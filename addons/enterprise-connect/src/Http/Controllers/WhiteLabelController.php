<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LabelDesk\Addons\EnterpriseConnect\Services\WhiteLabelService;

/**
 * Inbound white-label traffic between nodes (HMAC-authenticated by
 * AuthenticateNode, which attaches the verified peer). A child posts a request
 * up; a parent posts a decision down.
 */
class WhiteLabelController
{
    public function __construct(protected WhiteLabelService $whitelabel) {}

    public function request(Request $request): JsonResponse
    {
        $peer = (array) $request->attributes->get('enterprise_peer');
        if (($peer['source'] ?? null) !== 'child') {
            return response()->json(['message' => 'Requests may only come from a child.'], 403);
        }

        $stored = $this->whitelabel->receiveRequest($request->all(), (string) ($peer['domain'] ?? ''));

        return response()->json(['accepted' => $stored !== null]);
    }

    public function decision(Request $request): JsonResponse
    {
        $peer = (array) $request->attributes->get('enterprise_peer');
        if (($peer['source'] ?? null) !== 'parent') {
            return response()->json(['message' => 'Decisions may only come from the parent.'], 403);
        }

        $this->whitelabel->receiveDecision($request->all());

        return response()->json(['accepted' => true]);
    }
}
