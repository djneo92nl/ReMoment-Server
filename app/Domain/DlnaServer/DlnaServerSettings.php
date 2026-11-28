<?php

namespace App\Domain\DlnaServer;

use App\Domain\Library\LibraryCache;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Settings of ReMoment as a DLNA MediaServer (docs/architecture/import-and-dlna-server.md, part C): on/off, the
 * name clients show, the stable UDN, and the SystemUpdateID clients use to notice a changed library.
 */
final class DlnaServerSettings
{
    public const ENABLED = 'dlna_server_enabled';

    public const NAME = 'dlna_server_name';

    public const UDN = 'dlna_server_udn';

    private const UPDATE_ID = 'dlna_server:update_id';

    /** Off until the owner switches it on: the server is reachable by anything on the network once it runs. */
    public static function enabled(): bool
    {
        return filter_var(Setting::get(self::ENABLED, false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function friendlyName(): string
    {
        return trim((string) Setting::get(self::NAME, '')) ?: 'ReMoment';
    }

    /** `uuid:...`, generated once and kept: a client recognises the server again after a restart or an address change. */
    public static function udn(): string
    {
        $udn = Setting::get(self::UDN);
        if (!$udn) {
            $udn = 'uuid:'.Str::uuid();
            Setting::set(self::UDN, $udn);
        }

        return $udn;
    }

    /**
     * Changes whenever the library does (the time of the last library write, which `LibraryCache` already tracks) and
     * on `bumpUpdateId()`; a client that caches a browse re-reads when the number differs. Fits an unsigned 32-bit number.
     */
    public static function updateId(): int
    {
        return (int) (max(1, (int) LibraryCache::changedAt()) % 4_000_000_000) + (int) Cache::get(self::UPDATE_ID, 0);
    }

    /** Forces a new SystemUpdateID (a change the library tables do not show). */
    public static function bumpUpdateId(): void
    {
        Cache::forever(self::UPDATE_ID, (int) Cache::get(self::UPDATE_ID, 0) + 1);
    }
}
