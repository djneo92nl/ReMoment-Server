<?php

namespace Tests\Feature\Library;

use App\Domain\Library\DlnaServerRemover;
use App\Domain\Library\Enrichment;
use App\Jobs\RemoveDlnaServer;
use App\Models\Device;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Track;
use App\Models\Play;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeleteDlnaServerTest extends TestCase
{
    use RefreshDatabase;

    private DlnaServer $server;

    private DlnaServer $other;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $make = fn (string $name, string $ip) => DlnaServer::create(['friendly_name' => $name, 'ip' => $ip, 'port' => 8096, 'control_url' => "http://{$ip}:8096/c"]);
        $this->server = $make("Remko's old one", '10.0.0.1');
        $this->other = $make('Other', '10.0.0.10');
    }

    /** @param  list<DlnaServer>  $on */
    private function track(string $name, array $on, string $source = 'dlna', bool $file = false): Track
    {
        $artist = Artist::firstOrCreate(['name' => "Artist {$name}"], ['source' => 'dlna']);
        $album = Album::create(['artist_id' => $artist->id, 'name' => "Album {$name}", 'source' => 'dlna', 'images' => [['url' => 'http://10.0.0.1:8096/'.$name.'.jpg']]]);
        $track = Track::create(['artist_id' => $artist->id, 'album_id' => $album->id, 'name' => $name, 'source' => $source, 'external_id' => ($on[0]->id ?? 'x').':'.$name, 'duration' => 100]);
        foreach ($on as $server) {
            Enrichment::save($track, 'dlna_url', "http://{$server->ip}/{$name}", 'url', 'dlna:'.$server->id);
            Enrichment::save($track, 'bitrate', '320', 'int', 'dlna:'.$server->id);
        }
        if ($file) {
            Enrichment::save($track, 'dlna_url', 'http://own', 'url', 'files');
        }

        return $track;
    }

    public function test_only_the_library_of_that_server_goes(): void
    {
        $gone = $this->track('gone', [$this->server]);
        $spotifyId = $this->track('spotify', [$this->server], 'spotify');
        $noSource = $this->track('nosource', [$this->server]);
        $noSource->update(['source' => null]);
        $own = $this->track('own', [$this->server], file: true);
        $both = $this->track('both', [$this->server, $this->other]);
        $elsewhere = $this->track('elsewhere', [$this->other]);
        $play = Play::create(['device_id' => Device::factory()->create()->id, 'track_id' => $gone->id, 'source_type' => 'dlna', 'played_at' => now()]);

        $this->assertSame(['removed' => 3, 'kept' => 2], DlnaServerRemover::counts($this->server));
        $this->assertSame(['removed' => 3, 'kept' => 2], app(DlnaServerRemover::class)->remove($this->server));

        $this->assertNull(DlnaServer::find($this->server->id));
        $this->assertNull(Track::find($gone->id));
        $this->assertNull(Track::find($spotifyId->id));
        $this->assertNull(Track::find($noSource->id));
        $this->assertNull(Album::find($gone->album_id));
        $this->assertNull(Artist::find($gone->artist_id));

        $this->assertSame('files', $own->fresh()->source);
        $this->assertSame(['files'], $own->fresh()->sources());
        $this->assertNull($own->fresh()->album->images, 'its cover address was on the deleted server');
        $this->assertNull($both->fresh()->external_id, 'that was its id on the deleted server');
        $this->assertSame('dlna', $both->fresh()->source);
        $this->assertSame('http://10.0.0.10/both', $both->fresh()->getDlnaUrl());
        $this->assertSame('http://10.0.0.10/elsewhere', $elsewhere->fresh()->getDlnaUrl());

        $play->refresh();
        $this->assertSame([null, 'gone', null], [$play->track_id, $play->track_name, $play->image_url]);
        $this->assertDatabaseMissing('metadata', ['source' => 'dlna:'.$this->server->id]);
    }

    public function test_the_button_queues_the_delete_once_and_shows_it(): void
    {
        Queue::fake();
        $this->track('gone', [$this->server]);
        $this->actingAs(User::factory()->create());
        $this->get('/settings/dlna')->assertOk()->assertSee(route('settings.dlna.destroy', $this->server))->assertSee('1 tracks leave the library');

        $this->delete("/settings/dlna/{$this->server->id}")->assertRedirect()->assertSessionHas('success');
        $this->delete("/settings/dlna/{$this->server->id}")->assertRedirect();

        Queue::assertPushed(RemoveDlnaServer::class, 1);
        $this->get('/settings/dlna')->assertSee('Deleting…')->assertDontSee(route('settings.dlna.destroy', $this->server));
        $this->post("/settings/dlna/{$this->server->id}/scan")->assertSessionHas('error');

        (new RemoveDlnaServer($this->server->id))->failed(null);
        $this->get('/settings/dlna')->assertSee(route('settings.dlna.destroy', $this->server));
    }

    public function test_it_needs_the_login_and_waits_for_a_running_import(): void
    {
        $this->delete("/settings/dlna/{$this->server->id}")->assertRedirect('/login');
        ImportItem::create(['batch' => 'b', 'kind' => ImportItem::KIND_DLNA, 'source_id' => $this->server->id, 'source_key' => 'k', 'status' => ImportItem::QUEUED, 'title' => 't']);

        $this->actingAs(User::factory()->create())->delete("/settings/dlna/{$this->server->id}")->assertSessionHas('error');

        $this->assertNotNull(DlnaServer::find($this->server->id));
    }
}
