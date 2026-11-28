<?php

namespace Tests\Feature;

use App\Domain\DlnaServer\DlnaServerSettings;
use App\Models\File;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** ReMoment as a DLNA MediaServer: description, ContentDirectory Browse, ConnectionManager. */
class DlnaServerTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase;

    private function enable(): void
    {
        Setting::set(DlnaServerSettings::ENABLED, '1');
    }

    private function album(string $artist = 'Coldplay', string $album = 'Parachutes'): Album
    {
        $a = Artist::firstOrCreate(['name' => $artist], ['source' => 'files']);

        return Album::create(['artist_id' => $a->id, 'name' => $album, 'source' => 'files']);
    }

    private function trackNumber(Track $track, int $n): void
    {
        Metadata::create(['metadatable_type' => Track::class, 'metadatable_id' => $track->id, 'key' => 'track_number', 'value' => (string) $n, 'type' => 'int', 'source' => 'files']);
    }

    /** @return array{0: \Illuminate\Testing\TestResponse, 1: \SimpleXMLElement|null} */
    private function soap(string $action, array $args, string $service = 'ContentDirectory', array $server = []): array
    {
        $inner = '';
        foreach ($args as $k => $v) {
            $inner .= "<{$k}>".htmlspecialchars((string) $v).'</'.$k.'>';
        }
        $body = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/"><s:Body>'
            ."<u:{$action} xmlns:u=\"urn:schemas-upnp-org:service:{$service}:1\">{$inner}</u:{$action}></s:Body></s:Envelope>";

        $response = $this->call('POST', "/upnp/{$service}/control", [], [], [], $server + ['CONTENT_TYPE' => 'text/xml', 'HTTP_SOAPACTION' => "\"urn:schemas-upnp-org:service:{$service}:1#{$action}\""], $body);

        $xml = @simplexml_load_string($response->getContent());

        // `=== false`: a SimpleXMLElement with no default-namespace children is falsy.
        return [$response, $xml === false ? null : $xml];
    }

    /** The DIDL of a Browse answer. */
    private function didl(string $id, string $flag = 'BrowseDirectChildren', int $start = 0, int $count = 0): array
    {
        [$response, $xml] = $this->soap('Browse', ['ObjectID' => $id, 'BrowseFlag' => $flag, 'Filter' => '*', 'StartingIndex' => $start, 'RequestedCount' => $count, 'SortCriteria' => '']);
        $response->assertOk();
        $out = $xml->children('http://schemas.xmlsoap.org/soap/envelope/')->Body->children('urn:schemas-upnp-org:service:ContentDirectory:1')->BrowseResponse->children('');

        return [simplexml_load_string((string) $out->Result), (int) $out->NumberReturned, (int) $out->TotalMatches];
    }

    public function test_it_does_not_answer_until_switched_on(): void
    {
        $this->get('/upnp/description.xml')->assertNotFound();
        $this->soap('Browse', ['ObjectID' => '0', 'BrowseFlag' => 'BrowseDirectChildren'])[0]->assertNotFound();
    }

    public function test_a_public_address_is_refused(): void
    {
        $this->enable();

        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])->get('/upnp/description.xml')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.20'])->get('/upnp/description.xml')->assertOk();
    }

    public function test_the_description_names_the_server_and_its_services_with_a_stable_udn(): void
    {
        $this->enable();
        Setting::set(DlnaServerSettings::NAME, 'Living room & library');

        $first = $this->get('/upnp/description.xml')->assertOk()->getContent();
        $xml = simplexml_load_string($first);
        $xml->registerXPathNamespace('d', 'urn:schemas-upnp-org:device-1-0');

        $this->assertSame('urn:schemas-upnp-org:device:MediaServer:1', (string) $xml->xpath('//d:deviceType')[0]);
        $this->assertSame('Living room & library', (string) $xml->xpath('//d:friendlyName')[0]);
        $this->assertCount(2, $xml->xpath('//d:service'));
        $this->assertStringStartsWith('uuid:', (string) $xml->xpath('//d:UDN')[0]);
        $again = simplexml_load_string($this->get('/upnp/description.xml')->getContent());
        $again->registerXPathNamespace('d', 'urn:schemas-upnp-org:device-1-0');
        $this->assertSame((string) $xml->xpath('//d:UDN')[0], (string) $again->xpath('//d:UDN')[0]);

        foreach (['/upnp/ContentDirectory.xml', '/upnp/ConnectionManager.xml'] as $path) {
            $this->assertNotFalse(simplexml_load_string($this->get($path)->assertOk()->getContent()), $path);
        }
        $this->assertStringContainsString('<name>Browse</name>', $this->get('/upnp/ContentDirectory.xml')->getContent());
    }

    public function test_the_root_lists_the_shelves(): void
    {
        $this->enable();

        [$didl, $returned, $total] = $this->didl('0');

        $this->assertSame(5, $total);
        $this->assertSame(['Artists', 'Albums', 'Genres', 'Playlists', 'Recently added'], array_map(fn ($c) => (string) $c->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->container, false)));
    }

    public function test_only_local_files_are_listed(): void
    {
        $this->enable();
        $local = $this->album();
        $this->makeAnalysedTrack($local, 'Yellow');
        // A DLNA stream, a Spotify track and a track with a hidden file are not ours to serve.
        $this->makeLibraryTrack($local, 'Only on the NAS', true, null, null, 'dlna:1');
        $this->makeLibraryTrack($this->album('Streamer', 'Spotify Album'), 'Streamed', false, 'abc');
        $hiddenTrack = $this->makeAnalysedTrack($this->album('Hidden', 'Secret'), 'Secret track');
        File::query()->update(['hidden_at' => null]);
        File::whereHas('tracks', fn ($q) => $q->whereKey($hiddenTrack->id))->update(['hidden_at' => now()]);

        [$artists, , $total] = $this->didl('ar');
        $this->assertSame(1, $total);
        $this->assertSame('Coldplay', (string) $artists->container[0]->children('http://purl.org/dc/elements/1.1/')->title);

        [, , $albumTotal] = $this->didl('al');
        $this->assertSame(1, $albumTotal);

        [$tracks, , $trackTotal] = $this->didl('al:'.$local->id);
        $this->assertSame(1, $trackTotal);
        $this->assertSame('Yellow', (string) $tracks->item[0]->children('http://purl.org/dc/elements/1.1/')->title);
    }

    public function test_an_album_lists_its_tracks_in_order_with_stream_resources(): void
    {
        $this->enable();
        $album = $this->album();
        $second = $this->makeAnalysedTrack($album, 'Shiver');
        $first = $this->makeAnalysedTrack($album, 'Don\'t Panic & <Go>');
        $this->trackNumber($second, 2);
        $this->trackNumber($first, 1);

        [$didl, $returned, $total] = $this->didl('al:'.$album->id);

        $this->assertSame([2, 2], [$returned, $total]);
        $titles = array_map(fn ($i) => (string) $i->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->item, false));
        $this->assertSame(['Don\'t Panic & <Go>', 'Shiver'], $titles);

        $item = $didl->item[0];
        $res = $item->res[0];
        $this->assertSame('tr:'.$first->id, (string) $item->attributes()->id);
        $this->assertSame('al:'.$album->id, (string) $item->attributes()->parentID);
        $this->assertStringEndsWith('/stream/'.$first->id.'.flac', (string) $res);
        $this->assertStringContainsString('http-get:*:', (string) $res->attributes()->protocolInfo);
        $this->assertSame('object.item.audioItem.musicTrack', (string) $item->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->class);
        $this->assertSame('Parachutes', (string) $item->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->album);
    }

    public function test_paging_reports_an_honest_total(): void
    {
        $this->enable();
        $album = $this->album();
        foreach (range(1, 5) as $n) {
            $this->trackNumber($this->makeAnalysedTrack($album, "Song {$n}"), $n);
        }

        [$didl, $returned, $total] = $this->didl('al:'.$album->id, 'BrowseDirectChildren', 3, 2);

        $this->assertSame([2, 5], [$returned, $total]);
        $this->assertSame('Song 4', (string) $didl->item[0]->children('http://purl.org/dc/elements/1.1/')->title);
    }

    public function test_browse_metadata_and_the_errors(): void
    {
        $this->enable();
        $album = $this->album();
        $track = $this->makeAnalysedTrack($album, 'Yellow');

        [$didl, , $total] = $this->didl('tr:'.$track->id, 'BrowseMetadata');
        $this->assertSame(1, $total);
        $this->assertCount(1, $didl->item);

        [$didl] = $this->didl('al:'.$album->id, 'BrowseMetadata');
        $this->assertSame('1', (string) $didl->container[0]->attributes()->childCount);

        [$response, $xml] = $this->soap('Browse', ['ObjectID' => 'nope', 'BrowseFlag' => 'BrowseMetadata']);
        $response->assertStatus(500);
        $this->assertStringContainsString('<errorCode>701</errorCode>', $response->getContent());

        $this->soap('Browse', ['ObjectID' => '0', 'BrowseFlag' => 'Sideways'])[0]->assertStatus(500)->assertSee('402');
        $this->soap('Browse', ['ObjectID' => 'tr:'.$track->id, 'BrowseFlag' => 'BrowseDirectChildren'])[0]->assertStatus(500)->assertSee('710');
        $this->soap('Teleport', [])[0]->assertStatus(500)->assertSee('401');
    }

    public function test_recently_added_and_the_small_actions(): void
    {
        $this->enable();
        $album = $this->album();
        $this->makeAnalysedTrack($album, 'Old');
        $this->makeAnalysedTrack($album, 'New');

        [$didl] = $this->didl('rc');
        $this->assertSame('New', (string) $didl->item[0]->children('http://purl.org/dc/elements/1.1/')->title);

        $this->soap('GetSystemUpdateID', [])[0]->assertOk()->assertSee('<Id>1</Id>', false);
        DlnaServerSettings::bumpUpdateId();
        $this->soap('GetSystemUpdateID', [])[0]->assertSee('<Id>2</Id>', false);
        $this->soap('GetSearchCapabilities', [])[0]->assertOk();

        $this->soap('GetProtocolInfo', [], 'ConnectionManager')[0]->assertOk()->assertSee('http-get:*:', false);
        $this->soap('GetCurrentConnectionIDs', [], 'ConnectionManager')[0]->assertOk()->assertSee('<ConnectionIDs>0</ConnectionIDs>', false);
    }

    public function test_the_settings_page_switches_the_server_on_and_names_it(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());

        $this->get('/settings/dlna')->assertOk()->assertSee('ReMoment as a DLNA server')->assertSee('/upnp/description.xml');

        $this->post('/settings/dlna/server', ['enabled' => '1', 'name' => 'Kitchen'])->assertRedirect();
        $this->assertTrue(DlnaServerSettings::enabled());
        $this->assertSame('Kitchen', DlnaServerSettings::friendlyName());

        $this->post('/settings/dlna/server', ['name' => ''])->assertRedirect();
        $this->assertFalse(DlnaServerSettings::enabled());
        $this->assertSame('ReMoment', DlnaServerSettings::friendlyName());
    }
}
