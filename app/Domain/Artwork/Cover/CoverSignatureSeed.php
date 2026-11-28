<?php

namespace App\Domain\Artwork\Cover;

/** The string a procedural cover is seeded from: what makes two covers differ, in a fixed order. */
final class CoverSignatureSeed
{
    public static function of(array $params): string
    {
        return implode('|', [$params['family'] ?? '', $params['mood'] ?? '', $params['era'] ?? '', $params['bpm'] ?? '', $params['arousal'] ?? '', $params['valence'] ?? '', $params['seed'] ?? 0]);
    }
}
