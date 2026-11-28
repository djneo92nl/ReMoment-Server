<?php

namespace App\Domain\Import;

use App\Models\Setting;
use Illuminate\Support\Str;

/** The stable id of this ReMoment server (`GET /api/info` `server_id`): a peer recognises it again after an address change. */
final class ServerIdentity
{
    private const KEY = 'server_id';

    public static function id(): string
    {
        $id = Setting::get(self::KEY);
        if (!is_string($id) || $id === '') {
            $id = (string) Str::uuid();
            Setting::set(self::KEY, $id);
        }

        return $id;
    }
}
