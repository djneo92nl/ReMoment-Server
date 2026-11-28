<?php

namespace App\Domain\Artwork\Cover;

/**
 * Turns a CoverSignature into an image prompt with no LLM on the way (docs/architecture/v2-roadmap.md, workstream 5): the
 * family gives a concrete scene and a style, the mood gives light and colours, the era and the energy add colour. What the
 * experiments showed is built in: a scene beats mood words, instruments and objects are drawn literally (so none is named),
 * artists are not named, and no title goes into the prompt (who draws the title is still an open decision).
 */
final class CoverPrompt
{
    /** Bump when the wording changes: it is part of the cache key of a generated cover. */
    public const VERSION = 1;

    private const MAX_LENGTH = 600;

    public static function build(CoverSignature $signature): string
    {
        $table = CoverScenes::table();
        $family = $table['families'][$signature->family() ?? $table['fallback_family']] ?? $table['families'][$table['fallback_family']];
        $mood = $table['moods'][$signature->mood() ?? ''] ?? null;
        $f = $signature->facts;

        $parts = [ucfirst($family['scene'])];

        if ($mood !== null) {
            $parts[] = $mood['light'];
            $parts[] = 'colour palette of '.$mood['colors'];
            $parts[] = 'a mood that is '.$mood['energy'];
        } else {
            // No analysed mood: valence and arousal still say something.
            $parts[] = ($f['valence'] ?? 0.5) >= 0.6 ? 'warm bright light' : (($f['valence'] ?? 0.5) <= 0.4 ? 'cool dim light' : 'soft even light');
        }

        if (($era = $signature->era()) !== null) {
            $parts[] = self::era($era);
        }
        if (($f['arousal'] ?? null) !== null && $mood === null) {
            $parts[] = $f['arousal'] >= 0.6 ? 'energetic composition' : ($f['arousal'] <= 0.4 ? 'calm composition' : 'balanced composition');
        }

        $parts[] = $family['style'];
        // The model ignores "no text", but saying it costs nothing and helps now and then.
        $parts[] = 'square album cover, centred composition, no lettering';

        return mb_substr(implode(', ', $parts), 0, self::MAX_LENGTH);
    }

    /** The era as a look, not a date a model would print. */
    private static function era(int $decade): string
    {
        return match (true) {
            $decade < 1960 => 'mid century print look',
            $decade < 1970 => 'sixties colour look',
            $decade < 1980 => 'seventies film look',
            $decade < 1990 => 'eighties colour look',
            $decade < 2000 => 'nineties photograph look',
            $decade < 2010 => 'early digital photograph look',
            default => 'contemporary look',
        };
    }
}
