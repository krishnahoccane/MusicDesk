<?php

namespace App\Services\Qc;

use App\Enums\QcStatus;
use App\Enums\QcStepStatus;
use App\Enums\ReleaseStatus;
use App\Exceptions\CatalogException;
use App\Models\QcComment;
use App\Models\QcStepExecution;
use App\Models\QcSubmission;
use App\Models\QcWorkflow;
use App\Models\Release;
use App\Models\User;
use App\Services\Activity\ActivityLogger;
use App\Services\Catalog\ReleaseWorkflow;
use Illuminate\Support\Facades\DB;

/**
 * The sequential QC workflow engine. Every transition runs inside a locked transaction, is
 * re-checked against the submission's current state (so concurrent reviewers cannot double-decide),
 * records an immutable audit event, and notifies the people who need to act next.
 *
 * Release status is kept in step with QC so distribution still works: a completed QC marks the
 * release Ready (deliverable); a rejection or a revert-to-user marks it Rejected (editable again).
 */
class QcWorkflowEngine
{
    public function __construct(
        protected ActivityLogger $activity,
        protected ReleaseWorkflow $completeness,
        protected QcNotifier $notifier,
    ) {}

    // ------------------------------------------------------------ submit / resubmit

    /**
     * Submit a release to the active QC workflow (first submission) or resubmit a rejected /
     * returned release (a fresh revision that starts again from step 1).
     *
     * @throws CatalogException
     */
    public function submit(User $actor, Release $release): QcSubmission
    {
        abort_unless($actor->can('releases.submit'), 403);
        if ($release->trashed()) {
            throw new CatalogException(__('This release has been deleted.'));
        }

        $current = $this->currentSubmission($release);
        if ($current && $current->status->isOpen()) {
            throw new CatalogException(__('This release is already in quality control.'));
        }
        if ($current && $current->status === QcStatus::Approved) {
            throw new CatalogException(__('This release has already passed quality control.'));
        }

        $missing = collect($this->completeness->checklist($release))->reject(fn ($i) => $i['ok'])->pluck('label');
        if ($missing->isNotEmpty()) {
            throw new CatalogException(__('The release is not complete yet: :items.', ['items' => $missing->implode('; ')]));
        }

        $workflow = QcWorkflow::current();
        if (! $workflow || $workflow->steps->isEmpty()) {
            throw new CatalogException(__('No active QC workflow is configured. An administrator can set one up in Settings → QC Workflow.'));
        }

        $resubmitting = $current !== null;

        $submission = DB::transaction(function () use ($actor, $release, $workflow, $resubmitting) {
            /** @var Release $locked */
            $locked = Release::query()->whereKey($release->id)->lockForUpdate()->firstOrFail();

            $revision = (int) QcSubmission::query()->where('release_id', $locked->id)->max('revision') + 1;
            $snapshot = $workflow->snapshot();

            $submission = QcSubmission::query()->create([
                'release_id' => $locked->id,
                'qc_workflow_id' => $workflow->id,
                'revision' => $revision,
                'status' => QcStatus::InProgress,
                'workflow_snapshot' => $snapshot,
                'current_step' => 0,
                'submitted_by' => $actor->id,
                'started_at' => now(),
            ]);

            foreach ($snapshot['steps'] as $index => $step) {
                $submission->executions()->create([
                    'step_index' => $index,
                    'name' => $step['name'],
                    'status' => $index === 0 ? QcStepStatus::Active : QcStepStatus::Pending,
                    'activated_at' => $index === 0 ? now() : null,
                ]);
            }

            $locked->forceFill(['status' => ReleaseStatus::Submitted->value, 'submitted_at' => now(), 'approved_at' => null])->save();

            return $submission;
        });

        $this->event($submission, $actor, $resubmitting ? 'resubmitted' : 'submitted', toStatus: QcStatus::InProgress->value,
            meta: ['revision' => $submission->revision]);
        if ($resubmitting) {
            $this->event($submission, $actor, 'workflow_restarted');
        }
        $this->event($submission, $actor, 'workflow_initiated', meta: ['workflow' => $workflow->name]);
        $this->event($submission, $actor, 'step_activated', stepIndex: 0, meta: ['step' => $submission->stepName(0)]);

        $this->activity->log('qc.submitted', __('Submitted ":title" for quality control (revision :rev)', [
            'title' => $release->displayTitle(), 'rev' => $submission->revision,
        ]), $release, ['revision' => $submission->revision], $actor);

        $this->notifier->stepAssigned($submission, 0);

        return $submission;
    }

    public function resubmit(User $actor, Release $release): QcSubmission
    {
        $current = $this->currentSubmission($release);
        if (! $current || ! in_array($current->status, [QcStatus::Rejected, QcStatus::Reverted], true)) {
            throw new CatalogException(__('This release is not waiting to be resubmitted.'));
        }
        if ($current->status === QcStatus::Reverted && $current->reverted_to !== 'user') {
            throw new CatalogException(__('This release is still with the QC team.'));
        }

        return $this->submit($actor, $release);
    }

