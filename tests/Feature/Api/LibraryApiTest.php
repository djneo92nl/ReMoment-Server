<?php

namespace Tests\Feature\Api;

use App\Domain\Artwork\ArtworkCache;
use App\Domain\Device\DeviceCache;
use App\Domain\Device\State;
use App\Integrations\Spotify\MusicPlayerDriver as SpotifyDriver;
use App\Jobs\ProcessArtwork;
use App\Models\Device;
use App\Models\DeviceMeta;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Track;
use App\Models\Play;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\FakeBareDriver;
use Tests\Support\FakeLibraryPlaybackDriver;
use Tests\Support\FakesSpotify;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Contract tests for /api/library/* and playing albums/artists on a device (docs/api/library.md). */
class LibraryApiTest extends TestCase
{
    use FakesSpotify;
    use MakesLibraryTracks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set(\App\Domain\Library\LeadingSource::SETTING, 'all');

        FakeLibraryPlaybackDriver::reset();
    }

    private function artist(string $name): Artist
    {
        return Artist::create(['name' => $name, 'source' => 'dlna']);
    }

    private function album(Artist $artist, string $name, ?string $released = null, ?string $cover = null): Album
    {
        return Album::create([
            'artist_id' => $artist->id,
            'name' => $name,
            'source' => 'dlna',
            'released_at' => $released,
            'images' => $cover ? [['url' => $cover]] : null,
        ]);
    }

    private function track(Album $album, string $name, bool $dlna = true, ?string $spotifyId = null): Track
    {
        return $this->makeLibraryTrack($album, $name, $dlna, $spotifyId);
    }

    private function device(string $driver = FakeLibraryPlaybackDriver::class, State $state = State::Standby): Device
    {
        $device = Device::factory()->create([
            'ip_address' => '10.0.0.1',
            'device_driver' => $driver,
        ]);
        DeviceCache::updateState($device->id, $state);

        return $device;
    }

    private function processedCover(string $url): void
    {
        ArtworkCache::put($url, [
            'proxy_512' => '/storage/a/512.jpg', 'proxy_320' => '/storage/a/320.jpg', 'proxy_120' => '/storage/a/120.jpg',
            'proxy_bg' => '/storage/a/bg.jpg', 'proxy_bg_320x480' => '/storage/a/bg_320x480.jpg', 'proxy_bg_480x480' => '/storage/a/bg_480x480.jpg', 'colors' => [], 'safe_colors' => [],
        ]);
    }

    /** Spotify connected, with a mocked Web API client. */
    private function spotifyApi(): Mockery\MockInterface
    {
        return $this->connectSpotify();
    }

    // --- Related artists ---

    private function similar(Artist $artist, array $names): void
    {
        \App\Models\Media\Metadata::create(['metadatable_type' => Artist::class, 'metadatable_id' => $artist->id, 'key' => 'similar_artists', 'value' => json_encode($names), 'type' => 'json', 'source' => 'lastfm']);
    }

    public function test_artist_detail_lists_related_artists_in_the_library_in_lastfm_order(): void
    {
        $this->processedCover('https://img.test/c.jpg');
        $main = $this->artist('Muse');
        $this->album($main, 'Absolution');
        $this->album($this->artist('Coldplay'), 'Parachutes');
        $this->album($this->artist('The National'), 'Boxer', cover: 'https://img.test/c.jpg');
        $this->artist('No Albums');
        $this->similar($main, ['The National', 'Unknown Band', 'No Albums', 'Muse', 'Coldplay']);

        $response = $this->getJson("/api/library/artists/{$main->id}")->assertOk();

        $response->assertJsonPath('related_artists.*.name', ['The National', 'Coldplay']);
        $this->assertSame(Artist::where('name', 'The National')->value('id'), $response->json('related_artists.0.id'));
        $this->assertNotNull($response->json('related_artists.0.artwork.proxy_120'));
        $this->assertNull($response->json('related_artists.1.artwork'));
    }

    public function test_artist_image_is_the_photo_in_lists_and_related_rows_else_the_cover(): void
    {
        $this->processedCover('https://img.test/photo.jpg');
        $this->processedCover('https://img.test/cover.jpg');
        $main = $this->artist('Muse');
        $this->album($main, 'Absolution');
        $other = $this->artist('Coldplay');
        $this->album($other, 'Parachutes', cover: 'https://img.test/cover.jpg');
        \App\Models\Media\Metadata::create(['metadatable_type' => Artist::class, 'metadatable_id' => $other->id, 'key' => 'images', 'value' => json_encode(['thumb' => 'https://img.test/photo.jpg']), 'type' => 'json', 'source' => 'audiodb']);
        $this->similar($main, ['Coldplay']);

        $this->getJson("/api/library/artists/{$main->id}")->assertJsonPath('related_artists.0.artwork.hash', md5('https://img.test/photo.jpg'));
        $this->getJson('/api/library/artists')->assertJsonPath('data.0.artwork.hash', md5('https://img.test/photo.jpg'));

        $other->metadata()->delete();
        $this->getJson("/api/library/artists/{$main->id}")->assertJsonPath('related_artists.0.artwork.hash', md5('https://img.test/cover.jpg'));
    }

    public function test_related_artists_are_empty_without_lastfm_data_and_capped_at_twelve(): void
    {
        $main = $this->artist('Solo');
        $this->album($main, 'One');
        $this->getJson("/api/library/artists/{$main->id}")->assertOk()->assertJsonPath('related_artists', []);

        $names = [];
        foreach (range(1, 15) as $i) {
            $this->album($this->artist("Band $i"), 'LP');
            $names[] = "Band $i";
        }
        $this->similar($main, $names);

        $this->assertCount(12, $this->getJson("/api/library/artists/{$main->id}")->json('related_artists'));
    }

    // --- Browse ---

    public function test_artists_are_alphabetical_ignoring_the_and_only_with_albums(): void
    {
        $this->album($this->artist('The Beatles'), 'Abbey Road');
        $this->album($this->artist('ABBA'), 'Arrival');
        $this->album($this->artist('Coldplay'), 'Parachutes');
        $this->artist('No Albums');

        $this->getJson('/api/library/artists')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['ABBA', 'The Beatles', 'Coldplay'])
            ->assertJsonPath('next_cursor', null)
            ->assertJsonPath('data.0', [
                'id' => Artist::where('name', 'ABBA')->value('id'),
                'name' => 'ABBA',
                'album_count' => 1,
                'artwork' => null,
                'favorite' => false,
            ]);
    }

    public function test_artists_can_start_at_a_letter(): void
    {
        $this->album($this->artist('ABBA'), 'Arrival');
        $this->album($this->artist('The Beatles'), 'Abbey Road');
        $this->album($this->artist('Coldplay'), 'Parachutes');
        $this->album($this->artist('Muse'), 'Absolution');

        // "The Beatles" sorts under B
        $this->getJson('/api/library/artists?letter=B')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['The Beatles', 'Coldplay', 'Muse']);
        $this->getJson('/api/library/artists?letter=n')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/library/artists?letter=%23')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/library/artists?letter=AB')->assertUnprocessable();
    }

    public function test_artists_are_paged_by_an_opaque_cursor(): void
    {
        foreach (range(1, 52) as $i) {
            $this->album($this->artist(sprintf('Artist %02d', $i)), 'Album');
        }

        $first = $this->getJson('/api/library/artists')->assertJsonCount(50, 'data');
        $cursor = $first->json('next_cursor');
        $this->assertIsString($cursor);

        $this->getJson('/api/library/artists?cursor='.$cursor)
            ->assertJsonPath('data.*.name', ['Artist 51', 'Artist 52'])
            ->assertJsonPath('next_cursor', null);

        $this->getJson('/api/library/artists?cursor=nonsense')->assertStatus(422)->assertJsonValidationErrors('cursor');
    }

    private function playsOf(Track $track, int $times): void
    {
        $device = $this->device();
        foreach (range(1, $times) as $_) {
            Play::create(['device_id' => $device->id, 'track_id' => $track->id, 'source_type' => 'dlna', 'played_at' => now()]);
        }
    }

    public function test_artists_sort_by_plays_with_unplayed_last_and_name_then_id_as_ties(): void
    {
        $zed = $this->artist('Zed');
        $abba = $this->artist('Abba');
        $mid = $this->artist('The Mid');
        $none = $this->artist('Aaa Unplayed');
        $twin = $this->artist('Abbb');
        foreach ([$zed, $abba, $mid, $none, $twin] as $a) {
            $this->track($this->album($a, 'Album'), 'T');
        }
        $this->playsOf($zed->albums()->first()->tracks()->first(), 3);
        $this->playsOf($abba->albums()->first()->tracks()->first(), 1);
        $this->playsOf($mid->albums()->first()->tracks()->first(), 1);
        $this->playsOf($twin->albums()->first()->tracks()->first(), 1);

        $this->getJson('/api/library/artists?sort=plays')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$zed->id, $abba->id, $twin->id, $mid->id, $none->id])
            ->assertJsonPath('data.0.name', 'Zed');
    }

    public function test_artists_by_plays_page_stably_across_the_page_boundary(): void
    {
        foreach (range(1, 55) as $i) {
            $artist = $this->artist(sprintf('Artist %02d', $i));
            $track = $this->track($this->album($artist, 'Album'), 'T');
            $this->playsOf($track, $i % 3);
        }

        $first = $this->getJson('/api/library/artists?sort=plays')->assertJsonCount(50, 'data');
        $second = $this->getJson('/api/library/artists?sort=plays&cursor='.$first->json('next_cursor'))
            ->assertJsonCount(5, 'data')->assertJsonPath('next_cursor', null);

        $ids = array_merge($first->json('data.*.id'), $second->json('data.*.id'));
        $this->assertCount(55, array_unique($ids));
        $this->assertSame('Artist 02', $first->json('data.0.name'));
    }

    public function test_artists_default_order_is_unchanged_and_an_invalid_sort_is_rejected(): void
    {
        $b = $this->artist('Bravo');
        $a = $this->artist('Alpha');
        $this->playsOf($this->track($this->album($b, 'X'), 'T'), 4);
        $this->track($this->album($a, 'Y'), 'T');

        $this->getJson('/api/library/artists')->assertJsonPath('data.*.name', ['Alpha', 'Bravo']);
        $this->getJson('/api/library/artists?sort=name')->assertJsonPath('data.*.name', ['Alpha', 'Bravo']);
        $this->getJson('/api/library/artists?sort=bogus')->assertStatus(422)->assertJsonValidationErrors('sort');
    }

    public function test_albums_are_listed_by_name_and_sortable_and_only_with_tracks(): void
    {
        $zed = $this->artist('The Zed');
        $abba = $this->artist('Abba');
        $this->track($this->album($zed, 'Bravo', '2001-01-01'), 'One');
        $this->track($this->album($abba, 'Charlie', '2020-01-01'), 'One');
        $this->track($this->album($abba, 'Alpha'), 'One');
        $this->album($abba, 'Empty');

        $this->getJson('/api/library/albums')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Alpha', 'Bravo', 'Charlie'])
            ->assertJsonPath('data.0.artist_name', 'Abba')
            ->assertJsonPath('next_cursor', null);

        $this->getJson('/api/library/albums?sort=year')->assertJsonPath('data.*.name', ['Charlie', 'Bravo', 'Alpha']);
        $this->getJson('/api/library/albums?sort=artist')->assertJsonPath('data.*.name', ['Alpha', 'Charlie', 'Bravo']);
        $this->getJson('/api/library/albums?sort=added')->assertJsonPath('data.*.name', ['Alpha', 'Charlie', 'Bravo']);
        $this->getJson('/api/library/albums?sort=bogus')->assertUnprocessable()->assertJsonValidationErrors('sort');
    }

    public function test_albums_can_start_at_a_letter_by_name(): void
    {
        $artist = $this->artist('Someone');
        foreach (['1999', 'Alpha', 'bravo', 'Charlie', 'The Dawn', 'Echo'] as $name) {
            $this->track($this->album($artist, $name), 'One');
        }

        // Case-insensitive; "The " is not ignored for album names (as in the name sort)
        $this->getJson('/api/library/albums?letter=B')->assertOk()
            ->assertJsonPath('data.*.name', ['bravo', 'Charlie', 'Echo', 'The Dawn']);
        $this->getJson('/api/library/albums?letter=t')->assertOk()->assertJsonPath('data.*.name', ['The Dawn']);
        $this->getJson('/api/library/albums?letter=D')->assertOk()->assertJsonPath('data.*.name', ['Echo', 'The Dawn']);
        $this->getJson('/api/library/albums?letter=%23')->assertOk()->assertJsonCount(6, 'data');
        $this->getJson('/api/library/albums?letter=Z')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/library/albums?letter=AB')->assertUnprocessable()->assertJsonValidationErrors('letter');
        $this->getJson('/api/library/albums?letter=1')->assertUnprocessable();
    }

    public function test_albums_can_start_at_a_letter_by_artist_and_other_sorts_ignore_it(): void
    {
        $this->track($this->album($this->artist('ABBA'), 'Zzz', '2001-01-01'), 'One');
        $this->track($this->album($this->artist('The Beatles'), 'Yyy', '2002-01-01'), 'One');
        $this->track($this->album($this->artist('Coldplay'), 'Xxx', '2003-01-01'), 'One');

        // "The Beatles" sorts under B
        $this->getJson('/api/library/albums?sort=artist&letter=B')->assertOk()
            ->assertJsonPath('data.*.name', ['Yyy', 'Xxx']);
        $this->getJson('/api/library/albums?sort=artist&letter=%23')->assertJsonCount(3, 'data');
        // By name, "Y" is the album name
        $this->getJson('/api/library/albums?letter=Y')->assertJsonPath('data.*.name', ['Yyy', 'Zzz']);

        foreach (['year', 'added', 'plays'] as $sort) {
            $this->getJson('/api/library/albums?letter=Z&sort='.$sort)->assertOk()->assertJsonCount(3, 'data');
        }
    }

    public function test_albums_paging_continues_after_a_letter_jump_and_respects_scope(): void
    {
        $artist = $this->artist('Many');
        foreach (range(1, 70) as $i) {
            $this->track($this->album($artist, sprintf('A %02d', $i)), 'One');
        }
        foreach (range(1, 62) as $i) {
            $this->track($this->album($artist, sprintf('B %02d', $i)), 'One');
        }

        $first = $this->getJson('/api/library/albums?letter=B')->assertJsonCount(60, 'data');
        $first->assertJsonPath('data.0.name', 'B 01');
        $second = $this->getJson('/api/library/albums?cursor='.$first->json('next_cursor'))
            ->assertJsonPath('data.*.name', ['B 61', 'B 62'])
            ->assertJsonPath('next_cursor', null);
        $this->assertNull($second->json('next_cursor'));

        $this->getJson('/api/library/albums?scope=all&letter=B')->assertJsonPath('data.0.name', 'B 01');
    }

    public function test_albums_are_paged_by_an_opaque_cursor(): void
    {
        $artist = $this->artist('Many');
        foreach (range(1, 62) as $i) {
            $this->track($this->album($artist, sprintf('Album %02d', $i)), 'One');
        }

        $cursor = $this->getJson('/api/library/albums')->assertJsonCount(60, 'data')->json('next_cursor');
        $this->assertIsString($cursor);

        $this->getJson('/api/library/albums?cursor='.$cursor)
            ->assertJsonPath('data.*.name', ['Album 61', 'Album 62'])
            ->assertJsonPath('next_cursor', null);

        $this->getJson('/api/library/albums?cursor=nonsense')->assertStatus(422)->assertJsonValidationErrors('cursor');
    }

    public function test_artwork_is_the_small_object_or_null_and_queued_once(): void
    {
        Queue::fake();
        $artist = $this->artist('Muse');
        $this->album($artist, 'Absolution', cover: 'https://img.test/done.jpg');
        $this->processedCover('https://img.test/done.jpg');
        $pending = $this->album($this->artist('Other'), 'Pending', cover: 'https://img.test/new.jpg');

        $this->getJson('/api/library/artists')
            ->assertJsonPath('data.0.artwork', [
                'hash' => md5('https://img.test/done.jpg'),
                'proxy_120' => '/storage/a/120.jpg',
                'proxy_320' => '/storage/a/320.jpg',
                'colors' => [],
                'safe_colors' => [],
            ]);

        $this->getJson("/api/library/albums/{$pending->id}")->assertJsonPath('artwork', null);
        $this->getJson("/api/library/albums/{$pending->id}")->assertJsonPath('artwork', null);

        Queue::assertPushed(ProcessArtwork::class, 1);
    }

    public function test_artist_detail_lists_albums_newest_year_first_then_name(): void
    {
        $artist = $this->artist('Radiohead');
        $this->album($artist, 'Pablo Honey', '1993-02-22');
        $this->album($artist, 'Kid A', '2000-10-02');
        $this->album($artist, 'Amnesiac', '2000-06-05');
        $this->album($artist, 'Unknown Year');

        $this->getJson("/api/library/artists/{$artist->id}")
            ->assertOk()
            ->assertJsonPath('name', 'Radiohead')
            ->assertJsonPath('favorite', false)
            ->assertJsonPath('albums.*.name', ['Amnesiac', 'Kid A', 'Pablo Honey', 'Unknown Year'])
            ->assertJsonPath('albums.0', [
                'id' => Album::where('name', 'Amnesiac')->value('id'),
                'name' => 'Amnesiac',
                'artist_name' => 'Radiohead',
                'year' => 2000,
                'artwork' => null,
                'favorite' => false,
                'kind' => 'album',
            ]);
    }

    public function test_album_tracks_carry_their_own_number(): void
    {
        $album = $this->album($this->artist('The Weeknd'), 'Starboy', '2016-11-25');
        // Track 1 is not in the library; one track has no position and one is tagged 0.
        foreach ([['Untagged', []], ['Zero', ['track_number' => 0]], ['False Alarm', ['track_number' => 3, 'disc_number' => 1]], ['Party Monster', ['track_number' => 2, 'disc_number' => 1]]] as [$name, $position]) {
            $track = $this->track($album, $name);
            foreach ($position as $key => $value) {
                $track->metadata()->create(['key' => $key, 'value' => (string) $value, 'type' => 'int', 'source' => 'files']);
            }
        }

        $this->getJson("/api/library/albums/{$album->id}")
            ->assertOk()
            ->assertJsonPath('tracks.*.name', ['Party Monster', 'False Alarm', 'Untagged', 'Zero'])
            ->assertJsonPath('tracks.*.number', [2, 3, null, null])
            ->assertJsonPath('tracks.*.disc', [1, 1, null, null]);
    }

    public function test_album_detail(): void
    {
        $artist = $this->artist('Muse');
        $album = $this->album($artist, 'Absolution', '2003-09-15');
        $one = $this->track($album, 'Intro');
        $two = $this->track($album, 'Apocalypse Please', dlna: false);

        $this->getJson("/api/library/albums/{$album->id}")
            ->assertOk()
            ->assertExactJson([
                'id' => $album->id,
                'canonical_id' => $album->id,
                'name' => 'Absolution',
                'artist' => ['id' => $artist->id, 'name' => 'Muse'],
                'year' => 2003,
                'artwork' => null,
                'favorite' => false,
                'sources' => ['files'],
                'plays' => 0,
                'last_played_at' => null,
                'genres' => [],
                'details' => [
                    'label' => null, 'catalog_number' => null, 'release_type' => null, 'secondary_types' => [],
                    'release_date' => null, 'country' => null, 'track_count' => null, 'disc_count' => null,
                    'summary' => null, 'wikipedia_url' => null, 'format' => null, 'mood' => null, 'style' => null,
                    'theme' => null, 'rating' => null, 'tags' => [], 'credits' => [], 'discogs_url' => null,
                    'listeners' => null, 'playcount' => null, 'listeners_source' => null,
                ],
                'playable' => true,
                'tracks' => [
                    ['id' => $one->id, 'name' => 'Intro', 'duration' => 200, 'playable' => true, 'favorite' => false, 'plays' => 0, 'last_played_at' => null, 'number' => null, 'disc' => null, 'details' => ['genres' => [], 'quality' => null, 'credits' => [], 'isrc' => null, 'lyrics_language' => null, 'explicit' => null, 'popularity' => null, 'listeners' => null, 'playcount' => null, 'listeners_source' => null, 'analysis' => null, 'sections' => null, 'sections_reason' => null, 'stems' => null, 'vocal_ratio' => null, 'instrumental' => null, 'mood_curve' => null]],
                    ['id' => $two->id, 'name' => 'Apocalypse Please', 'duration' => 200, 'playable' => false, 'favorite' => false, 'plays' => 0, 'last_played_at' => null, 'number' => null, 'disc' => null, 'details' => ['genres' => [], 'quality' => null, 'credits' => [], 'isrc' => null, 'lyrics_language' => null, 'explicit' => null, 'popularity' => null, 'listeners' => null, 'playcount' => null, 'listeners_source' => null, 'analysis' => null, 'sections' => null, 'sections_reason' => null, 'stems' => null, 'vocal_ratio' => null, 'instrumental' => null, 'mood_curve' => null]],
                ],
            ]);

        // Per device: a device without a library path can play nothing.
        $bare = $this->device(FakeBareDriver::class);
        $this->getJson("/api/library/albums/{$album->id}?device_id={$bare->id}")
            ->assertJsonPath('playable', false)
            ->assertJsonPath('tracks.0.playable', false);
    }

    public function test_recent_lists_distinct_albums_by_last_play(): void
    {
        $device = $this->device();
        $artist = $this->artist('Muse');
        $old = $this->album($artist, 'Old');
        $new = $this->album($artist, 'New');
        $this->album($artist, 'Never Played');
        foreach ([[$old, 3], [$new, 2], [$old, 1]] as [$album, $daysAgo]) {
            Play::create(['device_id' => $device->id, 'track_id' => $this->track($album, 'T')->id, 'source_type' => 'dlna', 'played_at' => now()->subDays($daysAgo)]);
        }

        $this->getJson('/api/library/recent')->assertJsonPath('data.*.name', ['Old', 'New']);
        $this->getJson('/api/library/recent?limit=1')->assertJsonPath('data.*.name', ['Old']);
        $this->getJson('/api/library/recent?limit=101')->assertStatus(422);
    }

    // --- Search ---

    public function test_search_finds_artists_albums_and_tracks_by_name(): void
    {
        $muse = $this->artist('Muse');
        $absolution = $this->album($muse, 'Absolution');
        $this->track($absolution, 'Hysteria');
        $this->track($absolution, 'Apocalypse Please');
        $other = $this->album($this->artist('Abba'), 'Gold');
        $this->track($other, 'Waterloo');

        $this->getJson('/api/library/search?q=muse')
            ->assertOk()
            ->assertJsonPath('artists.*.name', ['Muse'])
            ->assertJsonPath('albums', [])
            ->assertJsonPath('tracks', []);

        $this->getJson('/api/library/search?q=ABSOL')
            ->assertOk()
            ->assertJsonPath('albums.*.name', ['Absolution'])
            ->assertJsonPath('albums.0.artist_name', 'Muse');

        $this->getJson('/api/library/search?q=hyster')
            ->assertOk()
            ->assertJsonPath('tracks.*.name', ['Hysteria'])
            ->assertJsonPath('tracks.0.album_id', $absolution->id)
            ->assertJsonPath('tracks.0.artist_name', 'Muse');
    }

    public function test_search_needs_two_characters_and_escapes_wildcards(): void
    {
        $this->album($this->artist('Muse'), 'Absolution');

        $this->getJson('/api/library/search?q=a')->assertStatus(422);
        $this->getJson('/api/library/search')->assertStatus(422);
        $this->getJson('/api/library/search?q=%25%25')->assertOk()->assertJsonPath('albums', []);
    }

    // --- Favorites ---

    public function test_favorites_can_be_set_and_listed_newest_first(): void
    {
        $artist = $this->artist('Muse');
        $first = $this->album($artist, 'First');
        $second = $this->album($artist, 'Second');

        $this->travel(-2)->minutes();
        $this->putJson("/api/library/albums/{$first->id}/favorite", ['favorite' => true])->assertExactJson(['favorite' => true, 'canonical_id' => $first->id]);
        $this->travelBack();
        $this->putJson("/api/library/albums/{$second->id}/favorite", ['favorite' => true])->assertOk();
        // Favoriting again keeps the original time.
        $this->putJson("/api/library/albums/{$first->id}/favorite", ['favorite' => true])->assertOk();
        $this->putJson("/api/library/artists/{$artist->id}/favorite", ['favorite' => true])->assertExactJson(['favorite' => true, 'canonical_id' => $artist->id]);

        $this->getJson('/api/library/favorites')
            ->assertOk()
            ->assertJsonPath('albums.*.name', ['Second', 'First'])
            ->assertJsonPath('albums.0.favorite', true)
            ->assertJsonPath('artists.0.name', 'Muse')
            ->assertJsonPath('artists.0.album_count', 2)
            ->assertJsonPath('artists.0.favorite', true);

        $this->putJson("/api/library/albums/{$second->id}/favorite", ['favorite' => false])->assertExactJson(['favorite' => false, 'canonical_id' => $second->id]);
        $this->getJson('/api/library/favorites')->assertJsonPath('albums.*.name', ['First']);
        $this->getJson("/api/library/albums/{$first->id}")->assertJsonPath('favorite', true);
        $this->putJson("/api/library/albums/{$first->id}/favorite", [])->assertStatus(422);
    }

    // --- Play on a device: DLNA ---

    public function test_play_album_over_dlna_from_a_start_track(): void
    {
        $device = $this->device();
        $album = $this->album($this->artist('Muse'), 'Absolution');
        $this->track($album, 'One');
        $two = $this->track($album, 'Two');
        $this->track($album, 'Three');

        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id, 'start_track_id' => $two->id])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'album' => 'Absolution']);

        $this->assertSame(['Two', 'Three'], FakeLibraryPlaybackDriver::$calls[0]['tracks']->pluck('name')->all());
    }

    public function test_play_album_shuffled_and_play_artist(): void
    {
        $device = $this->device();
        $artist = $this->artist('Muse');
        $album = $this->album($artist, 'Absolution');
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->track($album, $name);
        }

        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id, 'shuffle' => true])->assertOk();
        $this->assertEqualsCanonicalizing(['One', 'Two', 'Three'], FakeLibraryPlaybackDriver::$calls[0]['tracks']->pluck('name')->all());

        $this->postJson("/api/devices/{$device->id}/library/play-artist", ['artist_id' => $artist->id, 'shuffle' => false])
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'artist' => 'Muse']);
        $this->assertSame(['One', 'Two', 'Three'], FakeLibraryPlaybackDriver::$calls[1]['tracks']->pluck('name')->all());
    }

    public function test_play_album_errors(): void
    {
        $album = $this->album($this->artist('Muse'), 'No Streams');
        $this->track($album, 'Nothing', dlna: false);
        $other = $this->track($this->album($this->artist('X'), 'Other'), 'Elsewhere');

        $device = $this->device();
        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id])
            ->assertStatus(422)->assertJsonPath('error', 'not_playable');
        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id, 'start_track_id' => $other->id])
            ->assertStatus(422)->assertJsonValidationErrors('start_track_id');

        $bare = $this->device(FakeBareDriver::class);
        $this->postJson("/api/devices/{$bare->id}/library/play-artist", ['artist_id' => $album->artist_id])
            ->assertStatus(422)->assertJsonPath('error', 'not_playable');

        $gone = $this->device(state: State::Unreachable);
        $this->postJson("/api/devices/{$gone->id}/library/play-album", ['album_id' => $album->id])
            ->assertStatus(503)->assertJsonPath('error', 'unreachable');
    }

    // --- Play on a device: Spotify ---

    public function test_play_album_on_a_mapped_speaker_through_spotify(): void
    {
        $api = $this->spotifyApi();
        $device = $this->device(FakeBareDriver::class);
        DeviceMeta::create(['device_id' => $device->id, 'key' => 'spotify_connect_name', 'value' => 'Living Room Speaker']);
        $album = $this->album($this->artist('Muse'), 'Absolution');
        $this->track($album, 'One', dlna: false, spotifyId: 'one');
        $this->track($album, 'Two', dlna: false, spotifyId: 'two');

        $this->getJson("/api/devices/{$device->id}")->assertJsonPath('data.capabilities', ['library_playback']);

        $api->shouldReceive('getMyDevices')->andReturn(['devices' => [['id' => 'connect-1', 'name' => 'Living Room Speaker']]]);
        $api->shouldReceive('getTrack')->once()->with('spotify:track:one')->andReturn(['album' => ['uri' => 'spotify:album:xyz']]);
        $api->shouldReceive('play')->twice()->with('connect-1', Mockery::on(fn ($o) => $o['context_uri'] === 'spotify:album:xyz'))->andReturn(true);
        $api->shouldReceive('shuffle')->with(['state' => false, 'device_id' => 'connect-1'])->andReturn(true);

        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id])
            ->assertOk()->assertJsonPath('album', 'Absolution');

        // The album URI is stored, so it is looked up once.
        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id])->assertOk();
        $this->assertSame('spotify:album:xyz', $album->metadata()->where('key', 'spotify_album_uri')->value('value'));
    }

    public function test_play_artist_on_the_spotify_device_plays_the_track_uris(): void
    {
        $api = $this->spotifyApi();
        $spotify = $this->device(SpotifyDriver::class);
        $artist = $this->artist('Muse');
        $this->track($this->album($artist, 'A'), 'One', dlna: false, spotifyId: 'one');
        $this->track($this->album($artist, 'B'), 'Two', dlna: false, spotifyId: 'two');

        $api->shouldReceive('play')->once()->with('', ['uris' => ['spotify:track:one', 'spotify:track:two']])->andReturn(true);
        $api->shouldReceive('shuffle')->with(['state' => false])->andReturn(true);

        $this->postJson("/api/devices/{$spotify->id}/library/play-artist", ['artist_id' => $artist->id])->assertOk();
    }

    public function test_spotify_errors_are_502_and_a_missing_connect_device_too(): void
    {
        $api = $this->spotifyApi();
        $device = $this->device(FakeBareDriver::class);
        DeviceMeta::create(['device_id' => $device->id, 'key' => 'spotify_connect_name', 'value' => 'Living Room Speaker']);
        $album = $this->album($this->artist('Muse'), 'Absolution');
        $this->track($album, 'One', dlna: false, spotifyId: 'one');

        $api->shouldReceive('getMyDevices')->andReturn(['devices' => []]);

        $this->postJson("/api/devices/{$device->id}/library/play-album", ['album_id' => $album->id])
            ->assertStatus(502)
            ->assertJsonPath('error', 'driver_error');
    }

    public function test_a_mapped_speaker_has_no_library_playback_without_spotify(): void
    {
        $device = $this->device(FakeBareDriver::class);
        DeviceMeta::create(['device_id' => $device->id, 'key' => 'spotify_connect_name', 'value' => 'Living Room Speaker']);

        $this->getJson("/api/devices/{$device->id}")->assertJsonPath('data.capabilities', []);
    }

    public function test_the_web_pages_toggle_favorites(): void
    {
        $artist = $this->artist('Muse');
        $album = $this->album($artist, 'Absolution');

        $this->post("/albums/{$album->id}/favorite")->assertRedirect();
        $this->post("/artists/{$artist->id}/favorite")->assertRedirect();
        $this->assertNotNull($album->fresh()->favorited_at);
        $this->assertNotNull($artist->fresh()->favorited_at);

        $this->post("/albums/{$album->id}/favorite");
        $this->assertNull($album->fresh()->favorited_at);
        $this->get("/albums/{$album->id}")->assertOk()->assertSee('Add to favorites');
    }
}
