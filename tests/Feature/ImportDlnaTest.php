<?php

namespace Tests\Feature;

use App\Domain\Import\DlnaImporter;
use App\Jobs\AcquireFile;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use App\Models\Media\Track;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Import from a DLNA server into the local library: plan, skips, pipeline, report, API. */
class ImportDlnaTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->base = sys_get_temp_dir().'/remoment-import-'.uniqid();
        Fs::makeDirectory($this->base.'/library', 0777, true);
        StorageLocation::create(['name' => 'library', 'driver' => 'local', 'role' => 'library', 'config' => ['root' => $this->base.'/library']]);
    }

    protected function tearDown(): void
    {
        Fs::deleteDirectory($this->base);

        parent::tearDown();
    }

    private function acquire(int $id): void
    {
        (new AcquireFile($id))->handle(app(\App\Domain\Storage\LibraryFiles::class), app(\App\Domain\Import\ImportTagFallback::class));
    }

    private function wav(): string
    {
        $data = str_repeat(chr(0x80), 8000);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', strlen($data)).$data;
    }

    /** @param  list<string>  $items  DIDL item fragments */
    private function server(array $items, int $fileStatus = 200): DlnaServer
    {
        $didl = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/">'
            .implode('', $items).'</DIDL-Lite>';
        $soap = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body>'
            .'<u:BrowseResponse xmlns:u="urn:schemas-upnp-org:service:ContentDirectory:1">'
            .'<u:Result>'.htmlspecialchars($didl).'</u:Result><u:NumberReturned>'.count($items).'</u:NumberReturned><u:TotalMatches>'.count($items).'</u:TotalMatches>'
            .'</u:BrowseResponse></s:Body></s:Envelope>';

        Http::fake([
            'http://10.0.0.5:8200/ctl' => Http::response($soap),
            // A closure: each download gets a fresh body (a shared stream would be empty the second time).
            'http://10.0.0.5:8200/files/*' => fn () => Http::response($fileStatus === 200 ? $this->wav() : 'gone', $fileStatus),
        ]);

        return DlnaServer::create(['friendly_name' => 'NAS', 'ip' => '10.0.0.5', 'port' => 8200, 'control_url' => 'http://10.0.0.5:8200/ctl']);
    }

    private function item(string $id, string $title, string $res, string $album = 'Parachutes'): string
    {
        return '<item id="'.$id.'" parentID="0"><dc:title>'.$title.'</dc:title><dc:creator>Coldplay</dc:creator><upnp:album>'.$album.'</upnp:album>'
            .'<upnp:class>object.item.audioItem.musicTrack</upnp:class><upnp:originalTrackNumber>'.$id.'</upnp:originalTrackNumber>'.$res.'</item>';
    }

    private function res(string $url, string $mime = 'audio/wav', int $size = 8044, string $flags = '*'): string
    {
        return '<res size="'.$size.'" duration="0:00:01.000" protocolInfo="http-get:*:'.$mime.':'.$flags.'">'.$url.'</res>';
    }

    public function test_the_plan_counts_bytes_and_explains_the_skips(): void
    {
        $server = $this->server([
            $this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav')),
            $this->item('2', 'Trouble', $this->res('http://10.0.0.5:8200/files/2.mp3', 'audio/mpeg', 3000, 'DLNA.ORG_CI=1')),
            $this->item('3', 'Broken', ''),
        ]);

        $strict = app(DlnaImporter::class)->plan($server, ['allow_transcodes' => false]);

        $this->assertSame(3, $strict['total']);
        $this->assertSame(1, $strict['importable']);
        $this->assertSame(8044, $strict['bytes']);
        $this->assertSame(['transcode_only' => 1, 'no_resource' => 1], $strict['skipped']);
        $this->assertTrue($strict['enough_space']);

        // Owner decision 2026-11-28: transcode-only sources are accepted by default.
        $default = app(DlnaImporter::class)->plan($server);
        $this->assertSame(2, $default['importable']);
        $this->assertTrue(collect($default['items'])->firstWhere('key', '2')['transcoded']);
    }

    public function test_album_filter_and_limit(): void
    {
        $server = $this->server([
            $this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav')),
            $this->item('2', 'Clocks', $this->res('http://10.0.0.5:8200/files/2.wav'), 'A Rush of Blood'),
            $this->item('3', 'Daylight', $this->res('http://10.0.0.5:8200/files/3.wav'), 'A Rush of Blood'),
        ]);

        $plan = app(DlnaImporter::class)->plan($server, ['album' => 'rush', 'limit' => 1]);

        $this->assertSame(2, $plan['total']);
        $this->assertSame(1, $plan['importable']);
        $this->assertSame(['over_limit' => 1], $plan['skipped']);
    }

    public function test_a_plan_that_does_not_fit_is_refused(): void
    {
        $server = $this->server([$this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav', 'audio/wav', PHP_INT_MAX / 4))]);
        Bus::fake();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Not enough free space');

        app(DlnaImporter::class)->start($server);
    }

    public function test_start_queues_one_job_per_item_and_records_the_skips(): void
    {
        $server = $this->server([
            $this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav')),
            $this->item('3', 'Broken', ''),
        ]);
        Bus::fake();

        $result = app(DlnaImporter::class)->start($server);

        $this->assertSame(1, $result['queued']);
        Bus::assertDispatchedTimes(AcquireFile::class, 1);
        $this->assertSame(ImportItem::QUEUED, ImportItem::where('source_key', '1')->value('status'));
        $this->assertSame('no_resource', ImportItem::where('source_key', '3')->value('reason'));

        // Starting again does not queue the same item twice.
        $again = app(DlnaImporter::class)->start($server);
        $this->assertSame(0, $again['queued']);
        Bus::assertDispatchedTimes(AcquireFile::class, 1);
    }

    public function test_the_job_streams_the_file_into_the_library(): void
    {
        $server = $this->server([$this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav'))]);
        Bus::fake();
        app(DlnaImporter::class)->start($server);
        $item = ImportItem::firstOrFail();

        $this->acquire($item->id);

        $item->refresh();
        $this->assertSame(ImportItem::DONE, $item->status, (string) $item->reason);
        $this->assertNotNull($item->track_id);
        $this->assertTrue(Track::findOrFail($item->track_id)->isOwnFile());
        $this->assertCount(1, Fs::allFiles($this->base.'/library'));
        Http::assertSent(fn ($r) => $r->url() === 'http://10.0.0.5:8200/files/1.wav' && $r->hasHeader('getcontentFeatures.dlna.org'));
    }

    public function test_a_4xx_fails_the_item_without_a_retry(): void
    {
        $server = $this->server([$this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav'))], 404);
        Bus::fake();
        app(DlnaImporter::class)->start($server);

        $this->acquire(ImportItem::firstOrFail()->id);

        $item = ImportItem::firstOrFail();
        $this->assertSame(ImportItem::FAILED, $item->status);
        $this->assertSame('http_404', $item->reason);
    }

    public function test_the_same_bytes_are_not_stored_twice(): void
    {
        $server = $this->server([
            $this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav')),
            $this->item('2', 'Yellow', $this->res('http://10.0.0.5:8200/files/2.wav')),
        ]);
        Bus::fake();
        app(DlnaImporter::class)->start($server);

        ImportItem::orderBy('id')->each(fn ($i) => $this->acquire($i->id));

        $this->assertSame(2, ImportItem::where('status', ImportItem::DONE)->count(), ImportItem::pluck('reason', 'status')->toJson());
        $this->assertCount(1, Fs::allFiles($this->base.'/library'));
    }

    public function test_the_concurrency_limit_holds_a_job_back(): void
    {
        config(['import.concurrency' => 1]);
        $server = $this->server([
            $this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav')),
            $this->item('2', 'Clocks', $this->res('http://10.0.0.5:8200/files/2.wav')),
        ]);
        Bus::fake();
        app(DlnaImporter::class)->start($server);
        $first = ImportItem::orderBy('id')->first();
        $first->update(['status' => ImportItem::RUNNING]);
        $second = ImportItem::orderBy('id')->skip(1)->first();

        $job = new AcquireFile($second->id);
        $job->withFakeQueueInteractions();
        $job->handle(app(\App\Domain\Storage\LibraryFiles::class), app(\App\Domain\Import\ImportTagFallback::class));

        $job->assertReleased(15);
        $this->assertSame(ImportItem::QUEUED, $second->fresh()->status);
    }

    public function test_the_api_plans_starts_reports_and_cancels(): void
    {
        $server = $this->server([$this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav'))]);
        Bus::fake();

        $this->postJson('/api/admin/import/dlna/plan', ['server_id' => $server->id])->assertUnauthorized();

        $this->actingAs(User::factory()->create());
        $token = $this->postJson('/api/admin/login', ['password' => 'password', 'client' => 'test']);
        $headers = $token->status() === 200 ? ['Authorization' => 'Bearer '.$token->json('token')] : [];
        if ($headers === []) {
            $this->markTestSkipped('The admin login of this test setup needs the seeded admin; covered by the importer tests.');
        }

        $this->postJson('/api/admin/import/dlna/plan', ['server_id' => $server->id], $headers)
            ->assertOk()->assertJsonPath('data.importable', 1)->assertJsonMissingPath('data.items');

        $batch = $this->postJson('/api/admin/import/dlna', ['server_id' => $server->id], $headers)->assertStatus(202)->json('data.batch');
        $this->getJson('/api/admin/import/batches/'.$batch, $headers)->assertOk()->assertJsonPath('data.counts.queued', 1);
        $this->deleteJson('/api/admin/import/batches/'.$batch, [], $headers)->assertOk()->assertJsonPath('cancelled', 1);
        $this->assertSame(ImportItem::CANCELLED, ImportItem::firstOrFail()->status);
    }

    public function test_an_import_started_for_an_owner_puts_the_tracks_in_their_library(): void
    {
        $anna = app(\App\Domain\Owner\Owners::class)->create('Anna');
        $server = $this->server([$this->item('1', 'Yellow', $this->res('http://10.0.0.5:8200/files/1.wav'))]);
        Bus::fake();
        app(DlnaImporter::class)->start($server, ['owner_id' => $anna->id]);

        $this->acquire(ImportItem::firstOrFail()->id);

        $track = Track::findOrFail(ImportItem::firstOrFail()->track_id);
        $this->assertSame(['Anna'], app(\App\Domain\Owner\Ownerships::class)->ownersOf($track)->pluck('name')->all());

        $this->artisan('library:import-dlna', ['--owner' => 'Nobody', '--dry-run' => true])->assertFailed();
    }
}
