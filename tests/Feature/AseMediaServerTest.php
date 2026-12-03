<?php

namespace Tests\Feature;

use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Domain\DlnaServer\DlnaServerSettings;
use App\Integrations\Common\UnsupportedOperationException;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools;
use App\Models\AdminToken;
use App\Models\Device;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAseConnector;
use Tests\Support\FakeAseMusicPlayerDriver;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/**
 * Which DLNA server a BeoSound Moment harvests. The bodies are what a Moment (fw 2.2.29827) answered on 2026-12-03,
 * the writes the ones it accepted (docs/architecture/ase-moment-features.md).
 */
class AseMediaServerTest extends TestCase
{
    use RefreshDatabase;
    use SignsInAsAdmin;

    private const REMOMENT = 'uuid:8747878b-ab23-42b0-9d1b-3f7c6eea415b';

    private const JELLYFIN = 'uuid:9ebf9e7e-806a-4725-8c64-e1de4f692f4e';

    private function settings(bool $remomentSelected = true, string $status = 'harvestDone'): array
    {
        $jellyfin = [
            'id' => 'uuid%3a9ebf9e7e-806a-4725-8c64-e1de4f692f4e', 'udn' => self::JELLYFIN, 'friendlyName' => 'jellyfin', 'selected' => !$remomentSelected,
            'status' => $remomentSelected ? 'available' : $status, 'action' => 'none',
            '_capabilities' => ['editable' => $remomentSelected ? ['selected'] : ['selected', 'action'], 'value' => ['action' => ['none', 'harvest', 'reset']]],
            '_links' => ['/relation/modify' => ['href' => './uuid%3a9ebf9e7e-806a-4725-8c64-e1de4f692f4e']],
        ];
        if ($remomentSelected) {
            unset($jellyfin['_capabilities']['value']);
        }
        $remoment = [
            'id' => 'uuid%3a8747878b-ab23-42b0-9d1b-3f7c6eea415b', 'udn' => self::REMOMENT, 'friendlyName' => 'ReMoment', 'ip' => '192.168.1.242', 'selected' => $remomentSelected,
            'status' => $remomentSelected ? $status : 'available', 'action' => 'none',
            '_capabilities' => ['editable' => ['selected', 'action'], 'value' => ['action' => ['none', 'harvest', 'reset']]],
            '_links' => ['/relation/modify' => ['href' => './uuid%3a8747878b-ab23-42b0-9d1b-3f7c6eea415b']],
        ];
        if (!$remomentSelected) {
            $remoment['_capabilities'] = ['editable' => ['selected']];
        }

        return ['profile' => ['name' => 'dlnaSettingsProfile', 'expertMode' => true, 'browseForArtistImages' => true, 'dlnaSettings' => ['server' => [$jellyfin, $remoment]]]];
    }

    /** @return array{0: Device, 1: FakeAseConnector} */
    private function moment(string $product = 'BeoSound Moment', array $settings = []): array
    {
        $api = FakeAseMusicPlayerDriver::$connector = new FakeAseConnector;
        $api->seed('BeoDevice/dlnaSettings', $settings ?: $this->settings());
        Setting::set(DlnaServerSettings::UDN, self::REMOMENT);

        $device = Device::factory()->create([
            'device_brand_name' => 'Bang & Olufsen', 'device_product_type' => $product, 'device_driver' => FakeAseMusicPlayerDriver::class, 'device_driver_name' => 'ASE',
        ]);
        DeviceCache::updateState($device->id, State::Standby);

        return [$device, $api];
    }

    public function test_the_servers_are_read_and_our_own_is_recognised(): void
    {
        [$device] = $this->moment();

        $state = $device->driver->getMediaServers();

        $this->assertTrue($state->expertMode);
        $this->assertSame(['jellyfin', 'ReMoment'], array_map(fn ($s) => $s->name, $state->servers));
        $remoment = $state->find('8747878b-ab23-42b0-9d1b-3f7c6eea415b');
        $this->assertTrue($remoment->selected && $remoment->thisServer && $remoment->canHarvest && !$remoment->scanning);
        $this->assertSame('harvestDone', $remoment->status);
        $jellyfin = $state->find('9EBF9E7E-806a-4725-8c64-e1de4f692f4e');
        $this->assertFalse($jellyfin->selected || $jellyfin->thisServer || $jellyfin->canHarvest, 'only the selected server offers a harvest');
        $this->assertArrayNotHasKey('path', $remoment->toArray());
    }

    public function test_a_scan_in_progress_is_reported(): void
    {
        [$device] = $this->moment(settings: $this->settings(false, 'harvestFullScanInProgress'));

        $jellyfin = $device->driver->getMediaServers()->find('9ebf9e7e-806a-4725-8c64-e1de4f692f4e');

        $this->assertTrue($jellyfin->selected && $jellyfin->scanning);
    }

