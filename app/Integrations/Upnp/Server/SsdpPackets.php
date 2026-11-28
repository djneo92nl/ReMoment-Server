<?php

namespace App\Integrations\Upnp\Server;

/** The SSDP messages of a MediaServer: M-SEARCH replies and NOTIFY alive / byebye, and reading an M-SEARCH. */
final class SsdpPackets
{
    public const ADDRESS = '239.255.255.250';

    public const PORT = 1900;

    /** Seconds a client may cache an announcement; alive is repeated at about half of it. */
    public const MAX_AGE = 1800;

    public const SERVER = 'Linux UPnP/1.0 ReMoment/1.0';

    private const DEVICE = 'urn:schemas-upnp-org:device:MediaServer:1';

    private const SERVICES = ['urn:schemas-upnp-org:service:ContentDirectory:1', 'urn:schemas-upnp-org:service:ConnectionManager:1'];

    /**
     * What the server announces and answers for: [notification type (NT / ST), USN]. The root device, the device UUID,
     * the device type and each service.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function targets(string $udn): array
    {
        $targets = [['upnp:rootdevice', $udn.'::upnp:rootdevice'], [$udn, $udn], [self::DEVICE, $udn.'::'.self::DEVICE]];
        foreach (self::SERVICES as $service) {
            $targets[] = [$service, $udn.'::'.$service];
        }

        return $targets;
    }

    /**
     * The targets an M-SEARCH for $st is answered with (`ssdp:all` is every one, anything else the matching one).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function matching(string $udn, string $st): array
    {
        $targets = self::targets($udn);

        return $st === 'ssdp:all' ? $targets : array_values(array_filter($targets, fn (array $t) => strcasecmp($t[0], $st) === 0));
    }

    /** @return array{st: string, mx: int}|null null when the datagram is not an `ssdp:discover` M-SEARCH */
    public static function parseSearch(string $raw): ?array
    {
        $lines = preg_split("/\r\n|\n/", $raw) ?: [];
        if (!isset($lines[0]) || !preg_match('/^M-SEARCH \* HTTP\/1\.1$/i', trim($lines[0]))) {
            return null;
        }

        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        if (strtolower(trim($headers['man'] ?? '', '"')) !== 'ssdp:discover' || empty($headers['st'])) {
            return null;
        }

        // MX is the longest a reply may be delayed; a missing or silly value is clamped to 1..5 seconds.
        return ['st' => $headers['st'], 'mx' => max(1, min(5, (int) ($headers['mx'] ?? 1)))];
    }

    public static function searchResponse(string $st, string $usn, string $location): string
    {
        return "HTTP/1.1 200 OK\r\n"
            .'CACHE-CONTROL: max-age='.self::MAX_AGE."\r\n"
            .'DATE: '.gmdate('D, d M Y H:i:s')." GMT\r\n"
            ."EXT:\r\n"
            ."LOCATION: {$location}\r\n"
            .'SERVER: '.self::SERVER."\r\n"
            ."ST: {$st}\r\n"
            ."USN: {$usn}\r\n\r\n";
    }

    public static function notify(string $nt, string $usn, string $location, bool $alive): string
    {
        return "NOTIFY * HTTP/1.1\r\n"
            .'HOST: '.self::ADDRESS.':'.self::PORT."\r\n"
            .($alive ? 'CACHE-CONTROL: max-age='.self::MAX_AGE."\r\nLOCATION: {$location}\r\n" : '')
            ."NT: {$nt}\r\n"
            .'NTS: '.($alive ? 'ssdp:alive' : 'ssdp:byebye')."\r\n"
            .($alive ? 'SERVER: '.self::SERVER."\r\n" : '')
            ."USN: {$usn}\r\n\r\n";
    }
}
