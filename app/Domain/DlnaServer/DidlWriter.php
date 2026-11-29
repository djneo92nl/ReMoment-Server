<?php

namespace App\Domain\DlnaServer;

use App\Integrations\Upnp\DidlLite;

/** DIDL-Lite for the objects of `ContentTree`: containers (artist, album, playlist, folder) and music track items. */
final class DidlWriter
{
    /** @param  list<array<string, mixed>>  $objects */
    public static function write(array $objects, bool $lossy = false): string
    {
        return '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/">'
            .implode('', array_map(fn (array $o) => $o['kind'] === 'item' ? self::item($o, $lossy) : self::container($o), $objects))
            .'</DIDL-Lite>';
    }

    private static function container(array $o): string
    {
        return '<container id="'.self::e($o['id']).'" parentID="'.self::e($o['parent']).'" restricted="1" searchable="0" childCount="'.(int) $o['child_count'].'">'
            .'<dc:title>'.self::e($o['title']).'</dc:title>'
            .(!empty($o['artist']) ? '<dc:creator>'.self::e($o['artist']).'</dc:creator><upnp:artist>'.self::e($o['artist']).'</upnp:artist>' : '')
            .(!empty($o['date']) ? '<dc:date>'.self::e($o['date']).'</dc:date>' : '')
            .(!empty($o['art']) ? '<upnp:albumArtURI>'.self::e($o['art']).'</upnp:albumArtURI>' : '')
            .'<upnp:class>'.self::e($o['class']).'</upnp:class></container>';
    }

    private static function item(array $o, bool $lossy = false): string
    {
        $mime = $o['mime'];
        // OP=01: byte seeking (the stream route answers Range); CI=0: not converted.
        $protocol = 'http-get:*:'.$mime.':DLNA.ORG_OP=01;DLNA.ORG_CI=0;DLNA.ORG_FLAGS=01700000000000000000000000000000';
        $attributes = array_filter([
            'size' => $o['size'] ?? null,
            'duration' => !empty($o['duration']) ? DidlLite::time((int) $o['duration']) : null,
            // UPnP gives bitrate in bytes per second.
            'bitrate' => !empty($o['bitrate']) ? (int) round($o['bitrate'] * 1000 / 8) : null,
            'sampleFrequency' => $o['sample_rate'] ?? null,
            'nrAudioChannels' => $o['channels'] ?? null,
            'bitsPerSample' => $o['bit_depth'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        $res = '';
        foreach ($attributes as $name => $value) {
            $res .= ' '.$name.'="'.self::e((string) $value).'"';
        }

        return '<item id="'.self::e($o['id']).'" parentID="'.self::e($o['parent']).'" restricted="1">'
            .'<dc:title>'.self::e($o['title']).'</dc:title>'
            .(!empty($o['artist']) ? '<dc:creator>'.self::e($o['artist']).'</dc:creator><upnp:artist>'.self::e($o['artist']).'</upnp:artist>' : '')
            .(!empty($o['album']) ? '<upnp:album>'.self::e($o['album']).'</upnp:album>' : '')
            .(!empty($o['track_number']) ? '<upnp:originalTrackNumber>'.(int) $o['track_number'].'</upnp:originalTrackNumber>' : '')
            .(!empty($o['genre']) ? '<upnp:genre>'.self::e($o['genre']).'</upnp:genre>' : '')
            .(!empty($o['date']) ? '<dc:date>'.self::e($o['date']).'</dc:date>' : '')
            .(!empty($o['art']) ? '<upnp:albumArtURI>'.self::e($o['art']).'</upnp:albumArtURI>' : '')
            .'<upnp:class>'.self::e($o['class']).'</upnp:class>'
            .'<res protocolInfo="'.self::e($protocol).'"'.$res.'>'.self::e($o['url']).'</res>'
            .($lossy && !empty($o['lossy_url']) ? self::lossyRes($o) : '')
            .'</item>';
    }

    /** A second `res` with the MP3 proxy, for a client that cannot play the original (FLAC and friends). */
    private static function lossyRes(array $o): string
    {
        $protocol = 'http-get:*:audio/mpeg:DLNA.ORG_PN=MP3;DLNA.ORG_OP=01;DLNA.ORG_CI=1;DLNA.ORG_FLAGS=01700000000000000000000000000000';
        $duration = !empty($o['duration']) ? ' duration="'.self::e(DidlLite::time((int) $o['duration'])).'"' : '';

        return '<res protocolInfo="'.self::e($protocol).'"'.$duration.'>'.self::e($o['lossy_url']).'</res>';
    }

    /** XML text with the characters that break DIDL (`&`, `<`, quotes) escaped; invalid control characters dropped. */
    public static function e(?string $value): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
