<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Another ReMoment server's request for access to import from this one. No password travels: the importer sends its name
 * and keeps a secret; this server's admin approves, which issues an ordinary admin token (revocable under Settings > Admin
 * & Apps like any app sign-in). The token is handed to the importer once, when it asks with its secret.
 */
class PeerRequest extends Model
{
    use HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    /** Minutes an undecided request stays open. */
    public const TTL_MINUTES = 60;

    protected $fillable = ['name', 'secret_hash', 'status', 'requested_ip', 'admin_token_id', 'token', 'decided_at'];

    protected $hidden = ['secret_hash', 'token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'decided_at' => 'datetime'];
    }

    /** @return array{0: self, 1: string} the request and the secret to hand out once */
    public static function open(string $name, ?string $ip): array
    {
        $secret = Str::random(40);

        return [static::create(['name' => $name, 'secret_hash' => hash('sha256', $secret), 'requested_ip' => $ip]), $secret];
    }

    public function secretMatches(string $secret): bool
    {
        return hash_equals($this->secret_hash, hash('sha256', $secret));
    }

    public function expired(): bool
    {
        return $this->status === self::PENDING && $this->created_at->lt(now()->subMinutes(self::TTL_MINUTES));
    }

    /** Pending and not yet expired, newest first. */
    public static function pending()
    {
        return static::where('status', self::PENDING)->where('created_at', '>=', now()->subMinutes(self::TTL_MINUTES))->orderByDesc('created_at');
    }

    public function approve(): void
    {
        [$token, $plain] = AdminToken::issue('Import peer: '.$this->name);
        $this->update(['status' => self::APPROVED, 'admin_token_id' => $token->id, 'token' => $plain, 'decided_at' => now()]);
    }

    public function deny(): void
    {
        $this->update(['status' => self::DENIED, 'decided_at' => now()]);
    }
}
