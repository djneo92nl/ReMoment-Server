<?php

namespace App\Domain\Features;

use App\Domain\Features\Transports\AseTransport;
use App\Domain\Features\Transports\HttpJsonTransport;
use App\Domain\Features\Transports\UpnpSoapTransport;
use App\Domain\Features\Transports\WiimTransport;

/** The transports by name. Tests put a fake in with swap(). */
final class Transports
{
    private const MAP = ['ase' => AseTransport::class, 'upnp_soap' => UpnpSoapTransport::class, 'wiim' => WiimTransport::class, 'http_json' => HttpJsonTransport::class];

    /** @var array<string, FeatureTransport> */
    private static array $swapped = [];

    public static function for(string $name): FeatureTransport
    {
        return self::$swapped[$name] ?? (isset(self::MAP[$name]) ? new (self::MAP[$name]) : throw new \InvalidArgumentException("Unknown transport {$name}."));
    }

    public static function names(): array
    {
        return array_keys(self::MAP);
    }

    public static function swap(string $name, ?FeatureTransport $transport): void
    {
        $transport === null ? self::$swapped = array_diff_key(self::$swapped, [$name => 1]) : self::$swapped[$name] = $transport;
    }
}
