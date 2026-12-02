<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LabelDesk\Addons\EnterpriseConnect\Services\Qc\QcPropagator;

/**
 * Inbound QC traffic (HMAC-authenticated; the verified peer is attached by
 * AuthenticateNode). A decision only ever comes DOWN from the immediate parent;
 * this node reflects it locally and relays it one hop further toward the origin.
 */
class QcController
{
    public function __construct(protected QcPropagator $propagator) {}

    public function decision(Request $request): JsonResponse
    {
        if (! $this->fromParent($request)) {
            return response()->json(['message' => 'QC decisions may only come from the parent.'], 403);
        }

        $data = $request->validate([
            'origin_node_uuid' => ['required', 'string'],
            'origin_release_id' => ['required', 'integer'],
            'decision' => ['required', 'string', 'in:approved,rejected,reverted_user'],
            'reason' => ['nullable', 'string', 'max:5000'],
            'source_domain' => ['nullable', 'string', 'max:255'],
        ]);

        $applied = $this->propagator->receiveDecision($data);

        return response()->json(['applied' => $applied]);
    }

    protected function fromParent(Request $request): bool
    {
        $peer = (array) $request->attributes->get('enterprise_peer');

        return ($peer['source'] ?? null) === 'parent';
    }
}
