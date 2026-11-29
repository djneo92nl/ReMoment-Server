<?php

namespace Tests\Feature\Api;

use App\Jobs\AcquireFile;
use App\Models\Peer;
use App\Models\StorageLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Http;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/** REST for the ReMoment servers this one imports from (docs/api/import.md). */
class PeerApiTest extends TestCase
{
    use RefreshDatabase, SignsInAsAdmin;

    private const URL = 'http://192.168.1.20:8080';

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    private function peer(string $status = Peer::ACTIVE): Peer
    {
        return Peer::create(['name' => 'Attic', 'url' => self::URL, 'server_id' => 'aaaaaaaa-1111-2222-3333-444444444444', 'status' => $status, 'token' => 'rmt_x']);
    }

    private function info(array $extra = []): array
    {
        return $extra + ['name' => 'Attic', 'api_version' => 1, 'server_id' => 'aaaaaaaa-1111-2222-3333-444444444444', 'features' => ['profile' => 'full']];
    }

    public function test_every_route_needs_the_admin_token(): void
    {
        $peer = $this->peer();

        $this->assertNeedsAdminToken([['GET', '/api/admin/peers'], ['POST', '/api/admin/peers'], ['POST', "/api/admin/peers/{$peer->id}/refresh"],
            ['POST', "/api/admin/peers/{$peer->id}/plan"], ['POST', "/api/admin/peers/{$peer->id}/import"], ['DELETE', "/api/admin/peers/{$peer->id}"]]);
    }

    public function test_adding_a_peer_asks_and_refreshing_collects_the_token(): void
    {
        $headers = $this->adminHeaders();
        Http::fake([
            self::URL.'/api/info' => Http::response($this->info()),
            self::URL.'/api/peer-requests' => Http::response(['id' => 'REQ1', 'secret' => 's'], 202),
            self::URL.'/api/peer-requests/REQ1' => Http::response(['status' => 'approved', 'token' => 'rmt_abc']),
        ]);

        $id = $this->postJson('/api/admin/peers', ['url' => self::URL], $headers)->assertStatus(202)->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('data.token')->json('data.id');
        $this->getJson('/api/admin/peers', $headers)->assertOk()->assertJsonPath('data.0.name', 'Attic')->assertJsonMissingPath('data.0.secret');

        $this->postJson("/api/admin/peers/{$id}/refresh", [], $headers)->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('rmt_abc', Peer::find($id)->token);

        $this->postJson('/api/admin/peers', ['url' => self::URL], $headers)->assertOk()->assertJsonPath('data.status', 'active');
        $this->deleteJson("/api/admin/peers/{$id}", [], $headers)->assertOk();
        $this->assertSame(0, Peer::count());
    }

    public function test_a_server_that_cannot_be_used_is_a_422(): void
    {
        Http::fake([self::URL.'/api/info' => Http::response($this->info(['features' => ['profile' => 'control']]))]);

        $this->postJson('/api/admin/peers', ['url' => self::URL], $this->adminHeaders())->assertStatus(422)->assertJsonPath('error', 'invalid_peer');
        $this->postJson('/api/admin/peers', [], $this->adminHeaders())->assertStatus(422);
    }

    public function test_plan_and_import_go_through_the_importer(): void
    {
        $base = sys_get_temp_dir().'/remoment-peer-api-'.uniqid();
        Fs::makeDirectory($base.'/library', 0777, true);
        StorageLocation::create(['name' => 'library', 'driver' => 'local', 'role' => 'library', 'config' => ['root' => $base.'/library']]);
        $record = ['format' => 1, 'id' => 1, 'identity' => ['title' => 'Yellow', 'artist' => 'Coldplay', 'album' => 'Parachutes'], 'file' => ['sha256' => str_repeat('a', 64), 'size' => 100, 'extension' => 'wav', 'stream' => '/stream/1.wav']];
        Http::fake([self::URL.'/api/admin/library-export/tracks*' => Http::response(['data' => [$record], 'next_cursor' => null])]);
        Bus::fake();
        $peer = $this->peer();
        $headers = $this->adminHeaders();

        $this->postJson("/api/admin/peers/{$peer->id}/plan", [], $headers)->assertOk()->assertJsonPath('data.download', 1)->assertJsonPath('data.mapped', 0)->assertJsonMissingPath('data.items')
            ->assertJsonPath('data.sample.0.title', 'Yellow');

        $this->postJson("/api/admin/peers/{$peer->id}/import", ['artist' => 'cold'], $headers)->assertStatus(202)->assertJsonPath('data.queued', 1);
        Bus::assertDispatched(AcquireFile::class);

        $pending = Peer::create(['name' => 'Other', 'url' => 'http://192.168.1.21', 'server_id' => 'bbbbbbbb-1111-2222-3333-444444444444', 'status' => Peer::PENDING]);
        $this->postJson("/api/admin/peers/{$pending->id}/import", [], $headers)->assertStatus(422)->assertJsonPath('error', 'cannot_import');

        Fs::deleteDirectory($base);
    }
}
