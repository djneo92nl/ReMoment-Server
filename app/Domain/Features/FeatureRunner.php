<?php

namespace App\Domain\Features;

use App\Domain\Developer\CallTimings;
use App\Domain\Device\DeviceEvents;
use App\Integrations\Common\UnsupportedOperationException;
use App\Integrations\Contracts\ExposesFeaturesInterface;
use App\Mcp\ApiBridge;
use App\Models\Device;

/** Reads and invokes catalogue features: validation against the descriptor, the risk gate, then the transport (or the REST API for layer A). */
final class FeatureRunner
{
    /** @throws FeatureException */
    public static function read(Device $device, FeatureDescriptor $feature): mixed
    {
        if (!$feature->readable) {
            throw new FeatureException('This feature cannot be read.', 422, 'unsupported');
        }

        return self::timed($device, $feature, 'read', function () use ($device, $feature) {
            if ($feature->layer === 'standard') {
                $read = $feature->operation['read'];
                [$status, $body] = app(ApiBridge::class)->call($read['method'], self::path($read['path'], $device));

                return $status < 400 ? JsonPointer::get($body, $read['pointer'] ?? null) : throw new FeatureException($body['message'] ?? 'The call failed.', $status, $body['error'] ?? 'driver_error');
            }

            return self::transport($device, $feature)->read($device, $feature);
        });
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{value: mixed}
     *
     * @throws FeatureException
     */
    public static function invoke(Device $device, FeatureDescriptor $feature, array $params, bool $admin): array
    {
        if (!$feature->writable) {
            throw new FeatureException('This feature is read-only.', 422, 'unsupported');
        }
        if ($feature->risk === 'dangerous' && !$admin) {
            throw new FeatureException('This feature can lock a device out or break it: it needs the admin login.', 403, 'forbidden');
        }

        $params = self::validate($feature, $params);

        $value = self::timed($device, $feature, 'invoke', function () use ($device, $feature, $params) {
            if ($feature->layer === 'standard') {
                $write = $feature->operation['write'];
                $body = isset($write['field']) ? [$write['field'] => $params['value']] : $params;
                [$status, $answer] = app(ApiBridge::class)->call($write['method'], self::path($write['path'], $device), $body);

                return $status < 400 ? $answer : throw new FeatureException($answer['message'] ?? 'The call failed.', $status, $answer['error'] ?? 'driver_error', $answer);
            }

            return self::transport($device, $feature)->invoke($device, $feature, $params);
        });

        if ($feature->risk === 'dangerous') {
            DeviceEvents::record($device->id, 'command', ['action' => $feature->key, 'source' => 'feature', 'dangerous' => true]);
        }

        return ['value' => $value];
    }

    /**
     * Checks and completes the params against the descriptor: required, type, range, enum, defaults. Unknown names are refused.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function validate(FeatureDescriptor $feature, array $params): array
    {
        $unknown = array_diff(array_keys($params), array_keys($feature->params));
        if ($unknown !== []) {
            throw new FeatureException('Unknown parameter: '.implode(', ', $unknown).'.', 422, 'invalid');
        }

        $out = [];
        foreach ($feature->params as $name => $schema) {
            if (!array_key_exists($name, $params) || $params[$name] === null || $params[$name] === '') {
                if (array_key_exists('default', $schema)) {
                    $out[$name] = $schema['default'];

                    continue;
                }
                if ($schema['required'] ?? false) {
                    throw new FeatureException("{$name} is required.", 422, 'invalid');
                }

                continue;
            }

            $out[$name] = self::coerce($name, $schema, $params[$name]);
        }

        return $out;
    }

    private static function coerce(string $name, array $schema, mixed $value): mixed
    {
        $bad = fn (string $why) => new FeatureException("{$name} {$why}.", 422, 'invalid');

        switch ($schema['type'] ?? 'string') {
            case 'boolean':
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $bool ?? throw $bad('must be true or false');
            case 'integer':
            case 'number':
                if (!is_numeric($value) || (($schema['type'] === 'integer') && (int) $value != $value)) {
                    throw $bad($schema['type'] === 'integer' ? 'must be a whole number' : 'must be a number');
                }
                $number = $schema['type'] === 'integer' ? (int) $value : $value + 0;
                if (isset($schema['min']) && $number < $schema['min']) {
                    throw $bad("must be at least {$schema['min']}");
                }
                if (isset($schema['max']) && $number > $schema['max']) {
                    throw $bad("must be at most {$schema['max']}");
                }

                return $number;
            case 'enum':
                return in_array((string) $value, array_map('strval', $schema['options'] ?? []), true) ? (string) $value : throw $bad('must be one of: '.implode(', ', $schema['options'] ?? []));
            default:
                $text = (string) $value;

                return mb_strlen($text) <= 500 ? $text : throw $bad('is too long');
        }
    }

    private static function transport(Device $device, FeatureDescriptor $feature): FeatureTransport
    {
        if ($feature->transport === 'php') {
            $driver = $device->driver;
            if (!$driver instanceof ExposesFeaturesInterface) {
                throw new FeatureException('The driver no longer offers this feature.', 422, 'unsupported');
            }

            return new class($driver) implements FeatureTransport
            {
                public function __construct(private ExposesFeaturesInterface $driver) {}

                public function read(Device $device, FeatureDescriptor $feature): mixed
                {
                    return $this->driver->readFeature($feature->key);
                }

                public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
                {
                    return $this->driver->invokeFeature($feature->key, $params);
                }
            };
        }

        return Transports::for((string) $feature->transport);
    }

    private static function timed(Device $device, FeatureDescriptor $feature, string $what, \Closure $call): mixed
    {
        $started = microtime(true);
        $ms = fn () => (int) round((microtime(true) - $started) * 1000);

        try {
            $result = $call();
            CallTimings::record($device->id, "{$what} {$feature->key}", $ms(), true);
            DeviceEvents::command($device->id, "{$what} {$feature->key}", $ms(), null, 'feature');

            return $result;
        } catch (FeatureException $e) {
            CallTimings::record($device->id, "{$what} {$feature->key}", $ms(), false);
            if ($e->status >= 500) {
                DeviceEvents::command($device->id, "{$what} {$feature->key}", $ms(), $e->getMessage(), 'feature');
            }

            throw $e;
        } catch (UnsupportedOperationException $e) {
            throw new FeatureException($e->getMessage(), 422, 'unsupported');
        } catch (\InvalidArgumentException $e) {
            throw new FeatureException($e->getMessage(), 422, 'invalid');
        } catch (\Throwable $e) {
            CallTimings::record($device->id, "{$what} {$feature->key}", $ms(), false);
            DeviceEvents::command($device->id, "{$what} {$feature->key}", $ms(), get_class($e).': '.$e->getMessage(), 'feature');

            throw new FeatureException('The device did not respond: '.$e->getMessage(), 502, 'driver_error');
        }
    }

    private static function path(string $template, Device $device): string
    {
        return str_replace('{device}', (string) $device->id, $template);
    }
}
