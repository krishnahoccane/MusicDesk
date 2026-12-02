<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseDomain;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseUserSetting;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseWhitelabelRequest;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use Throwable;

/**
 * White-label configuration and its central approval.
 *
 * Every flag is persisted server-side and a white-label domain is only live once
 * the root (Label A) has authorized it. Enabling white-label on a non-root
 * installation raises a request that propagates up the chain to the root; the
 * approval propagates back down to the origin. The root installation authorizes
 * its own users' white-label locally (it IS the central authority).
 *
 * Loop prevention: each request carries a hop_path of node uuids; a node that
 * sees itself already in the path drops the request. Idempotency: requests and
 * decisions are keyed by request_uuid.
 */
class WhiteLabelService
{
    public function __construct(
        protected NodeIdentity $identity,
        protected RootHostDetector $rootHost,
        protected NodeTransport $transport,
    ) {}

    public function settingsFor(User $user): EnterpriseUserSetting
    {
        return EnterpriseUserSetting::query()->firstOrNew(['user_id' => $user->id]);
    }

    /**
     * Persist the white-label toggles for a user. When white-label is enabled
     * with a domain that is not yet approved, raise/propagate a request (or
     * authorize immediately if this installation is the root).
     *
     * @param  array{whitelabel_enabled?: bool, whitelabel_domain?: ?string, qc_module_enabled?: bool, child_whitelabel_enabled?: bool}  $data
     */
    public function saveSettings(User $subject, array $data): EnterpriseUserSetting
    {
        $setting = $this->settingsFor($subject);
        $newDomain = isset($data['whitelabel_domain']) ? NodeIdentity::normalize((string) $data['whitelabel_domain']) : $setting->whitelabel_domain;

        $domainChanged = $newDomain !== $setting->whitelabel_domain;

        $setting->fill([
            'whitelabel_enabled' => (bool) ($data['whitelabel_enabled'] ?? $setting->whitelabel_enabled),
            'whitelabel_domain' => $newDomain ?: null,
            'qc_module_enabled' => (bool) ($data['qc_module_enabled'] ?? $setting->qc_module_enabled),
            'child_whitelabel_enabled' => (bool) ($data['child_whitelabel_enabled'] ?? $setting->child_whitelabel_enabled),
        ]);

        // Changing the domain (or turning white-label on for a new domain) needs
        // fresh authorization.
        if ($domainChanged) {
            $setting->approved_by_root = false;
            $setting->approved_at = null;
        }

        $setting->save();

        if ($setting->whitelabel_enabled && filled($setting->whitelabel_domain) && ! $setting->approved_by_root) {
            if ($this->rootHost->isRoot()) {
                $this->authorizeLocally($setting);
            } else {
                $this->raiseRequest($subject, (string) $setting->whitelabel_domain);
            }
        }

        return $setting->fresh();
    }

    /** Raise a white-label request originating at this installation and send it up the chain. */
    public function raiseRequest(?User $subject, string $domain): EnterpriseWhitelabelRequest
    {
        $request = EnterpriseWhitelabelRequest::query()->updateOrCreate(
            ['requested_domain' => NodeIdentity::normalize($domain), 'origin_domain' => $this->identity->domain(), 'status' => 'pending'],
            [
                'request_uuid' => (string) Str::uuid(),
                'user_id' => $subject?->id,
                'subject_label' => $subject?->name,
                'origin_node_uuid' => $this->identity->uuid(),
                'hop_path' => [$this->identity->uuid()],
            ],
        );

        $this->forwardUp($request);

        return $request;
    }

    /**
     * Inbound: a child forwarded a white-label request. Deduplicate, guard loops,
     * record who it came from, then forward it further up (or hold it at the root).
     *
     * @param  array<string, mixed>  $payload
     */
    public function receiveRequest(array $payload, string $fromDomain): ?EnterpriseWhitelabelRequest
    {
        $uuid = (string) ($payload['request_uuid'] ?? '');
        if ($uuid === '') {
            return null;
        }

        $hopPath = array_values(array_filter((array) ($payload['hop_path'] ?? [])));
        if (in_array($this->identity->uuid(), $hopPath, true)) {
            Log::warning('EnterpriseConnect: dropping looping white-label request', ['uuid' => $uuid]);

            return null; // loop
        }
        $hopPath[] = $this->identity->uuid();

        $request = EnterpriseWhitelabelRequest::query()->updateOrCreate(
            ['request_uuid' => $uuid],
            [
                'requested_domain' => NodeIdentity::normalize((string) ($payload['requested_domain'] ?? '')),
                'subject_label' => $payload['subject_label'] ?? null,
                'origin_node_uuid' => $payload['origin_node_uuid'] ?? null,
                'origin_domain' => NodeIdentity::normalize((string) ($payload['origin_domain'] ?? $fromDomain)),
                'received_from_domain' => NodeIdentity::normalize($fromDomain),
                'status' => 'pending',
                'hop_path' => $hopPath,
            ],
        );

        $this->forwardUp($request);

        return $request;
    }

