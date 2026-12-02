<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Release;

use App\Models\Release;

/**
 * Serializes a release (metadata, artists, tracks, credits) into a portable
 * payload for the parent to mirror. Identifiers minted at origin — the release
 * UPC and each track ISRC — are included verbatim so the parent preserves them
 * and never regenerates them. Audio and artwork are NOT inlined here; they are
 * transferred separately in integrity-checked chunks.
 */
class ReleasePayload
{
    /** @return array<string, mixed> */
    public function build(Release $release): array
    {
        $release->loadMissing(['artists', 'genre', 'language', 'tracks.artists', 'tracks.credits.contributor', 'tracks.language', 'tracks.mood']);

        return [
            'title' => $release->title,
            'version' => $release->version,
            'type' => $release->type?->value,
            'upc' => $release->upc,                 // minted at origin, carried unchanged
            'catalog_number' => $release->catalog_number,
            'label_name' => $release->label_name,
            'c_line' => $release->c_line,
            'p_line' => $release->p_line,
            'release_date' => optional($release->release_date)->toDateString(),
            'original_release_date' => optional($release->original_release_date)->toDateString(),
            'genre' => $release->genre?->name,
            'language' => ['code' => $release->language?->code, 'name' => $release->language?->name],
            'explicit' => (bool) $release->explicit,
            'artists' => $release->artists->map(fn ($a) => ['name' => $a->name, 'role' => $a->pivot->role])->values()->all(),
            'tracks' => $release->tracks->map(fn ($t) => [
                'title' => $t->title,
                'version' => $t->version,
                'isrc' => $t->isrc,                 // minted at origin, carried unchanged
                'explicit' => (bool) $t->explicit,
                'duration_seconds' => $t->duration_seconds,
                'language' => ['code' => $t->language?->code, 'name' => $t->language?->name],
                'mood' => $t->mood?->name,
                'crbt_name' => $t->crbt_name,
                'crbt_start_seconds' => $t->crbt_start_seconds,
                'audio_sha256' => $t->audio_path ? @hash_file('sha256', $this->localPath($t->audio_path)) : null,
                'audio_mime' => $t->audio_mime,
                'audio_size' => $t->audio_size,
                'artists' => $t->artists->map(fn ($a) => ['name' => $a->name, 'role' => $a->pivot->role])->values()->all(),
                'credits' => $t->credits->map(fn ($c) => ['name' => $c->contributor?->name, 'role' => $c->role, 'share' => $c->share])->filter(fn ($c) => $c['name'])->values()->all(),
            ])->values()->all(),
        ];
    }

    protected function localPath(string $path): string
    {
        return \Illuminate\Support\Facades\Storage::disk('local')->path($path);
    }
}
