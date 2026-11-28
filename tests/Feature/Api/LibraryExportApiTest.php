<?php

namespace Tests\Feature\Api;

use App\Models\File;
use App\Models\FileAnalysis;
use App\Models\FileEmbedding;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Metadata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesLibraryTracks;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/** The source side of an import between ReMoment servers (docs/api/library-export.md). */
class LibraryExportApiTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase, SignsInAsAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    private function album(): Album
    {
        $artist = Artist::create(['name' => 'Coldplay', 'source' => 'files']);

        return Album::create(['artist_id' => $artist->id, 'name' => 'Parachutes', 'source' => 'files']);
    }

    public function test_every_route_needs_the_admin_token(): void
    {
        $this->assertNeedsAdminToken([['GET', '/api/admin/library-export/manifest'], ['GET', '/api/admin/library-export/tracks'], ['GET', '/api/admin/library-export/tracks/1']]);
    }

    public function test_the_manifest_has_the_server_id_counts_and_models(): void
    {
        $track = $this->makeAnalysedTrack($this->album(), 'Yellow');
        $file = File::firstOrFail();
        FileEmbedding::create(['file_id' => $file->id, 'model' => 'discogs-effnet', 'dimensions' => 4, 'vector' => pack('g4', 1, 0, 0, 0), 'content_hash' => $file->hash]);
        $this->makeLibraryTrack(Album::first(), 'Only on the NAS', true, null, null, 'dlna:1');

        $this->getJson('/api/admin/library-export/manifest', $this->adminHeaders())->assertOk()
            ->assertJsonPath('data.format', 1)
            ->assertJsonPath('data.server_id', $this->getJson('/api/info')->json('server_id'))
            ->assertJsonPath('data.counts.tracks', 1)
            ->assertJsonPath('data.models.embedding.0.model', 'discogs-effnet');
        $this->assertNotNull($track);
    }

    public function test_a_record_carries_identity_file_analysis_embedding_and_knowledge_but_no_locations(): void
    {
        $album = $this->album();
        $track = $this->makeAnalysedTrack($album, 'Yellow', ['bpm' => 87.5, 'key' => 'C', 'mood_tags' => ['relaxed'], 'stages' => ['essentia' => ['version' => '3']]]);
        $file = File::firstOrFail();
        FileEmbedding::create(['file_id' => $file->id, 'model' => 'discogs-effnet', 'dimensions' => 4, 'vector' => pack('g4', 1, 0, 0, 0), 'content_hash' => $file->hash]);
        foreach ([['lyrics_plain', 'la la', 'lrclib'], ['external_id', 'spotify:track:abc', 'spotify'], ['genres', '["Rock"]', 'musicbrainz']] as [$key, $value, $source]) {
            Metadata::create(['metadatable_type' => $track->getMorphClass(), 'metadatable_id' => $track->id, 'key' => $key, 'value' => $value, 'type' => 'string', 'source' => $source]);
        }

        $record = $this->getJson('/api/admin/library-export/tracks/'.$track->id, $this->adminHeaders())->assertOk()->json('data');

        $this->assertSame(['title' => 'Yellow', 'artist' => 'Coldplay', 'album' => 'Parachutes'], array_intersect_key($record['identity'], array_flip(['title', 'artist', 'album'])));
        $this->assertSame($file->hash, $record['file']['sha256']);
        $this->assertSame('/stream/'.$track->id.'.flac', $record['file']['stream']);
        $this->assertSame(87.5, $record['analysis']['bpm']);
        $this->assertSame(['relaxed'], $record['analysis']['mood_tags']);
        $this->assertSame('3', $record['analysis']['stages']['essentia']['version']);
        $this->assertSame(pack('g4', 1, 0, 0, 0), base64_decode($record['embedding']['vector']));
        $this->assertEqualsCanonicalizing(['lyrics_plain', 'genres'], array_column($record['metadata'], 'key'));
    }

    public function test_pages_are_cursor_paged_and_only_local_tracks_are_listed(): void
    {
        $album = $this->album();
        $ids = collect(range(1, 5))->map(fn ($n) => $this->makeAnalysedTrack($album, "Song {$n}")->id)->all();
        $this->makeLibraryTrack($album, 'Only on the NAS', true, null, null, 'dlna:1');
        $headers = $this->adminHeaders();

        $first = $this->getJson('/api/admin/library-export/tracks?limit=2&embeddings=0', $headers)->assertOk();
        $this->assertSame(array_slice($ids, 0, 2), array_column($first->json('data'), 'id'));
        $this->assertNull($first->json('data.0.embedding'));

        $second = $this->getJson('/api/admin/library-export/tracks?limit=2&cursor='.$first->json('next_cursor'), $headers)->assertOk();
        $this->assertSame(array_slice($ids, 2, 2), array_column($second->json('data'), 'id'));

        $last = $this->getJson('/api/admin/library-export/tracks?limit=2&cursor='.$second->json('next_cursor'), $headers)->assertOk();
        $this->assertSame([$ids[4]], array_column($last->json('data'), 'id'));
        $this->assertNull($last->json('next_cursor'));
    }

    public function test_a_track_without_a_file_is_not_found(): void
    {
        $track = $this->makeLibraryTrack($this->album(), 'Only on the NAS', true, null, null, 'dlna:1');

        $this->getJson('/api/admin/library-export/tracks/'.$track->id, $this->adminHeaders())->assertNotFound();
        $this->assertNotNull(FileAnalysis::query());
    }
}
