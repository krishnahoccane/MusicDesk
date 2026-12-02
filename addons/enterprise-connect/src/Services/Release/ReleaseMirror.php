<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Release;

use App\Models\Release;
use App\Models\Track;
use App\Services\Catalog\ReleaseService;
use App\Services\Catalog\TrackService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LabelDesk\Addons\EnterpriseConnect\Models\EnterpriseReleaseMapping;
use LabelDesk\Addons\EnterpriseConnect\Support\ServiceActor;

/**
 * Reconstructs a release received from a child on THIS installation, reusing the
 * core ReleaseService / TrackService (never a second release engine). The UPC and
 * each ISRC are set from the payload and preserved; nothing here mints an
 * identifier. Provenance (origin node/domain/release id and the trusted "via"
 * domain) is recorded in enterprise_release_mappings.
 *
 * Idempotent on (origin_node_uuid, origin_release_id): a repeat submission
 * updates the existing mirror instead of creating a duplicate.
 */
class ReleaseMirror
{
    public function __construct(
        protected ReleaseService $releases,
        protected TrackService $tracks,
        protected ServiceActor $serviceActor,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  the ReleasePayload
     * @param  array{via_domain: string, origin_node_uuid: ?string, origin_domain: ?string, origin_release_id: ?int, submitted_by_name: ?string, hop_path?: array}  $provenance
     * @return array{release: Release, mapping: EnterpriseReleaseMapping}
     */
    public function apply(array $payload, array $provenance): array
    {
        $actor = $this->serviceActor->user();

        return DB::transaction(function () use ($payload, $provenance, $actor) {
            $previous = Auth::user();
            Auth::setUser($actor); // so artist-account scope + created_by resolve
            try {
                $resolver = new EntityResolver($actor);

                $existing = EnterpriseReleaseMapping::query()
                    ->where('origin_node_uuid', $provenance['origin_node_uuid'])
                    ->where('origin_release_id', $provenance['origin_release_id'])
                    ->first();

                $data = [
                    'title' => $payload['title'] ?? 'Untitled',
                    'version' => $payload['version'] ?? null,
                    'type' => $payload['type'] ?? 'single',
                    'upc' => $payload['upc'] ?? null, // preserved
                    'catalog_number' => $payload['catalog_number'] ?? null,
                    'label_name' => $payload['label_name'] ?? null,
                    'c_line' => $payload['c_line'] ?? null,
                    'p_line' => $payload['p_line'] ?? null,
                    'release_date' => $payload['release_date'] ?? null,
                    'original_release_date' => $payload['original_release_date'] ?? null,
                    'genre_id' => $resolver->genre($payload['genre'] ?? null)?->id,
                    'language_id' => $resolver->language($payload['language']['code'] ?? null, $payload['language']['name'] ?? null)?->id,
                ];

                $artists = $this->mapArtists($resolver, $payload['artists'] ?? []);

                if ($existing && $existing->release) {
                    $release = $existing->release;
                    $this->releases->update($actor, $release, $data, $artists, draft: true);
                } else {
                    $release = $this->releases->create($actor, $data, $artists, draft: true);
                }

                $this->mirrorTracks($actor, $resolver, $release, $payload['tracks'] ?? []);

                $mapping = EnterpriseReleaseMapping::query()->updateOrCreate(
                    ['release_id' => $release->id],
                    [
                        'origin_node_uuid' => $provenance['origin_node_uuid'] ?? null,
                        'origin_domain' => $provenance['origin_domain'] ?? null,
                        'origin_release_id' => $provenance['origin_release_id'] ?? null,
                        'upstream_release_id' => null,
                        'upc' => $payload['upc'] ?? null,
                        'isrcs' => collect($payload['tracks'] ?? [])->pluck('isrc')->filter()->values()->all(),
                        'submitted_by_name' => $provenance['submitted_by_name'] ?? null,
                        'via_domain' => $provenance['via_domain'] ?? null,
                        'hop_path' => $provenance['hop_path'] ?? [],
                        'direction' => 'upstream',
                        'last_synced_at' => now(),
                    ],
                );

                return ['release' => $release, 'mapping' => $mapping];
            } finally {
                $previous ? Auth::setUser($previous) : Auth::forgetUser();
            }
        });
    }

    /**
     * @param  list<array{name: string, role: string}>  $artists
     * @return list<array{artist_id: int, role: string}>
     */
    protected function mapArtists(EntityResolver $resolver, array $artists): array
    {
        $out = [];
        foreach ($artists as $a) {
            if (filled($a['name'] ?? null)) {
                $out[] = ['artist_id' => $resolver->artist($a['name'])->id, 'role' => $a['role'] ?? 'primary'];
            }
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $tracks */
    protected function mirrorTracks($actor, EntityResolver $resolver, Release $release, array $tracks): void
    {
        $existingByIsrc = $release->tracks()->get()->keyBy(fn (Track $t) => (string) $t->isrc);

        foreach ($tracks as $t) {
            $track = filled($t['isrc'] ?? null) ? $existingByIsrc->get((string) $t['isrc']) : null;

            $credits = [];
            foreach ($t['credits'] ?? [] as $c) {
                if (filled($c['name'] ?? null)) {
                    $credits[] = ['contributor_id' => $resolver->contributor($c['name'])->id, 'role' => $c['role'] ?? 'composer', 'share' => $c['share'] ?? null];
                }
            }

            $this->tracks->save($actor, $release, $track, [
                'title' => $t['title'] ?? 'Untitled',
                'version' => $t['version'] ?? null,
                'isrc' => $t['isrc'] ?? null,          // preserved
                'explicit' => (bool) ($t['explicit'] ?? false),
                'language_id' => $resolver->language($t['language']['code'] ?? null, $t['language']['name'] ?? null)?->id,
                'mood_id' => $resolver->mood($t['mood'] ?? null)?->id,
                'crbt_name' => $t['crbt_name'] ?? null,
                'crbt_start_seconds' => $t['crbt_start_seconds'] ?? null,
                'duration_seconds' => $t['duration_seconds'] ?? null,
                'is_draft' => false,
            ], $this->mapArtists($resolver, $t['artists'] ?? []), $credits);
        }
    }
}
