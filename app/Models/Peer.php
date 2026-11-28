<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Another ReMoment server this one imports from. The token is the admin token its admin approved (docs/api/peer-requests.md). */
class Peer extends Model
{
    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    protected $fillable = ['name', 'url', 'server_id', 'status', 'request_id', 'secret', 'token', 'last_cursor', 'last_seen_at'];

    protected $hidden = ['secret', 'token'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'token' => 'encrypted', 'last_seen_at' => 'datetime'];
    }
}
