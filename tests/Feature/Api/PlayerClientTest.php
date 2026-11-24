<?php

namespace Tests\Feature\Api;

use App\Domain\Clients\ClientAdmin;
use App\Domain\Players\PlayerClients;
use App\Integrations\ReMoment\PlayerDevice;
use App\Models\Client;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 2 of docs/architecture/unified-client-model.md: the `player` role makes a device and the api_token works on the player routes. */
class PlayerClientTest extends TestCase
{
    use RefreshDatabase;

    private function register(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/clients/register', array_merge([
            'hardware_id' => 'mac-uuid-1', 'name' => 'Studio Mac', 'label' => 'mac', 'roles' => ['player'],
            'capabilities' => ['player' => ['controls' => ['seek', 'volume_control', 'bogus'], 'formats' => ['audio/flac', 'audio/mpeg'], 'profile' => 'mp3-lo']],
        ], $extra));
    }

    public function test_registering_with_the_player_role_answers_with_a_token_and_a_device(): void
    {
        $response = $this->register()->assertCreated()
            ->assertJsonPath('status', 'approved')
            ->assertJsonStructure(['api_token', 'device_id', 'command_topic', 'last_command_id', 'mqtt' => ['host', 'port', 'ws_port']]);

        $device = Device::findOrFail($response->json('device_id'));
        $this->assertSame('Studio Mac', $device->device_name);
        $this->assertSame('remoment/playercmd/'.$device->id, $response->json('command_topic'));
        $this->assertSame('mac', PlayerDevice::kind($device));
        $this->assertSame(['seek', 'volume_control'], PlayerDevice::capabilities($device), 'unknown controls are dropped');
        $this->assertSame(['audio/flac', 'audio/mpeg'], PlayerDevice::formats($device));
        $this->assertSame('mp3-lo', PlayerDevice::profile($device));
        $this->assertSame($device->id, PlayerClients::deviceFor(Client::first())->id);
    }

    public function test_the_api_token_works_on_the_player_routes(): void
    {
        $token = $this->register()->json('api_token');

        $this->putJson("/api/players/{$token}/state", ['state' => 'paused', 'volume' => 40, 'muted' => false])->assertOk();
        $this->getJson("/api/players/{$token}/commands?since=0")->assertOk()->assertJsonPath('commands', []);
        $this->getJson("/api/clients/{$token}/devices")->assertOk();
    }

    public function test_the_player_shows_in_the_players_list_with_its_label(): void
    {
        $this->register()->assertCreated();

        $this->getJson('/api/players')->assertOk()
            ->assertJsonPath('data.0.name', 'Studio Mac')->assertJsonPath('data.0.kind', 'mac');
    }

    public function test_registering_again_returns_the_same_client_and_device(): void
    {
        $first = $this->register()->assertCreated();
        ClientAdmin::update(Client::first(), ['name' => 'Living room Mac']);

        $second = $this->register(['name' => 'Something else', 'label' => 'laptop'])->assertOk();

        $this->assertSame(1, Client::count());
        $this->assertSame(1, Device::count());
        $this->assertSame($first->json('device_id'), $second->json('device_id'));
        $this->assertSame($first->json('api_token'), $second->json('api_token'));
        $device = Device::first();
        $this->assertSame('Living room Mac', $device->device_name, 'the admin\'s name for the client wins');
        $this->assertSame('laptop', PlayerDevice::kind($device), 'the label follows the latest registration');
    }

    public function test_with_auto_approval_off_the_admin_approves_and_the_device_appears(): void
    {
        config(['clients.auto_approve_players' => false]);

        $response = $this->register()->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertArrayNotHasKey('api_token', $response->json());
        $this->assertSame(0, Device::count());

        ClientAdmin::approve(Client::first());

        $this->assertSame(1, Device::count());
        $status = $this->getJson('/api/clients/status/'.$response->json('registration_token'))->assertOk();
        $status->assertJsonPath('status', 'approved')->assertJsonPath('roles', ['player'])
            ->assertJsonStructure(['api_token', 'device_id', 'command_topic']);
    }

    public function test_a_node_that_declares_player_gets_its_device_when_the_admin_approves_it(): void
    {
        $registered = $this->postJson('/api/clients/register', ['kind' => 'node', 'hardware_id' => 'mac-1', 'name' => 'Studio Mac', 'label' => 'mac', 'roles' => ['line-in', 'player']])
            ->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertSame(0, Device::count(), 'a node waits for the admin, also for its player');

        // The admin ticks only the gated role: approving the node already approves its player.
        $node = ClientAdmin::approve(Client::first(), ['roles' => ['line-in']]);
        $this->assertSame(['line-in', 'player'], $node->activeRoles());
        $this->assertSame(1, Device::count());
        $this->assertSame('mac', PlayerDevice::kind(Device::first()));

        $this->putJson('/api/players/'.$node->api_token.'/state', ['state' => 'stopped'])->assertOk();

        // The same node registering again (the app and its bundled node helper both do) gets its token and device.
        $again = $this->postJson('/api/clients/register', ['kind' => 'node', 'hardware_id' => 'mac-1', 'label' => 'mac', 'roles' => ['line-in', 'player']])->assertOk();
        $this->assertSame($node->api_token, $again->json('api_token'));
        $this->assertSame(Device::first()->id, $again->json('device_id'));
        $this->assertSame(1, Client::count());
    }

    public function test_a_node_without_the_player_role_gets_no_device(): void
    {
        $this->postJson('/api/clients/register', ['kind' => 'node', 'hardware_id' => 'pi-1', 'roles' => ['line-in']])->assertCreated();

        ClientAdmin::approve(Client::first(), ['roles' => ['line-in']]);

        $this->assertSame(0, Device::count());
    }

    public function test_a_gated_role_without_kind_node_is_still_refused(): void
    {
        $this->register(['roles' => ['player', 'line-in']])->assertStatus(422)->assertJsonPath('error', 'role_requires_node');
        $this->assertSame(0, Device::count());
    }

    public function test_a_client_without_the_player_role_has_no_player_token(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'esp-1'])->assertCreated();
        $esp = ClientAdmin::approve(Client::first());

        $this->putJson('/api/players/'.$esp->api_token.'/state', ['state' => 'stopped'])->assertNotFound();
        $this->assertSame(0, Device::count());
    }

    public function test_a_client_that_drops_the_player_role_loses_the_player_routes_but_keeps_the_device(): void
    {
        $token = $this->register()->json('api_token');

        $this->register(['roles' => []])->assertOk();

        $this->putJson("/api/players/{$token}/state", ['state' => 'stopped'])->assertNotFound();
        $this->assertSame(1, Device::count());
    }

    public function test_deleting_the_client_keeps_the_device_and_ends_the_token(): void
    {
        $token = $this->register()->json('api_token');

        ClientAdmin::delete(Client::first());

        $this->putJson("/api/players/{$token}/state", ['state' => 'stopped'])->assertNotFound();
        $this->assertSame(1, Device::count());
    }

    public function test_a_wrong_token_is_still_404_and_the_old_players_are_unchanged(): void
    {
        $this->putJson('/api/players/nope/state', ['state' => 'stopped'])->assertNotFound();

        $legacy = $this->postJson('/api/players/register', ['name' => 'Old browser', 'kind' => 'web'])->assertCreated();
        $this->putJson('/api/players/'.$legacy->json('player_token').'/state', ['state' => 'stopped'])->assertOk();
        $this->assertSame(['player_token', 'name', 'device_id', 'command_topic', 'last_command_id', 'mqtt'], array_keys($legacy->json()));
    }

    public function test_a_client_with_no_roles_is_untouched(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'esp-1', 'name' => 'Hall remote'])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonMissingPath('api_token');
        $this->assertSame('Hall remote', Client::first()->name);
        $this->assertSame(0, Device::count());
    }
}
