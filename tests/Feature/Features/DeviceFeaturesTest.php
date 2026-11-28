<?php

namespace Tests\Feature\Features;

use App\Domain\Features\ContractMap;
use App\Domain\Features\FeatureCatalogue;
use App\Domain\Features\FeatureDescriptor;
use App\Domain\Features\FeatureTransport;
use App\Domain\Features\Introspectors\AseIntrospector;
use App\Domain\Features\Introspectors\UpnpIntrospector;
use App\Domain\Features\Transports;
use App\Models\AdminToken;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePlayerDriver;
use Tests\TestCase;

class DeviceFeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakePlayerDriver::reset();
    }

    protected function tearDown(): void
    {
        Transports::swap('ase', null);
        Transports::swap('upnp_soap', null);
        Transports::swap('http_json', null);
        FakePlayerDriver::reset();
        parent::tearDown();
    }

    /** What ApiMapper::map() returns for a Bluetooth and a sound resource (shape of docs/architecture/ase-api-map.md). */
    private function aseMap(): array
    {
        return ['endpoints' => [
            'BeoDevice/bluetoothSettings/deviceSettings' => [
                'status' => 200,
                'body' => ['deviceSettings' => ['deviceName' => 'Kitchen', 'bluetoothOn' => true, 'discoverabilityMode' => 'notDiscoverable', 'alwaysOpen' => false, 'reconnectMode' => 'manual', '_capabilities' => []]],
                'editable' => ['deviceSettings.discoverabilityMode', 'deviceSettings.alwaysOpen', 'deviceSettings.reconnectMode'],
                'values' => ['deviceSettings.discoverabilityMode' => ['notDiscoverable', 'discoverable'], 'deviceSettings.reconnectMode' => ['manual', 'automatic', 'disabled']],
            ],
            'BeoZone/Zone/Sound/Adjustment' => [
                'status' => 200,
                'body' => ['adjustment' => ['bass' => 2, 'treble' => 0, 'loudness' => true]],
                'editable' => ['adjustment.bass', 'adjustment.treble', 'adjustment.loudness'],
                'ranges' => ['adjustment.bass' => [['min' => -10, 'max' => 10, 'step' => 1]]],
            ],
            'BeoDevice/credentials' => ['status' => 200, 'body' => null, 'redacted' => true],
        ]];
    }

    public function test_the_ase_introspector_turns_a_self_describing_api_into_features(): void
    {
        $byKey = collect(AseIntrospector::fromMap($this->aseMap()))->keyBy('key');

        $mode = $byKey['ase.BeoDevice.bluetoothSettings.deviceSettings.discoverabilityMode'];
        $this->assertSame('select', $mode->kind);
        $this->assertSame(['notDiscoverable', 'discoverable'], $mode->params['value']['options']);
        $this->assertTrue($mode->writable);
        $this->assertSame('toggle', $byKey['ase.BeoDevice.bluetoothSettings.deviceSettings.alwaysOpen']->kind);
        $this->assertSame('readonly', $byKey['ase.BeoDevice.bluetoothSettings.deviceSettings.bluetoothOn']->kind);
        $this->assertFalse($byKey['ase.BeoDevice.bluetoothSettings.deviceSettings.bluetoothOn']->writable);

        $bass = $byKey['ase.BeoZone.Zone.Sound.Adjustment.bass'];
        $this->assertSame('number', $bass->kind);
        $this->assertSame([-10, 10, 1], [$bass->params['value']['min'], $bass->params['value']['max'], $bass->params['value']['step']]);
        $this->assertSame('Sound', $bass->group);
        $this->assertSame('untested', $bass->verified);
        $this->assertSame('changes_state', $bass->risk);
        $this->assertFalse($byKey->has('ase.BeoDevice.credentials.x'));
    }

    public function test_the_upnp_introspector_reads_actions_arguments_and_ranges_and_skips_what_contracts_cover(): void
    {
        $scpd = <<<'XML'
<scpd xmlns="urn:schemas-upnp-org:service-1-0"><actionList>
<action><name>SetLEDState</name><argumentList><argument><name>DesiredLEDState</name><direction>in</direction><relatedStateVariable>LEDState</relatedStateVariable></argument></argumentList></action>
<action><name>GetLEDState</name><argumentList><argument><name>CurrentLEDState</name><direction>out</direction><relatedStateVariable>LEDState</relatedStateVariable></argument></argumentList></action>
<action><name>SetBass</name><argumentList><argument><name>InstanceID</name><direction>in</direction><relatedStateVariable>InstanceID</relatedStateVariable></argument><argument><name>DesiredBass</name><direction>in</direction><relatedStateVariable>Bass</relatedStateVariable></argument></argumentList></action>
<action><name>SetVolume</name></action>
</actionList><serviceStateTable>
<stateVariable><name>LEDState</name><dataType>string</dataType><allowedValueList><allowedValue>On</allowedValue><allowedValue>Off</allowedValue></allowedValueList></stateVariable>
<stateVariable><name>InstanceID</name><dataType>ui4</dataType></stateVariable>
<stateVariable><name>Bass</name><dataType>i2</dataType><allowedValueRange><minimum>-10</minimum><maximum>10</maximum><step>1</step></allowedValueRange></stateVariable>
</serviceStateTable></scpd>
XML;

        $byKey = collect(UpnpIntrospector::fromScpd('urn:schemas-upnp-org:service:RenderingControl:1', 'http://10.0.0.10:1400/RC/Control', $scpd))->keyBy('key');

        $this->assertSame(['upnp.RenderingControl.SetLEDState', 'upnp.RenderingControl.GetLEDState', 'upnp.RenderingControl.SetBass'], $byKey->keys()->all(), 'SetVolume is a contract operation');
        $this->assertSame(['On', 'Off'], $byKey['upnp.RenderingControl.SetLEDState']->params['DesiredLEDState']['options']);
        $this->assertSame('readonly', $byKey['upnp.RenderingControl.GetLEDState']->kind);
        $this->assertSame('safe', $byKey['upnp.RenderingControl.GetLEDState']->risk);
        $bass = $byKey['upnp.RenderingControl.SetBass']->params;
        $this->assertSame(['type' => 'integer', 'min' => '-10', 'max' => '10', 'step' => '1'], array_intersect_key($bass['DesiredBass'], array_flip(['type', 'min', 'max', 'step'])));
        $this->assertSame('0', $bass['InstanceID']['default']);
        $this->assertEmpty(UpnpIntrospector::fromScpd('urn:schemas-upnp-org:service:AVTransport:1', 'x', $scpd));
    }

    public function test_every_contract_has_an_entry_in_the_map(): void
    {
        $this->assertSame([], ContractMap::missing(), 'a new driver contract needs operations in ContractMap, or a place in NO_FEATURES');
    }

    public function test_the_catalogue_lists_contract_operations_with_support_and_native_ones_from_a_scan(): void
    {
        $device = Device::factory()->create();

        $rows = collect(FeatureCatalogue::for($device))->keyBy(fn ($r) => $r['feature']->key);
        $this->assertTrue($rows['std.play']['supported']);
        $this->assertFalse($rows['std.bluetooth_discoverable']['supported']);
        $this->assertStringContainsString('does not implement', $rows['std.bluetooth_discoverable']['reason']);

        \Illuminate\Support\Facades\Cache::forever("features:introspected:{$device->id}", array_map(fn ($f) => $f->toArray(true), AseIntrospector::fromMap($this->aseMap())));
        $this->assertContains('ase.BeoZone.Zone.Sound.Adjustment.bass', collect(FeatureCatalogue::for($device))->pluck('feature.key')->all());
    }

    public function test_the_list_and_the_page_show_only_what_the_device_has(): void
    {
        $device = Device::factory()->create();

        $keys = collect($this->getJson("/api/devices/{$device->id}/features")->assertOk()->json('data'))->pluck('key');
        $this->assertContains('std.play', $keys);
        $this->assertNotContains('std.bluetooth_discoverable', $keys);
        $all = collect($this->getJson("/api/devices/{$device->id}/features?include_unsupported=1")->json('data'))->pluck('key');
        $this->assertContains('std.bluetooth_discoverable', $all);
    }

    public function test_the_deny_list_marks_dangerous_and_hides_secrets(): void
    {
        $device = Device::factory()->create();
        $map = ['endpoints' => ['BeoDevice/networkSettings/wired' => ['status' => 200, 'body' => ['wired' => ['dhcp' => true, 'apiToken' => 'x']], 'editable' => ['wired.dhcp', 'wired.apiToken']]]];
        \Illuminate\Support\Facades\Cache::forever("features:introspected:{$device->id}", array_map(fn ($f) => $f->toArray(true), AseIntrospector::fromMap($map)));

        $rows = collect(FeatureCatalogue::for($device))->keyBy(fn ($r) => $r['feature']->key);
        $this->assertSame('dangerous', $rows['ase.BeoDevice.networkSettings.wired.dhcp']['feature']->risk);
        $this->assertArrayNotHasKey('ase.BeoDevice.networkSettings.wired.apiToken', $rows->all());
    }

    public function test_the_api_lists_reads_and_invokes_with_a_fake_transport(): void
    {
        $device = Device::factory()->create();
        \Illuminate\Support\Facades\Cache::forever("features:introspected:{$device->id}", array_map(fn ($f) => $f->toArray(true), AseIntrospector::fromMap($this->aseMap())));
        $calls = [];
        Transports::swap('ase', new class($calls) implements FeatureTransport
        {
            public function __construct(public array &$calls) {}

            public function read(Device $device, FeatureDescriptor $feature): mixed
            {
                return 2;
            }

            public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
            {
                $this->calls[] = [$feature->key, $params];

                return $params['value'];
            }
        });

        $key = 'ase.BeoZone.Zone.Sound.Adjustment.bass';
        $list = $this->getJson("/api/devices/{$device->id}/features")->assertOk()->assertJsonPath('scanned', true)->json('data');
        $this->assertContains($key, array_column($list, 'key'));
        $this->assertArrayNotHasKey('spec', collect($list)->firstWhere('key', $key), 'the transport spec is for admins');

        $this->getJson("/api/devices/{$device->id}/features/{$key}/value")->assertOk()->assertJsonPath('value', 2);
        $this->postJson("/api/devices/{$device->id}/features/{$key}", ['params' => ['value' => 4]])->assertOk()->assertJsonPath('value', 4);
        $this->assertSame([[$key, ['value' => 4]]], $calls);

        $this->postJson("/api/devices/{$device->id}/features/{$key}", ['params' => ['value' => 99]])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->postJson("/api/devices/{$device->id}/features/{$key}", ['params' => ['value' => 1, 'extra' => 1]])->assertStatus(422);
        $this->postJson("/api/devices/{$device->id}/features/{$key}", [])->assertStatus(422);
        $this->getJson("/api/devices/{$device->id}/features/nope")->assertNotFound();
    }

    public function test_a_contract_operation_goes_through_the_rest_api(): void
    {
        $device = Device::factory()->inState(\App\Domain\Device\State::Playing)->create();

        $this->postJson("/api/devices/{$device->id}/features/std.pause")->assertOk()->assertJsonPath('status', 'ok');
        $this->assertNotEmpty(FakePlayerDriver::$calls);
        $this->postJson("/api/devices/{$device->id}/features/std.bluetooth_discoverable", ['params' => ['value' => true]])->assertStatus(422)->assertJsonPath('error', 'unsupported');
    }

    public function test_dangerous_features_need_the_admin_token(): void
    {
        $device = Device::factory()->create();
        $map = ['endpoints' => ['BeoDevice/networkSettings/wired' => ['status' => 200, 'body' => ['wired' => ['dhcp' => true]], 'editable' => ['wired.dhcp']]]];
        \Illuminate\Support\Facades\Cache::forever("features:introspected:{$device->id}", array_map(fn ($f) => $f->toArray(true), AseIntrospector::fromMap($map)));
        Transports::swap('ase', new class implements FeatureTransport
        {
            public function read(Device $device, FeatureDescriptor $feature): mixed
            {
                return true;
            }

            public function invoke(Device $device, FeatureDescriptor $feature, array $params): mixed
            {
                return $params['value'];
            }
        });
        $key = 'ase.BeoDevice.networkSettings.wired.dhcp';

        $this->postJson("/api/devices/{$device->id}/features/{$key}", ['params' => ['value' => false]])->assertStatus(403)->assertJsonPath('error', 'forbidden');

        User::factory()->create();
        [, $token] = AdminToken::issue('t');
        $this->withToken($token)->postJson("/api/devices/{$device->id}/features/{$key}", ['params' => ['value' => false]])->assertOk();
        $this->assertSame('dangerous', \App\Models\DeviceEvent::where('kind', 'command')->first()->data['source'] === 'feature' ? 'dangerous' : '');
    }

    public function test_custom_features_overrides_and_the_manifest(): void
    {
        $device = Device::factory()->create(['device_driver' => 'App\\Integrations\\Wiim\\MusicPlayerDriver']);
        User::factory()->create();
        [, $token] = AdminToken::issue('t');
        $auth = ['Authorization' => 'Bearer '.$token];

        // The WiiM manifest is there without any scan.
        $this->assertContains('wiim.status.firmware', collect(FeatureCatalogue::for($device))->pluck('feature.key')->all());

        $this->postJson("/api/admin/devices/{$device->id}/features/custom", ['label' => 'Status page', 'kind' => 'readonly', 'read' => ['path' => '/status.json', 'pointer' => '/temp']], $auth)
            ->assertCreated()->assertJsonPath('data.key', 'custom.status_page')->assertJsonPath('data.source', 'custom');
        $this->postJson("/api/admin/devices/{$device->id}/features/custom", ['label' => 'Evil', 'kind' => 'readonly', 'read' => ['path' => 'http://elsewhere/x']], $auth)->assertStatus(422);

        Http::fake(['*' => Http::response(['temp' => 41])]);
        $this->getJson("/api/devices/{$device->id}/features/custom.status_page/value")->assertOk()->assertJsonPath('value', 41);

        $this->putJson("/api/admin/devices/{$device->id}/features/override/custom.status_page", ['label' => 'Temperature', 'pinned' => true, 'household_verified' => true], $auth)->assertOk();
        $row = collect($this->getJson("/api/devices/{$device->id}/features")->json('data'))->firstWhere('key', 'custom.status_page');
        $this->assertSame(['Temperature', true, 'household'], [$row['label'], $row['pinned'], $row['verified']]);

        $this->putJson("/api/admin/devices/{$device->id}/features/override/custom.status_page", ['hidden' => true], $auth)->assertOk();
        $this->assertNotContains('custom.status_page', array_column($this->getJson("/api/devices/{$device->id}/features")->json('data'), 'key'));

        $this->deleteJson("/api/admin/devices/{$device->id}/features/custom/custom.status_page", [], $auth)->assertOk();
    }

    public function test_the_console_is_get_only_and_stays_on_the_device(): void
    {
        $device = Device::factory()->create(['ip_address' => '10.0.0.77']);
        User::factory()->create();
        [, $token] = AdminToken::issue('t');
        $auth = ['Authorization' => 'Bearer '.$token];
        Http::fake(['*' => Http::response(['name' => 'x', 'apiToken' => 'secret'])]);

        $this->postJson("/api/admin/devices/{$device->id}/console", ['path' => '/info', 'port' => 80], $auth)->assertOk()
            ->assertJsonPath('data.status', 200)->assertJsonPath('data.json.apiToken', '[redacted]');
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_starts_with($r->url(), 'http://10.0.0.77') && str_ends_with($r->url(), '/info'));

        foreach (['http://evil/x', '//evil/x', 'info', '/a b'] as $bad) {
            $this->postJson("/api/admin/devices/{$device->id}/console", ['path' => $bad], $auth)->assertStatus(422);
        }
        $this->postJson("/api/admin/devices/{$device->id}/console", ['path' => '/x', 'port' => 22], $auth)->assertStatus(422);
        $this->postJson("/api/devices/{$device->id}/features/scan")->assertNotFound();
        $this->postJson("/api/admin/devices/{$device->id}/console", ['path' => '/x'])->assertUnauthorized();
    }

    public function test_parameters_are_validated_against_the_descriptor(): void
    {
        $feature = new FeatureDescriptor('x', 'X', 'G', 'action', params: [
            'n' => ['type' => 'integer', 'min' => 1, 'max' => 5, 'required' => true], 'e' => ['type' => 'enum', 'options' => ['a', 'b']], 'b' => ['type' => 'boolean', 'default' => false],
        ], writable: true);

        $this->assertSame(['n' => 3, 'e' => 'a', 'b' => false], \App\Domain\Features\FeatureRunner::validate($feature, ['n' => '3', 'e' => 'a']));
        foreach ([['n' => 0], ['n' => 1.5], ['n' => 2, 'e' => 'z'], []] as $bad) {
            try {
                \App\Domain\Features\FeatureRunner::validate($feature, $bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (\App\Domain\Features\FeatureException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }
}
