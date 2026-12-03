<?php

namespace App\Integrations\BangOlufsen\Ase\Connectors;

use App\Domain\Device\Settings\AdjustmentRange;
use App\Domain\Device\Settings\ChoiceSetting;
use App\Domain\Device\Settings\NumberSetting;
use App\Domain\Device\Settings\PowerTimeouts;
use App\Domain\Device\Settings\RegionalSettings;
use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use App\Integrations\Common\HttpConnector;
use App\Integrations\Common\UnsupportedOperationException;

/**
 * Default volume, regional settings, power timeouts and line-in sensitivity. Read from the device maps of a Moment, an
 * Essence and an M3; the write bodies were verified on a BeoSound Moment 2026-12-03 (same value written back, nothing
 * changed): every write wraps its value twice, `{"idleTimeout":{"timeout":30}}`, `{"language":{"language":"nl_NL"}}`,
 * `{"lineInSettings":{"sensitivity":"medium"}}`; the bare value is a 400 `An object is expected`. An out-of-range number
 * is ignored with 200, so ranges are checked here and every write is read back.
 * The default volume has no `_capabilities` on a Moment (read-only there); its write body is a guess, only tried when
 * the device lists `defaultLevel` as editable.
 */
trait DeviceSettingsControls
{
    abstract protected function deviceApiClient(): HttpConnector;

    private const SPEAKER = 'BeoZone/Zone/Sound/Volume/Speaker';

    public function getDefaultVolume(): NumberSetting
    {
        AseFeatureGate::assert($this->device, 'default_volume');

        $level = $this->deviceApiClient()->getStrict(self::SPEAKER.'/DefaultLevel');
        $range = $this->deviceApiClient()->getStrict(self::SPEAKER.'/Range')['range'] ?? [];

        return new NumberSetting(
            new AdjustmentRange((int) ($level['defaultLevel'] ?? 0), (int) ($range['minimum'] ?? 0), (int) ($range['maximum'] ?? 100)),
            in_array('defaultLevel', $level['_capabilities']['editable'] ?? [], true),
        );
    }

    public function setDefaultVolume(int $level): void
    {
        $current = $this->getDefaultVolume();
        if (!$current->writable) {
            throw new UnsupportedOperationException('This device does not let its default volume be set.');
        }
        $current->range->assertAccepts('level', $level);

        $this->deviceApiClient()->putStrict(self::SPEAKER.'/DefaultLevel', ['defaultLevel' => $level]);

        if ($this->getDefaultVolume()->range->value !== $level) {
            throw new \RuntimeException('The device did not apply the default volume.');
        }
    }

    public function getRegionalSettings(): RegionalSettings
    {
        AseFeatureGate::assert($this->device, 'regional_settings');

        $r = $this->deviceApiClient()->getStrict('BeoDevice/regionalSettings')['profile']['regionalSettings'] ?? [];
        $choice = fn (string $key) => new ChoiceSetting(
            isset($r[$key][$key]) ? (string) $r[$key][$key] : null,
            array_values($r[$key]['_capabilities']['value'][$key] ?? []),
            in_array($key, $r[$key]['_capabilities']['editable'] ?? [], true),
        );

        return new RegionalSettings(
            $choice('country'), $choice('language'), $choice('region'), $choice('dateTimeMode'),
            $r['timeZone']['timeZone'] ?? null, $r['timeZone']['inTimeZone'] ?? null,
            $r['daylightSaving']['daylightSaving'] ?? null, isset($r['daylightSaving']['inDaylightSaving']) ? (bool) $r['daylightSaving']['inDaylightSaving'] : null,
            $r['dateTime']['dateTime'] ?? null,
        );
    }

