<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Qc;

use App\Enums\QcStatus;
use App\Enums\ReleaseStatus;
use App\Models\QcEvent;
use App\Models\Release;
use App\Models\User;
use App\Services\Qc\QcWorkflowEngine;
use Illuminate\Support\Facades\DB;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseInstallation;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Services\NodeTransport;
use LabelDesk\Addons\EnterpriseConnect\Services\Release\ReleaseSubmission;
use LabelDesk\Addons\EnterpriseConnect\Services\Webhooks\WebhookEmitter;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use LabelDesk\Addons\EnterpriseConnect\Support\ServiceActor;
use Throwable;

/**
 * Multi-tier Quality Control propagation. This never duplicates the v4.4.1 QC
 * engine: it reacts to the engine's own immutable {@see QcEvent} audit rows (the
 * engine fires no Laravel events) and drives the same engine to move a release on.
 *
 * Up the chain (origin → root): when a tier's QC completes — or is auto-accepted
 * because this tier's QC stage is disabled — the release is forwarded to the
 * immediate parent, where it enters that tier's QC stage. Each tier's enable flag
 * governs ONLY its own stage; a disabled tier auto-accepts and forwards, and can
 * never bypass another tier's QC.
 *
 * Down the chain (deciding tier → origin): a rejection or a return-to-submitter
 * cascades to the child the release arrived from, hop by hop, until it reaches the
 * origin and makes the release editable again. The original reason and the tier
 * that decided are preserved unchanged across every hop. The final, enterprise-wide
 * approval is the ROOT's approval, which likewise cascades down to the origin.
 *
 * A re-entrancy guard keeps our own engine-driving (auto-accept, applying an
 * upstream decision) from being re-processed as if a local reviewer had acted.
 */
class QcPropagator
{
    /** True while THIS service is driving the core engine, so the observer ignores the events we cause. */
    protected static bool $applying = false;

    public function __construct(
        protected QcWorkflowEngine $engine,
        protected ServiceActor $serviceActor,
        protected NodeTransport $transport,
        protected ReleaseSubmission $submission,
        protected NodeIdentity $identity,
        protected WebhookEmitter $webhooks,
    ) {}

    /** Emit a webhook event for a chain happening; never let a webhook failure break QC. */
    protected function emit(string $type, array $payload): void
    {
        try {
            $this->webhooks->emit($type, $payload);
        } catch (Throwable) {
            // best-effort: webhook delivery is retried by the background task
        }
    }

    // ------------------------------------------------------------ settings

    /** This installation's QC stage on/off. Default on. Governs only this node's stage. */
    public function tierQcEnabled(): bool
    {
        $self = EnterpriseInstallation::selfNode();

        return (bool) ($self?->meta['qc_enabled'] ?? true);
    }

    public function setTierQcEnabled(bool $enabled): void
    {
        $self = EnterpriseInstallation::selfNode();
        if ($self === null) {
            return;
        }
        $meta = $self->meta ?? [];
        $meta['qc_enabled'] = $enabled;
        $self->update(['meta' => $meta]);
    }

    // ------------------------------------------------------------ observer entry point

    /** Called by the QcEvent observer for every QC audit row the engine writes. */
    public function onQcEvent(QcEvent $event): void
    {
        if (self::$applying) {
            return; // our own driving; not a genuine local decision
        }

        $release = Release::query()->find($event->release_id);
        if ($release === null) {
            return;
        }

        match ($event->action) {
            'submitted', 'resubmitted' => $this->onSubmitted($release),
            'completed' => $this->onCompleted($release),
            'rejected' => $this->onLocalDecision($release, 'rejected', $event->reason),
            'reverted_user' => $this->onLocalDecision($release, 'reverted_user', $event->reason),
            default => null, // step_activated, approved, reverted_step, commented: internal to this tier
        };
    }

    // ------------------------------------------------------------ up the chain

