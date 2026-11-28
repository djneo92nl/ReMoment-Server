<?php

namespace Tests\Feature;

use App\Jobs\AcquireFile;
use App\Livewire\DlnaImport;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use App\Models\StorageLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File as Fs;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** The import panel on /settings/dlna: check, start, follow. */
class DlnaImportComponentTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/remoment-import-ui-'.uniqid();
        Fs::makeDirectory($this->base.'/library', 0777, true);
        StorageLocation::create(['name' => 'library', 'driver' => 'local', 'role' => 'library', 'config' => ['root' => $this->base.'/library']]);
        $this->actingAs(User::factory()->create());
    }

    protected function tearDown(): void
    {
        Fs::deleteDirectory($this->base);

        parent::tearDown();
    }

    private function server(): DlnaServer
    {
        $didl = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:upnp="urn:schemas-upnp-org:metadata-1-0/upnp/">'
            .'<item id="1" parentID="0"><dc:title>Yellow</dc:title><dc:creator>Coldplay</dc:creator><upnp:album>Parachutes</upnp:album><upnp:class>object.item.audioItem.musicTrack</upnp:class>'
            .'<res size="1000" protocolInfo="http-get:*:audio/flac:*">http://10.0.0.5:8200/files/1.flac</res></item></DIDL-Lite>';
        $soap = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><u:BrowseResponse xmlns:u="urn:schemas-upnp-org:service:ContentDirectory:1">'
            .'<u:Result>'.htmlspecialchars($didl).'</u:Result><u:NumberReturned>1</u:NumberReturned><u:TotalMatches>1</u:TotalMatches></u:BrowseResponse></s:Body></s:Envelope>';
        Http::fake(['http://10.0.0.5:8200/ctl' => Http::response($soap)]);

        return DlnaServer::create(['friendly_name' => 'NAS', 'ip' => '10.0.0.5', 'port' => 8200, 'control_url' => 'http://10.0.0.5:8200/ctl']);
    }

    public function test_the_page_offers_the_import_for_each_server(): void
    {
        $this->server();

        $this->get('/settings/dlna')->assertOk()->assertSee('Import to local library');
    }

    public function test_check_shows_the_plan_and_start_queues_the_batch(): void
    {
        $server = $this->server();
        Bus::fake();

        Livewire::test(DlnaImport::class, ['serverId' => $server->id])
            ->call('toggle')
            ->call('check')
            ->assertSee('1 of 1 track will be copied')
            ->call('start')
            ->assertSet('plan', null)
            ->assertSee('0 imported, 1 waiting');

        Bus::assertDispatched(AcquireFile::class);
        $this->assertSame(1, ImportItem::where('status', ImportItem::QUEUED)->count());
    }

    public function test_an_unknown_folder_is_reported(): void
    {
        $server = $this->server();

        Livewire::test(DlnaImport::class, ['serverId' => $server->id])
            ->call('toggle')
            ->set('root', 'Nowhere')
            ->call('check')
            ->assertSee("No folder 'Nowhere' here");
    }
}
