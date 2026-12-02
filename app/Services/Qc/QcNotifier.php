<?php

namespace App\Services\Qc;

use App\Models\QcSubmission;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * E-mails for QC workflow events, using the app's plain-mail pattern (the same one sign-ups and
 * support sign-in use). Never throws: a mail problem must not roll back a QC decision.
 */
class QcNotifier
{
    /** The reviewers assigned to a step now have a release waiting for them. */
    public function stepAssigned(QcSubmission $submission, int $stepIndex): void
    {
        $users = $this->activeUsers($submission->assignedTo($stepIndex));
        if ($users === []) {
            return;
        }
        $title = $submission->release->displayTitle();
        $step = $submission->stepName($stepIndex);

        foreach ($users as $user) {
            $this->send($user->email, __('QC task: :title', ['title' => $title]), [
                __('Hello :name,', ['name' => $user->name]),
                '',
                __('":title" is waiting for your review at the “:step” step.', ['title' => $title, 'step' => $step]),
                $this->link($submission),
            ]);
        }
    }

    public function submitterRejected(QcSubmission $submission, string $reason): void
    {
        $this->toSubmitter($submission, __('Changes needed: :title', ['title' => $submission->release->displayTitle()]), [
            __('Your release ":title" was rejected during quality control.', ['title' => $submission->release->displayTitle()]),
            '',
            __('Reason: :reason', ['reason' => $reason]),
            '',
            __('You can edit the release and submit it again.'),
        ]);
    }

    public function submitterReverted(QcSubmission $submission, string $reason): void
    {
        $this->toSubmitter($submission, __('Corrections requested: :title', ['title' => $submission->release->displayTitle()]), [
            __('Your release ":title" was returned to you for corrections.', ['title' => $submission->release->displayTitle()]),
            '',
            __('What to correct: :reason', ['reason' => $reason]),
            '',
            __('Make the changes and submit it again; quality control will start over.'),
        ]);
    }

    public function submitterApproved(QcSubmission $submission): void
    {
        $this->toSubmitter($submission, __('Approved: :title', ['title' => $submission->release->displayTitle()]), [
            __('Good news — ":title" passed quality control and is ready for delivery.', ['title' => $submission->release->displayTitle()]),
            $this->link($submission),
        ]);
    }

    protected function toSubmitter(QcSubmission $submission, string $subject, array $lines): void
    {
        $user = $submission->submitter;
        if ($user && $user->is_active) {
            array_unshift($lines, __('Hello :name,', ['name' => $user->name]), '');
            $this->send($user->email, $subject, $lines);
        }
    }

    /** @param  list<int>  $ids  @return list<User> */
    protected function activeUsers(array $ids): array
    {
        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->where('is_active', true)->get()->all();
    }

    protected function link(QcSubmission $submission): string
    {
        return rescue(fn () => route('qc.review', $submission->release_id), '', report: false);
    }

    protected function send(?string $to, string $subject, array $lines): void
    {
        if (! $to || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            Mail::raw(implode("\n", array_filter($lines, fn ($l) => $l !== null)), fn ($m) => $m->to($to)->subject($subject));
        } catch (Throwable $e) {
            Log::warning('QC notification could not be sent', ['error' => $e->getMessage()]);
        }
    }
}