    /** Approve a pending request (at the root), then route the decision down toward the origin. */
    public function approve(EnterpriseWhitelabelRequest $request, ?User $actor = null): void
    {
        $request->update(['status' => 'approved', 'decided_by' => $actor?->name ?? 'root', 'decided_at' => now()]);
        $this->routeDecisionDown($request);
    }

    public function reject(EnterpriseWhitelabelRequest $request, ?User $actor = null, ?string $reason = null): void
    {
        $request->update(['status' => 'rejected', 'decided_by' => $actor?->name ?? 'root', 'decided_at' => now(), 'reason' => $reason]);
        $this->routeDecisionDown($request);
    }

    /**
     * Inbound: a parent sent a decision. Apply it locally if this is the origin,
     * otherwise forward it further down toward the origin.
     *
     * @param  array<string, mixed>  $payload
     */
    public function receiveDecision(array $payload): void
    {
        $uuid = (string) ($payload['request_uuid'] ?? '');
        $status = (string) ($payload['status'] ?? '');
        if ($uuid === '' || ! in_array($status, ['approved', 'rejected'], true)) {
            return;
        }

        $request = EnterpriseWhitelabelRequest::query()->where('request_uuid', $uuid)->first();
        if ($request === null) {
            return; // unknown here; nothing to route
        }

        $request->update(['status' => $status, 'decided_by' => $payload['decided_by'] ?? 'root', 'decided_at' => now(), 'reason' => $payload['reason'] ?? null]);

        if ($request->origin_node_uuid === $this->identity->uuid()) {
            if ($status === 'approved') {
                $this->applyApprovalToSubject($request);
            }

            return;
        }

        $this->routeDecisionDown($request);
    }

    // ---------------------------------------------------------------- internals

    protected function forwardUp(EnterpriseWhitelabelRequest $request): void
    {
        if ($this->rootHost->isRoot() || ! $this->transport->hasParent()) {
            return; // the root holds it for central approval
        }

        try {
            $this->transport->toParent('whitelabel/request', [
                'request_uuid' => $request->request_uuid,
                'requested_domain' => $request->requested_domain,
                'subject_label' => $request->subject_label,
                'origin_node_uuid' => $request->origin_node_uuid,
                'origin_domain' => $request->origin_domain,
                'hop_path' => $request->hop_path,
            ]);
        } catch (Throwable $e) {
            Log::warning('EnterpriseConnect: white-label request not forwarded', ['error' => $e->getMessage()]);
        }
    }

    protected function routeDecisionDown(EnterpriseWhitelabelRequest $request): void
    {
        // At the origin there is nowhere further down.
        if ($request->origin_node_uuid === $this->identity->uuid()) {
            if ($request->status === 'approved') {
                $this->applyApprovalToSubject($request);
            }

            return;
        }

        $childDomain = $request->received_from_domain;
        if (! $childDomain) {
            return;
        }

        $child = EnterpriseConnection::query()->children()->where('remote_domain', $childDomain)->whereNull('revoked_at')->first();
        if ($child === null) {
            return;
        }

        try {
            $this->transport->toChild($child, 'whitelabel/decision', [
                'request_uuid' => $request->request_uuid,
                'status' => $request->status,
                'decided_by' => $request->decided_by,
                'reason' => $request->reason,
            ]);
        } catch (Throwable $e) {
            Log::warning('EnterpriseConnect: white-label decision not routed down', ['error' => $e->getMessage()]);
        }
    }

    protected function applyApprovalToSubject(EnterpriseWhitelabelRequest $request): void
    {
        $setting = EnterpriseUserSetting::query()
            ->where('whitelabel_domain', $request->requested_domain)
            ->when($request->user_id, fn ($q) => $q->orWhere('user_id', $request->user_id))
            ->first();

        if ($setting !== null) {
            $setting->update(['approved_by_root' => true, 'approved_at' => now()]);
        }

        $this->authorizeDomain($request->requested_domain);
    }

    protected function authorizeLocally(EnterpriseUserSetting $setting): void
    {
        $setting->update(['approved_by_root' => true, 'approved_at' => now()]);
        $this->authorizeDomain((string) $setting->whitelabel_domain);
    }

    protected function authorizeDomain(string $domain): void
    {
        EnterpriseDomain::query()->updateOrCreate(
            ['domain' => NodeIdentity::normalize($domain)],
            ['kind' => 'whitelabel', 'authorized' => true, 'authorized_by_root' => true, 'source' => 'root'],
        );
    }
}
