<?php

namespace Tests\Feature;

use App\Domain\Import\PeerImporter;
use App\Domain\Import\PeerService;
use App\Domain\Import\ServerIdentity;
use App\Domain\Similar\Embeddings;
use App\Jobs\AcquireFile;
use App\Models\File;
use App\Models\FileAnalysis;
use App\Models\FileEmbedding;
use App\Models\ImportItem;
use App\Models\Media\Metadata;
use App\Models\Peer;
use App\Models\StorageLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Import from another ReMoment server: handshake, plan, files plus what the source computed. */
class ImportPeerTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://192.168.1.20:8080';

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        config(['profile.current' => 'standard']);
        Cache::flush();
        $this->base = sys_get_temp_dir().'/remoment-peer-'.uniqid();
        Fs::makeDirectory($this->base.'/library', 0777, true);
        StorageLocation::create(['name' => 'library', 'driver' => 'local', 'role' => 'library', 'config' => ['root' => $this->base.'/library']]);
    }

    protected function tearDown(): void
    {
        Fs::deleteDirectory($this->base);

        parent::tearDown();
    }

    private function wav(): string
    {
        $data = str_repeat(chr(0x80), 8000);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', strlen($data)).$data;
    }

    private function info(string $serverId = 'aaaaaaaa-1111-2222-3333-444444444444', string $profile = 'full'): array
    {
        return ['name' => 'Attic', 'version' => '1.0.0', 'api_version' => 1, 'server_id' => $serverId, 'features' => ['profile' => $profile]];
    }

    private function record(int $id, string $title, ?string $sha = null, array $extra = []): array
    {
        return array_replace_recursive([
            'format' => 1, 'id' => $id,
            'identity' => ['title' => $title, 'artist' => 'Coldplay', 'album' => 'Parachutes', 'track_number' => $id],
            'file' => ['sha256' => $sha ?? hash('sha256', $this->wav()), 'size' => strlen($this->wav()), 'extension' => 'wav', 'stream' => "/stream/{$id}.wav"],
            'metadata' => [['key' => 'lyrics_plain', 'value' => 'la la', 'type' => 'string', 'source' => 'lrclib']],
            'album_metadata' => [], 'artist_metadata' => [],
            'analysis' => ['bpm' => 87.5, 'key' => 'C', 'mood_tags' => ['relaxed'], 'stages' => ['essentia' => ['version' => '3']], 'analyzed_at' => '2026-11-20T10:00:00+00:00'],
            'embedding' => ['model' => Embeddings::MODEL, 'dimensions' => Embeddings::DIMENSIONS, 'vector' => base64_encode(pack('g*', ...array_fill(0, Embeddings::DIMENSIONS, 0.5)))],
        ], $extra);
    }

    /** A new set of fake responses: a second `Http::fake` would only add behind the first. */
    private function fake(array $responses): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($responses);
    }

    private function peer(): Peer
    {
        return Peer::firstOrCreate(['server_id' => 'aaaaaaaa-1111-2222-3333-444444444444'], ['name' => 'Attic', 'url' => self::URL, 'status' => Peer::ACTIVE, 'token' => 'rmt_secret']);
    }

    /** @param  list<array>  $records */
    private function source(array $records): void
    {
        $byId = collect($records)->keyBy('id');
        Http::fake([
            self::URL.'/api/admin/library-export/tracks/*' => fn ($request) => Http::response(['data' => $byId->get((int) basename($request->url()))]),
            self::URL.'/api/admin/library-export/tracks*' => Http::response(['data' => $records, 'next_cursor' => null]),
            self::URL.'/stream/*' => fn () => Http::response($this->wav()),
        ]);
    }

    private function acquire(int $id): void
    {
        (new AcquireFile($id))->handle(app(\App\Domain\Storage\LibraryFiles::class), app(\App\Domain\Import\ImportTagFallback::class));
    }

    public function test_the_handshake_asks_then_collects_the_token_once_approved(): void
    {
        Http::fake([
            self::URL.'/api/info' => Http::response($this->info()),
            self::URL.'/api/peer-requests' => Http::response(['id' => 'REQ1', 'secret' => 's3cret', 'status' => 'pending'], 202),
            self::URL.'/api/peer-requests/REQ1' => Http::sequence()->push(['status' => 'pending'])->push(['status' => 'approved', 'token' => 'rmt_abc']),
        ]);
        $service = app(PeerService::class);

        $peer = $service->connect('192.168.1.20:8080', 'Home');

        $this->assertSame(Peer::PENDING, $peer->status);
        $this->assertSame(self::URL, $peer->url);
        $this->assertSame('pending', $service->refresh($peer));
        $this->assertSame('active', $service->refresh($peer));
        $peer->refresh();
        $this->assertSame('rmt_abc', $peer->token);
        $this->assertNull($peer->secret);
        Http::assertSent(fn ($r) => $r->url() === self::URL.'/api/peer-requests/REQ1' && $r->header('X-Peer-Secret') === ['s3cret']);
    }

    public function test_a_denial_and_the_servers_it_refuses(): void
    {
        Http::fake([
            self::URL.'/api/info' => Http::response($this->info()),
            self::URL.'/api/peer-requests' => Http::response(['id' => 'REQ1', 'secret' => 's'], 202),
            self::URL.'/api/peer-requests/REQ1' => Http::response(['status' => 'denied']),
        ]);
        $peer = app(PeerService::class)->connect(self::URL, 'Home');
        $this->assertSame('denied', app(PeerService::class)->refresh($peer));

        $this->fake([self::URL.'/api/info' => Http::response($this->info(ServerIdentity::id()))]);
        $this->expectExceptionMessage('That is this server itself.');
        app(PeerService::class)->connect(self::URL, 'Home');
    }

    public function test_it_refuses_a_control_server_and_a_non_remoment_address(): void
    {
        Http::fake([self::URL.'/api/info' => Http::response($this->info('bbbbbbbb-1111-2222-3333-444444444444', 'control'))]);
        try {
            app(PeerService::class)->connect(self::URL, 'Home');
            $this->fail('A Control server has no library.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('no library', $e->getMessage());
        }

        $this->fake([self::URL.'/api/info' => Http::response('nope', 404)]);
        $this->expectExceptionMessage('did not answer as a ReMoment server');
        app(PeerService::class)->connect(self::URL, 'Home');
    }

    public function test_the_plan_downloads_what_is_new_and_maps_what_is_already_here(): void
    {
        $this->source([$this->record(1, 'Yellow'), $this->record(2, 'Clocks', hash('sha256', 'other bytes')), $this->record(3, 'Broken', '')]);
        $local = File::create(['storage_location_id' => StorageLocation::library()->id, 'path' => 'x/clocks.flac', 'hash' => hash('sha256', 'other bytes'), 'size' => 1, 'mtime' => 1, 'status' => File::PRESENT, 'extension' => 'flac']);

        $plan = app(PeerImporter::class)->plan($this->peer());

        $this->assertSame(3, $plan['total']);
        $this->assertSame(1, $plan['download']);
        $this->assertSame(1, $plan['mapped']);
        $this->assertSame(strlen($this->wav()), $plan['bytes']);
        $this->assertSame(['no_hash' => 1], $plan['skipped']);
        $this->assertSame($local->id, collect($plan['items'])->firstWhere('key', '2')['item']['local_file_id']);
        $this->assertSame(3, $plan['last_id']);
    }

    public function test_start_queues_items_and_a_full_run_moves_the_cursor(): void
    {
        $this->source([$this->record(1, 'Yellow'), $this->record(2, 'Clocks')]);
        Bus::fake();
        $peer = $this->peer();

        $result = app(PeerImporter::class)->start($peer);

        $this->assertSame(2, $result['queued']);
        Bus::assertDispatchedTimes(AcquireFile::class, 2);
        $this->assertSame(2, $peer->fresh()->last_cursor);
        $this->assertSame(ImportItem::KIND_REMOMENT, ImportItem::first()->kind);

        // A filtered run leaves the cursor where it is.
        $peer->update(['last_cursor' => 0]);
        app(PeerImporter::class)->start($peer->fresh(), ['artist' => 'cold']);
        $this->assertSame(0, $peer->fresh()->last_cursor);
    }

    public function test_the_job_downloads_the_file_and_applies_what_the_source_computed(): void
    {
        $this->source([$this->record(1, 'Yellow')]);
        Bus::fake();
        app(PeerImporter::class)->start($this->peer());

        $this->acquire(ImportItem::firstOrFail()->id);

        $item = ImportItem::firstOrFail();
        $this->assertSame(ImportItem::DONE, $item->status, (string) $item->reason);
        $this->assertNull($item->reason);
        $file = File::firstOrFail();
        $this->assertSame(hash('sha256', $this->wav()), $file->hash);

        $analysis = FileAnalysis::where('file_id', $file->id)->firstOrFail();
        $this->assertSame(87.5, $analysis->bpm);
        $this->assertSame(['relaxed'], $analysis->mood_tags);
        $this->assertSame('3', $analysis->stageVersion('essentia'));
        $this->assertSame(Embeddings::DIMENSIONS, FileEmbedding::where('file_id', $file->id)->firstOrFail()->dimensions);
        $this->assertSame('la la', Metadata::where('key', 'lyrics_plain')->where('source', 'remoment:aaaaaaaa-1111-2222-3333-444444444444')->value('value'));
    }

    public function test_a_hash_mismatch_keeps_the_file_but_applies_no_analysis(): void
    {
        $this->source([$this->record(1, 'Yellow', hash('sha256', 'a different encoding'))]);
        Bus::fake();
        app(PeerImporter::class)->start($this->peer());

        $this->acquire(ImportItem::firstOrFail()->id);

        $item = ImportItem::firstOrFail();
        $this->assertSame(ImportItem::DONE, $item->status);
        $this->assertSame('hash_mismatch', $item->reason);
        $this->assertSame(0, FileAnalysis::count());
        $this->assertSame(0, FileEmbedding::count());
        $this->assertSame(1, File::count());
    }

    public function test_an_embedding_of_another_model_and_a_local_analysis_are_left_alone(): void
    {
        $this->source([$this->record(1, 'Yellow', null, ['embedding' => ['model' => 'some-other-net']])]);
        Bus::fake();
        app(PeerImporter::class)->start($this->peer());
        // This server already analysed the very same bytes.
        $this->acquireWithLocalAnalysis();

        $this->assertSame(0, FileEmbedding::count(), 'vectors of different models never meet');
        $this->assertSame(120.0, FileAnalysis::firstOrFail()->bpm, 'a local result stays');
    }

    private function acquireWithLocalAnalysis(): void
    {
        // Put the file there first (the second item downloads nothing), with a local analysis.
        $path = $this->base.'/library/Coldplay/Parachutes/01.wav';
        Fs::makeDirectory(dirname($path), 0777, true);
        file_put_contents($path, $this->wav());
        $file = File::create(['storage_location_id' => StorageLocation::library()->id, 'path' => 'Coldplay/Parachutes/01.wav', 'hash' => hash('sha256', $this->wav()), 'size' => strlen($this->wav()), 'mtime' => 1, 'status' => File::PRESENT, 'extension' => 'wav']);
        FileAnalysis::create(['file_id' => $file->id, 'content_hash' => $file->hash, 'bpm' => 120.0, 'stages' => ['essentia' => ['version' => '9']]]);

        $item = ImportItem::firstOrFail();
        $item->update(['item' => array_merge($item->item, ['local_file_id' => $file->id])]);
        $this->acquire($item->id);
        $this->assertSame(ImportItem::DONE, $item->fresh()->status);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/stream/'));
    }

    public function test_metadata_fills_blanks_and_never_overwrites(): void
    {
        $this->source([$this->record(1, 'Yellow', null, ['metadata' => [
            ['key' => 'lyrics_plain', 'value' => 'remote lyrics', 'type' => 'string', 'source' => 'lrclib'],
            ['key' => 'mbid', 'value' => 'mb-123', 'type' => 'string', 'source' => 'musicbrainz'],
        ]])]);
        Bus::fake();
        app(PeerImporter::class)->start($this->peer());
        $this->acquire(ImportItem::firstOrFail()->id);
        $track = File::firstOrFail()->tracks()->firstOrFail();
        Metadata::where('metadatable_id', $track->id)->where('key', 'mbid')->delete();
        Metadata::create(['metadatable_type' => $track->getMorphClass(), 'metadatable_id' => $track->id, 'key' => 'lyrics_plain', 'value' => 'my own lyrics', 'type' => 'string', 'source' => 'lrclib']);
        Metadata::where('source', 'like', 'remoment:%')->delete();

        // Apply again: lyrics exist locally (kept), the missing mbid is filled.
        $result = app(\App\Domain\Import\ApplyRemoteRecord::class)->apply($this->peer(), $this->record(1, 'Yellow', null, ['metadata' => [
            ['key' => 'lyrics_plain', 'value' => 'remote lyrics', 'type' => 'string', 'source' => 'lrclib'],
            ['key' => 'mbid', 'value' => 'mb-123', 'type' => 'string', 'source' => 'musicbrainz'],
        ]]), File::firstOrFail());

        $this->assertSame(1, $result['metadata']);
        $this->assertSame('my own lyrics', $track->metadata()->where('key', 'lyrics_plain')->value('value'));
        $this->assertSame('mb-123', $track->metadata()->where('key', 'mbid')->value('value'));
    }
}
