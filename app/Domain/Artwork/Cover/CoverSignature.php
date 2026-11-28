<?php

namespace App\Domain\Artwork\Cover;

use App\Models\FileAnalysis;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\TrackFile;
use Illuminate\Support\Collection;

/**
 * What a playlist sounds like, as a few bucketed facts (docs/architecture/v2-roadmap.md, workstream 5): dominant mood and
 * genre tags of its analysed tracks, mean BPM, arousal, valence, the share in a major key, the era, and its top artists.
 * Numbers are bucketed so the `hash()` changes when the character of the playlist changes, not on every added track.
 */
final class CoverSignature
{
    /** Tracks looked at: a playlist of thousands is described by a sample. */
    public const SAMPLE = 300;

    /**
     * @param  array{tracks: int, analysed: int, moods: array<string, float>, genres: array<string, float>, free_genres: array<string, float>, bpm: ?int, arousal: ?float, valence: ?float, major: ?float, decades: list<int>, artists: list<string>}  $facts
     */
    public function __construct(public readonly array $facts) {}

    public static function forPlaylist(Playlist $playlist): self
    {
        $tracks = $playlist->tracks()->with('artist', 'album')->limit(self::SAMPLE)->get();
        $files = TrackFile::whereIn('track_id', $tracks->pluck('id'))->where('is_primary', true)->pluck('file_id');
        $analyses = FileAnalysis::whereIn('file_id', $files)->get(['mood_tags', 'genre_tags', 'bpm', 'arousal', 'valence', 'mode']);

        return self::build($tracks, $analyses);
    }

    /**
     * @param  Collection<int, Track>  $tracks  with artist and album loaded
     * @param  Collection<int, FileAnalysis>  $analyses
     */
    public static function build(Collection $tracks, Collection $analyses): self
    {
        $mean = fn (string $column) => ($values = $analyses->pluck($column)->filter(fn ($v) => $v !== null))->isEmpty() ? null : (float) $values->avg();
        $modes = $analyses->pluck('mode')->filter();

        $years = $tracks->map(fn (Track $t) => $t->album?->released_at?->year)->filter()->values();
        $freeGenres = $tracks->flatMap(fn (Track $t) => $t->genres())->filter();

        return new self([
            'tracks' => $tracks->count(),
            'analysed' => $analyses->count(),
            'moods' => self::shares($analyses->flatMap(fn ($a) => array_column($a->mood_tags ?? [], 'name'))),
            'genres' => self::shares($analyses->flatMap(fn ($a) => array_column($a->genre_tags ?? [], 'name'))),
            'free_genres' => self::shares($freeGenres),
            'bpm' => ($bpm = $mean('bpm')) === null ? null : (int) (round($bpm / 10) * 10),
            'arousal' => self::bucket($mean('arousal')),
            'valence' => self::bucket($mean('valence')),
            'major' => $modes->isEmpty() ? null : self::bucket($modes->filter(fn ($m) => strtolower((string) $m) === 'major')->count() / $modes->count()),
            'decades' => $years->map(fn ($y) => (int) (floor($y / 10) * 10))->unique()->sort()->values()->all(),
            'artists' => $tracks->map(fn (Track $t) => $t->artist?->name)->filter()->countBy()->sortDesc()->keys()->take(5)->values()->all(),
        ]);
    }

    /** The decade most tracks come from, or null when the years are unknown. */
    public function era(): ?int
    {
        $decades = $this->facts['decades'];

        return $decades === [] ? null : $decades[(int) floor((count($decades) - 1) / 2)];
    }

    /** The most common mood among the closed vocabulary, or null. */
    public function mood(): ?string
    {
        foreach (array_keys($this->facts['moods']) as $mood) {
            if (in_array($mood, CoverScenes::moodKeys(), true)) {
                return $mood;
            }
        }

        return null;
    }

    /**
     * The genre family the playlist is closest to: the analysis genres first, then the free-form genres of the files and
     * Spotify; ordered by share, the first that belongs to a family wins. Null when nothing maps.
     */
    public function family(): ?string
    {
        foreach ([$this->facts['genres'], $this->facts['free_genres']] as $genres) {
            $votes = [];
            foreach ($genres as $name => $share) {
                if ($family = CoverScenes::familyOf((string) $name)) {
                    $votes[$family] = ($votes[$family] ?? 0) + $share;
                }
            }
            if ($votes !== []) {
                arsort($votes);

                return (string) array_key_first($votes);
            }
        }

        return null;
    }

    /** Identity of what the prompt will be built from; artist names are not part of it. */
    public function hash(): string
    {
        $f = $this->facts;

        return md5(json_encode([$this->mood(), $this->family(), $this->era(), $f['bpm'], $f['arousal'], $f['valence'], $f['major']]));
    }

    /** Share of the items per name, most common first, three names, shares rounded to quarters (so a track more does not flip the hash). @return array<string, float> */
    private static function shares(Collection $names): array
    {
        $names = $names->filter()->map(fn ($n) => (string) $n);
        if ($names->isEmpty()) {
            return [];
        }

        $total = $names->count();

        return $names->countBy()->sortDesc()->take(3)->map(fn ($n) => round($n / $total * 4) / 4)->all();
    }

    /** 0..1 rounded to fifths; null stays null. */
    private static function bucket(?float $value): ?float
    {
        return $value === null ? null : round(max(0.0, min(1.0, $value)) * 5) / 5;
    }
}
