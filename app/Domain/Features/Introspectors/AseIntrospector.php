<?php

namespace App\Domain\Features\Introspectors;

use App\Domain\Features\FeatureDescriptor;
use App\Integrations\BangOlufsen\Ase\Services\ApiMapper;
use App\Models\Device;
use Illuminate\Support\Str;

/**
 * The ASE REST API describes itself (`_capabilities`: editable, value enums, ranges), so every scalar field of every
 * resource becomes a feature without anyone writing it: editable + enum a select, boolean a toggle, number a slider,
 * text a text field, anything the device does not allow to change read-only. Built from `ApiMapper::map()` (GET only).
 */
final class AseIntrospector
{
    /** One crawl of the device. Needs the network: the catalogue keeps the result, it is never done per request. @return list<FeatureDescriptor> */
    public static function scan(Device $device): array
    {
        return self::fromMap((new ApiMapper($device->ip_address, 8080, 300))->map());
    }

    /** @param  array{endpoints?: array<string, array>}  $map  @return list<FeatureDescriptor> */
    public static function fromMap(array $map): array
    {
        $out = [];

        foreach ($map['endpoints'] ?? [] as $path => $node) {
            $body = $node['body'] ?? null;
            if (!is_array($body) || !empty($node['redacted']) || ($node['status'] ?? 0) !== 200) {
                continue;
            }

            $roots = array_filter(array_keys($body), fn ($k) => is_string($k) && !str_starts_with($k, '_') && is_array($body[$k]) && !array_is_list($body[$k]));

            foreach ($roots as $root) {
                foreach ($body[$root] as $field => $value) {
                    if (!is_string($field) || str_starts_with($field, '_') || !is_scalar($value) && $value !== null) {
                        continue;
                    }
                    $out[] = self::descriptor((string) $path, $root, $field, $value, $node, count($roots) > 1);
                }
            }
        }

        return $out;
    }

    private static function descriptor(string $path, string $root, string $field, mixed $value, array $node, bool $withRoot): FeatureDescriptor
    {
        $full = "{$root}.{$field}";
        $editable = in_array($full, $node['editable'] ?? [], true);
        $options = $node['values'][$full] ?? null;
        $range = $node['ranges'][$full][0] ?? null;
        $type = is_bool($value) ? 'boolean' : (is_int($value) ? 'integer' : (is_float($value) ? 'number' : 'string'));

        $kind = match (true) {
            !$editable => 'readonly',
            is_array($options) && $options !== [] => 'select',
            $type === 'boolean' => 'toggle',
            $type === 'integer' || $type === 'number' || is_array($range) => 'number',
            default => 'text',
        };

        $param = match ($kind) {
            'select' => ['type' => 'enum', 'options' => array_values($options)],
            'toggle' => ['type' => 'boolean'],
            'number' => array_filter(['type' => $type === 'number' ? 'number' : 'integer', 'min' => $range['min'] ?? null, 'max' => $range['max'] ?? null, 'step' => $range['step'] ?? null], fn ($v) => $v !== null),
            'text' => ['type' => 'string'],
            default => null,
        };

        $segments = array_values(array_filter(explode('/', trim($path, '/')), fn ($s) => !in_array($s, ['BeoZone', 'BeoDevice', 'Zone'], true) && $s !== ''));
        $group = Str::headline($segments[0] ?? 'Device');

        return new FeatureDescriptor(
            key: preg_replace('/[^A-Za-z0-9_.:-]/', '_', 'ase.'.str_replace('/', '.', trim($path, '/')).($withRoot ? ".{$root}" : '').".{$field}"),
            label: Str::headline($field),
            group: $group,
            kind: $kind,
            layer: 'native',
            source: 'introspected',
            readable: true,
            writable: $editable,
            risk: $editable ? 'changes_state' : 'safe',
            verified: 'untested',
            help: "B&O ASE resource {$path}",
            params: $param ? ['value' => $param + ['required' => true]] : [],
            transport: 'ase',
            spec: ['path' => $path, 'root' => $root, 'field' => $field, 'type' => $type],
        );
    }
}
