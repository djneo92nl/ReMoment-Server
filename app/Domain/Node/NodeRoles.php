<?php

namespace App\Domain\Node;

/**
 * The closed list of roles a ReMoment Node can declare (docs/architecture/node-agent.md).
 * Declared by the node, enabled by the admin; an unknown name is a validation error.
 */
final class NodeRoles
{
    public const KIND_CLIENT = 'client';

    public const KIND_NODE = 'node';

    public const KINDS = [self::KIND_CLIENT, self::KIND_NODE];

    public const ROLES = [
        'ripper' => 'CD ripper',
        'line-in' => 'Line-in',
        'player' => 'Player',
        'sync-target' => 'Sync target',
    ];

    /** Roles any client may use without an admin switching them on: it only plays what the server sends it. */
    public const OPEN_ROLES = ['player'];

    /** What a client's display label may look like: a short lower-case word (`mac`, `pi`, `web`). */
    public const LABEL_PATTERN = '/^[a-z0-9-]{1,20}$/';

    /** Largest `capabilities` document a node may send, in bytes of JSON. */
    public const MAX_CAPABILITIES_BYTES = 16384;

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ROLES);
    }

    /** @return list<string> roles that run jobs and need an admin's yes (and a node registration) */
    public static function gated(): array
    {
        return array_values(array_diff(self::names(), self::OPEN_ROLES));
    }

    /** @param  array<int, mixed>|null  $roles */
    public static function hasGated(?array $roles): bool
    {
        return array_intersect(self::gated(), array_map('strval', $roles ?? [])) !== [];
    }

    /** The declared roles that are switched on from the start, in the canonical order. */
    public static function open(?array $roles): array
    {
        return self::normalize(array_intersect(self::OPEN_ROLES, array_map('strval', $roles ?? [])));
    }

    /**
     * Keep only known, distinct role names, in the canonical order.
     *
     * @param  array<int, mixed>|null  $roles
     * @return list<string>
     */
    public static function normalize(?array $roles): array
    {
        $roles = array_map('strval', $roles ?? []);

        return array_values(array_filter(self::names(), fn (string $r) => in_array($r, $roles, true)));
    }
}
