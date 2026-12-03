<?php

namespace Tests\Feature;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Integrations\Common\UnsupportedOperationException;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools;
use App\Models\AdminToken;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAseConnector;
use Tests\Support\FakeAseMusicPlayerDriver;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/**
 * Default volume, regional settings, power timeouts and line-in sensitivity of an ASE speaker. Bodies are what a
 * BeoSound Moment (fw 2.2.29827) answered on 2026-12-03; the writes are the ones it accepted.
 */
class AseDeviceSettingsTest extends TestCase
{
    use RefreshDatabase;
    use SignsInAsAdmin;

    private function regional(string $language = 'nl_NL'): array
    {
        $choice = fn ($key, $value, $values) => [$key => $value, '_capabilities' => ['editable' => [$key], 'value' => [$key => $values]]];

        return ['profile' => ['regionalSettings' => [
            'dateTime' => ['dateTime' => '2026-12-03T23:01:38'],
            'dateTimeMode' => $choice('dateTimeMode', 'Automatic', ['Automatic', 'Manually']),
            'daylightSaving' => ['daylightSaving' => 'Automatic', 'inDaylightSaving' => false],
            'timeZone' => ['timeZone' => 'Automatic', 'inTimeZone' => 'UTC+01:00'],
            'country' => $choice('country', 'NL', ['DE', 'NL']),
            'region' => $choice('region', 'Automatic', ['Automatic']),
            'language' => $choice('language', $language, ['en_GB', 'nl_NL']),
        ]]];
    }

    private function power(int $idle = 30, int $play = 24): array
    {
        $t = fn ($key, $v, $max) => [$key => ['timeout' => $v, '_capabilities' => ['editable' => ['timeout'], 'range' => ['timeout' => [['min' => 0, 'max' => $max, 'step' => 1]]]]]];

        return ['profile' => ['powerManagement' => $t('idleTimeout', $idle, 60) + $t('playTimeout', $play, 24)]];
    }

    private function lineIn(string $value = 'medium'): array
    {
        return ['profile' => ['lineInSettings' => ['sensitivity' => $value, '_capabilities' => ['editable' => ['sensitivity'], 'value' => ['sensitivity' => ['high', 'medium', 'low', 'disabled']]]]]];
    }

    /** @return array{0: Device, 1: FakeAseConnector} */
    private function speaker(string $product = 'BeoSound Moment', bool $defaultWritable = false): array
    {
        $api = FakeAseMusicPlayerDriver::$connector = new FakeAseConnector;
        $api->seed('BeoDevice/regionalSettings', $this->regional());
        $api->seed('BeoDevice/powerManagement', $this->power());
        $api->seed('BeoDevice/lineInSettings', $this->lineIn());
        $api->seed('BeoZone/Zone/Sound/Volume/Speaker/DefaultLevel', ['defaultLevel' => 20] + ($defaultWritable ? ['_capabilities' => ['editable' => ['defaultLevel']]] : []));
        $api->seed('BeoZone/Zone/Sound/Volume/Speaker/Range', ['range' => ['minimum' => 20, 'maximum' => 50]]);

        $device = Device::factory()->create([
            'device_brand_name' => 'Bang & Olufsen', 'device_product_type' => $product, 'device_driver' => FakeAseMusicPlayerDriver::class, 'device_driver_name' => 'ASE',
        ]);
        DeviceCache::updateState($device->id, State::Standby);

        return [$device, $api];
    }

    public function test_the_settings_are_read(): void
    {
        [$device] = $this->speaker();
        $driver = $device->driver;

        $default = $driver->getDefaultVolume();
        $this->assertSame([20, 20, 50], [$default->range->value, $default->range->min, $default->range->max]);
        $this->assertFalse($default->writable, 'the Moment lists no capabilities on DefaultLevel');

        $regional = $driver->getRegionalSettings();
        $this->assertSame(['NL', ['DE', 'NL'], true], [$regional->country->value, $regional->country->options, $regional->country->writable]);
        $this->assertSame(['nl_NL', 'Automatic', 'UTC+01:00', false], [$regional->language->value, $regional->dateTimeMode->value, $regional->timeZoneOffset, $regional->inDaylightSaving]);

        $power = $driver->getPowerTimeouts();
        $this->assertSame([30, 60, 24, 24], [$power->idle->range->value, $power->idle->range->max, $power->play->range->value, $power->play->range->max]);

        $this->assertSame(['medium', ['high', 'medium', 'low', 'disabled']], [$driver->getLineInSensitivity()->value, $driver->getLineInSensitivity()->options]);
    }