    public function setRegionalSettings(array $changes): void
    {
        $current = $this->getRegionalSettings();
        $keys = ['country' => 'country', 'language' => 'language', 'region' => 'region', 'date_time_mode' => 'dateTimeMode'];
        $settings = ['country' => $current->country, 'language' => $current->language, 'region' => $current->region, 'date_time_mode' => $current->dateTimeMode];

        foreach ($changes as $name => $value) {
            $setting = $settings[$name] ?? throw new \InvalidArgumentException("Unknown setting {$name}.");
            if (!$setting->writable) {
                throw new UnsupportedOperationException("This device does not let {$name} be set.");
            }
            if (!$setting->accepts((string) $value)) {
                throw new \InvalidArgumentException("{$name} must be one of the values the device lists.");
            }
        }

        foreach ($changes as $name => $value) {
            $key = $keys[$name];
            $this->deviceApiClient()->putStrict("BeoDevice/regionalSettings/{$key}", [$key => [$key => (string) $value]]);
        }

        $after = $this->getRegionalSettings();
        $read = ['country' => $after->country, 'language' => $after->language, 'region' => $after->region, 'date_time_mode' => $after->dateTimeMode];
        foreach ($changes as $name => $value) {
            if ($read[$name]->value !== (string) $value) {
                throw new \RuntimeException("The device did not apply {$name}.");
            }
        }
    }

    public function getPowerTimeouts(): PowerTimeouts
    {
        AseFeatureGate::assert($this->device, 'power_timeouts');

        $pm = $this->deviceApiClient()->getStrict('BeoDevice/powerManagement')['profile']['powerManagement'] ?? [];
        $number = function (string $key) use ($pm) {
            $e = $pm[$key] ?? [];
            $range = $e['_capabilities']['range']['timeout'][0] ?? [];

            return new NumberSetting(
                new AdjustmentRange((int) ($e['timeout'] ?? 0), (int) ($range['min'] ?? 0), (int) ($range['max'] ?? 60), (int) ($range['step'] ?? 1)),
                in_array('timeout', $e['_capabilities']['editable'] ?? [], true),
            );
        };

        return new PowerTimeouts($number('idleTimeout'), $number('playTimeout'));
    }

    public function setPowerTimeouts(array $changes): void
    {
        $current = $this->getPowerTimeouts();
        $map = ['idle' => ['idleTimeout', $current->idle], 'play' => ['playTimeout', $current->play]];

        foreach ($changes as $name => $minutes) {
            [, $setting] = $map[$name] ?? throw new \InvalidArgumentException("Unknown setting {$name}.");
            if (!$setting->writable) {
                throw new UnsupportedOperationException("This device does not let the {$name} timeout be set.");
            }
            $setting->range->assertAccepts("{$name} minutes", (int) $minutes);
        }

        foreach ($changes as $name => $minutes) {
            $key = $map[$name][0];
            $this->deviceApiClient()->putStrict("BeoDevice/powerManagement/{$key}", [$key => ['timeout' => (int) $minutes]]);
        }

        $after = $this->getPowerTimeouts();
        $read = ['idle' => $after->idle, 'play' => $after->play];
        foreach ($changes as $name => $minutes) {
            if ($read[$name]->range->value !== (int) $minutes) {
                throw new \RuntimeException("The device did not apply the {$name} timeout.");
            }
        }
    }

    public function getLineInSensitivity(): ChoiceSetting
    {
        AseFeatureGate::assert($this->device, 'line_in_sensitivity');

        $l = $this->deviceApiClient()->getStrict('BeoDevice/lineInSettings')['profile']['lineInSettings'] ?? [];

        return new ChoiceSetting(
            isset($l['sensitivity']) ? (string) $l['sensitivity'] : null,
            array_values($l['_capabilities']['value']['sensitivity'] ?? []),
            in_array('sensitivity', $l['_capabilities']['editable'] ?? [], true),
        );
    }

    public function setLineInSensitivity(string $sensitivity): void
    {
        $current = $this->getLineInSensitivity();
        if (!$current->writable) {
            throw new UnsupportedOperationException('This device does not let the line-in sensitivity be set.');
        }
        if (!$current->accepts($sensitivity)) {
            throw new \InvalidArgumentException('sensitivity must be one of: '.implode(', ', $current->options).'.');
        }

        $this->deviceApiClient()->putStrict('BeoDevice/lineInSettings', ['lineInSettings' => ['sensitivity' => $sensitivity]]);

        if ($this->getLineInSensitivity()->value !== $sensitivity) {
            throw new \RuntimeException('The device did not apply the line-in sensitivity.');
        }
    }
}
