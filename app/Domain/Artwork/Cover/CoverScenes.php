<?php

namespace App\Domain\Artwork\Cover;

use App\Models\Setting;

/**
 * The scene table behind generated playlist covers (docs/architecture/v2-roadmap.md, workstream 5): one small table of
 * **moods** (light, colours, energy) and one of genre **families** (a concrete scene and a style each), composed at prompt
 * time instead of one entry per mood and genre pair. The default ships as data (`resources/data/cover-scenes.json`, written
 * once at development time and reviewed by hand); an owner's imported entries override single keys and can be reset.
 */
final class CoverScenes
{
    public const OVERRIDE_SETTING = 'cover_scenes_override';

    /** @return array{version: int, moods: array<string, array<string, string>>, families: array<string, array<string, mixed>>, fallback_family: string} */
    public static function table(): array
    {
        static $default = null;
        $default ??= json_decode((string) file_get_contents(resource_path('data/cover-scenes.json')), true);

        $override = self::override();
        $table = $default;

        foreach ($override['moods'] ?? [] as $key => $entry) {
            if (isset($table['moods'][$key])) {
                $table['moods'][$key] = array_merge($table['moods'][$key], $entry);
            }
        }
        foreach ($override['families'] ?? [] as $key => $entry) {
            $table['families'][$key] = array_merge($table['families'][$key] ?? ['genres' => []], $entry);
        }

        return $table;
    }

    /** The owner's stored overrides (already validated when stored), or an empty array. @return array{moods?: array, families?: array} */
    public static function override(): array
    {
        $raw = Setting::get(self::OVERRIDE_SETTING);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    public static function reset(): void
    {
        Setting::forget(self::OVERRIDE_SETTING);
    }

    /** @return list<string> the closed mood vocabulary of the analysis model */
    public static function moodKeys(): array
    {
        return array_keys(self::table()['moods']);
    }

    /**
     * The family a genre name belongs to: an exact alias, else the longest alias the name contains ("Indie Rock" is
     * `alternative` through `indie`, not `rock`, because the longer alias wins). Null when none matches.
     */
    public static function familyOf(string $genre): ?string
    {
        $genre = self::normalize($genre);
        if ($genre === '') {
            return null;
        }

        $best = null;
        $bestLength = 0;
        foreach (self::table()['families'] as $key => $family) {
            foreach ($family['genres'] ?? [] as $alias) {
                $alias = self::normalize($alias);
                if ($alias === $genre) {
                    return $key;
                }
                if ($alias !== '' && str_contains($genre, $alias) && strlen($alias) > $bestLength) {
                    $best = $key;
                    $bestLength = strlen($alias);
                }
            }
        }

        return $best;
    }

    private static function normalize(string $value): string
    {
        return trim(preg_replace('/[^a-z0-9& ]+/', ' ', mb_strtolower($value)) ?? '');
    }
}
