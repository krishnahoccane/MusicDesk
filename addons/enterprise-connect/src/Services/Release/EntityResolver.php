<?php

namespace LabelDesk\Addons\EnterpriseConnect\Services\Release;

use App\Models\Artist;
use App\Models\Contributor;
use App\Models\Genre;
use App\Models\Language;
use App\Models\Mood;
use App\Models\User;

/**
 * Finds or creates the catalog entities a mirrored release references (genre,
 * language, mood, artists, contributors) by stable keys carried in the payload.
 * Runs under the enterprise service actor so created_by and artist-account scope
 * resolve correctly.
 */
class EntityResolver
{
    public function __construct(protected User $actor) {}

    public function genre(?string $name): ?Genre
    {
        return filled($name) ? Genre::query()->firstOrCreate(['name' => trim($name)], ['is_active' => true]) : null;
    }

    public function language(?string $code, ?string $name = null): ?Language
    {
        if (! filled($code)) {
            return null;
        }

        return Language::query()->firstOrCreate(['code' => trim($code)], ['name' => $name ?: $code]);
    }

    public function mood(?string $name): ?Mood
    {
        return filled($name)
            ? Mood::query()->firstOrCreate(['name' => trim($name)], ['value' => \Illuminate\Support\Str::slug($name), 'is_active' => true])
            : null;
    }

    public function artist(string $name): Artist
    {
        $artist = Artist::query()->withoutGlobalScopes()->where('name', trim($name))->first();
        if ($artist === null) {
            $artist = new Artist(['name' => trim($name)]);
            $artist->created_by = $this->actor->id;
            $artist->save();
        }

        return $artist;
    }

    public function contributor(string $name): Contributor
    {
        $contributor = Contributor::query()->withoutGlobalScopes()->where('name', trim($name))->first();
        if ($contributor === null) {
            $contributor = new Contributor(['name' => trim($name)]);
            $contributor->created_by = $this->actor->id;
            $contributor->save();
        }

        return $contributor;
    }
}
