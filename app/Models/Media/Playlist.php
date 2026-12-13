<?php

namespace App\Models\Media;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Playlist extends Model
{
    protected $table = 'playlists';

    protected $fillable = [
        'name',
        'source',
        'kind',
        'icon',
        'color',
        'external_id',
        'description',
        'images',
        'cover_style',
        'cover_seed',
        'last_played_at',
        'rules',
        'refreshed_at',
    ];

    protected $casts = [
        'images' => 'array',
        'rules' => 'array',
        'last_played_at' => 'datetime',
        'refreshed_at' => 'datetime',
    ];

    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(Track::class, 'playlist_track')
            ->withPivot('position')
            ->orderByPivot('position');
    }

    /**
     * Playlists with at least one track, most recently played from the
     * server first (`last_played_at`), then the never-played ones by name.
     */
    public function scopeWithTracksByRecency(Builder $query): Builder
    {
        return $query
            ->whereHas('tracks')
            ->orderByRaw('CASE WHEN playlists.last_played_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('playlists.last_played_at')
            ->orderByRaw('LOWER(playlists.name)')
            ->orderBy('playlists.id');
    }

    public function metadata(): MorphMany
    {
        return $this->morphMany(Metadata::class, 'metadatable');
    }

    /** Whether its tracks are picked by hand (local playlists). */
    public function isEditable(): bool
    {
        return $this->source === 'local';
    }

    /** Whether its tracks are selected by `rules` and refreshed automatically. */
    public function isSmart(): bool
    {
        return $this->source === 'smart';
    }

    /** Whether it is a mood: a smart playlist that makes itself (always read from the Local library). */
    public function isMood(): bool
    {
        return $this->kind === 'mood' && $this->isSmart();
    }

    /** The key of a mood in the listening-modes API: `focus` for a seeded one (`mood:focus`), else the playlist id. */
    public function moodKey(): string
    {
        return str_starts_with((string) $this->external_id, 'mood:') ? substr($this->external_id, 5) : (string) $this->id;
    }

    /** Whether it can be deleted here: playlists made here, not those synced from Spotify. */
    public function isDeletable(): bool
    {
        return $this->isEditable() || $this->isSmart();
    }

    public function spotifyOwner(): ?string
    {
        return $this->metadata()->where('key', 'spotify_owner')->value('value');
    }
}
