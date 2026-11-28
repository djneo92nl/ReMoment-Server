<?php

namespace Tests\Feature\Artwork;

use App\Domain\Artwork\ArtworkCache;
use App\Domain\Artwork\Cover\CoverScenes;
use App\Domain\Artwork\Cover\GeneratedCover;
use App\Domain\Artwork\Cover\ProceduralCoverRenderer;
use App\Domain\Artwork\PlaylistArtwork;
use App\Jobs\ProcessArtwork;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Playlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Generated playlist covers, phase 2: the procedural renderer, the pseudo URL, cover_style and the ProcessArtwork path. */
class GeneratedCoverTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase;

    private const PARAMS = ['mood' => 'sad', 'family' => 'trip-hop', 'era' => 1990, 'bpm' => 90, 'arousal' => 0.4, 'valence' => 0.2, 'seed' => 0];

    private function playlist(string $style = 'generated', int $seed = 0): Playlist
    {
        $artist = Artist::firstOrCreate(['name' => 'Massive Attack'], ['source' => 'files']);
        $album = Album::firstOrCreate(['artist_id' => $artist->id, 'name' => 'Mezzanine', 'source' => 'files'], ['released_at' => '1998-04-20']);
        $playlist = Playlist::create(['name' => 'Evening '.uniqid(), 'source' => 'local', 'cover_style' => $style, 'cover_seed' => $seed]);
        $track = $this->makeAnalysedTrack($album, 'Teardrop '.uniqid(), ['bpm' => 87, 'arousal' => 0.3, 'valence' => 0.2, 'mode' => 'minor',
            'mood_tags' => [['name' => 'sad', 'score' => 0.9]], 'genre_tags' => [['name' => 'Trip Hop', 'score' => 0.8]]]);
        $playlist->tracks()->attach($track->id, ['position' => 1]);

        return $playlist;
    }

    public function test_the_pseudo_url_is_the_hash_of_the_parameters(): void
    {
        $url = GeneratedCover::url(self::PARAMS);

        $this->assertTrue(GeneratedCover::isUrl($url));
        $this->assertFalse(PlaylistArtwork::isCompositeUrl($url));
        $this->assertTrue(GeneratedCover::matches($url, [GeneratedCover::encode(self::PARAMS)]));
        $this->assertFalse(GeneratedCover::matches($url, [GeneratedCover::encode(['seed' => 1] + self::PARAMS)]));
        $this->assertFalse(GeneratedCover::matches($url, []));
        $this->assertNotSame($url, GeneratedCover::url(['seed' => 1] + self::PARAMS), 'a new seed is a new cover');
    }

    public function test_the_renderer_is_deterministic_square_and_different_per_seed(): void
    {
        $a = ProceduralCoverRenderer::render(self::PARAMS, 128);

        $this->assertSame($a, ProceduralCoverRenderer::render(self::PARAMS, 128));
        $this->assertNotSame($a, ProceduralCoverRenderer::render(['seed' => 3] + self::PARAMS, 128));
        $this->assertSame([128, 128, IMAGETYPE_PNG], array_slice(getimagesizefromstring($a), 0, 3));
        // The default is the size of the mosaic.
        $this->assertSame(1024, getimagesizefromstring(ProceduralCoverRenderer::render(self::PARAMS))[0]);
    }

    public function test_every_family_and_mood_renders_and_unknown_ones_fall_back(): void
    {
        foreach (array_keys(CoverScenes::table()['families']) as $family) {
            $png = ProceduralCoverRenderer::render(['family' => $family, 'mood' => 'party', 'arousal' => 0.8, 'valence' => 0.9], 128);
            $this->assertSame(128, getimagesizefromstring($png)[0], $family);
        }
        foreach (CoverScenes::moodKeys() as $mood) {
            $this->assertSame(128, getimagesizefromstring(ProceduralCoverRenderer::render(['mood' => $mood, 'family' => 'jazz'], 128))[0], $mood);
        }
        $this->assertSame(128, getimagesizefromstring(ProceduralCoverRenderer::render(['mood' => 'nope', 'family' => 'nope'], 128))[0]);
        $this->assertSame(128, getimagesizefromstring(ProceduralCoverRenderer::render([], 128))[0]);
    }

    public function test_a_generated_playlist_gets_the_generated_cover_and_the_default_stays_the_mosaic(): void
    {
        $generated = $this->playlist('generated');
        $mosaic = $this->playlist('mosaic');

        $choice = PlaylistArtwork::choose(collect([$generated->fresh()]))[$generated->id];
        $this->assertSame(GeneratedCover::FROM, $choice['from']);
        $this->assertTrue(GeneratedCover::isUrl($choice['url']));
        $this->assertTrue(GeneratedCover::matches($choice['url'], $choice['sources']));
        $params = json_decode($choice['sources'][0], true);
        $this->assertSame(['trip-hop', 'sad', 1990], [$params['family'], $params['mood'], $params['era']]);

        $this->assertNull(PlaylistArtwork::choose(collect([$mosaic->fresh()]))[$mosaic->id], 'no album covers: the mosaic has nothing to show');
        $this->assertSame('mosaic', Playlist::create(['name' => 'x', 'source' => 'local'])->fresh()->cover_style);
    }

    public function test_a_new_seed_changes_the_cover_and_a_partial_select_stays_the_mosaic(): void
    {
        $playlist = $this->playlist('generated');
        $first = PlaylistArtwork::choose(collect([$playlist->fresh()]))[$playlist->id]['url'];

        $playlist->update(['cover_seed' => 1]);
        $second = PlaylistArtwork::choose(collect([$playlist->fresh()]))[$playlist->id]['url'];
        $this->assertNotSame($first, $second);

        $partial = Playlist::query()->select(['id', 'images'])->find($playlist->id);
        $this->assertNull(PlaylistArtwork::choose(collect([$partial]))[$playlist->id]);
    }

    public function test_the_job_draws_the_cover_through_the_normal_artwork_pipeline(): void
    {
        Storage::fake('public');
        Cache::flush();
        $url = GeneratedCover::url(self::PARAMS);

        (new ProcessArtwork($url, [GeneratedCover::encode(self::PARAMS)]))->handle();

        $this->assertTrue(ArtworkCache::has($url));
        $dir = 'artwork/'.md5($url);
        foreach (['512.jpg', '320.jpg', '120.jpg'] as $file) {
            $bytes = Storage::disk('public')->get("{$dir}/{$file}");
            $this->assertStringContainsString("\xFF\xC0", $bytes, "{$file} is not baseline");
            $this->assertStringNotContainsString("\xFF\xC2", $bytes, "{$file} is progressive (the ESP32 cannot read it)");
        }
        $this->assertCount(5, ArtworkCache::get($url)['safe_colors']);
    }

    public function test_a_generated_url_without_its_parameters_is_skipped(): void
    {
        Storage::fake('public');
        $url = GeneratedCover::url(self::PARAMS);

        (new ProcessArtwork($url))->handle();
        (new ProcessArtwork($url, [GeneratedCover::encode(['seed' => 9] + self::PARAMS)]))->handle();

        $this->assertNull(ArtworkCache::get($url));
    }
}
