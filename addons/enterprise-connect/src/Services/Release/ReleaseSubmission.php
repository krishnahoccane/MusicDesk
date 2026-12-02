<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Release;

use App\Models\Release;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseConnection;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Services\NodeTransport;
use LabelDesk\Addons\EnterpriseConnect\Support\NodeIdentity;
use RuntimeException;

/**
 * Child side of release propagation: package a locally-submitted release and
 * send it to the immediate parent, then stream each master and the artwork in
 * integrity-checked chunks. The origin identity, origin release id and the
 * ISRC/UPC minted at origin are carried unchanged. Only the immediate parent is
 * contacted; the parent forwards further up itself.
 */
class ReleaseSubmission
{
    public function __construct(
        protected ReleasePayload $payload,
        protected NodeTransport $transport,
        protected NodeIdentity $identity,
    ) {}

    public function submitToParent(Release $release, ?string $submittedByName = null): ?EnterpriseReleaseMapping
    {
        if (! $this->transport->hasParent()) {
            return null; // this installation is the top of its own chain
        }

        $mapping = $this->localMapping($release, $submittedByName);
        $payload = $this->payload->build($release);

        $response = $this->transport->toParent('release/submit', [
            'release' => $payload,
            'origin_node_uuid' => $mapping->origin_node_uuid,
            'origin_domain' => $mapping->origin_domain,
            'origin_release_id' => $mapping->origin_release_id,
            'submitted_by_name' => $submittedByName ?? $mapping->submitted_by_name,
            'hop_path' => array_values(array_unique(array_merge((array) $mapping->hop_path, [$this->identity->uuid()]))),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('The parent rejected the release submission.');
        }

        $mapping->update([
            'upstream_release_id' => $response->json('upstream_release_id'),
            'last_synced_at' => now(),
        ]);

        $this->streamMedia($release, $payload);

        // Media is attached on the parent; tell it the mirror is complete so it enters QC up there.
        $this->transport->toParent('release/finalize', [
            'origin_node_uuid' => $mapping->origin_node_uuid,
            'origin_release_id' => $mapping->origin_release_id,
        ]);

        return $mapping;
    }

    /** Ensure a mapping exists; when this installation originated the release, it is the origin. */
    protected function localMapping(Release $release, ?string $submittedByName = null): EnterpriseReleaseMapping
    {
        $mapping = EnterpriseReleaseMapping::query()->firstOrCreate(
            ['release_id' => $release->id],
            [
                'origin_node_uuid' => $this->identity->uuid(),
                'origin_domain' => $this->identity->domain(),
                'origin_release_id' => $release->id,
                'upc' => $release->upc,
                'isrcs' => $release->tracks()->pluck('isrc')->filter()->values()->all(),
                'submitted_by_name' => $submittedByName,
                'direction' => 'local',
                'hop_path' => [$this->identity->uuid()],
            ],
        );

        if ($submittedByName && $mapping->submitted_by_name !== $submittedByName) {
            $mapping->update(['submitted_by_name' => $submittedByName]);
        }

        return $mapping;
    }

    /** @param array<string, mixed> $payload */
    protected function streamMedia(Release $release, array $payload): void
    {
        foreach ($release->tracks()->get() as $track) {
            if ($track->audio_path) {
                $this->sendFile($release->id, $this->localPath($track->audio_path), (string) $track->audio_mime, 'audio', ['isrc' => $track->isrc, 'filename' => $track->audio_original_name ?: 'master']);
            }
        }

        if ($release->artwork_original_path || $release->artwork_path) {
            $art = $release->artwork_original_path ?: $release->artwork_path;
            $this->sendFile($release->id, $this->localPath($art), 'image/jpeg', 'artwork', ['filename' => 'artwork.jpg']);
        }
    }

    /** @param array<string, mixed> $target */
    protected function sendFile(int $releaseId, string $path, string $mime, string $kind, array $target): void
    {
        if (! is_file($path)) {
            return;
        }

        $transferId = 'rel'.$releaseId.'-'.$kind.'-'.Str::random(8);
        $size = filesize($path);
        $sha = (string) hash_file('sha256', $path);

        $this->transport->toParent('release/media/init', ['transfer_id' => $transferId, 'sha256' => $sha, 'size' => $size, 'mime' => $mime, 'kind' => $kind] + $target + ['release_id' => $releaseId]);

        $chunkBytes = (int) config('enterprise-connect.media.chunk_bytes', 5 * 1024 * 1024);
        $handle = fopen($path, 'rb');
        $index = 0;
        while (! feof($handle)) {
            $buffer = fread($handle, $chunkBytes);
            if ($buffer === '' || $buffer === false) {
                break;
            }
            $this->transport->toParent('release/media/chunk', ['transfer_id' => $transferId, 'index' => $index, 'data' => base64_encode($buffer), 'sha256' => hash('sha256', $buffer)]);
            $index++;
        }
        fclose($handle);

        $this->transport->toParent('release/media/complete', ['transfer_id' => $transferId, 'release_id' => $releaseId, 'kind' => $kind] + $target);
    }

    protected function localPath(string $path): string
    {
        return Storage::disk('local')->path($path);
    }
}