    public function test_selecting_a_server_puts_the_selected_body_on_its_own_link_and_reads_back(): void
    {
        [$device, $api] = $this->moment();
        $api->onPut('BeoDevice/dlnaSettings/uuid%3a9ebf9e7e-806a-4725-8c64-e1de4f692f4e', fn ($body, FakeAseConnector $api) => $api->replace('BeoDevice/dlnaSettings', $this->settings(false, 'harvestFullScanInProgress')));

        $device->driver->selectMediaServer('9ebf9e7e-806a-4725-8c64-e1de4f692f4e');

        $this->assertSame(['PUT BeoDevice/dlnaSettings/uuid%3a9ebf9e7e-806a-4725-8c64-e1de4f692f4e'], array_values(array_filter($api->requests, fn ($r) => !str_starts_with($r, 'GET'))));
        $this->assertSame([['dlnaSettings' => ['selected' => true]]], $api->bodies);
    }

    public function test_selecting_the_selected_one_writes_nothing_and_an_unknown_id_is_refused(): void
    {
        [$device, $api] = $this->moment();

        $device->driver->selectMediaServer('8747878b-ab23-42b0-9d1b-3f7c6eea415b');
        $this->assertSame([], $api->bodies);

        $this->expectException(\InvalidArgumentException::class);
        $device->driver->selectMediaServer('nope');
    }

    public function test_a_speaker_that_does_not_switch_is_an_error(): void
    {
        [$device, $api] = $this->moment();
        $api->ignoreWrites = true;

        $this->expectException(\RuntimeException::class);
        $device->driver->selectMediaServer('9ebf9e7e-806a-4725-8c64-e1de4f692f4e');
    }

    public function test_harvest_goes_to_the_selected_server_only(): void
    {
        [$device, $api] = $this->moment();

        $device->driver->harvestMediaServer('8747878b-ab23-42b0-9d1b-3f7c6eea415b');
        $this->assertSame([['dlnaSettings' => ['action' => 'harvest']]], $api->bodies);

        $this->expectException(UnsupportedOperationException::class);
        $device->driver->harvestMediaServer('9ebf9e7e-806a-4725-8c64-e1de4f692f4e');
    }

    public function test_other_models_do_not_have_it_until_it_is_switched_on(): void
    {
        [$essence] = $this->moment('BeoSound Essence');

        $this->expectException(UnsupportedOperationException::class);
        $essence->driver->getMediaServers();
    }

    public function test_the_rest_routes_need_the_admin_token_and_the_capability(): void
    {
        [$moment] = $this->moment();
        $this->assertNeedsAdminToken([
            ['GET', "/api/devices/{$moment->id}/media-servers"],
            ['PUT', "/api/devices/{$moment->id}/media-servers/9ebf9e7e-806a-4725-8c64-e1de4f692f4e"],
            ['POST', "/api/devices/{$moment->id}/media-servers/8747878b-ab23-42b0-9d1b-3f7c6eea415b/harvest"],
        ]);

        $this->withHeaders($this->adminHeaders());
        $this->assertContains('device_media_server', $this->getJson("/api/devices/{$moment->id}")->json('data.capabilities'));

        $this->getJson("/api/devices/{$moment->id}/media-servers")->assertOk()
            ->assertJsonPath('servers.1.name', 'ReMoment')->assertJsonPath('servers.1.this_server', true)->assertJsonPath('servers.1.selected', true)->assertJsonPath('expert_mode', true);

        $this->putJson("/api/devices/{$moment->id}/media-servers/9ebf9e7e-806a-4725-8c64-e1de4f692f4e", ['selected' => false])->assertStatus(422);
        $this->putJson("/api/devices/{$moment->id}/media-servers/nope", ['selected' => true])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->postJson("/api/devices/{$moment->id}/media-servers/9ebf9e7e-806a-4725-8c64-e1de4f692f4e/harvest")->assertStatus(422)->assertJsonPath('error', 'unsupported');
        $this->postJson("/api/devices/{$moment->id}/media-servers/8747878b-ab23-42b0-9d1b-3f7c6eea415b/harvest")->assertOk();

        [$essence] = $this->moment('BeoSound Essence');
        $this->assertNotContains('device_media_server', $this->getJson("/api/devices/{$essence->id}")->json('data.capabilities'));
        $this->getJson("/api/devices/{$essence->id}/media-servers")->assertStatus(422)->assertJsonPath('error', 'unsupported');
    }

    public function test_the_mcp_tool_is_admin_only_and_goes_through_the_api(): void
    {
        [$moment, $api] = $this->moment();

        ReMomentServer::tool(Tools\DeviceMediaServer::class, ['device_id' => $moment->id])->assertNotRegistered();

        User::factory()->create();
        [, $plain] = AdminToken::issue('test');
        request()->headers->set('Authorization', 'Bearer '.$plain);

        ReMomentServer::tool(Tools\DeviceMediaServer::class, ['device_id' => $moment->id])->assertOk()->assertSee('"this_server":true');
        ReMomentServer::tool(Tools\DeviceMediaServer::class, ['device_id' => $moment->id, 'action' => 'select'])->assertHasErrors();
        ReMomentServer::tool(Tools\DeviceMediaServer::class, ['device_id' => $moment->id, 'action' => 'harvest', 'server' => '8747878b-ab23-42b0-9d1b-3f7c6eea415b'])->assertOk();
        $this->assertSame([['dlnaSettings' => ['action' => 'harvest']]], $api->bodies);
    }
}
