<?php

namespace LabelDesk\Addons\EnterpriseConnect\Http\Controllers;

use App\Models\Track;
use App\Services\Catalog\ReleaseService;
use App\Services\Catalog\TrackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Services\Media\MediaReceiver;
use LabelDesk\Addons\EnterpriseConnect\Services\Release\ReleaseMirror;
use LabelDesk\Addons\EnterpriseConnect\Support\ServiceActor;
use RuntimeException;
use Throwable;

/**
 * Inbound release traffic from a child (HMAC-authenticated; the verified peer is
 * attached by AuthenticateNode). A release is mirrored through the core services,
 * its media arrives in integrity-checked chunks, and once complete it enters the
 * local Quality Control engine (and, at an intermediate node, is forwarded up).
 */
class ReleaseController
{
    public function __construct(
        protected ReleaseMirror $mirror,
        protected MediaReceiver $media,
        protected ServiceActor $serviceActor,
        protected TrackService $tracks,
        protected ReleaseService $releases,
    ) {}

    public function submit(Request $request): JsonResponse
    {
        $peer = $this->childPeer($request);
        if ($peer === null) {
            return response()->json(['message' => 'Releases may only come from a child.'], 403);
        }

        $payload = (array) $request->input('release');

        try {
            $result = $this->mirror->apply($payload, [
                'via_domain' => (string) $peer['domain'],
                'origin_node_uuid' => $request->input('origin_node_uuid'),
                'origin_domain' => $request->input('origin_domain'),
                'origin_release_id' => $request->input('origin_release_id'),
                'submitted_by_name' => $request->input('submitted_by_name'),
                'hop_path' => (array) $request->input('hop_path', []),
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Could not mirror the release: '.$e->getMessage()], 422);
        }

        return response()->json([
            'upstream_release_id' => $result['release']->id,
            'tracks' => $result['release']->tracks()->get(['id', 'isrc'])->map(fn ($t) => ['isrc' => $t->isrc, 'id' => $t->id]),
        ]);
    }

    public function mediaInit(Request $request): JsonResponse
    {
        if ($this->childPeer($request) === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        try {
            $this->media->init(
                (string) $request->input('transfer_id'),
                (string) $request->input('sha256'),
                (int) $request->input('size'),
                (string) $request->input('mime'),
                (string) $request->input('kind'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ready' => true]);
    }

    public function mediaChunk(Request $request): JsonResponse
    {
        if ($this->childPeer($request) === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        try {
            $this->media->chunk(
                (string) $request->input('transfer_id'),
                (int) $request->input('index'),
                (string) $request->input('data'),
                (string) $request->input('sha256'),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function mediaComplete(Request $request): JsonResponse
    {
        if ($this->childPeer($request) === null) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        try {
            $path = $this->media->complete((string) $request->input('transfer_id'));
            $this->attach($request, $path);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['stored' => true]);
    }

    /** Attach a completed media file to the target track (audio) or release (artwork). */
    protected function attach(Request $request, string $path): void
    {
        $actor = $this->serviceActor->user();
        $previous = Auth::user();
        Auth::setUser($actor);

        try {
            $release = \App\Models\Release::query()->findOrFail((int) $request->input('release_id'));
            $kind = (string) $request->input('kind');
            $name = (string) $request->input('filename', 'master');
            $mime = (string) $request->input('mime');
            $file = new UploadedFile($path, $name, $mime, null, true);

            if ($kind === 'artwork') {
                $this->releases->setArtwork($actor, $release, $file);
            } else {
                $track = Track::query()->where('release_id', $release->id)->where('isrc', $request->input('isrc'))->firstOrFail();
                $this->tracks->setAudio($actor, $track, $file);
            }
        } finally {
            @unlink($path);
            $previous ? Auth::setUser($previous) : Auth::forgetUser();
        }
    }

    /** @return array<string, mixed>|null the verified child peer */
    protected function childPeer(Request $request): ?array
    {
        $peer = (array) $request->attributes->get('enterprise_peer');

        return ($peer['source'] ?? null) === 'child' ? $peer : null;
    }
}
