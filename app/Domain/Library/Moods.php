<?php

namespace App\Domain\Library;

use App\Domain\Library\SmartPlaylist\SmartPlaylistBuilder;
use App\Models\Media\Playlist;
use App\Models\Setting;

/**
 * Moods: smart playlists (`playlists.kind = mood`) that select the own, analysed files for a situation and make themselves.
 * This is the catalogue they are created from. A catalogue entry is created once per key (the keys already created are
 * remembered in the `moods_seeded` setting), so a mood the household deletes or edits is never put back, and a mood a
 * later release adds to the catalogue appears by itself (`php artisan moods:seed`, run by the upgrade).
 *
 * Thresholds are starting points on the 0–100 % scale of the smart fields (loudness in LUFS); they are tuned against a
 * real library, so change them here. A mood with fewer than ListeningModes::MIN_TRACKS matches is not offered to clients.
 * See docs/architecture/moods.md.
 */
final class Moods
{
    /** Tracks a seeded mood keeps (a cap, not a target). */
    public const LIMIT = 100;

    private const SETTING = 'moods_seeded';

    /**
     * Key => name, description, icon (a free key, Font Awesome names), colour key and the definition.
     *
     * @return array<string, array{name: string, description: string, icon: string, color: string, definition: array}>
     */
    public static function catalogue(): array
    {
        return [
            'focus' => self::mood('Focus', 'Instrumental and calm, nothing to sing along to.', 'bullseye', 'indigo', [
                ['instrumental', 'yes'],
                ['energy', 'lte', 60],
            ]),
            'party' => self::mood('Party', 'Danceable, upbeat and positive, between 100 and 140 BPM.', 'champagne-glasses', 'pink', [
                ['danceability', 'gte', 80],
                ['energy', 'gte', 50],
                ['positivity', 'gte', 55],
                ['bpm', 'gte', 100],
                ['bpm', 'lte', 140],
            ]),
            'sleep' => self::mood('Sleep', 'Relaxed, slow and low in energy.', 'moon', 'blue', [
                ['mood', 'is', 'relaxed'],
                ['energy', 'lte', 50],
                ['danceability', 'lte', 70],
                ['bpm', 'lte', 125],
            ]),
            'workout' => self::mood('Workout', 'Fast, loud and danceable, 125 to 170 BPM.', 'person-running', 'orange', [
                ['bpm', 'gte', 125],
                ['bpm', 'lte', 170],
                ['energy', 'gte', 50],
                ['danceability', 'gte', 70],
                ['loudness', 'gte', -9],
            ]),
            'chill' => self::mood('Chill', 'Easy and warm, slow to medium tempo.', 'couch', 'teal', [
                ['energy', 'lte', 60],
                ['positivity', 'gte', 45],
                ['bpm', 'lte', 115],
            ]),
            'morning' => self::mood('Morning', 'Bright and gentle for getting up, 90 to 125 BPM.', 'sun', 'amber', [
                ['positivity', 'gte', 55],
                ['energy', 'gte', 35],
                ['energy', 'lte', 65],
                ['bpm', 'gte', 90],
                ['bpm', 'lte', 125],
            ]),
            'dinner' => self::mood('Dinner', 'Soft background for a table, never loud.', 'utensils', 'rose', [
                ['energy', 'gte', 25],
                ['energy', 'lte', 55],
                ['positivity', 'gte', 45],
                ['bpm', 'lte', 120],
            ]),
            'road-trip' => self::mood('Road trip', 'Positive and driving, 100 to 140 BPM.', 'car', 'green', [
                ['positivity', 'gte', 55],
                ['energy', 'gte', 55],
                ['bpm', 'gte', 100],
                ['bpm', 'lte', 140],
            ]),
            'melancholy' => self::mood('Melancholy', 'Sad and quiet.', 'cloud-rain', 'slate', [
                ['mood', 'is', 'sad'],
                ['energy', 'lte', 55],
            ]),
            'acoustic' => self::mood('Acoustic', 'Guitars, pianos and voices.', 'guitar', 'amber', [
                ['mood', 'is', 'acoustic'],
            ]),
            'late-night' => self::mood('Late night', 'Electronic and low-lit, up to 125 BPM.', 'cloud-moon', 'purple', [
                ['mood', 'is', 'electronic'],
                ['energy', 'lte', 60],
                ['bpm', 'lte', 125],
            ]),
            'rainy-day' => self::mood('Rainy day', 'Low in energy and a little blue.', 'umbrella', 'sky', [
                ['positivity', 'lte', 45],
                ['energy', 'lte', 50],
            ]),
            'throwback' => self::mood('Throwback', 'Albums from the eighties and nineties.', 'record-vinyl', 'red', [
                ['decade', 'is', '1980'],
                ['decade', 'is', '1990'],
            ], match: 'any'),
        ];
    }

    /** Creates the catalogue's moods that were never created before; returns how many it made. */
    public static function seedMissing(): int
    {
        $done = self::seeded();
        $made = 0;

        foreach (self::catalogue() as $key => $mood) {
            if (in_array($key, $done, true)) {
                continue;
            }

            // A mood with this key that exists already (an earlier run lost the setting) is adopted, not duplicated.
            $playlist = Playlist::firstOrCreate(['external_id' => 'mood:'.$key, 'source' => 'smart'], [
                'name' => $mood['name'],
                'kind' => 'mood',
                'description' => $mood['description'],
                'icon' => $mood['icon'],
                'color' => $mood['color'],
                'cover_style' => 'generated',
                'rules' => $mood['definition'],
            ]);

            if ($playlist->wasRecentlyCreated) {
                SmartPlaylistBuilder::refresh($playlist);
                $made++;
            }

            $done[] = $key;
        }

        Setting::set(self::SETTING, json_encode(array_values(array_unique($done))));

        return $made;
    }

    /** @return list<string> */
    private static function seeded(): array
    {
        $value = Setting::get(self::SETTING);
        $list = is_string($value) ? json_decode($value, true) : $value;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * @param  list<array{0: string, 1: string, 2?: string|int}>  $rules  [field, operator, value?]
     * @return array{name: string, description: string, icon: string, color: string, definition: array}
     */
    private static function mood(string $name, string $description, string $icon, string $color, array $rules, string $match = 'all'): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'icon' => $icon,
            'color' => $color,
            // A mood plays a fresh pick each time it is played; the daily job keeps the stored list and its count current.
            'definition' => SmartPlaylistBuilder::normalize([
                'match' => $match,
                'rules' => array_map(fn (array $r) => ['field' => $r[0], 'operator' => $r[1], 'value' => $r[2] ?? ''], $rules),
                'sort' => 'random',
                'limit' => self::LIMIT,
                'refresh' => SmartPlaylistBuilder::REFRESH_ON_PLAY,
            ]),
        ];
    }
}
