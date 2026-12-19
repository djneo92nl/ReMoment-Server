<?php

namespace Tests\Feature;

use App\Domain\Cloud\CloudImport;
use App\Jobs\AcquireFile;
use App\Models\Device;
use App\Models\ImportItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeStreamDriver;
use Tests\TestCase;

/** Browsing another server of the cloud account, playing it on a device here, copying what was picked. */
class CloudBrowseTest extends TestCase
{
    use RefreshDatabase;

    private const AGENT = 'http://127.0.0.1:7790';

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard', 'cloud.agent_url' => self::AGENT, 'app.stream_url' => 'http://192.168.1.50']);
        FakeStreamDriver::$played = [];
    }

    private function online(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([
            self::AGENT.'/peers' => Http::response([['id' => 7, 'name' => 'Living room']]),
            self::AGENT.'/peer/7/api/library/albums/12*' => Http::response(['id' => 12, 'name' => 'Absolution', 'artist' => ['id' => 1, 'name' => 'Muse'], 'year' => 2003, 'tracks' => [['id' => 34, 'name' => 'Intro', 'duration' => 213], ['id' => 35, 'name' => 'Apocalypse Please', 'duration' => 252]]]),
            self::AGENT.'/peer/7/api/library/albums*' => Http::response(['data' => [['id' => 12, 'name' => 'Absolution', 'artist_name' => 'Muse', 'year' => 2003]], 'next_cursor' => null]),
            self::AGENT.'/peer/7/api/library/favorites*' => Http::response(['tracks' => [['id' => 34, 'name' => 'Intro', 'artist_name' => 'Muse'], ['id' => 99, 'name' => 'Unknown', 'artist_name' => 'Nobody']]]),
            self::AGENT.'/peer/7/stream/*' => Http::response('x', 206, ['Content-Type' => 'audio/flac']),
        ]);
    }

    public function test_browse_needs_the_admin_login_and_an_online_server(): void
    {
        $this->get('/settings/cloud/7/browse')->assertRedirect();

        $this->actingAs(User::factory()->create());
        Http::fake([self::AGENT.'/peers' => Http::response([])]);
        $this->get('/settings/cloud/7/browse')->assertNotFound();
    }

    public function test_it_lists_albums_and_opens_one_with_its_tracks_through_the_read_api_in_local_scope(): void
    {
        $this->online();

        $this->get('/settings/cloud/7/browse')->assertOk()->assertSee('Absolution')->assertSee('Muse');
        $this->get('/settings/cloud/7/browse?album=12')->assertOk()->assertSee('Intro')->assertSee('Apocalypse Please')->assertSee('Copy the ticked tracks');

        Http::assertSent(fn ($r) => str_contains($r->url(), '/peer/7/api/library/albums/12') && str_contains($r->url(), 'scope=local'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'admin'));
    }

    public function test_playing_hands_the_device_a_signed_url_on_this_server_not_the_agent(): void
    {
        $this->online();
        $device = Device::factory()->driver(FakeStreamDriver::class)->create(['device_name' => 'Kitchen']);

        $this->post('/settings/cloud/7/play', ['track' => 34, 'title' => 'Intro', 'device' => $device->id])->assertRedirect()->assertSessionHas('success');

        [$url, $title] = FakeStreamDriver::$played[0];
        $this->assertSame('Intro · Living room', $title);
        $this->assertStringStartsWith('http://192.168.1.50/cloud-stream/7/34?', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('7790', $url);
    }

    public function test_the_stream_route_refuses_an_unsigned_url_and_passes_a_signed_one_through_with_range(): void
    {
        $this->online();

        $this->get('/cloud-stream/7/34')->assertClientError();
        Http::assertNothingSent();

        $signed = \Illuminate\Support\Facades\URL::temporarySignedRoute('cloud.stream', now()->addHour(), ['peer' => 7, 'remote' => 34]);
        $this->withHeaders(['Range' => 'bytes=0-0'])->get($signed)->assertStatus(206)->assertHeader('Content-Type', 'audio/flac');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/peer/7/stream/34') && $r->header('Range') === ['bytes=0-0']);
    }

    public function test_importing_queues_only_the_ticked_tracks_with_a_file_name_from_the_stream_type(): void
    {
        $this->online();
        Bus::fake();

        $this->post('/settings/cloud/7/import', [
            'tracks' => [
                ['id' => 34, 'title' => 'Intro', 'artist' => 'Muse', 'album' => 'Absolution'],
                ['id' => 35, 'title' => 'Apocalypse Please', 'artist' => 'Muse', 'album' => 'Absolution'],
            ],
            'pick' => [35 => '1'],
        ])->assertRedirect()->assertSessionHas('success');

        Bus::assertDispatchedTimes(AcquireFile::class, 1);
        $item = ImportItem::sole();
        $this->assertSame(ImportItem::KIND_CLOUD, $item->kind);
        $this->assertSame('35', $item->source_key);
        $this->assertSame('Muse - Apocalypse Please.flac', $item->filename);
        $this->assertSame(self::AGENT.'/peer/7/stream/35', $item->url);
        $this->assertSame('Absolution', $item->item['album']);
    }

    public function test_nothing_ticked_asks_for_a_pick_and_a_second_import_does_not_queue_it_twice(): void
    {
        $this->online();
        Bus::fake();

        $this->post('/settings/cloud/7/import', ['tracks' => [['id' => 34, 'title' => 'Intro']]])->assertSessionHasErrors('import');
        Bus::assertNothingDispatched();

        $import = app(CloudImport::class);
        $this->assertSame(1, $import->queue(7, [['id' => 34, 'title' => 'Intro']])['queued']);
        $again = $import->queue(7, [['id' => 34, 'title' => 'Intro']]);
        $this->assertSame(0, $again['queued']);
        $this->assertSame(['already' => 1], $again['skipped']);
    }

    public function test_a_track_whose_type_is_unknown_is_skipped_not_guessed(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::AGENT.'/peer/7/stream/*' => Http::response('x', 200, ['Content-Type' => 'application/octet-stream'])]);
        Bus::fake();

        $result = app(CloudImport::class)->queue(7, [['id' => 9, 'title' => 'Mystery']]);

        $this->assertSame(0, $result['queued']);
        $this->assertSame(['no_file' => 1], $result['skipped']);
        Bus::assertNothingDispatched();
    }

    public function test_mirroring_is_a_setting_and_only_queues_what_this_library_lacks(): void
    {
        $this->online();
        Bus::fake();

        $this->post('/settings/cloud/7/mirror', ['on' => 1])->assertRedirect();
        $this->assertSame([7], \App\Domain\Cloud\CloudMirror::peers());
        $this->get('/settings/cloud/7/browse')->assertSee('Turn off');

        $artist = \App\Models\Media\Artist::create(['name' => 'Muse']);
        \App\Models\Media\Track::create(['name' => 'Intro', 'artist_id' => $artist->id]);

        $this->artisan('cloud:mirror')->assertSuccessful();

        $this->assertNotNull(\App\Models\Media\Track::where('name', 'Intro')->first()->favorited_at);
        Bus::assertDispatchedTimes(AcquireFile::class, 1);
        $this->assertSame('35', ImportItem::sole()->source_key);

        $this->post('/settings/cloud/7/mirror', ['on' => 0]);
        $this->assertSame([], \App\Domain\Cloud\CloudMirror::peers());
    }
}
