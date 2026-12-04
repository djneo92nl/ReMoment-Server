<?php

namespace Tests\Feature;

use App\Domain\DlnaServer\DlnaServerSettings;
use App\Domain\Library\Rediscover;
use App\Models\File;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Metadata;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\Support\CachesArtwork;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** ReMoment as a DLNA MediaServer: description, ContentDirectory Browse, ConnectionManager. */
class DlnaServerTest extends TestCase
{
    use CachesArtwork, MakesLibraryTracks, RefreshDatabase;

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

    /** @return array{0: TestResponse, 1: \SimpleXMLElement|null} */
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

        $this->assertSame(8, $total);
        $this->assertSame(['Artists', 'Albums', 'Tracks', 'Genres', 'Playlists', 'Recently added', 'Rediscover', 'Random albums'], array_map(fn ($c) => (string) $c->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->container, false)));
    }

    public function test_browse_sorts_a_list_and_refuses_an_unknown_sort_property(): void
    {
        $this->enable();
        $this->makeAnalysedTrack($this->album('Bee', 'First'), 'One');
        $this->makeAnalysedTrack($this->album('Ant', 'Second'), 'Two');

        $titles = function (string $sort) {
            [$response, $xml] = $this->soap('Browse', ['ObjectID' => 'ar', 'BrowseFlag' => 'BrowseDirectChildren', 'Filter' => '*', 'StartingIndex' => 0, 'RequestedCount' => 0, 'SortCriteria' => $sort]);
            $out = $xml->children('http://schemas.xmlsoap.org/soap/envelope/')->Body->children('urn:schemas-upnp-org:service:ContentDirectory:1')->BrowseResponse->children('');
            $didl = simplexml_load_string((string) $out->Result);

            return array_map(fn ($c) => (string) $c->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->container, false));
        };

        $this->assertSame(['Ant', 'Bee'], $titles('+dc:title'));
        $this->assertSame(['Bee', 'Ant'], $titles('-dc:title'));
        $this->soap('Browse', ['ObjectID' => 'ar', 'BrowseFlag' => 'BrowseDirectChildren', 'SortCriteria' => 'dc:size'])[0]->assertStatus(500)->assertSee('709');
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

        [$didl] = $this->didl('tk');
        $this->assertSame(['New', 'Old'], array_map(fn ($i) => (string) $i->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->item, false)));

        $before = DlnaServerSettings::updateId();
        $this->soap('GetSystemUpdateID', [])[0]->assertOk()->assertSee('<Id>'.$before.'</Id>', false);
        DlnaServerSettings::bumpUpdateId();
        $this->assertSame($before + 1, DlnaServerSettings::updateId());
        $this->soap('GetSystemUpdateID', [])[0]->assertSee('<Id>'.($before + 1).'</Id>', false);
        $this->soap('GetSearchCapabilities', [])[0]->assertOk();

        $this->soap('GetProtocolInfo', [], 'ConnectionManager')[0]->assertOk()->assertSee('http-get:*:', false);
        $this->soap('GetCurrentConnectionIDs', [], 'ConnectionManager')[0]->assertOk()->assertSee('<ConnectionIDs>0</ConnectionIDs>', false);
    }

    public function test_the_settings_page_switches_the_server_on_and_names_it(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/settings/dlna')->assertOk()->assertSee('ReMoment as a DLNA server')->assertSee('/upnp/description.xml');

        $this->post('/settings/dlna/server', ['enabled' => '1', 'name' => 'Kitchen'])->assertRedirect();
        $this->assertTrue(DlnaServerSettings::enabled());
        $this->assertSame('Kitchen', DlnaServerSettings::friendlyName());

        $this->post('/settings/dlna/server', ['name' => ''])->assertRedirect();
        $this->assertFalse(DlnaServerSettings::enabled());
        $this->assertSame('ReMoment', DlnaServerSettings::friendlyName());
    }

    private function search(string $criteria, string $sort = '', string $container = '0', int $start = 0, int $count = 0): array
    {
        [$response, $xml] = $this->soap('Search', ['ContainerID' => $container, 'SearchCriteria' => $criteria, 'Filter' => '*', 'StartingIndex' => $start, 'RequestedCount' => $count, 'SortCriteria' => $sort]);
        $response->assertOk();
        $out = $xml->children('http://schemas.xmlsoap.org/soap/envelope/')->Body->children('urn:schemas-upnp-org:service:ContentDirectory:1')->SearchResponse->children('');

        return [simplexml_load_string((string) $out->Result), (int) $out->TotalMatches];
    }

    private function titles(\SimpleXMLElement $didl, string $node = 'item'): array
    {
        return array_map(fn ($i) => (string) $i->children('http://purl.org/dc/elements/1.1/')->title, iterator_to_array($didl->{$node}, false));
    }

    public function test_search_finds_tracks_by_title_artist_and_album(): void
    {
        $this->enable();
        $a = $this->album('Coldplay', 'Parachutes');
        $b = $this->album('Muse', 'Absolution');
        $this->makeAnalysedTrack($a, 'Yellow');
        $this->makeAnalysedTrack($b, 'Hysteria');
        $this->makeLibraryTrack($a, 'Only on the NAS', true, null, null, 'dlna:1');

        [$didl, $total] = $this->search('upnp:class derivedfrom "object.item.audioItem" and dc:title contains "yel"');
        $this->assertSame([1, ['Yellow']], [$total, $this->titles($didl)]);

        [$didl] = $this->search('upnp:artist contains "muse"');
        $this->assertSame(['Hysteria'], $this->titles($didl));

        [$didl] = $this->search('upnp:album = "parachutes" or dc:title contains "hyst"', '-dc:title');
        $this->assertSame(['Yellow', 'Hysteria'], $this->titles($didl));

        [$didl, $total] = $this->search('dc:title contains "nas"');
        $this->assertSame(0, $total, 'DLNA-only tracks are not served');

        [, $none] = $this->search('dc:size = "1"');
        $this->assertSame(0, $none, 'an unknown property matches nothing');
    }

    public function test_search_can_ask_for_albums_and_artists_and_stay_in_a_container(): void
    {
        $this->enable();
        $a = $this->album('Coldplay', 'Parachutes');
        $b = $this->album('Muse', 'Absolution');
        $this->makeAnalysedTrack($a, 'Yellow');
        $this->makeAnalysedTrack($b, 'Hysteria');

        [$didl] = $this->search('upnp:class derivedfrom "object.container.album.musicAlbum" and dc:title contains "abs"');
        $this->assertSame(['Absolution'], $this->titles($didl, 'container'));

        [$didl] = $this->search('upnp:class = "object.container.person.musicArtist"', '-dc:title');
        $this->assertSame(['Muse', 'Coldplay'], $this->titles($didl, 'container'));

        [$didl] = $this->search('dc:title contains ""', '', 'al:'.$b->id);
        $this->assertSame(['Hysteria'], $this->titles($didl));
    }

    public function test_search_finds_playlists_the_way_the_moment_asks_for_them(): void
    {
        $this->enable();
        $album = $this->album();
        $yellow = $this->makeAnalysedTrack($album, 'Yellow');
        $nas = $this->makeLibraryTrack($album, 'Only on the NAS', true, null, null, 'dlna:1');
        $road = Playlist::create(['name' => 'Road trip', 'source' => 'local']);
        $road->tracks()->attach($yellow->id, ['position' => 1]);
        Playlist::create(['name' => 'Empty', 'source' => 'local']);
        $nasOnly = Playlist::create(['name' => 'NAS only', 'source' => 'local']);
        $nasOnly->tracks()->attach($nas->id, ['position' => 1]);

        // Exactly what the speaker sent on 2026-12-01: it must find the same playlists Browse "pl" lists.
        [$didl, $total] = $this->search('upnp:class derivedfrom "object.container.playlistContainer"', '', '0', 0, 50);
        $this->assertSame([1, ['Road trip']], [$total, $this->titles($didl, 'container')]);
        $this->assertSame('object.container.playlistContainer', (string) $didl->container[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->class);
        $this->assertSame('pl:'.$road->id, (string) $didl->container[0]['id']);

        [$browsedDidl, $browsed] = $this->didl('pl');
        $this->assertSame('object.container.playlistContainer', (string) $browsedDidl->container[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->class);
        [$artistsDidl] = $this->didl('ar');
        $this->assertSame('object.container.person.musicArtist', (string) $artistsDidl->container[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->class);
        $this->assertSame($total, $browsed);

        [$didl] = $this->search('upnp:class = "object.container.playlistContainer" and dc:title contains "road"', '-dc:title', 'pl');
        $this->assertSame(['Road trip'], $this->titles($didl, 'container'));

        [, $none] = $this->search('upnp:class derivedfrom "object.container.playlistContainer"', '', 'al:'.$album->id);
        $this->assertSame(0, $none);

        [, $tracks] = $this->search('upnp:class derivedfrom "object.item.audioItem"');
        $this->assertSame(1, $tracks, 'a track search still returns tracks');
    }

    public function test_a_playlists_tracks_carry_their_own_id_and_stream_not_the_pivot_rows(): void
    {
        $this->enable();
        $album = $this->album();
        $yellow = $this->makeAnalysedTrack($album, 'Yellow');
        $shiver = $this->makeAnalysedTrack($album, 'Shiver');
        // Pivot rows of another playlist first, so playlist_track ids no longer equal track ids (on production they were ~13000).
        $other = Playlist::create(['name' => 'Other', 'source' => 'local']);
        foreach (range(1, 5) as $i) {
            $other->tracks()->attach($this->makeAnalysedTrack($album, 'Filler '.$i)->id, ['position' => $i]);
        }
        $road = Playlist::create(['name' => 'Road trip', 'source' => 'local']);
        $road->tracks()->attach($shiver->id, ['position' => 1]);
        $road->tracks()->attach($yellow->id, ['position' => 2]);

        [$didl, , $total] = $this->didl('pl:'.$road->id);

        $this->assertSame(2, $total);
        $this->assertSame(['tr:'.$shiver->id, 'tr:'.$yellow->id], array_map(fn ($i) => (string) $i->attributes()->id, iterator_to_array($didl->item, false)));
        $this->assertStringEndsWith('/stream/'.$shiver->id.'.flac', (string) $didl->item[0]->res[0]);
        $this->assertStringEndsWith('/stream/'.$yellow->id.'.flac', (string) $didl->item[1]->res[0]);
    }

    public function test_a_playlist_carries_the_cover_the_library_shows_not_only_its_own_image(): void
    {
        $this->enable();
        $album = $this->album();
        $album->update(['images' => [['url' => 'https://img.test/parachutes.jpg']]]);
        $road = Playlist::create(['name' => 'Road trip', 'source' => 'local']);
        $road->tracks()->attach($this->makeAnalysedTrack($album, 'Yellow')->id, ['position' => 1]);
        $this->cacheProcessedArtwork('https://img.test/parachutes.jpg', ['proxy_320' => 'http://x/storage/artwork/p/320.jpg']);

        [$didl] = $this->didl('pl');
        $art = (string) $didl->container[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->albumArtURI;
        $this->assertStringEndsWith('/storage/artwork/p/320.jpg', $art);
    }

    public function test_genre_folders_carry_the_music_genre_class(): void
    {
        $this->enable();
        $track = $this->makeAnalysedTrack($this->album(), 'Yellow');
        $genre = \App\Models\Media\Genre::create(['name' => 'Pop', 'slug' => 'pop', 'name_key' => 'pop']);
        $track->genreRelation()->attach($genre->id, ['position' => 0, 'source' => 'test']);

        $class = fn ($didl) => (string) $didl->container[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->class;
        [$list] = $this->didl('ge');
        $this->assertSame('object.container.genre.musicGenre', $class($list));
        [$one] = $this->didl('ge:'.$genre->id, 'BrowseMetadata');
        $this->assertSame('object.container.genre.musicGenre', $class($one));

        [$tracks] = $this->didl('ge:'.$genre->id);
        $this->assertSame('Pop', (string) $tracks->item[0]->children('urn:schemas-upnp-org:metadata-1-0/upnp/')->genre);
    }

    public function test_a_track_page_costs_the_same_number_of_queries_however_many_tracks(): void
    {
        $this->enable();
        $album = $this->album();
        foreach (range(1, 3) as $i) {
            $this->makeAnalysedTrack($album, "Song {$i}");
        }
        $count = function (): int {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            $this->didl('tk', 'BrowseDirectChildren', 0, 50);

            return count(\DB::getQueryLog());
        };
        $few = $count();

        foreach (range(4, 20) as $i) {
            $this->makeAnalysedTrack($album, "Song {$i}");
        }

        $this->assertSame($few, $count(), 'no query per track');
    }

    public function test_search_errors(): void
    {
        $this->enable();

        [$response] = $this->soap('Search', ['ContainerID' => '0', 'SearchCriteria' => 'dc:title matches "x"', 'SortCriteria' => '']);
        $response->assertStatus(500)->assertSee('708');
        [$response] = $this->soap('Search', ['ContainerID' => '0', 'SearchCriteria' => '*', 'SortCriteria' => '+dc:size']);
        $response->assertStatus(500)->assertSee('709');
        [$response] = $this->soap('Search', ['ContainerID' => 'nope', 'SearchCriteria' => '*', 'SortCriteria' => '']);
        $response->assertStatus(500)->assertSee('710');

        $this->soap('GetSortCapabilities', [])[0]->assertSee('dc:title', false);
    }

    public function test_the_random_shelf_lists_local_albums_and_rediscover_is_empty_without_history(): void
    {
        $this->enable();
        $album = $this->album();
        $this->makeAnalysedTrack($album, 'Yellow');
        $this->makeLibraryTrack($this->album('NAS', 'Elsewhere'), 'Remote', true, null, null, 'dlna:1');

        [$didl, , $total] = $this->didl('ra');
        $this->assertSame(1, $total);
        $this->assertSame(['Parachutes'], $this->titles($didl, 'container'));

        [, , $shelves] = $this->didl('rd');
        $this->assertSame(0, $shelves, 'no plays, no favorites: nothing to rediscover yet');
        [, , $favorites] = $this->didl('rd:'.Rediscover::FORGOTTEN_FAVORITES);
        $this->assertSame(0, $favorites);

        $album->update(['favorited_at' => now()->subYear()]);
        Cache::flush();
        [$didl, , $favorites] = $this->didl('rd:'.Rediscover::FORGOTTEN_FAVORITES);
        $this->assertSame(1, $favorites);
        $this->assertSame(['Parachutes'], $this->titles($didl, 'container'));
    }
}