    public function test_writes_wrap_the_value_twice_and_read_back(): void
    {
        [$device, $api] = $this->speaker();
        $api->onPut('BeoDevice/lineInSettings', fn ($body, $api) => $api->replace('BeoDevice/lineInSettings', $this->lineIn($body['lineInSettings']['sensitivity'])));
        $api->onPut('BeoDevice/powerManagement/idleTimeout', fn ($body, $api) => $api->replace('BeoDevice/powerManagement', $this->power($body['idleTimeout']['timeout'])));
        $api->onPut('BeoDevice/regionalSettings/language', fn ($body, $api) => $api->replace('BeoDevice/regionalSettings', $this->regional($body['language']['language'])));

        $device->driver->setLineInSensitivity('low');
        $device->driver->setPowerTimeouts(['idle' => 45]);
        $device->driver->setRegionalSettings(['language' => 'en_GB']);

        $this->assertSame([
            ['lineInSettings' => ['sensitivity' => 'low']],
            ['idleTimeout' => ['timeout' => 45]],
            ['language' => ['language' => 'en_GB']],
        ], $api->bodies);
    }

    public function test_values_the_device_would_ignore_are_refused_before_sending(): void
    {
        [$device, $api] = $this->speaker();

        foreach ([
            fn () => $device->driver->setLineInSensitivity('bogus'),
            fn () => $device->driver->setPowerTimeouts(['idle' => 99]),
            fn () => $device->driver->setPowerTimeouts(['play' => 25]),
            fn () => $device->driver->setRegionalSettings(['country' => 'XX']),
        ] as $call) {
            try {
                $call();
                $this->fail('expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $api->bodies);
    }

    public function test_a_device_that_does_not_apply_a_write_is_an_error(): void
    {
        [$device, $api] = $this->speaker();
        $api->ignoreWrites = true;

        $this->expectException(\RuntimeException::class);
        $device->driver->setLineInSensitivity('high');
    }

    public function test_default_volume_is_only_written_when_the_device_says_it_can(): void
    {
        [$device] = $this->speaker();
        try {
            $device->driver->setDefaultVolume(25);
            $this->fail('expected UnsupportedOperationException');
        } catch (UnsupportedOperationException) {
            $this->addToAssertionCount(1);
        }

        [$device, $api] = $this->speaker(defaultWritable: true);
        $api->onPut('BeoZone/Zone/Sound/Volume/Speaker/DefaultLevel', fn ($body, $api) => $api->replace('BeoZone/Zone/Sound/Volume/Speaker/DefaultLevel', ['defaultLevel' => $body['defaultLevel'], '_capabilities' => ['editable' => ['defaultLevel']]]));
        $device->driver->setDefaultVolume(25);
        $this->assertSame([['defaultLevel' => 25]], $api->bodies);

        $this->expectException(\InvalidArgumentException::class);
        $device->driver->setDefaultVolume(10);
    }

    public function test_another_model_does_not_have_them_until_switched_on(): void
    {
        [$essence] = $this->speaker('BeoSound Essence');

        $this->expectException(UnsupportedOperationException::class);
        $essence->driver->getLineInSensitivity();
    }

    public function test_rest_reads_are_open_and_writes_need_the_admin_token(): void
    {
        [$moment] = $this->speaker();
        $id = $moment->id;

        $this->assertContains('line_in_sensitivity', $this->getJson("/api/devices/{$id}")->json('data.capabilities'));
        $this->getJson("/api/devices/{$id}/regional-settings")->assertOk()->assertJsonPath('country.value', 'NL')->assertJsonPath('date_time_mode.options.1', 'Manually');
        $this->getJson("/api/devices/{$id}/power-timeouts")->assertOk()->assertJsonPath('idle.max', 60);
        $this->getJson("/api/devices/{$id}/default-volume")->assertOk()->assertJsonPath('writable', false);

        $this->assertNeedsAdminToken([
            ['PUT', "/api/devices/{$id}/default-volume", ['value' => 25]],
            ['PUT', "/api/devices/{$id}/regional-settings", ['language' => 'en_GB']],
            ['PUT', "/api/devices/{$id}/power-timeouts", ['idle' => 10]],
            ['PUT', "/api/devices/{$id}/line-in-sensitivity", ['sensitivity' => 'low']],
        ]);

        $this->withHeaders($this->adminHeaders());
        $this->putJson("/api/devices/{$id}/line-in-sensitivity", ['sensitivity' => 'bogus'])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->putJson("/api/devices/{$id}/default-volume", ['value' => 25])->assertStatus(422)->assertJsonPath('error', 'unsupported');
        $this->putJson("/api/devices/{$id}/power-timeouts", [])->assertStatus(200);

        [$essence] = $this->speaker('BeoSound Essence');
        $this->getJson("/api/devices/{$essence->id}/power-timeouts")->assertStatus(422)->assertJsonPath('error', 'unsupported');
    }

    public function test_the_mcp_settings_tool_reaches_them(): void
    {
        [$moment] = $this->speaker();
        User::factory()->create();
        [, $plain] = AdminToken::issue('test');
        request()->headers->set('Authorization', 'Bearer '.$plain);

        ReMomentServer::tool(Tools\DeviceSettings::class, ['device_id' => $moment->id, 'setting' => 'line-in-sensitivity'])->assertOk()->assertSee('"value":"medium"');
        ReMomentServer::tool(Tools\DeviceSettings::class, ['device_id' => $moment->id, 'setting' => 'line-in-sensitivity', 'values' => ['sensitivity' => 'bogus']])->assertHasErrors();
    }
}
