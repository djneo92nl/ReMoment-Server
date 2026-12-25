<?php

namespace Tests\Feature;

use App\Domain\Library\Enrichment;
use App\Jobs\EnrichAlbumAudioDb;
use App\Jobs\EnrichAlbumDiscogs;
use App\Jobs\EnrichArtistAudioDb;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Track;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** TheAudioDB and Discogs; ListenBrainz has its own test. */
class ExtraSourcesEnrichmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function records(): array
    {
        $artist = Artist::create(['name' => 'Band', 'source' => 'dlna']);
        $album = Album::create(['artist_id' => $artist->id, 'name' => 'LP', 'source' => 'dlna']);
        $track = Track::create(['artist_id' => $artist->id, 'album_id' => $album->id, 'name' => 'Song', 'source' => 'dlna']);

        return [$artist, $album, $track];
    }

    public function test_audiodb_stores_artist_images_mood_and_bio(): void
    {
        Http::fake(['theaudiodb.com/*' => Http::response(['artists' => [[
            'idArtist' => '111', 'strArtistThumb' => 'https://img.test/thumb.jpg', 'strArtistFanart' => 'https://img.test/fan.jpg',
            'strArtistLogo' => null, 'strMood' => 'Dreamy', 'strStyle' => 'Rock/Pop', 'strGenre' => 'Shoegaze',
            'strBiographyEN' => 'AudioDB bio.',
        ]]])]);
        [$artist] = $this->records();
        Enrichment::save($artist, 'mbid', 'art-1', 'string', Enrichment::MUSICBRAINZ);

        EnrichArtistAudioDb::dispatchSync($artist);

        $details = $artist->fresh()->details();
        $this->assertEquals((object) ['thumb' => 'https://img.test/thumb.jpg', 'fanart' => 'https://img.test/fan.jpg'], $details['images']);
        $this->assertSame('Dreamy', $details['mood']);
        $this->assertSame('AudioDB bio.', $details['bio'], 'last in line after Wikipedia and an earlier Last.fm bio');
        $this->assertSame(['Shoegaze', 'Rock/Pop'], $artist->genres());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'artist-mb.php?i=art-1'));
    }

    public function test_audiodb_uses_the_working_public_key_by_default(): void
    {
        $this->assertSame('123', config('metadata.audiodb_key'), 'the old public key "2" answers 404 for everything');
    }

    public function test_requeue_migration_clears_markers_without_data_only(): void
    {
        [$empty, $album] = $this->records();
        $full = Artist::create(['name' => 'Other', 'source' => 'dlna']);
        Enrichment::markDone($empty, Enrichment::AUDIODB);
        Enrichment::markDone($album, Enrichment::AUDIODB);
        Enrichment::markDone($full, Enrichment::AUDIODB);
        Enrichment::save($full, 'mood', 'Dreamy', 'string', Enrichment::AUDIODB);

        (require database_path('migrations/2026_10_12_120000_requeue_audiodb_after_dead_public_key.php'))->up();

        $this->assertFalse(Enrichment::isDone($empty, Enrichment::AUDIODB));
        $this->assertFalse(Enrichment::isDone($album, Enrichment::AUDIODB));
        $this->assertTrue(Enrichment::isDone($full, Enrichment::AUDIODB));
    }

    public function test_audiodb_album_and_missing_data(): void
    {
        Http::fake(['theaudiodb.com/*' => Http::sequence()
            ->push(['album' => [['idAlbum' => '5', 'strMood' => 'Sad', 'strTheme' => 'Rainy day', 'intScore' => '8.66', 'strDescriptionEN' => 'Described.']]])
            ->push(['album' => null]),
        ]);
        [$artist, $album] = $this->records();
        $other = Album::create(['artist_id' => $artist->id, 'name' => 'Other', 'source' => 'dlna']);
        Enrichment::save($album, 'release_group_mbid', 'rg-1', 'string', Enrichment::MUSICBRAINZ);
        Enrichment::save($other, 'release_group_mbid', 'rg-2', 'string', Enrichment::MUSICBRAINZ);

        EnrichAlbumAudioDb::dispatchSync($album);
        EnrichAlbumAudioDb::dispatchSync($other);

        $details = $album->fresh()->details();
        $this->assertSame('Sad', $details['mood']);
        $this->assertSame('Rainy day', $details['theme']);
        $this->assertSame(8.7, $details['rating']);
        $this->assertSame('Described.', $details['summary']);
        $this->assertTrue(Enrichment::isDone($other, Enrichment::AUDIODB), 'nothing there is still done');
    }

    public function test_discogs_needs_a_token_and_an_exact_title_match(): void
    {
        [, $album] = $this->records();

        EnrichAlbumDiscogs::dispatchSync($album);
        $this->assertFalse(Enrichment::isDone($album, Enrichment::DISCOGS), 'without a token nothing is asked or marked');

        config(['metadata.discogs_token' => 'tok']);
        Http::fake([
            'api.discogs.com/database/search*' => Http::response(['results' => [
                ['id' => 1, 'title' => 'Band - LP (Deluxe Tour Edition Box)'],
                ['id' => 2, 'title' => 'Band (3) - LP'],
            ]]),
            'api.discogs.com/releases/2' => Http::response([
                'id' => 2, 'uri' => 'https://www.discogs.com/release/2',
                'formats' => [['name' => 'Vinyl', 'descriptions' => ['LP', 'Album']]],
                'styles' => ['Shoegaze'], 'genres' => ['Rock'],
                'extraartists' => [
                    ['name' => 'Pro Ducer (2)', 'role' => 'Producer'],
                    ['name' => 'Mas Terer', 'role' => 'Mastered By [Assisted]'],
                    ['name' => 'Pro Ducer (2)', 'role' => 'Producer'],
                ],
            ]),
        ]);

        EnrichAlbumDiscogs::dispatchSync($album);

        $details = $album->fresh()->details();
        $this->assertSame('Vinyl, LP, Album', $details['format']);
        $this->assertSame('https://www.discogs.com/release/2', $details['discogs_url']);
        $this->assertSame(['Shoegaze', 'Rock'], $album->genres());
        $this->assertEquals((object) ['producer' => ['Pro Ducer'], 'mastered by' => ['Mas Terer']], $details['credits']);
        $this->assertTrue(Enrichment::isDone($album, Enrichment::DISCOGS));
    }

    public function test_queue_adds_the_album_and_artist_jobs_for_enabled_sources(): void
    {
        Queue::fake();
        config(['metadata.discogs_token' => 'tok']);
        [, , $track] = $this->records();

        Enrichment::queue($track->load('artist', 'album'));

        Queue::assertPushed(EnrichAlbumDiscogs::class);
        Queue::assertNotPushed(EnrichArtistAudioDb::class, 'needs the MusicBrainz id first');
        Queue::assertNotPushed(EnrichAlbumAudioDb::class);
    }

    public function test_unknown_albums_are_not_looked_up(): void
    {
        Queue::fake();
        $artist = Artist::create(['name' => 'Band', 'source' => 'dlna']);
        $album = Album::create(['artist_id' => $artist->id, 'name' => 'Unknown Album', 'source' => 'dlna']);

        $this->assertSame(0, Enrichment::queueAlbum($album));
        $this->assertSame(0, Enrichment::albumBacklog()->count());
    }

    public function test_pages_show_the_new_data(): void
    {
        [$artist, $album, $track] = $this->records();
        Enrichment::save($artist, 'images', json_encode(['thumb' => 'https://img.test/thumb.jpg']), 'json', Enrichment::AUDIODB);
        Enrichment::save($artist, 'mood', 'Dreamy', 'string', Enrichment::AUDIODB);
        Enrichment::save($artist, 'lastfm_listeners', '1200', 'int', Enrichment::LASTFM);
        Enrichment::save($artist, 'lastfm_playcount', '99000', 'int', Enrichment::LASTFM);
        Enrichment::save($album, 'format', 'Vinyl, LP', 'string', Enrichment::DISCOGS);
        Enrichment::save($album, 'rating', '8.7', 'float', Enrichment::AUDIODB);
        Enrichment::save($album, 'credits', json_encode([['role' => 'producer', 'name' => 'Pro Ducer']]), 'json', Enrichment::DISCOGS);
        Enrichment::save($track, 'lastfm_listeners', '10', 'int', Enrichment::LASTFM);
        Enrichment::save($track, 'lastfm_playcount', '20', 'int', Enrichment::LASTFM);

        $this->get("/artists/{$artist->id}")->assertOk()
            ->assertDontSee('https://img.test/thumb.jpg', false)->assertSee('Dreamy')->assertSee('1,200 listeners · 99,000 plays on Last.fm');
        $this->get("/albums/{$album->id}")->assertOk()
            ->assertSee('Vinyl, LP')->assertSee('★ 8.7 / 10')->assertSeeInOrder(['Credits', 'Producer', 'Pro Ducer'])
            ->assertSee('10 listeners · 20 plays');
    }
}
