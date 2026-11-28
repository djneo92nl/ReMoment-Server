<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A PIN-protected owner on an app or device that cannot keep the web cookie: one revocable row per install, like `admin_tokens`. */
class OwnerToken extends Model
{
    public const PREFIX = 'rmo_';

    protected $fillable = ['library_owner_id', 'token', 'name', 'last_used_at'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(LibraryOwner::class, 'library_owner_id');
    }

    /** @return array{0: self, 1: string} the stored token and the plain token to hand out once */
    public static function issue(LibraryOwner $owner, ?string $name): array
    {
        $plain = self::PREFIX.Str::random(48);

        return [static::create(['library_owner_id' => $owner->id, 'token' => hash('sha256', $plain), 'name' => $name]), $plain];
    }

    public static function findPlain(string $plain): ?self
    {
        return str_starts_with($plain, self::PREFIX) ? static::where('token', hash('sha256', $plain))->first() : null;
    }
}
