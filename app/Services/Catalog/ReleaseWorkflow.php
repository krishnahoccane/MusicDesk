<?php

namespace App\Services\Catalog;

use App\Enums\ArtistRole;
use App\Enums\ContributorRole;
use App\Models\Release;

/**
 * Release completeness checks. Since 4.4.1 the approval workflow itself lives in the Quality Control
 * module (App\Services\Qc); this class only answers "is the release complete enough to submit?", which
 * the release page shows as a checklist and the QC engine uses as the gate before a submission starts.
 */
class ReleaseWorkflow
{
    /**
     * Completeness checks before a release can be submitted for quality control.
     *
     * @return list<array{label: string, ok: bool}>
     */
    public function checklist(Release $release): array
    {
        $tracks = $release->tracks()
            ->withCount([
                'artists as primary_artists_count' => fn ($q) => $q->where('track_artists.role', ArtistRole::Primary->value),
                'credits as composer_credits_count' => fn ($q) => $q->whereIn('role', [ContributorRole::Composer->value, ContributorRole::Songwriter->value]),
                'credits as lyricist_credits_count' => fn ($q) => $q->whereIn('role', [ContributorRole::Lyricist->value, ContributorRole::Songwriter->value]),
            ])
            ->get();

        return [
            ['label' => __('Primary artist'), 'ok' => $release->primaryArtists()->exists()],
            ['label' => __('Release date'), 'ok' => $release->release_date !== null],
            ['label' => __('Genre and language'), 'ok' => $release->genre_id !== null && $release->language_id !== null],
            ['label' => __('© and ℗ lines'), 'ok' => filled($release->c_line) && filled($release->p_line)],
            ['label' => __('Artwork'), 'ok' => $release->artwork_path !== null],
            ['label' => __('At least one track'), 'ok' => $tracks->isNotEmpty()],
            ['label' => __('Every track has a primary artist'), 'ok' => $tracks->isNotEmpty() && $tracks->every(fn ($t) => $t->primary_artists_count > 0)],
            ['label' => __('Every track has a master audio file'), 'ok' => $tracks->isNotEmpty() && $tracks->every(fn ($t) => $t->audio_path !== null)],
            ['label' => __('Every track has a composer and a lyricist'), 'ok' => $tracks->isNotEmpty() && $tracks->every(fn ($t) => $t->composer_credits_count > 0 && $t->lyricist_credits_count > 0)],
            ['label' => __('No track is still a draft'), 'ok' => $tracks->isNotEmpty() && $tracks->every(fn ($t) => ! $t->is_draft)],
        ];
    }
}
