<?php

namespace App\Domain\Features;

/**
 * One thing a device can do or tell, whichever way it was found (docs/architecture/device-features.md): a contract
 * operation (layer `standard`, `source` contract) or a native feature (layer `native`, source introspected, manifest,
 * custom or php). Immutable; overrides and the deny-list produce modified copies.
 */
final readonly class FeatureDescriptor
{
    public const KINDS = ['button', 'toggle', 'number', 'select', 'text', 'readonly', 'action'];

    public const RISKS = ['safe', 'changes_state', 'dangerous'];

    public const VERIFIED = ['hardware', 'household', 'docs', 'untested'];

    public const SOURCES = ['contract', 'php', 'manifest', 'custom', 'introspected'];

    /**
     * @param  array<string, array<string, mixed>>  $params  name => {type: string|integer|number|boolean|enum, label?, min?, max?, step?, options?, required?, default?}
     * @param  array<string, mixed>  $spec  what the transport needs (never shown to non-admins)
     * @param  array<string, mixed>|null  $operation  layer standard: {method, path} with {device} for the device id
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $group,
        public string $kind,
        public string $layer = 'native',
        public string $source = 'introspected',
        public bool $readable = false,
        public bool $writable = false,
        public string $risk = 'changes_state',
        public string $verified = 'untested',
        public ?string $help = null,
        public array $params = [],
        public ?string $transport = null,
        public array $spec = [],
        public ?array $operation = null,
        public bool $pinned = false,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            key: (string) $data['key'],
            label: (string) ($data['label'] ?? $data['key']),
            group: (string) ($data['group'] ?? 'Other'),
            kind: in_array($data['kind'] ?? null, self::KINDS, true) ? $data['kind'] : 'action',
            layer: ($data['layer'] ?? 'native') === 'standard' ? 'standard' : 'native',
            source: in_array($data['source'] ?? null, self::SOURCES, true) ? $data['source'] : 'custom',
            readable: (bool) ($data['readable'] ?? false),
            writable: (bool) ($data['writable'] ?? false),
            risk: in_array($data['risk'] ?? null, self::RISKS, true) ? $data['risk'] : 'changes_state',
            verified: in_array($data['verified'] ?? null, self::VERIFIED, true) ? $data['verified'] : 'untested',
            help: $data['help'] ?? null,
            params: (array) ($data['params'] ?? []),
            transport: $data['transport'] ?? null,
            spec: (array) ($data['spec'] ?? []),
            operation: $data['operation'] ?? null,
            pinned: (bool) ($data['pinned'] ?? false),
        );
    }

    public function with(array $changes): self
    {
        return self::fromArray(array_merge($this->toArray(true), $changes));
    }

    /** @return array<string, mixed> `$withSpec` adds the transport's own data (admin only, and what is stored). */
    public function toArray(bool $withSpec = false): array
    {
        $data = [
            'key' => $this->key,
            'label' => $this->label,
            'group' => $this->group,
            'kind' => $this->kind,
            'layer' => $this->layer,
            'source' => $this->source,
            'readable' => $this->readable,
            'writable' => $this->writable,
            'risk' => $this->risk,
            'verified' => $this->verified,
            'help' => $this->help,
            'params' => $this->params === [] ? (object) [] : $this->params,
            'pinned' => $this->pinned,
        ];

        if ($withSpec) {
            $data += ['transport' => $this->transport, 'spec' => $this->spec, 'operation' => $this->operation];
            $data['params'] = $this->params;
        }

        return $data;
    }
}
