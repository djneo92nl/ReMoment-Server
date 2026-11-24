<?php

namespace Tests\Feature;

use App\Domain\Device\State;
use App\Domain\Players\PlayerClients;
use App\Livewire\NodePanel;
use App\Models\Client;
use App\Models\Device;
use App\Models\DeviceMeta;
use App\Models\NodeJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\FakeStreamDriver;
use Tests\TestCase;

/** The node panel of the device page: a node's player device shows the node, its CD ripper and its line-in. */
class NodePanelTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> what the fake Icecast reports */
    private array $live = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::fake(['icecast.test:8000/status-json.xsl' => fn () => Http::response(['icestats' => $this->live])]);
        config(['radio_relay.icecast.port' => 8123, 'radio_relay.icecast.internal_url' => 'http://icecast.test:8000', 'app.stream_url' => 'http://192.168.1.48:8080']);
    }

    /** A node (a Mac running the app) with its player device, as the unified client model makes them. */
    private function mac(array $roles = ['player'], array $enabled = ['player'], array $extra = []): array
    {
        $node = Client::create($extra + [
            'name' => 'Studio Mac', 'kind' => 'node', 'label' => 'mac', 'status' => 'approved', 'hardware_id' => 'mac-'.uniqid(),
            'registration_token' => Client::generateToken(), 'api_token' => Client::generateToken(), 'roles' => $roles, 'enabled_roles' => $enabled,
            'last_seen_at' => now(), 'node_status' => ['roles' => [], 'uptime_seconds' => 3700, 'disk_free_bytes' => 120 * 1073741824],
            'capabilities' => ['line-in' => ['inputs' => [['id' => 'Built-in Microphone', 'label' => 'Built-in Microphone']]], 'ripper' => ['drive' => 'auto', 'engine' => 'cyanrip']],
        ]);
        $device = PlayerClients::provision($node);

        return [$node, $device];
    }

    private function speaker(string $name = 'Kitchen'): Device
    {
        return Device::factory()->driver(FakeStreamDriver::class)->inState(State::Standby)->create(['device_name' => $name]);
    }

    private function admin(): void
    {
        $this->actingAs(User::factory()->create());
    }

    public function test_a_device_that_is_no_nodes_player_shows_nothing(): void
    {
        $device = $this->speaker();

        Livewire::test(NodePanel::class, ['device' => $device])->assertDontSee('data-test="node-panel"', false);
    }

    public function test_a_legacy_player_without_a_client_shows_nothing(): void
    {
        $device = \App\Integrations\ReMoment\PlayerDevice::create('Old browser');

        Livewire::test(NodePanel::class, ['device' => $device])->assertDontSee('data-test="node-panel"', false);
        $this->assertNull(PlayerClients::clientFor($device));
    }

    public function test_the_panel_shows_the_node_its_state_and_its_roles(): void
    {
        [, $device] = $this->mac(['ripper', 'line-in', 'player'], ['player']);

        Livewire::test(NodePanel::class, ['device' => $device])
            ->assertSee('data-test="node-panel"', false)
            ->assertSee('Studio Mac')->assertSee('mac')
            ->assertSeeHtml('data-test="node-online"')
            ->assertSee('Player')->assertSee('Line-in (off)')->assertSee('CD ripper (off)')
            ->assertSee('up 1h 1m')->assertSee('120 GB free');
    }

    public function test_an_offline_node_says_so(): void
    {
        [, $device] = $this->mac(extra: ['last_seen_at' => now()->subMinutes(10)]);

        Livewire::test(NodePanel::class, ['device' => $device])->assertSeeHtml('data-test="node-offline"');
    }

    public function test_the_line_in_lists_the_other_devices_that_can_play_a_stream_and_never_the_node_itself(): void
    {
        [$node, $device] = $this->mac(['line-in', 'player'], ['line-in', 'player']);
        $kitchen = $this->speaker('Kitchen');
        $this->live = ["linein-{$node->id}.mp3" => []];

        $html = Livewire::test(NodePanel::class, ['device' => $device])
            ->assertSeeHtml('data-test="node-line-in"')->assertSee('Built-in Microphone')
            ->assertSeeHtml('data-test="line-in-target"')->assertSee('Kitchen')->html();

        $this->assertStringNotContainsString('>Studio Mac</option>', $html, 'playing the Mac\'s microphone on the Mac would feed back');
    }

    public function test_a_live_line_in_shows_its_listeners_and_where_it_plays(): void
    {
        [$node, $device] = $this->mac(['line-in', 'player'], ['line-in', 'player']);
        $kitchen = $this->speaker('Kitchen');
        $mount = "linein-{$node->id}.mp3";
        $this->live = ['source' => ['listenurl' => "http://x:8123/{$mount}", 'listeners' => 2]];
        \App\Domain\LineIn\LineIns::addTarget($node, $kitchen->id);

        Livewire::test(NodePanel::class, ['device' => $device])
            ->assertSeeHtml('data-test="line-in-live"')->assertSee('2 listeners')
            ->assertSee('Playing on Kitchen');
    }

    public function test_a_line_in_that_is_off_or_a_node_without_it_shows_no_line_in(): void
    {
        [, $device] = $this->mac(['line-in', 'player'], ['player']);

        Livewire::test(NodePanel::class, ['device' => $device])->assertDontSeeHtml('data-test="node-line-in"');
    }

    public function test_the_line_in_error_the_node_reports_is_shown(): void
    {
        [, $device] = $this->mac(['line-in', 'player'], ['line-in', 'player'], ['node_status' => ['roles' => ['line-in' => ['state' => 'error', 'detail' => 'Microphone access denied']]]]);

        Livewire::test(NodePanel::class, ['device' => $device])->assertSee('Microphone access denied');
    }

    public function test_stopping_the_line_in_needs_the_admin_and_asks_the_node_to_stop(): void
    {
        [$node, $device] = $this->mac(['line-in', 'player'], ['line-in', 'player']);
        $this->live = ["linein-{$node->id}.mp3" => []];

        Livewire::test(NodePanel::class, ['device' => $device])->call('stopLineIn')->assertForbidden();
        $this->assertSame(0, NodeJob::count());

        $this->admin();
        Livewire::test(NodePanel::class, ['device' => $device])->call('stopLineIn')->assertOk();
        $this->assertTrue(NodeJob::where('client_id', $node->id)->where('type', 'line_in.stop')->exists());
    }

    public function test_the_ripper_card_in_the_panel_is_for_this_node_only(): void
    {
        [$node, $device] = $this->mac(['ripper', 'player'], ['ripper', 'player']);
        Client::create([
            'name' => 'Pi with a drive', 'kind' => 'node', 'status' => 'approved', 'hardware_id' => 'pi', 'registration_token' => Client::generateToken(), 'api_token' => Client::generateToken(),
            'roles' => ['ripper'], 'enabled_roles' => ['ripper'], 'last_seen_at' => now(), 'capabilities' => ['ripper' => ['drive' => '/dev/sr0', 'engine' => 'cyanrip']],
        ]);

        $panel = Livewire::test(NodePanel::class, ['device' => $device])->assertSeeHtml('data-test="node-panel"');
        $html = $panel->html();

        $this->assertStringContainsString('data-test="ripper-'.$node->id.'"', $html);
        $this->assertStringNotContainsString('Pi with a drive', $html);
    }

    public function test_the_device_page_includes_the_panel(): void
    {
        [, $device] = $this->mac(['line-in', 'player'], ['line-in', 'player']);

        $this->actingAs(User::factory()->create())->get('/devices/'.$device->id)->assertOk()->assertSee('Studio Mac')->assertSee('Line-in');
    }

    public function test_the_player_client_link_is_what_ties_a_device_to_its_node(): void
    {
        [$node, $device] = $this->mac();

        $this->assertSame($node->id, PlayerClients::clientFor($device)->id);
        $this->assertSame(1, DeviceMeta::where('key', PlayerClients::LINK)->count());
    }
}