    // ------------------------------------------------------------ reviewer decisions

    public function approveStep(User $actor, QcSubmission $submission, ?string $comment = null): void
    {
        $this->decide($actor, $submission, function (QcSubmission $locked, QcStepExecution $active) use ($actor, $comment) {
            $active->forceFill([
                'status' => QcStepStatus::Approved->value, 'decision' => 'approve',
                'decided_by' => $actor->id, 'decided_at' => now(), 'reason' => $comment ?: null,
            ])->save();

            $steps = $locked->snapshotSteps();
            $next = $active->step_index + 1;

            if ($next < count($steps)) {
                $locked->executions()->where('step_index', $next)->update([
                    'status' => QcStepStatus::Active->value, 'activated_at' => now(),
                ]);
                $locked->forceFill(['current_step' => $next, 'status' => QcStatus::InProgress->value, 'reverted_to' => null])->save();

                return ['next' => $next];
            }

            // Last step approved: QC is complete and the release becomes deliverable.
            $locked->forceFill(['current_step' => null, 'status' => QcStatus::Approved->value, 'reverted_to' => null, 'completed_at' => now()])->save();
            Release::query()->whereKey($locked->release_id)->update(['status' => ReleaseStatus::Ready->value, 'approved_at' => now()]);

            return ['completed' => true];
        }, function (QcSubmission $submission, array $result, QcStepExecution $active) use ($actor, $comment) {
            $this->event($submission, $actor, 'approved', stepIndex: $active->step_index, reason: $comment,
                toStatus: QcStatus::InProgress->value, meta: ['step' => $active->name]);

            if ($result['completed'] ?? false) {
                $this->event($submission, $actor, 'completed', toStatus: QcStatus::Approved->value);
                $this->activity->log('qc.completed', __('":title" passed quality control', ['title' => $submission->release->displayTitle()]), $submission->release, [], $actor);
                $this->notifier->submitterApproved($submission);
            } else {
                $this->event($submission, $actor, 'step_activated', stepIndex: $result['next'], meta: ['step' => $submission->stepName($result['next'])]);
                $this->notifier->stepAssigned($submission, $result['next']);
            }
        });
    }

    public function reject(User $actor, QcSubmission $submission, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CatalogException(__('A rejection needs a reason.'));
        }