    /** A release just entered this tier's QC. If this tier's QC is disabled, auto-accept and let it forward. */
    protected function onSubmitted(Release $release): void
    {
        if ($this->tierQcEnabled()) {
            return; // reviewers will act; forwarding happens on 'completed'
        }
        if (! $this->belongsToChain($release)) {
            return; // not an enterprise release; leave core QC untouched
        }

        $this->autoAccept($release); // drives approveStep → fires 'completed' → onCompleted forwards
    }

    /** QC passed at this tier (a reviewer approved the last step, or auto-accept completed it). */
    protected function onCompleted(Release $release): void
    {
        $mapping = EnterpriseReleaseMapping::forRelease($release->id);

        if ($this->transport->hasParent()) {
            // Forward up: a child's own release, or an intermediate mirror. The origin identity,
            // origin release id and the ISRC/UPC minted at origin travel unchanged (ReleaseSubmission).
            self::$applying = true;
            try {
                $submitter = $mapping?->submitted_by_name ?? $this->submitterName($release);
                $this->submission->submitToParent($release, $submitter);
            } finally {
                self::$applying = false;
            }
            $fresh = EnterpriseReleaseMapping::forRelease($release->id);
            $fresh?->update(['qc_state' => 'forwarded']);
            $this->emit('release.forwarded', ['release_id' => $release->id, 'origin_release_id' => $fresh?->origin_release_id, 'upstream_release_id' => $fresh?->upstream_release_id]);

            return;
        }

        // No parent: this is the root. A mirror that reached the root is now approved
        // enterprise-wide, so the approval cascades down to the origin.
        if ($mapping && $mapping->via_domain) {
            $mapping->update(['qc_state' => 'approved']);
            $this->emit('qc.approved', ['release_id' => $release->id, 'origin_release_id' => $mapping->origin_release_id, 'final' => true]);
            $this->cascadeDown($mapping, 'approved', null, $this->identity->domain());
        }
    }

    /** Drive the engine to approve every remaining step with the service actor (QC disabled at this tier). */
    protected function autoAccept(Release $release): void
    {
        $actor = $this->serviceActor->user();
        $reason = __('Auto-accepted: QC is disabled at this tier.');

        $submission = $release->currentQcSubmission();
        $guard = 0;
        while ($submission && $submission->awaitsReview() && $guard++ < 500) {
            $this->engine->approveStep($actor, $submission, $reason);
            $submission = $release->fresh()?->currentQcSubmission();
        }
    }

    // ------------------------------------------------------------ down the chain

    /** A local reviewer rejected or returned a mirror: cascade the decision toward the origin. */
    protected function onLocalDecision(Release $release, string $decision, ?string $reason): void
    {
        $mapping = EnterpriseReleaseMapping::forRelease($release->id);
        if ($mapping === null || ! $mapping->via_domain) {
            return; // only a mirror received from a child cascades down
        }

        $mapping->update(['qc_state' => $decision]);
        $this->emit('qc.'.$decision, ['release_id' => $release->id, 'origin_release_id' => $mapping->origin_release_id, 'reason' => $reason]);
        $this->cascadeDown($mapping, $decision, $reason, $this->identity->domain());
    }

    /** Send a decision to the child the release arrived from. Only the immediate neighbour is contacted. */
    protected function cascadeDown(EnterpriseReleaseMapping $mapping, string $decision, ?string $reason, ?string $source): void
    {
        if (! $mapping->via_domain) {
            return; // we are the origin: the local engine already reflects the decision
        }

        $child = EnterpriseConnection::query()->children()
            ->where('remote_domain', $mapping->via_domain)
            ->where('status', 'connected')->whereNull('revoked_at')->first();
        if ($child === null) {
            return; // the child is gone; nothing to notify
        }

        $this->transport->toChild($child, 'qc/decision', [
            'origin_node_uuid' => $mapping->origin_node_uuid,
            'origin_release_id' => $mapping->origin_release_id,
            'decision' => $decision,       // approved | rejected | reverted_user
            'reason' => $reason,
            'source_domain' => $source,    // the tier that decided; preserved unchanged down the chain
        ]);
    }

