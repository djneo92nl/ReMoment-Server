<?php

namespace Tests\Feature;

use App\Domain\CdPlayer\CdPlayers;
use App\Domain\Device\State;
use App\Domain\Node\NodeJobs;
use App\Livewire\NodePanel;
use App\Models\Client;
use App\Models\Device;
use App\Models\NodeJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Support\FakeStreamDriver;
use Tests\TestCase;

/** The CD player as a stream source (docs/architecture/node-ripper.md, "CD player"): domain, API, jobs, idle stop and the panel section. */
class CdPlayerTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> what the fake Icecast reports */
    private array $live = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        FakeStreamDriver::$played = [];
        Http::fake(['icecast.test:8000/status-json.xsl' => fn () => Http::response(['icestats' => $this->live])]);
        config([
            'app.stream_url' => 'http://192.168.1.48:8080', 'radio_relay.icecast.port' => 8123, 'radio_relay.icecast.internal_url' => 'http://icecast.test:8000',
            'radio_relay.icecast.source_password' => 'src-pw', 'cd_player.live_wait_seconds' => 0, 'cd_player.switch_wait_seconds' => 0, 'cd_player.idle_seconds' => 300,
        ]);
    }

    private function node(array $roles = ['ripper'], array $enabled = ['ripper'], bool $playback = true, array $extra = []): Client
    {
        return Client::create($extra + [
            'name' => 'Hi-fi Pi', 'kind' => 'node', 'status' => 'approved', 'hardware_id' => 'n'.uniqid(), 'registration_token' => Client::generateToken(),
            'api_token' => Client::generateToken(), 'roles' => $roles, 'enabled_roles' => $enabled, 'last_seen_at' => now(),
            'capabilities' => ['ripper' => ['drive' => 'auto', 'engine' => 'cyanrip'] + ($playback ? ['playback' => true] : [])],
        ]);
    }

    private function speaker(string $name = 'Kitchen'): Device
    {
        return Device::factory()->driver(FakeStreamDriver::class)->inState(State::Standby)->create(['device_name' => $name]);
    }

    private function icecast(?string $mount, int $listeners = 0): void
    {
        $this->live = $mount === null ? [] : ['source' => ['listenurl' => "http://x:8123/{$mount}", 'listeners' => $listeners]];
    }

    /** A finished disc check on the node: a 3-track audio disc. */
    private function checked(Client $node, bool $present = true, bool $audio = true): void
    {
        $job = NodeJobs::create($node, 'ripper.status');
        $job->update(['state' => 'succeeded', 'finished_at' => now(), 'result' => [
            'present' => $present, 'audio' => $audio, 'tracks' => 3, 'disc_id' => 'a'.str_repeat('b', 27),
            'toc' => '1 3 40000 150 15150 30150',
        ]]);
    }

    public function test_the_tracks_and_their_lengths_come_from_the_toc(): void
    {
        $this->assertSame([['number' => 1, 'seconds' => 200], ['number' => 2, 'seconds' => 200], ['number' => 3, 'seconds' => 131]], CdPlayers::tracksFromToc('1 3 40000 150 15150 30150'));
        $this->assertSame([['number' => 5, 'seconds' => 60]], CdPlayers::tracksFromToc('5 5 4650 150'));
        foreach ([null, '', '1 3', '1 3 40000 150', '3 1 100 150', 'a b c d', '1 2 40000 150 -5'] as $bad) {
            $this->assertSame([], CdPlayers::tracksFromToc($bad), (string) $bad);
        }
    }

    public function test_a_node_is_a_cd_player_only_with_the_ripper_on_and_the_playback_capability(): void
    {
        $player = $this->node();
        $this->node(['ripper'], []);                     // declared, not switched on
        $this->node(['ripper'], ['ripper'], false);      // a ripper that cannot play (an older node)
        $this->node(['line-in'], ['line-in']);           // other role

        $this->assertSame([$player->id], CdPlayers::nodes()->pluck('id')->all());
    }

    public function test_the_list_has_one_cd_player_per_node_with_the_disc_and_the_state(): void
    {
        $node = $this->node();
        $this->checked($node);
        $this->icecast("cd-{$node->id}.mp3", 2);

        $this->getJson('/api/cd-players')->assertOk()->assertJsonCount(1, 'data')->assertJson(['data' => [[
            'id' => $node->id, 'name' => 'CD player on Hi-fi Pi', 'title' => 'CD', 'mount' => "cd-{$node->id}.mp3",
            'url' => "http://192.168.1.48:8123/cd-{$node->id}.mp3", 'live' => true, 'listeners' => 2, 'node_online' => true,
            'disc' => ['present' => true, 'audio' => true, 'tracks' => [['number' => 1, 'seconds' => 200], ['number' => 2, 'seconds' => 200], ['number' => 3, 'seconds' => 131]]],
        ]]]);
    }

    public function test_play_starts_the_disc_from_the_track_and_plays_the_mount_on_the_device(): void
    {
        $node = $this->node();
        $speaker = $this->speaker();
        $this->icecast("cd-{$node->id}.mp3", 0);

        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => $node->id, 'track' => 2])->assertOk()
            ->assertJson(['status' => 'ok', 'url' => "http://192.168.1.48:8123/cd-{$node->id}.mp3", 'title' => 'CD · track 2', 'track' => 2]);

        $job = NodeJob::where('client_id', $node->id)->where('type', 'cd.start')->firstOrFail();
        $this->assertSame(['mount' => "cd-{$node->id}.mp3", 'track' => 2], $job->params);
        $this->assertSame('CD · track 2', FakeStreamDriver::$played[0][1] ?? null);
        $this->assertSame([$speaker->id], CdPlayers::describe($node)['device_ids']);
        $this->assertSame(2, CdPlayers::describe($node)['track']);
    }

    public function test_the_same_track_on_a_live_mount_needs_no_job_and_another_track_restarts_it(): void
    {
        $node = $this->node();
        $speaker = $this->speaker();
        $this->icecast("cd-{$node->id}.mp3", 1);

        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['track' => 1])->assertOk();
        $this->assertSame(1, NodeJob::where('type', 'cd.start')->count(), 'not live before: started');

        NodeJob::where('type', 'cd.start')->update(['state' => 'succeeded']);
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['track' => 1])->assertOk();
        $this->assertSame(1, NodeJob::where('type', 'cd.start')->count(), 'live and the same track: nothing to do');

        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['track' => 3])->assertOk();
        $this->assertSame(2, NodeJob::where('type', 'cd.start')->count(), 'live, another track: the node restarts from it');
        $this->assertSame(3, CdPlayers::describe($node)['track']);
    }

    public function test_play_refusals(): void
    {
        $speaker = $this->speaker();
        $this->postJson("/api/devices/{$speaker->id}/cd-player")->assertStatus(422)->assertJsonPath('error', 'unsupported');

        $node = $this->node();
        $this->node();
        $this->postJson("/api/devices/{$speaker->id}/cd-player")->assertStatus(422)->assertJsonPath('error', 'invalid');          // two, none named
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => 999])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => $node->id, 'track' => 100])->assertStatus(422);
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => $node->id, 'track' => 0])->assertStatus(422);

        $this->icecast(null);   // nothing comes up in time
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => $node->id])->assertStatus(502)->assertJsonPath('error', 'cd_not_live');
        $this->assertSame([], FakeStreamDriver::$played, 'the speaker is not touched when the disc did not start');

        $node->update(['last_seen_at' => now()->subMinutes(10)]);
        $this->postJson("/api/devices/{$speaker->id}/cd-player", ['node_id' => $node->id])->assertStatus(503)->assertJsonPath('error', 'node_offline');
    }

    public function test_a_device_without_stream_url_is_refused(): void
    {
        $node = $this->node();
        $this->icecast("cd-{$node->id}.mp3");
        $device = Device::factory()->inState(State::Standby)->create();   // the default fake driver has no stream_url

        $this->postJson("/api/devices/{$device->id}/cd-player", ['node_id' => $node->id])->assertStatus(422);
    }

    public function test_the_job_types_are_gated_by_the_ripper_role_and_validate_their_params(): void
    {
        $node = $this->node();
        $job = NodeJobs::create($node, 'cd.start', ['mount' => "cd-{$node->id}.mp3", 'track' => 4]);
        $delivered = NodeJobs::deliver($job)['params'];

        $this->assertSame(8123, $delivered['icecast_port']);
        $this->assertSame('src-pw', $delivered['source_password'], 'the password is added at delivery');
        $this->assertArrayNotHasKey('source_password', (array) $job->fresh()->params, 'and never stored');

        foreach ([['mount' => 'linein-1.mp3'], ['mount' => 'cd-1.mp3; ls'], ['mount' => 'cd-1.mp3', 'track' => 0], ['mount' => 'cd-1.mp3', 'track' => 100], []] as $params) {
            try {
                NodeJobs::create($node, 'cd.start', $params);
                $this->fail('refused: '.json_encode($params));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $off = $this->node(['ripper'], []);
        $this->expectException(ValidationException::class);
        NodeJobs::create($off, 'cd.stop');
    }

    public function test_stop_asks_the_node_and_forgets_the_demand(): void
    {
        $node = $this->node();
        CdPlayers::addTarget($node, $this->speaker()->id);

        CdPlayers::stop($node);
        CdPlayers::stop($node);

        $this->assertSame(1, NodeJob::where('client_id', $node->id)->where('type', 'cd.stop')->count(), 'one open stop job');
        $this->assertFalse(CdPlayers::anyWanted());
    }

    public function test_the_idle_sweep_stops_a_cd_nobody_listens_to(): void
    {
        $node = $this->node();
        $mount = "cd-{$node->id}.mp3";
        CdPlayers::addTarget($node, $this->speaker()->id);

        $this->icecast($mount, 1);
        $this->assertSame([], CdPlayers::sweep(), 'a listener keeps it');

        $this->icecast($mount, 0);
        $this->assertSame([], CdPlayers::sweep(), 'idle, but not for long enough');

        $this->travel(301)->seconds();
        $this->assertSame([$node->id], CdPlayers::sweep());
        $this->assertTrue(NodeJob::where('type', 'cd.stop')->exists());
    }

    // ---- the panel -------------------------------------------------------------------------------------------------

    private function macDevice(Client $node): Device
    {
        $device = \App\Integrations\ReMoment\PlayerDevice::create('Studio Mac');
        \App\Integrations\ReMoment\PlayerDevice::setMeta($device, \App\Domain\Players\PlayerClients::LINK, (string) $node->id);

        return $device;
    }

    public function test_the_panel_section_shows_the_unchecked_disc_then_the_tracks(): void
    {
        $node = $this->node(extra: ['name' => 'Studio Mac']);
        $device = $this->macDevice($node);
        $this->speaker('Kitchen');

        Livewire::test(NodePanel::class, ['device' => $device])
            ->assertSeeHtml('data-test="node-cd"')->assertSeeHtml('data-test="cd-unknown"')->assertDontSeeHtml('data-test="cd-tracks"');

        $this->checked($node);

        Livewire::test(NodePanel::class, ['device' => $device])
            ->assertSeeHtml('data-test="cd-ready"')->assertSee('Audio CD · 3 tracks')
            ->assertSeeHtml('data-test="cd-tracks"')->assertSeeHtml('data-test="cd-play-2"')
            ->assertSee('3:20')->assertSee('2:11')->assertSeeHtml('data-test="cd-target"')->assertSee('Kitchen');
    }

    public function test_the_panel_shows_no_disc_and_a_live_cd_with_where_it_plays(): void
    {
        $node = $this->node(extra: ['name' => 'Studio Mac']);
        $device = $this->macDevice($node);
        $this->checked($node, present: false);

        Livewire::test(NodePanel::class, ['device' => $device])->assertSeeHtml('data-test="cd-empty"');

        $kitchen = $this->speaker('Kitchen');
        $this->icecast("cd-{$node->id}.mp3", 1);
        CdPlayers::addTarget($node, $kitchen->id);

        Livewire::test(NodePanel::class, ['device' => $device])->assertSeeHtml('data-test="cd-live"')->assertSee('Playing on Kitchen');
    }

    public function test_no_cd_section_without_the_playback_capability_or_the_role(): void
    {
        $old = $this->node(['ripper'], ['ripper'], false, ['name' => 'Old node']);
        $off = $this->node(['ripper'], [], true, ['name' => 'Off node']);

        Livewire::test(NodePanel::class, ['device' => $this->macDevice($old)])->assertDontSeeHtml('data-test="node-cd"');
        Livewire::test(NodePanel::class, ['device' => $this->macDevice($off)])->assertDontSeeHtml('data-test="node-cd"');
    }

    public function test_checking_the_disc_and_stopping_the_cd_need_the_admin(): void
    {
        $node = $this->node(extra: ['name' => 'Studio Mac']);
        $device = $this->macDevice($node);

        Livewire::test(NodePanel::class, ['device' => $device])->call('checkDisc')->assertForbidden();
        Livewire::test(NodePanel::class, ['device' => $device])->call('stopCd')->assertForbidden();
        $this->assertSame(0, NodeJob::count());

        $this->actingAs(User::factory()->create());
        Livewire::test(NodePanel::class, ['device' => $device])->call('checkDisc')->call('stopCd');

        $this->assertTrue(NodeJob::where('client_id', $node->id)->where('type', 'ripper.status')->exists());
        $this->assertTrue(NodeJob::where('client_id', $node->id)->where('type', 'cd.stop')->exists());
    }
}
