<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Settings > ReMoment Cloud: the page talks to the cloud agent's local door and nothing else. */
class CloudSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const AGENT = 'http://127.0.0.1:7790';

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard', 'cloud.agent_url' => self::AGENT]);
    }

    public function test_the_page_is_behind_the_admin_login(): void
    {
        $this->get('/settings/cloud')->assertRedirect();
        $this->post('/settings/cloud/pair', ['cloud' => 'https://c.example', 'code' => 'X'])->assertRedirect();
    }

    public function test_it_says_when_the_agent_is_not_running(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::AGENT.'/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);

        $this->get('/settings/cloud')->assertOk()->assertSee('The cloud agent is not running')->assertSee('--profile cloud');
        $this->get('/settings')->assertOk()->assertSee('Agent not running');
    }

    public function test_it_pairs_with_a_code_through_the_agent_with_the_control_header(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([
            self::AGENT.'/status' => Http::response(['paired' => false, 'connected' => false]),
            self::AGENT.'/pair' => Http::response(['paired' => true, 'connected' => false, 'cloud' => 'https://c.example']),
        ]);

        $this->get('/settings/cloud')->assertOk()->assertSee('Not connected')->assertSee('Pairing code');
        $this->post('/settings/cloud/pair', ['cloud' => 'https://c.example', 'code' => 'K7QF-29XM'])->assertRedirect()->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->url() === self::AGENT.'/pair'
            && $r->hasHeader('X-Remoment-Control', '1')
            && $r->isJson()
            && $r->data() === ['cloud' => 'https://c.example', 'code' => 'K7QF-29XM']);
    }

    public function test_a_refused_code_shows_the_reason(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::AGENT.'/pair' => Http::response(['error' => 'pairing refused (422): wrong, used or expired'], 422)]);

        $this->post('/settings/cloud/pair', ['cloud' => 'https://c.example', 'code' => 'NOPE'])
            ->assertRedirect()->assertSessionHasErrors(['code' => 'pairing refused (422): wrong, used or expired']);
    }

    public function test_it_validates_the_address_before_asking_the_agent(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake();

        $this->post('/settings/cloud/pair', ['cloud' => 'javascript:alert(1)', 'code' => 'X'])->assertSessionHasErrors('cloud');
        Http::assertNothingSent();
    }

    public function test_when_connected_it_lists_the_other_servers_and_can_disconnect(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([
            self::AGENT.'/status' => Http::response(['paired' => true, 'connected' => true, 'cloud' => 'https://c.example', 'remote_id' => '7']),
            self::AGENT.'/peers' => Http::response([['id' => 8, 'name' => 'Office']]),
            self::AGENT.'/unpair' => Http::response(['paired' => false, 'connected' => false]),
        ]);

        $this->get('/settings/cloud')->assertOk()->assertSee('Online')->assertSee('Office')->assertSee('https://c.example');
        $this->get('/settings')->assertSee('Connected');
        $this->post('/settings/cloud/unpair')->assertRedirect()->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->url() === self::AGENT.'/unpair' && $r->hasHeader('X-Remoment-Control', '1'));
    }

    public function test_the_control_profile_has_no_cloud_page(): void
    {
        config(['profile.current' => 'control']);
        $this->actingAs(User::factory()->create());

        $this->get('/settings/cloud')->assertRedirect('/not-in-profile/library');
    }

    public function test_the_api_tells_clients_the_cloud_state_and_other_servers(): void
    {
        Http::fake([
            self::AGENT.'/status' => Http::response(['paired' => true, 'connected' => true]),
            self::AGENT.'/peers' => Http::response([['id' => 7, 'name' => 'Living room']]),
        ]);

        $this->getJson('/api/cloud')->assertOk()->assertExactJson(['available' => true, 'paired' => true, 'connected' => true, 'servers' => [['id' => 7, 'name' => 'Living room']]]);

        Http::fake([self::AGENT.'/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('refused')]);
        $this->getJson('/api/cloud')->assertOk()->assertJson(['available' => false, 'connected' => false, 'servers' => []]);
    }
}