    // ------------------------------------------------------------ inbound (from the parent)

    /** Finalize an inbound mirror: it is complete, so put it into this tier's QC stage. */
    public function ingest(Release $release): void
    {
        if (! $this->belongsToChain($release)) {
            return;
        }
        // engine.submit fires 'submitted' → the observer forwards (if QC disabled here) or waits.
        $this->engine->submit($this->serviceActor->user(), $release);
    }

    /**
     * A decision arrived from the parent. Reflect it on this node and relay it one hop further down.
     *
     * @param  array{origin_node_uuid: ?string, origin_release_id: ?int, decision: string, reason: ?string, source_domain: ?string}  $data
     */
    public function receiveDecision(array $data): bool
    {
        $mapping = EnterpriseReleaseMapping::query()
            ->where('origin_node_uuid', $data['origin_node_uuid'] ?? null)
            ->where('origin_release_id', $data['origin_release_id'] ?? null)
            ->first();
        if ($mapping === null || $mapping->release === null) {
            return false;
        }

        $decision = (string) ($data['decision'] ?? '');
        $reason = $data['reason'] ?? null;
        $source = $data['source_domain'] ?? null;
        $mapping->update(['qc_state' => $decision]);

        if ($decision === 'approved') {
            // This node's QC already completed (that is how the release forwarded up); just relay down.
            $this->cascadeDown($mapping, 'approved', $reason, $source);

            return true;
        }

        if (in_array($decision, ['rejected', 'reverted_user'], true)) {
            $this->applyUpstreamDecision($mapping->release, $decision, $reason, $source);
            $this->cascadeDown($mapping, $decision, $reason, $source);

            return true;
        }

        return false;
    }

    /**
     * Reflect an upstream rejection/return on this node's (already-closed) QC submission and make the
     * release editable again, preserving the original reason and the deciding tier. Done directly
     * (not through a reviewer action) because the decision originates up-chain, not from a local step.
     */
    protected function applyUpstreamDecision(Release $release, string $decision, ?string $reason, ?string $source): void
    {
        $actor = $this->serviceActor->user();
        $submission = $release->currentQcSubmission();

        self::$applying = true;
        try {
            DB::transaction(function () use ($release, $submission, $decision, $reason, $source, $actor) {
                if ($submission) {
                    $submission->forceFill([
                        'status' => QcStatus::Rejected->value,
                        'reverted_to' => $decision === 'reverted_user' ? 'user' : null,
                    ])->save();

                    $submission->events()->create([
                        'release_id' => $release->id,
                        'user_id' => $actor->id,
                        'user_name' => $source ? (__('via').' '.$source) : $actor->name,
                        'action' => $decision === 'reverted_user' ? 'reverted_user' : 'rejected',
                        'to_status' => QcStatus::Rejected->value,
                        'reason' => $reason,
                        'meta' => ['enterprise_source' => $source, 'upstream' => true],
                    ]);
                }
                // Editable again so the submitter can correct and resubmit (which restarts the chain).
                Release::query()->whereKey($release->id)->update(['status' => ReleaseStatus::Rejected->value]);
            });
        } finally {
            self::$applying = false;
        }
    }

    // ------------------------------------------------------------ helpers

    /** A release is part of the chain if it already has a mapping, or this install forwards (has a parent). */
    protected function belongsToChain(Release $release): bool
    {
        return EnterpriseReleaseMapping::forRelease($release->id) !== null || $this->transport->hasParent();
    }

    protected function submitterName(Release $release): ?string
    {
        $submission = $release->currentQcSubmission();

        return $submission ? User::query()->whereKey($submission->submitted_by)->value('name') : null;
    }
}
