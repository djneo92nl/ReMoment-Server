<?php

namespace App\Domain\Import;

/**
 * Picks the file to import from the several `<res>` a DLNA item can have: the original, not the server's own
 * transcode (DLNA.ORG_CI=1); the largest, then the highest bitrate, then lossless over lossy (the order of the plan).
 */
final class DlnaResourcePicker
{
    private const LOSSLESS = ['audio/flac', 'audio/x-flac', 'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/l16', 'audio/aiff', 'audio/x-aiff', 'audio/x-ape', 'audio/x-alac'];

    private const EXTENSIONS = [
        'audio/flac' => 'flac', 'audio/x-flac' => 'flac', 'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/mpeg3' => 'mp3',
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg', 'audio/x-ogg' => 'ogg',
        'audio/opus' => 'opus', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav', 'audio/l16' => 'wav',
        'audio/aiff' => 'aiff', 'audio/x-aiff' => 'aiff', 'audio/x-ape' => 'ape', 'audio/x-ms-wma' => 'wma',
    ];

    /**
     * @param  list<array{url: string, mime?: ?string, size?: ?int, bitrate?: ?int, transcoded?: bool}>  $resources
     * @return array{resource: array, transcode_only: bool}|null null when the item has no resource at all
     */
    public static function pick(array $resources): ?array
    {
        $resources = array_values(array_filter($resources, fn ($r) => !empty($r['url'])));
        if ($resources === []) {
            return null;
        }

        $originals = array_values(array_filter($resources, fn ($r) => empty($r['transcoded'])));
        $pool = $originals ?: $resources;

        usort($pool, fn ($a, $b) => [(int) ($b['size'] ?? 0), (int) ($b['bitrate'] ?? 0), self::lossless($b)]
            <=> [(int) ($a['size'] ?? 0), (int) ($a['bitrate'] ?? 0), self::lossless($a)]);

        return ['resource' => $pool[0], 'transcode_only' => $originals === []];
    }

    /** The file name to store the download under: tidy title plus the extension of the MIME type or URL. */
    public static function filename(array $item, array $resource): string
    {
        $extension = self::EXTENSIONS[strtolower((string) ($resource['mime'] ?? ''))]
            ?? strtolower(pathinfo((string) parse_url($resource['url'], PHP_URL_PATH), PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{2,5}$/', $extension) ? $extension : 'bin';

        $number = !empty($item['track_number']) ? sprintf('%02d ', $item['track_number']) : '';
        $name = trim(($item['artist'] ?? '').' - '.$number.($item['title'] ?? ''), ' -');
        $name = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '_', $name) ?? '');

        return mb_substr($name !== '' ? $name : 'track', 0, 150).'.'.$extension;
    }

    private static function lossless(array $resource): int
    {
        return in_array(strtolower((string) ($resource['mime'] ?? '')), self::LOSSLESS, true) ? 1 : 0;
    }
}
