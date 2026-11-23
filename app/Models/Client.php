<?php

namespace App\Models;

use App\Domain\Node\NodeRoles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

class Client extends Model
{
    protected $fillable = [
        'name', 'type', 'kind', 'label', 'roles', 'enabled_roles', 'capabilities', 'node_status', 'hidden_sources', 'status', 'hardware_id',
        'registration_token', 'pairing_code', 'api_token',
        'ip_address', 'firmware_version', 'build_number',
        'battery_percent', 'battery_charging',
        'metadata', 'last_seen_at', 'approved_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'hidden_sources' => 'array',
        'roles' => 'array',
        'enabled_roles' => 'array',
        'capabilities' => 'array',
        'node_status' => 'array',
        'battery_percent' => 'integer',
        'battery_charging' => 'boolean',
        'last_seen_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function devices(): BelongsToMany
    {
        return $this->belongsToMany(Device::class)
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }

    public function isNode(): bool
    {
        return $this->kind === NodeRoles::KIND_NODE;
    }

    /** @return list<string> the roles the admin switched on (never more than the node declared) */
    public function activeRoles(): array
    {
        return NodeRoles::normalize(array_values(array_intersect($this->enabled_roles ?? [], $this->roles ?? [])));
    }

    /** Unambiguous alphabet for codes a human reads off a screen: no 0/O, 1/I. */
    public const PAIRING_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const PAIRING_CODE_LENGTH = 6;

    /** The client with this API token; 404 when none. */
    public static function byApiToken(string $apiToken): self
    {
        return static::where('api_token', $apiToken)->firstOrFail();
    }

    public static function generateToken(): string
    {
        return Str::random(48);
    }

    /** A short code the client shows on its screen so the admin can match it in /settings/clients. */
    public static function generatePairingCode(): string
    {
        $max = strlen(self::PAIRING_CODE_ALPHABET) - 1;

        do {
            $code = '';
            for ($i = 0; $i < self::PAIRING_CODE_LENGTH; $i++) {
                $code .= self::PAIRING_CODE_ALPHABET[random_int(0, $max)];
            }
        } while (static::where('pairing_code', $code)->exists());

        return $code;
    }
}
