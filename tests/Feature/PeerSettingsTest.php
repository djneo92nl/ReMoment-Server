<?php

namespace Tests\Feature;

use App\Livewire\PeerImportPanel;
use App\Models\Peer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** The page of ReMoment servers to import from (/settings/peers). */
class PeerSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://192.168.1.20:8080';

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    public function test_the_page_is_behind_the_admin_login_and_adds_refreshes_and_forgets(): void
    {
        $this->get('/settings/peers')->assertRedirect();
        $this->actingAs(User::factory()->create());
        Http::fake([
            self::URL.'/api/info' => Http::response(['name' => 'Attic', 'api_version' => 1, 'server_id' => 'aaaaaaaa-1111-2222-3333-444444444444', 'features' => ['profile' => 'full']]),
            self::URL.'/api/peer-requests' => Http::response(['id' => 'REQ1', 'secret' => 's'], 202),
            self::URL.'/api/peer-requests/REQ1' => Http::response(['status' => 'approved', 'token' => 'rmt_abc']),
        ]);

        $this->get('/settings/peers')->assertOk()->assertSee('Ask for access')->assertSee('No other servers yet');
        $this->post('/settings/peers', ['url' => self::URL])->assertRedirect()->assertSessionHas('success');
        $peer = Peer::firstOrFail();
        $this->get('/settings/peers')->assertSee('Waiting for approval')->assertSee('Attic');

        $this->post("/settings/peers/{$peer->id}/refresh")->assertRedirect()->assertSessionHas('success');
        $this->assertSame('active', $peer->fresh()->status);
        $this->get('/settings/peers')->assertSee('Connected')->assertSee('Import from this server');
        $this->get('/settings')->assertSee('1 server to import from');

        $this->delete("/settings/peers/{$peer->id}")->assertRedirect();
        $this->assertSame(0, Peer::count());
    }

    public function test_a_server_that_cannot_be_used_is_reported_on_the_page(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake([self::URL.'/api/info' => Http::response('nope', 404)]);

        $this->post('/settings/peers', ['url' => self::URL])->assertSessionHasErrors('url');
        $this->assertSame(0, Peer::count());
    }

    public function test_the_panel_checks_what_would_be_imported(): void
    {
        $peer = Peer::create(['name' => 'Attic', 'url' => self::URL, 'server_id' => 'aaaaaaaa-1111-2222-3333-444444444444', 'status' => 'active', 'token' => 'rmt_x']);
        $record = ['format' => 1, 'id' => 1, 'identity' => ['title' => 'Yellow', 'artist' => 'Coldplay', 'album' => 'Parachutes'], 'file' => ['sha256' => str_repeat('a', 64), 'size' => 2048, 'extension' => 'flac', 'stream' => '/stream/1.flac']];
        Http::fake([self::URL.'/api/admin/library-export/tracks*' => Http::response(['data' => [$record], 'next_cursor' => null])]);

        Livewire::test(PeerImportPanel::class, ['peerId' => $peer->id])->call('toggle')->call('check')->assertSee('1 to download')->assertSee('of 1 track there');

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([self::URL.'/api/admin/library-export/tracks*' => Http::response('down', 500)]);
        Livewire::test(PeerImportPanel::class, ['peerId' => $peer->id])->call('toggle')->call('check')->assertSee('Could not read the other server');
    }
}
