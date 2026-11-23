<?php

namespace Tests\Feature\Api;

use App\Domain\Clients\ClientAdmin;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 1 of docs/architecture/unified-client-model.md: any client declares roles, capabilities and a free label. */
class UnifiedClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_plain_client_declares_the_player_role_and_a_label(): void
    {
        $this->postJson('/api/clients/register', [
            'hardware_id' => 'mac-1', 'label' => 'mac', 'roles' => ['player'],
            'capabilities' => ['player' => ['controls' => ['seek', 'volume_control'], 'formats' => ['audio/flac']]],
        ])->assertCreated()->assertJsonPath('status', 'approved');  // a player-only client is approved at once (step 2)

        $client = Client::first();
        $this->assertSame('client', $client->kind);
        $this->assertSame('mac', $client->label);
        $this->assertSame(['player'], $client->roles);
        $this->assertSame(['player'], $client->enabled_roles, 'an open role is on from the start');
        $this->assertSame(['player'], $client->activeRoles());
        $this->assertSame(['seek', 'volume_control'], $client->capabilities['player']['controls']);
    }

    public function test_a_label_can_be_any_short_word_but_not_anything(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'a', 'label' => 'raspberry-pi-4'])->assertCreated();
        $this->assertSame('raspberry-pi-4', Client::first()->label);

        foreach (['Mac Book', 'UPPER', str_repeat('a', 21), 'a/b', ''] as $bad) {
            $response = $this->postJson('/api/clients/register', ['hardware_id' => 'b', 'label' => $bad]);
            // The empty string is trimmed to null by the framework and so is allowed (no label).
            $bad === '' ? $response->assertCreated() : $response->assertStatus(422);
        }
    }

    public function test_a_plain_client_cannot_declare_any_gated_role(): void
    {
        foreach (['ripper', 'line-in', 'sync-target'] as $role) {
            $this->postJson('/api/clients/register', ['hardware_id' => 'x', 'roles' => ['player', $role]])
                ->assertStatus(422)->assertJsonPath('error', 'role_requires_node');
        }
        $this->assertSame(0, Client::count());
    }

    public function test_an_unknown_role_is_still_refused(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'x', 'roles' => ['shell']])->assertStatus(422);
    }

    public function test_a_node_is_unchanged_declared_roles_stay_off_until_approved(): void
    {
        $this->postJson('/api/clients/register', ['kind' => 'node', 'hardware_id' => 'pi-1', 'label' => 'pi', 'roles' => ['line-in', 'player']])->assertCreated();

        $node = Client::first();
        $this->assertSame('node', $node->kind);
        $this->assertSame('pi', $node->label);
        $this->assertSame(['line-in', 'player'], $node->roles);
        $this->assertNull($node->enabled_roles, 'nodes keep today\'s behaviour: the admin switches roles on');
    }

    public function test_re_registering_keeps_the_player_and_drops_a_role_no_longer_declared(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'roles' => ['player']])->assertCreated();
        Client::first()->update(['enabled_roles' => []]);

        $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'label' => 'mac', 'roles' => ['player']])->assertOk();
        $this->assertSame(['player'], Client::first()->enabled_roles);

        $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'roles' => []])->assertOk();
        $client = Client::first();
        $this->assertSame([], $client->roles);
        $this->assertSame([], $client->enabled_roles);
        $this->assertSame('mac', $client->label, 'a re-registration without a label keeps it');
    }

    public function test_a_plain_client_registering_without_roles_is_untouched(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'esp-1'])->assertCreated();

        $client = Client::first();
        $this->assertNull($client->roles);
        $this->assertNull($client->enabled_roles);
        $this->assertNull($client->label);
    }

    public function test_the_status_answer_carries_roles_and_label_for_a_plain_client(): void
    {
        $token = $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'label' => 'mac', 'roles' => ['player']])->json('registration_token');
        ClientAdmin::approve(Client::first(), ['name' => 'Studio Mac']);

        $this->getJson("/api/clients/status/{$token}")
            ->assertOk()->assertJsonPath('status', 'approved')
            ->assertJsonPath('roles', ['player'])->assertJsonPath('label', 'mac')
            ->assertJsonMissingPath('kind');
    }

    public function test_the_status_answer_of_a_client_without_roles_is_as_before(): void
    {
        $token = $this->postJson('/api/clients/register', ['hardware_id' => 'esp-1'])->json('registration_token');
        ClientAdmin::approve(Client::first());

        $this->getJson("/api/clients/status/{$token}")
            ->assertOk()->assertJsonMissingPath('roles')->assertJsonMissingPath('label');
    }

    public function test_approving_and_editing_keep_the_player_role_of_a_plain_client(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'roles' => ['player']])->assertCreated();

        $client = ClientAdmin::approve(Client::first(), ['roles' => []]);
        $this->assertSame(['player'], $client->enabled_roles);

        $client = ClientAdmin::update($client, ['roles' => []]);
        $this->assertSame(['player'], $client->fresh()->enabled_roles);
    }

    public function test_the_admin_api_shows_the_label(): void
    {
        $this->postJson('/api/clients/register', ['hardware_id' => 'mac-1', 'label' => 'mac', 'roles' => ['player']])->assertCreated();

        $this->assertSame('mac', ClientAdmin::toArray(Client::first())['label']);
    }
}
