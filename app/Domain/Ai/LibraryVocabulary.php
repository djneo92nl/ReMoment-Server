<?php

namespace App\Domain\Ai;

use App\Domain\Library\LeadingSource;
use App\Domain\Library\LibrarySources;
use App\Domain\Library\SmartPlaylist\SmartField;
use App\Domain\Library\SmartPlaylist\SmartFields;
use App\Models\FileAnalysis;
use App\Models\Media\Artist;
use App\Models\Media\Track;

/**
 * What the AI is told about the library: the smart-playlist fields with the values that exist here, and totals. No artist or
 * track names, unless the admin allows them (then the most present artists). Select values travel as their labels ("Rock"),
 * so `rules()` turns them back into what a rule stores.
 */
final class LibraryVocabulary
{
    /** Fields read from the audio analysis: only offered when files were analysed. */
    private const SOUND = ['bpm', 'danceability', 'energy', 'positivity', 'loudness', 'loudness_range', 'plr', 'camelot', 'musical_key', 'mode', 'mood', 'instrumental'];

    /** About the file, not the music. */
    private const LEFT_OUT = ['source', 'transcode', 'clipping', 'cutoff'];

    private const MAX_OPTIONS = 200;

    private const MAX_ARTISTS = 150;

    public static function describe(bool $names, ?string $scope): string
    {
        $tracks = LibrarySources::tracks(Track::query(), LeadingSource::hidden($scope ?? LeadingSource::defaultScope()));

        $data = [
            'tracks_in_library' => $tracks->count(),
            'tracks_with_sound_analysis' => self::analysed(),
            'fields' => self::fields(),
        ];
        if ($names) {
            $data['artists_with_most_tracks'] = Artist::query()->withCount('tracks')->orderByDesc('tracks_count')->limit(self::MAX_ARTISTS)->pluck('name')->all();
        }

        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<string> */
    public static function fieldKeys(): array
    {
        return array_column(self::fields(), 'field');
    }

    /** The rules of an answer with select labels turned into stored values; SmartPlaylistBuilder::normalize() drops what is unusable. */
    public static function rules(mixed $rules): array
    {
        $out = [];
        foreach (is_array($rules) ? $rules : [] as $rule) {
            $field = is_array($rule) ? SmartFields::find($rule['field'] ?? null) : null;
            if ($field === null || in_array($field->key, self::LEFT_OUT, true)) {
                continue;
            }
            if ($field->type === SmartField::SELECT && is_scalar($rule['value'] ?? null)) {
                $rule['value'] = self::optionValue($field, (string) $rule['value']);
            }
            $out[] = ['field' => $field->key, 'operator' => $rule['operator'] ?? null, 'value' => $rule['value'] ?? null];
        }

        return $out;
    }

    private static function optionValue(SmartField $field, string $given): string
    {
        foreach ($field->options() as $value => $label) {
            if (mb_strtolower((string) $label) === mb_strtolower(trim($given))) {
                return (string) $value;
            }
        }

        // Labels are what was sent; a genre id would be a guess, other values (1980, major) mean what they say.
        return $field->key === 'genre' ? '' : trim($given);
    }

    /** @return list<array<string, mixed>> */
    private static function fields(): array
    {
        $analysed = self::analysed() > 0;
        $out = [];

        foreach (SmartFields::all() as $key => $field) {
            if (in_array($key, self::LEFT_OUT, true) || (!$analysed && in_array($key, self::SOUND, true))) {
                continue;
            }

            $row = ['field' => $key, 'meaning' => $field->label, 'type' => $field->type, 'operators' => $field->operators];
            if ($field->unit !== '') {
                $row['unit'] = $field->unit;
            }
            if ($field->type === SmartField::SELECT) {
                $row['values'] = array_map(strval(...), array_slice(array_values($field->options()), 0, self::MAX_OPTIONS));
                if ($row['values'] === []) {
                    continue;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    private static function analysed(): int
    {
        return FileAnalysis::query()->count();
    }
}
