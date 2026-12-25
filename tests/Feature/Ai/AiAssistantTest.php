<?php

namespace Tests\Feature\Ai;

use App\Domain\Ai\Ai;
use App\Domain\Credentials\ServiceCredentials;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Domain\Library\LeadingSource;
use App\Livewire\AiListeningAnalysis;
use App\Livewire\AiPlay;
use App\Livewire\AiPlaylistMaker;
use App\Livewire\ServiceCredentialsManager;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools\AiAssistant;
use App\Models\Device;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Playlist;
use App\Models\Play;
use App\Models\Setting;
use App\Models\User;
use App\Support\SelectedDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\Support\FakeLibraryPlaybackDriver;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** The AI assistant against a fake provider: what is sent, how answers are checked, the daily limit (docs/architecture/ai.md). */
class AiAssistantTest extends TestCase
{
    use MakesLibraryTracks;
    use RefreshDatabase;

    private const KEY = 'test-ai-key-0123456789';

    private const FAST = ['field' => 'bpm', 'operator' => 'gte', 'value' => '100'];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        FakeLibraryPlaybackDriver::reset();
        Setting::set(LeadingSource::SETTING, 'all');
        config(['profile.current' => 'full', 'ai.api_key' => null, 'ai.base_url' => null, 'ai.share_names' => '', 'ai.daily_limit' => 50]);
    }

    private function configure(array $values = []): void
    {
        ServiceCredentials::save('ai', $values + ['api_key' => self::KEY]);
    }

    /** The provider answers these objects in turn. */
    private function answers(array ...$answers): void
    {
        $sequence = Http::sequence();
        foreach ($answers as $answer) {
            $sequence->push(['choices' => [['message' => ['content' => json_encode($answer)]]]]);
        }
        Http::fake(['*/chat/completions' => $sequence]);
    }

    private function idea(array $rules, array $with = []): array
    {
        return $with + ['name' => 'Fast ones', 'description' => 'Quick music.', 'icon' => 'car', 'color' => 'green', 'match' => 'all', 'rules' => $rules, 'sort' => 'name', 'limit' => 50];
    }

    /** @return list<int> 12 fast tracks and one slow one by "Secret Band" */
    private function library(): array
    {
        $album = Album::create(['artist_id' => Artist::create(['name' => 'Secret Band', 'source' => 'files'])->id, 'name' => 'LP', 'source' => 'files']);
        $ids = [];
        foreach (range(1, 12) as $i) {
            $ids[] = $this->makeAnalysedTrack($album, "Hidden Song {$i}", ['bpm' => 120])->id;
        }
        $this->makeAnalysedTrack($album, 'Hidden Slow', ['bpm' => 70]);

        return $ids;
    }

    private function plays(array $trackIds, int $count): void
    {
        $device = Device::factory()->create();
        foreach (range(1, $count) as $i) {
            Play::create(['device_id' => $device->id, 'track_id' => $trackIds[$i % count($trackIds)], 'source_type' => 'files', 'played_at' => now()->subHours($i), 'ended_at' => now()->subHours($i)->addSeconds(100)]);
        }
    }

    private function speaker(State $state = State::Standby): Device
    {
        $device = Device::factory()->create(['device_driver' => FakeLibraryPlaybackDriver::class]);
        DeviceCache::updateState($device->id, $state);

        return $device;
    }

    private function sent(): string
    {
        return Http::recorded()->map(fn ($pair) => $pair[0]->body())->implode("\n");
    }

    public function test_without_a_key_nothing_is_offered_or_sent(): void
    {
        Http::fake();

        $this->getJson('/api/library/ai')->assertOk()->assertJson(['enabled' => false]);
        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast music'])->assertStatus(422)->assertJson(['error' => 'ai_not_configured']);
        $this->postJson('/api/library/ai/analysis')->assertStatus(422)->assertJson(['error' => 'ai_not_configured']);
        $this->assertArrayNotHasKey('ai', $this->getJson('/api/info')->json('features'));
        $this->get('/playlists')->assertOk()->assertDontSee('Ask AI');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'chat/completions'));
    }

    public function test_control_has_no_ai(): void
    {
        $this->configure();
        config(['profile.current' => 'control']);

        $this->assertFalse(Ai::enabled());
        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast music'])->assertStatus(422)->assertJson(['error' => 'not_available_in_profile']);
    }

    public function test_a_guest_makes_a_smart_playlist_and_no_name_is_sent(): void
    {
        $this->library();
        $this->configure();
        $this->answers($this->idea([self::FAST]));

        $response = $this->postJson('/api/library/ai/playlists', ['prompt' => 'something fast'])->assertCreated()
            ->assertJson(['name' => 'Fast ones', 'kind' => 'playlist', 'smart' => true, 'track_count' => 12, 'icon' => null]);

        $this->assertSame([['field' => 'bpm', 'operator' => 'gte', 'value' => 100]], Playlist::find($response->json('id'))->rules['rules']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $r['model'] === 'gemini-flash-lite-latest' && $r['response_format']['type'] === 'json_schema');
        $this->assertStringContainsString('something fast', $this->sent());
        $this->assertStringNotContainsString('Secret Band', $this->sent());
        $this->assertStringNotContainsString('Hidden', $this->sent());
    }

    public function test_a_mood_gets_a_look_and_a_fresh_pick_per_play(): void
    {
        $this->library();
        $this->configure();
        $this->answers($this->idea([self::FAST], ['icon' => '<script>', 'color' => 'green']));

        $id = $this->postJson('/api/library/ai/playlists', ['prompt' => 'driving', 'kind' => 'mood'])->assertCreated()
            ->assertJson(['kind' => 'mood', 'color' => 'green', 'icon' => 'bullseye'])->json('id');

        $this->assertTrue(Playlist::find($id)->isMood());
        $this->assertSame('on_play', Playlist::find($id)->rules['refresh']);
    }

    public function test_labels_become_stored_values(): void
    {
        $this->library();
        Album::query()->update(['released_at' => '1994-05-01']);
        $this->configure();
        $this->answers($this->idea([['field' => 'decade', 'operator' => 'is', 'value' => '1990s']]));

        $id = $this->postJson('/api/library/ai/playlists', ['prompt' => 'nineties'])->assertCreated()->json('id');

        $this->assertSame('1990', Playlist::find($id)->rules['rules'][0]['value']);
    }

    public function test_too_few_matches_are_loosened_once(): void
    {
        $this->library();
        $this->configure();
        $this->answers($this->idea([['field' => 'bpm', 'operator' => 'gte', 'value' => '300']]), $this->idea([self::FAST]));

        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated()->assertJson(['track_count' => 12]);
        Http::assertSentCount(2);
        $this->assertSame(1, Ai::usedToday());
    }

    public function test_unusable_rules_never_become_the_whole_library(): void
    {
        $this->library();
        $this->configure();
        $bad = $this->idea([['field' => 'drop table', 'operator' => 'is', 'value' => 'x'], ['field' => 'genre', 'operator' => 'is', 'value' => 'Unknown']]);
        $this->answers($bad, $bad);

        $this->postJson('/api/library/ai/playlists', ['prompt' => 'odd'])->assertStatus(422)->assertJson(['error' => 'ai_no_match']);
        $this->assertSame(0, Playlist::count());
    }

    public function test_picking_needs_shared_names_and_only_takes_tracks_of_the_shortlist(): void
    {
        $ids = $this->library();
        $this->configure();
        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast', 'method' => 'pick'])->assertStatus(422)->assertJson(['error' => 'ai_names_not_shared']);
        Http::assertNothingSent();
        $this->assertSame(0, Ai::usedToday());

        $this->configure(['share_names' => '1']);
        $this->answers($this->idea([self::FAST]), ['track_ids' => [$ids[3], 999999, $ids[1], $ids[3], 'x']]);

        $id = $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast', 'method' => 'pick'])->assertCreated()->assertJson(['smart' => false, 'track_count' => 2])->json('id');
        $this->assertSame([$ids[3], $ids[1]], Playlist::find($id)->tracks->pluck('id')->all());
        $this->assertStringContainsString('Secret Band', $this->sent());
    }

    public function test_just_play_fills_the_queue_and_saves_nothing(): void
    {
        $ids = $this->library();
        $this->makeLibraryTrack(Album::first(), 'Not on this speaker', dlna: false, spotifyId: '4uLU6hMCjMI75M1A2tKUQC');
        $device = $this->speaker();
        $this->configure();
        $this->answers($this->idea([self::FAST, ['field' => 'title', 'operator' => 'contains', 'value' => 'Not on']], ['match' => 'any']));

        $this->postJson("/api/devices/{$device->id}/library/play-ai", ['prompt' => 'fast'])->assertOk()
            ->assertExactJson(['status' => 'ok', 'name' => 'Fast ones', 'description' => 'Quick music.', 'queued' => 12]);

        $this->assertCount(1, FakeLibraryPlaybackDriver::$calls);
        $this->assertEqualsCanonicalizing($ids, FakeLibraryPlaybackDriver::$calls[0]['tracks']->pluck('id')->all());
        $this->assertSame(0, Playlist::count());
        $this->assertSame(1, Ai::usedToday());
    }

    public function test_just_play_keeps_the_order_the_ai_picked(): void
    {
        $ids = $this->library();
        $device = $this->speaker();
        $this->configure(['share_names' => '1']);
        $this->answers($this->idea([self::FAST]), ['track_ids' => [$ids[5], $ids[0], $ids[9]]]);

        $this->postJson("/api/devices/{$device->id}/library/play-ai", ['prompt' => 'fast', 'method' => 'pick'])->assertOk()->assertJson(['queued' => 3]);
        $this->assertSame([$ids[5], $ids[0], $ids[9]], FakeLibraryPlaybackDriver::$calls[0]['tracks']->pluck('id')->all());
    }

    public function test_a_speaker_that_cannot_play_costs_no_request(): void
    {
        $this->library();
        $this->configure();

        $this->postJson("/api/devices/{$this->speaker(State::Unreachable)->id}/library/play-ai", ['prompt' => 'fast'])->assertStatus(503);
        $this->postJson('/api/devices/'.Device::factory()->inState(State::Standby)->create()->id.'/library/play-ai', ['prompt' => 'fast'])->assertStatus(422)->assertJson(['error' => 'unsupported']);
        $this->assertSame(0, Ai::usedToday());
    }

    public function test_the_dialog_just_plays_on_the_chosen_speaker(): void
    {
        $this->library();
        $this->configure();
        Livewire::test(AiPlaylistMaker::class)->assertDontSee('Just play');

        $this->speaker();
        $second = $this->speaker();
        $this->answers($this->idea([self::FAST]));
        Livewire::test(AiPlaylistMaker::class)->set('prompt', 'fast')->set('deviceId', $second->id)->call('play')
            ->assertSee('Fast ones')->assertSee('12 tracks')->assertNoRedirect()
            ->set('deviceId', $this->speaker(State::Unreachable)->id)->call('play')->assertSee('is not reachable');
        $this->assertCount(1, FakeLibraryPlaybackDriver::$calls);
        $this->assertSame(0, Playlist::count());
    }

    public function test_the_library_page_plays_on_the_pinned_player(): void
    {
        $this->library();
        $this->get('/library')->assertOk()->assertDontSee('What do you want to hear?');
        $this->configure();
        $this->get('/library')->assertOk()->assertSee('What do you want to hear?');

        $this->answers($this->idea([self::FAST]));
        Livewire::test(AiPlay::class)->set('prompt', 'evening mood')->call('play')->assertSee('Choose a player')->assertDispatched('open-player-panel');
        $this->assertSame(0, Ai::usedToday());

        $this->speaker();
        $pinned = $this->speaker();
        app()->forgetScopedInstances(); // another request: the pinned player is looked up once per request
        Livewire::withCookie(SelectedDevice::COOKIE, (string) $pinned->id)->test(AiPlay::class)->set('prompt', 'evening mood')->call('play')
            ->assertSet('deviceId', $pinned->id)->assertSee('12 tracks')->assertNoRedirect();
        $this->assertCount(1, FakeLibraryPlaybackDriver::$calls);
        $this->assertSame(0, Playlist::count());
    }

    public function test_the_daily_limit_stops_everyone(): void
    {
        $this->library();
        $this->configure(['daily_limit' => '1']);
        $this->answers($this->idea([self::FAST]));

        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated();
        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertStatus(429)->assertJson(['error' => 'ai_daily_limit']);
        $this->getJson('/api/library/ai')->assertJson(['used_today' => 1, 'daily_limit' => 1]);

        $this->travel(1)->days();
        $this->assertSame(0, Ai::usedToday());
    }

    public function test_a_provider_without_json_schema_gets_a_looser_request_next_time_too(): void
    {
        $this->library();
        $this->configure(['base_url' => 'http://ollama.test/v1']);
        $answer = ['choices' => [['message' => ['content' => "Sure:\n```json\n".json_encode($this->idea([self::FAST]))."\n```"]]]];
        Http::fake(['ollama.test/*' => fn (Request $r) => ($r['response_format']['type'] ?? null) === 'json_schema' ? Http::response(['error' => 'no'], 400) : Http::response($answer)]);

        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated();
        Http::assertSentCount(3);
        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated();
        Http::assertSentCount(4);
    }

    public function test_a_busy_gemini_model_is_followed_by_the_backup(): void
    {
        Sleep::fake();
        $this->library();
        $this->configure();
        $answer = Http::response(['choices' => [['message' => ['content' => json_encode($this->idea([self::FAST]))]]]]);
        $busy = null;
        Http::fake(['*/chat/completions' => function (Request $r) use (&$busy, $answer) {
            return $r['model'] === 'gemini-flash-lite-latest' ? $busy() : $answer;
        }]);

        foreach ([fn () => Http::response('busy', 503), fn () => Http::response('quota', 429), fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out')] as $busy) {
            $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated();
        }
        Http::assertSentCount(5); // the call that timed out has no response, so it is not counted
        Sleep::assertNeverSlept();

        // A refused key is not a busy model.
        $busy = fn () => Http::response('no', 401);
        $this->assertStringContainsString('rejected the key', $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertStatus(502)->json('message'));
    }

    public function test_an_overloaded_provider_is_asked_again(): void
    {
        Sleep::fake();
        $this->library();
        $this->configure();
        config(['ai.gemini_backup_model' => '']);
        Http::fake(['*' => Http::sequence()->push('busy', 503)->push('busy', 503)->push(['choices' => [['message' => ['content' => json_encode($this->idea([self::FAST]))]]]])->whenEmpty(Http::response('busy', 503))]);

        $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertCreated();
        Sleep::assertSleptTimes(2);
        $this->assertStringContainsString('overloaded', $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertStatus(502)->json('message'));
    }

    public function test_provider_faults_are_plain_and_never_show_its_words_or_the_key(): void
    {
        $this->library();
        $this->configure();
        foreach ([401 => 'rejected the key', 404 => 'does not know this model', 429 => 'rate limit', 500 => 'problem of its own'] as $status => $text) {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['*' => Http::response('leak '.self::KEY, $status)]);
            $response = $this->postJson('/api/library/ai/playlists', ['prompt' => 'fast'])->assertStatus(502)->assertJson(['error' => 'ai_failed']);
            $this->assertStringContainsString($text, $response->json('message'));
            $this->assertStringNotContainsString('leak', $response->getContent());
        }
    }

    public function test_the_analysis_sends_totals_only_and_is_kept_for_the_day(): void
    {
        $this->plays($this->library(), 25);
        $this->configure();
        $this->answers(['summary' => 'You like <b>it</b> fast.', 'observations' => [['title' => 'Tempo', 'text' => '25 plays'], ['title' => 'Half']], 'ideas' => [['title' => 'More', 'prompt' => 'Fast music']]]);

        $this->getJson('/api/library/ai/analysis')->assertOk()->assertJson(['data' => null]);
        $this->postJson('/api/library/ai/analysis', ['days' => 90])->assertOk()
            ->assertJsonPath('data.summary', 'You like it fast.')->assertJsonCount(1, 'data.observations')->assertJsonPath('data.ideas.0.prompt', 'Fast music');
        $this->postJson('/api/library/ai/analysis')->assertOk();
        $this->getJson('/api/library/ai/analysis')->assertJsonPath('data.summary', 'You like it fast.');

        Http::assertSentCount(1);
        $this->assertStringContainsString('\"plays\":25', $this->sent());
        foreach (['Secret Band', 'Hidden', Device::first()->device_name] as $private) {
            $this->assertStringNotContainsString($private, $this->sent());
        }
    }

    public function test_the_analysis_names_artists_when_allowed_and_needs_some_plays(): void
    {
        $ids = $this->library();
        $this->configure(['share_names' => '1']);
        $this->postJson('/api/library/ai/analysis')->assertStatus(422)->assertJson(['error' => 'ai_not_enough_plays']);

        $this->plays($ids, 25);
        Cache::flush();
        $this->answers(['summary' => 'Fast.', 'observations' => [], 'ideas' => []]);
        $this->postJson('/api/library/ai/analysis')->assertOk();
        $this->assertStringContainsString('Secret Band', $this->sent());
        $this->assertStringContainsString('Hidden Song', $this->sent());
    }

    public function test_the_web_pages_make_a_playlist_and_an_idea(): void
    {
        $this->plays($this->library(), 25);
        $this->configure();
        $this->get('/playlists')->assertOk()->assertSee('Ask AI')->assertDontSee('Hand-picked');
        $this->get('/stats')->assertOk()->assertSee('Analyse my listening');

        $this->answers($this->idea([self::FAST]), ['summary' => 'Fast.', 'observations' => [], 'ideas' => [['title' => 'More', 'prompt' => 'Fast music']]], $this->idea([self::FAST], ['name' => 'From idea']));
        Livewire::test(AiPlaylistMaker::class)->set('prompt', 'x')->call('make')->assertHasErrors('prompt')
            ->set('prompt', 'fast')->call('make')->assertRedirect(route('playlists.show', Playlist::first()));
        Livewire::test(AiListeningAnalysis::class)->call('analyse', false)->assertSee('Fast.')->call('makeIdea', 7)->assertNoRedirect()->call('makeIdea', 0)
            ->assertRedirect(route('playlists.show', Playlist::where('name', 'From idea')->first()));
    }

    public function test_the_page_shows_a_provider_fault(): void
    {
        $this->library();
        $this->configure();
        Http::fake(['*' => Http::response('no', 401)]);

        Livewire::test(AiPlaylistMaker::class)->set('prompt', 'fast')->call('make')->assertSee('rejected the key')->assertNoRedirect();
    }

    public function test_the_admin_switches_names_on_and_off_and_off_beats_the_env_file(): void
    {
        config(['ai.share_names' => '1']);
        $this->actingAs(User::factory()->create());

        Livewire::test(ServiceCredentialsManager::class)->assertSet('inputs.ai.share_names', '1')
            ->set('inputs.ai.api_key', self::KEY)->set('inputs.ai.share_names', '0')->set('inputs.ai.daily_limit', '20000')->call('save', 'ai')->assertHasErrors('inputs.ai.daily_limit')
            ->set('inputs.ai.daily_limit', '20')->call('save', 'ai')->assertHasNoErrors()->assertDontSee(self::KEY);

        $this->assertFalse(Ai::sharesNames());
        $this->assertSame(20, Ai::dailyLimit());
        $this->assertNotSame(self::KEY, Setting::get('ai_api_key'));
    }

    public function test_the_mcp_tool_uses_the_api(): void
    {
        $this->library();
        $this->configure();
        $this->answers($this->idea([self::FAST]), $this->idea([self::FAST]));

        ReMomentServer::tool(AiAssistant::class, ['action' => 'status'])->assertOk()->assertSee('daily_limit');
        ReMomentServer::tool(AiAssistant::class, ['action' => 'create_playlist', 'prompt' => 'fast'])->assertOk()->assertSee('Fast ones');
        ReMomentServer::tool(AiAssistant::class, ['action' => 'create_playlist'])->assertHasErrors(['422']);
        ReMomentServer::tool(AiAssistant::class, ['action' => 'play', 'prompt' => 'fast'])->assertHasErrors();
        ReMomentServer::tool(AiAssistant::class, ['action' => 'play', 'device_id' => $this->speaker()->id, 'prompt' => 'fast'])->assertOk()->assertSee('queued');
        $this->assertTrue($this->getJson('/api/info')->json('features.ai'));
    }
}
