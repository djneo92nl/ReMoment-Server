<?php

namespace App\Domain\Artwork\Cover;

/**
 * The generated cover of a playlist as artwork (docs/architecture/playlist-covers.md): a pseudo URL
 * `remoment:playlist-gen/v{n}/{md5 of the parameters}` run through ProcessArtwork like any cover, the way the mosaic is.
 * The parameters (mood, family, era, energy numbers, seed) are what the renderer draws from; the URL is their hash, so a
 * cover is redrawn exactly when the character of the playlist changes (the signature is bucketed), and a "new seed"
 * changes the hash too. Bump VERSION when the drawing changes.
 */
final class GeneratedCover
{
    public const VERSION = 1;

    public const FROM = 'generated';

    private const PREFIX = 'remoment:playlist-gen/';

    /** @return array{mood: ?string, family: string, era: ?int, bpm: ?int, arousal: ?float, valence: ?float, seed: int} */
    public static function params(CoverSignature $signature, int $seed = 0): array
    {
        $f = $signature->facts;

        return [
            'mood' => $signature->mood(), 'family' => $signature->family() ?? CoverScenes::table()['fallback_family'], 'era' => $signature->era(),
            'bpm' => $f['bpm'], 'arousal' => $f['arousal'], 'valence' => $f['valence'], 'seed' => $seed,
        ];
    }

    /** The one string ProcessArtwork carries as `sources`: the parameters as JSON, always in the same key order. */
    public static function encode(array $params): string
    {
        return json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function url(array $params): string
    {
        return self::PREFIX.'v'.self::VERSION.'/'.md5(self::encode($params));
    }

    public static function isUrl(string $url): bool
    {
        return (bool) preg_match('#^'.preg_quote(self::PREFIX, '#').'v\d+/[0-9a-f]{32}$#', $url);
    }

    /** Whether $sources (one JSON string) are the parameters $url was made from. */
    public static function matches(string $url, array $sources): bool
    {
        if (count($sources) !== 1) {
            return false;
        }
        $params = json_decode((string) $sources[0], true);

        return is_array($params) && self::url($params) === $url && self::encode($params) === (string) $sources[0];
    }
}