        $this->decide($actor, $submission, function (QcSubmission $locked, QcStepExecution $active) use ($actor, $reason) {
            $active->forceFill([
                'status' => QcStepStatus::Rejected->value, 'decision' => 'reject',
                'decided_by' => $actor->id, 'decided_at' => now(), 'reason' => $reason,
            ])->save();
            $locked->forceFill(['status' => QcStatus::Rejected->value, 'reverted_to' => null])->save();
            // The release becomes editable again so the submitter can fix it.
            Release::query()->whereKey($locked->release_id)->update(['status' => ReleaseStatus::Rejected->value]);

            return [];
        }, function (QcSubmission $submission, array $result, QcStepExecution $active) use ($actor, $reason) {
            $this->event($submission, $actor, 'rejected', stepIndex: $active->step_index, reason: $reason,
                toStatus: QcStatus::Rejected->value, meta: ['step' => $active->name]);
            $this->activity->log('qc.rejected', __('Rejected ":title" during quality control', ['title' => $submission->release->displayTitle()]), $submission->release, ['step' => $active->name], $actor);
            $this->notifier->submitterRejected($submission, $reason);
        });
    }

    /** Revert to an earlier step: approvals from that step onward are invalidated, earlier ones kept. */
    public function revertToStep(User $actor, QcSubmission $submission, int $target, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CatalogException(__('A revert needs a reason and correction instructions.'));
        }

        $this->decide($actor, $submission, function (QcSubmission $locked, QcStepExecution $active) use ($actor, $target, $reason) {
            if ($target < 0 || $target >= $active->step_index) {
                throw new CatalogException(__('Choose an earlier step to revert to.'));
            }

            // Everything from the target step onward must be reviewed again.
            foreach ($locked->executions()->where('step_index', '>=', $target)->get() as $execution) {
                $execution->forceFill([
                    'status' => $execution->step_index === $target ? QcStepStatus::Active->value : QcStepStatus::Invalidated->value,
                    'decision' => null, 'decided_by' => null, 'decided_at' => null, 'reason' => null,
                    'activated_at' => $execution->step_index === $target ? now() : null,
                ])->save();
            }
            // Record the revert decision as a note on the step it came from.
            $locked->comments()->create(['step_index' => $active->step_index, 'user_id' => $actor->id,
                'body' => __('Reverted to “:step”: :reason', ['step' => $locked->stepName($target), 'reason' => $reason])]);

            $locked->forceFill(['current_step' => $target, 'status' => QcStatus::Reverted->value, 'reverted_to' => 'step'])->save();
            // The release stays in QC (not editable by the submitter) while a reviewer handles it.
            Release::query()->whereKey($locked->release_id)->update(['status' => ReleaseStatus::Submitted->value]);

            return ['target' => $target, 'from' => $active->step_index];
        }, function (QcSubmission $submission, array $result, QcStepExecution $active) use ($actor, $reason) {
            $this->event($submission, $actor, 'reverted_step', stepIndex: $result['target'], reason: $reason,
                toStatus: QcStatus::Reverted->value, meta: ['from' => $submission->stepName($result['from']), 'to' => $submission->stepName($result['target'])]);
            $this->activity->log('qc.reverted', __('Reverted ":title" to an earlier QC step', ['title' => $submission->release->displayTitle()]), $submission->release, [], $actor);
            $this->notifier->stepAssigned($submission, $result['target']);
        });
    }

    /** Revert to the submitting user: QC stops, the release becomes editable, resubmission restarts QC. */
    public function revertToUser(User $actor, QcSubmission $submission, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new CatalogException(__('Explain what the submitter needs to correct.'));
        }

        $this->decide($actor, $submission, function (QcSubmission $locked, QcStepExecution $active) use ($actor, $reason) {
            $active->forceFill([
                'status' => QcStepStatus::Reverted->value, 'decision' => 'revert',
                'decided_by' => $actor->id, 'decided_at' => now(), 'reason' => $reason,
            ])->save();
            $locked->forceFill(['status' => QcStatus::Reverted->value, 'reverted_to' => 'user'])->save();
            Release::query()->whereKey($locked->release_id)->update(['status' => ReleaseStatus::Rejected->value]);

            return [];
        }, function (QcSubmission $submission, array $result, QcStepExecution $active) use ($actor, $reason) {
            $this->event($submission, $actor, 'reverted_user', stepIndex: $active->step_index, reason: $reason,
                toStatus: QcStatus::Reverted->value, meta: ['step' => $active->name]);
            $this->activity->log('qc.reverted', __('Returned ":title" to the submitter for corrections', ['title' => $submission->release->displayTitle()]), $submission->release, [], $actor);
            $this->notifier->submitterReverted($submission, $reason);
        });
    }

    public function addComment(User $actor, QcSubmission $submission, string $body): QcComment
    {
        abort_unless($this->canView($actor, $submission), 403);
        $body = trim($body);
        if ($body === '') {
            throw new CatalogException(__('Write a comment first.'));
        }

        $comment = $submission->comments()->create(['step_index' => $submission->current_step, 'user_id' => $actor->id, 'body' => $body]);
        $this->event($submission, $actor, 'commented', stepIndex: $submission->current_step);

        return $comment;
    }

    // ------------------------------------------------------------ authorization

    /** A reviewer assigned to the active step, or an administrator with the override permission. */
    public function canAct(User $actor, QcSubmission $submission): bool
    {
        if (! $submission->awaitsReview() || $submission->current_step === null) {
            return false;
        }
        if ($actor->can('qc.manage')) {
            return true; // administrative override
        }
        // Nobody reviews their own submission without the override.
        if ((int) $submission->submitted_by === $actor->id) {
            return false;
        }

        return $actor->can('qc.review') && in_array($actor->id, $submission->assignedTo($submission->current_step), true);
    }

    public function canView(User $actor, QcSubmission $submission): bool
    {
        return $actor->can('qc.manage') || $actor->can('qc.review')
            || (int) $submission->submitted_by === $actor->id;
    }

    // ------------------------------------------------------------ internals

    protected function currentSubmission(Release $release): ?QcSubmission
    {
        return QcSubmission::query()->where('release_id', $release->id)->orderByDesc('revision')->first();
    }

    /**
     * Run a reviewer decision under a row lock, after re-checking that the user may still act and the
     * step is still the active one. $apply changes state and returns data; $after fires events/notices.
     */
    protected function decide(User $actor, QcSubmission $submission, callable $apply, callable $after): void
    {
        $result = DB::transaction(function () use ($actor, $submission, $apply) {
            /** @var QcSubmission $locked */
            $locked = QcSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if (! $this->canAct($actor, $locked)) {
                throw new CatalogException(__('You are not allowed to act on this step, or it has already been decided.'));
            }

            $active = $locked->executions()->where('step_index', $locked->current_step)->first();
            if (! $active || $active->status !== QcStepStatus::Active) {
                throw new CatalogException(__('This step has already been handled. Refresh the page.'));
            }

            return [$apply($locked, $active), $locked->fresh(), $active->fresh()];
        });

        [$data, $fresh, $active] = $result;
        $after($fresh, $data, $active);
    }

    protected function event(QcSubmission $submission, User $actor, string $action, ?int $stepIndex = null, ?string $reason = null, ?string $toStatus = null, array $meta = []): void
    {
        $submission->events()->create([
            'release_id' => $submission->release_id,
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'action' => $action,
            'step_index' => $stepIndex,
            'to_status' => $toStatus,
            'reason' => $reason ?: null,
            'meta' => $meta ?: null,
        ]);
    }
}
