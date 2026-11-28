<?php

namespace App\Domain\Artwork\Cover;

use App\Models\FileAnalysis;
use App\Models\Media\Artist;
use App\Models\Media\Genre;
use App\Models\Setting;

/**
 * The owner extends the scene table without any API key on the server (docs/architecture/playlist-covers.md, phase 4): the
 * export is a text file holding the instructions, the exact JSON schema to answer with and **only the vocabulary** of the
 * library (mood and genre tags with counts; artist names only when asked), which the owner pastes into a hosted LLM of
 * their choice. The answer is imported through a strict validator: it is only ever data for an image prompt, never an
 * instruction and never executed.
 */
final class CoverMappingExchange
{
    public const MAX_TEXT = 160;

    public const MAX_FAMILIES = 60;

    public const SHAPES = ['horizon', 'rings', 'beams', 'stripes', 'peaks', 'grid', 'blobs'];

    /** @return string the file to paste into an LLM */
    public static function export(bool $withArtists = false): string
    {
        $table = CoverScenes::table();
        $vocabulary = [
            'moods' => self::analysisTags('mood_tags'),
            'genres' => self::analysisTags('genre_tags', 150),
            'free_form_genres' => Genre::query()->withCount('tracks')->orderByDesc('tracks_count')->limit(200)->get()->filter(fn ($g) => $g->tracks_count > 0)
                ->mapWithKeys(fn ($g) => [(string) $g->name => (int) $g->tracks_count])->all(),
        ];
        if ($withArtists) {
            $vocabulary['artists'] = Artist::query()->withCount('tracks')->orderByDesc('tracks_count')->limit(100)->pluck('tracks_count', 'name')->map(fn ($n) => (int) $n)->all();
        }

        $example = ['moods' => ['sad' => ['light' => 'overcast grey light, rain on glass', 'colors' => 'faded blue, slate and dim amber', 'energy' => 'quiet and wistful', 'palette' => ['#5a7396', '#3a4350', '#c08a45']]],
            'families' => ['jazz' => ['scene' => 'a rainy window of a late night cafe with a single lit table', 'style' => 'film noir photograph', 'shape' => 'blobs', 'genres' => ['jazz', 'bebop']]]];

        return implode("\n", [
            '# ReMoment: scenes for generated playlist covers',
            '',
            'ReMoment draws a cover for a playlist from what it sounds like: a mood (how it feels) and a genre family (where it is set).',
            'Below are the genres and moods found in my music library. Please write the table the cover generator uses.',
            '',
            '## What to write',
            '',
            'Answer with ONE JSON object and nothing else, in this shape (the example shows one entry of each):',
            '',
            json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            '',
            '## Rules',
            '',
            '- `moods`: only these keys: '.implode(', ', CoverScenes::moodKeys()).'. Each has `light`, `colors` (words), `energy` (all at most '.self::MAX_TEXT.' characters) and `palette`: exactly three hex colours.',
            '- `families`: at most '.self::MAX_FAMILIES.', a key is a lowercase slug (letters, digits, hyphen). Each has `scene`, `style` (at most '.self::MAX_TEXT.' characters), `shape` (one of: '.implode(', ', self::SHAPES).') and `genres`: up to 30 genre names (lowercase) that belong to it.',
            '- Describe a concrete **scene or place and an era**, not a mood word: "an empty highway toward a stormy horizon" works, "melancholic" does not.',
            '- **Never name instruments or objects of music** (guitar, piano, trumpet, microphone ...): the image model draws them literally.',
            '- No people, no text, no artist or band names, no brand names.',
            '- Cover every genre below in some family; a genre may sit in one family only.',
            '',
            '## Existing families (you may rewrite or extend them)',
            '',
            implode(', ', array_keys($table['families'])),
            '',
            '## My library: names with the number of tracks',
            '',
            json_encode($vocabulary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            '',
        ]);
    }

    /**
     * Validates the answer and stores what is valid as the owner's overrides. Unknown keys and anything out of bounds are
     * dropped and reported; nothing outside the schema is ever stored.
     *
     * @return array{moods: int, families: int, dropped: list<string>}
     *
     * @throws \InvalidArgumentException when the text holds no JSON object at all
     */
    public static function import(string $text, bool $replace = true): array
    {
        $data = self::decode($text);
        $dropped = [];
        $moods = [];
        $families = [];

        foreach (is_array($data['moods'] ?? null) ? $data['moods'] : [] as $key => $entry) {
            if (!in_array($key, CoverScenes::moodKeys(), true)) {
                $dropped[] = "mood {$key}: not in the vocabulary of the analysis";

                continue;
            }
            $clean = self::fields($entry, ['light', 'colors', 'energy']);
            $palette = self::palette($entry['palette'] ?? null);
            if ($palette !== null) {
                $clean['palette'] = $palette;
            }
            $clean !== [] ? $moods[$key] = $clean : $dropped[] = "mood {$key}: nothing valid in it";
        }

        foreach (is_array($data['families'] ?? null) ? $data['families'] : [] as $key => $entry) {
            if (count($families) >= self::MAX_FAMILIES) {
                $dropped[] = 'families: only '.self::MAX_FAMILIES.' are kept';
                break;
            }
            if (!is_string($key) || !preg_match('/^[a-z0-9][a-z0-9-]{1,29}$/', $key)) {
                $dropped[] = 'family '.mb_substr((string) $key, 0, 30).': not a lowercase slug';

                continue;
            }
            $clean = self::fields($entry, ['scene', 'style']);
            if (in_array($entry['shape'] ?? null, self::SHAPES, true)) {
                $clean['shape'] = $entry['shape'];
            }
            $genres = array_values(array_unique(array_filter(array_map(fn ($g) => is_string($g) ? self::text($g, 40) : null, is_array($entry['genres'] ?? null) ? array_slice($entry['genres'], 0, 30) : []))));
            if ($genres !== []) {
                $clean['genres'] = array_map('mb_strtolower', $genres);
            }
            // A new family needs a scene; an existing one may change any single field.
            if (isset($clean['scene']) || (isset(CoverScenes::table()['families'][$key]) && $clean !== [])) {
                $families[$key] = $clean;
            } else {
                $dropped[] = "family {$key}: no valid scene";
            }
        }

        $current = $replace ? [] : CoverScenes::override();
        $merged = ['moods' => array_replace_recursive($current['moods'] ?? [], $moods), 'families' => array_replace_recursive($current['families'] ?? [], $families)];
        Setting::set(CoverScenes::OVERRIDE_SETTING, json_encode($merged, JSON_UNESCAPED_UNICODE));

        return ['moods' => count($moods), 'families' => count($families), 'dropped' => $dropped];
    }

    /** The JSON object of an answer, with or without a code fence or a sentence around it. */
    private static function decode(string $text): array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $text, $m)) {
            $text = $m[1];
        } elseif (($start = strpos($text, '{')) !== false && ($end = strrpos($text, '}')) !== false && $end > $start) {
            $text = substr($text, $start, $end - $start + 1);
        }

        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('The answer holds no JSON object.');
        }

        return $data;
    }

    /** @param  list<string>  $keys  @return array<string, string> the keys of $entry that are short, plain strings */
    private static function fields(mixed $entry, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (is_array($entry) && is_string($entry[$key] ?? null) && ($value = self::text($entry[$key], self::MAX_TEXT)) !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** One line of plain text: no control characters, no markup, capped. */
    private static function text(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($value)) ?? '';

        return mb_substr(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 0, $max);
    }

    /** @return list<string>|null exactly three `#rrggbb` colours, or null */
    private static function palette(mixed $palette): ?array
    {
        if (!is_array($palette) || count($palette) !== 3) {
            return null;
        }
        $palette = array_values($palette);
        foreach ($palette as $color) {
            if (!is_string($color) || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                return null;
            }
        }

        return array_map('strtolower', $palette);
    }

    /** @return array<string, int> tag name => number of analysed files with it */
    private static function analysisTags(string $column, int $limit = 50): array
    {
        $counts = [];
        FileAnalysis::query()->whereNotNull($column)->select($column)->chunk(500, function ($rows) use (&$counts, $column) {
            foreach ($rows as $row) {
                foreach (array_column($row->{$column} ?? [], 'name') as $name) {
                    $counts[(string) $name] = ($counts[(string) $name] ?? 0) + 1;
                }
            }
        });
        arsort($counts);

        return array_slice($counts, 0, $limit, true);
    }
}
