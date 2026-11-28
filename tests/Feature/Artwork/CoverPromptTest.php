<?php

namespace Tests\Feature\Artwork;

use App\Domain\Artwork\Cover\CoverPrompt;
use App\Domain\Artwork\Cover\CoverScenes;
use App\Domain\Artwork\Cover\CoverSignature;
use App\Models\File;
use App\Models\FileAnalysis;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Playlist;
use App\Models\Media\Track;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Generated playlist covers, phase 1: signature, scene table and prompt builder (no model involved). */
class CoverPromptTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase;

    private function playlist(array $analysis, string $artist = 'Massive Attack', ?string $year = '1998-04-20', int $tracks = 4): Playlist
    {
        $a = Artist::firstOrCreate(['name' => $artist], ['source' => 'files']);
        $album = Album::firstOrCreate(['artist_id' => $a->id, 'name' => 'Album', 'source' => 'files'], ['released_at' => $year]);
        $playlist = Playlist::create(['name' => 'Evening '.uniqid(), 'source' => 'local']);
        foreach (range(1, $tracks) as $n) {
            $track = $this->makeAnalysedTrack($album, "Song {$n} ".uniqid(), $analysis);
            $playlist->tracks()->attach($track->id, ['position' => $n]);
        }

        return $playlist;
    }

    public function test_aliases_resolve_to_a_family_and_the_longest_alias_wins(): void
    {
        $this->assertSame('jazz', CoverScenes::familyOf('Jazz'));
        $this->assertSame('alternative', CoverScenes::familyOf('Indie Rock'), 'indie beats rock');
        $this->assertSame('trip-hop', CoverScenes::familyOf('Trip Hop'));
        $this->assertSame('house-techno', CoverScenes::familyOf('Deep House'));
        $this->assertSame('rock', CoverScenes::familyOf('Hard Rock'), 'exact alias');
        $this->assertNull(CoverScenes::familyOf('Zydeco Accordion Polka'));
        $this->assertNull(CoverScenes::familyOf(''));
    }

    public function test_the_default_table_covers_the_closed_mood_vocabulary(): void
    {
        $this->assertEqualsCanonicalizing(['party', 'aggressive', 'relaxed', 'electronic', 'acoustic', 'sad', 'happy'], CoverScenes::moodKeys());
        $table = CoverScenes::table();
        $this->assertGreaterThanOrEqual(25, count($table['families']));
        $this->assertArrayHasKey($table['fallback_family'], $table['families']);
        foreach ($table['families'] as $key => $family) {
            $this->assertNotEmpty($family['scene'], $key);
            $this->assertNotEmpty($family['genres'], $key);
        }
    }

    public function test_the_signature_summarises_the_playlist_in_buckets(): void
    {
        $playlist = $this->playlist(['bpm' => 87.4, 'arousal' => 0.31, 'valence' => 0.22, 'mode' => 'minor',
            'mood_tags' => [['name' => 'sad', 'score' => 0.9], ['name' => 'relaxed', 'score' => 0.6]], 'genre_tags' => [['name' => 'Trip Hop', 'score' => 0.8]]]);

        $signature = CoverSignature::forPlaylist($playlist);
        $facts = $signature->facts;

        $this->assertSame([4, 4], [$facts['tracks'], $facts['analysed']]);
        $this->assertSame(90, $facts['bpm']);
        $this->assertSame(0.4, $facts['arousal'], '0.31 rounds to the nearest fifth');
        $this->assertSame(0.2, $facts['valence']);
        $this->assertSame(0.0, $facts['major']);
        $this->assertSame([1990], $facts['decades']);
        $this->assertSame(['Massive Attack'], $facts['artists']);
        $this->assertSame('sad', $signature->mood());
        $this->assertSame('trip-hop', $signature->family());
        $this->assertSame(1990, $signature->era());
    }

    public function test_the_prompt_is_a_scene_with_light_colours_era_and_style(): void
    {
        $prompt = CoverPrompt::build(CoverSignature::forPlaylist($this->playlist(['bpm' => 87, 'arousal' => 0.3, 'valence' => 0.2, 'mode' => 'minor',
            'mood_tags' => [['name' => 'sad', 'score' => 0.9]], 'genre_tags' => [['name' => 'Trip Hop', 'score' => 0.8]]])));

        $this->assertStringContainsString('foggy bridge', $prompt, 'a concrete scene, not mood words');
        $this->assertStringContainsString('overcast grey light', $prompt);
        $this->assertStringContainsString('nineties photograph look', $prompt);
        $this->assertStringContainsString('no lettering', $prompt);
        $this->assertStringNotContainsString('Massive Attack', $prompt, 'artists are never in the prompt');
        $this->assertStringNotContainsString('Evening', $prompt, 'the title is not in the prompt');
        $this->assertLessThanOrEqual(600, mb_strlen($prompt));
    }

    public function test_the_default_prompts_name_no_instruments(): void
    {
        $words = ['guitar', 'piano', 'trumpet', 'bass', 'drum', 'violin', 'saxophone', 'microphone'];
        $table = CoverScenes::table();

        foreach ($table['families'] as $key => $family) {
            foreach ($words as $word) {
                $this->assertStringNotContainsString($word, $family['scene'].' '.$family['style'], "{$key}: a model draws it literally");
            }
        }
    }

    public function test_free_form_genres_stand_in_when_nothing_is_analysed(): void
    {
        $playlist = $this->playlist([], 'Miles Davis', '1959-08-17');
        $genre = \App\Models\Media\Genre::forKey('jazz', 'Jazz');
        Track::all()->each(fn (Track $t) => $t->genreRelation()->attach($genre));

        $signature = CoverSignature::forPlaylist($playlist);

        $this->assertNull($signature->mood());
        $this->assertSame('jazz', $signature->family());
        $this->assertStringContainsString('late night cafe', CoverPrompt::build($signature));
        $this->assertStringContainsString('mid century print look', CoverPrompt::build($signature));
    }

    public function test_no_data_at_all_falls_back_to_a_default_family(): void
    {
        $empty = new CoverSignature(['tracks' => 0, 'analysed' => 0, 'moods' => [], 'genres' => [], 'free_genres' => [], 'bpm' => null, 'arousal' => null, 'valence' => null, 'major' => null, 'decades' => [], 'artists' => []]);

        $prompt = CoverPrompt::build($empty);

        $this->assertStringContainsString(CoverScenes::table()['families'][CoverScenes::table()['fallback_family']]['scene'], ucfirst($prompt) === $prompt ? mb_strtolower($prompt) : $prompt);
    }

    public function test_the_hash_ignores_small_changes_and_follows_big_ones(): void
    {
        $base = ['bpm' => 87.4, 'arousal' => 0.31, 'valence' => 0.22, 'mode' => 'minor', 'mood_tags' => [['name' => 'sad', 'score' => 0.9]], 'genre_tags' => [['name' => 'Trip Hop', 'score' => 0.8]]];
        $hash = CoverSignature::forPlaylist($this->playlist($base))->hash();

        // One more track of the same character does not change it.
        $same = $this->playlist($base, 'Massive Attack', '1998-04-20', 5);
        $this->assertSame($hash, CoverSignature::forPlaylist($same)->hash());

        // A very different playlist does.
        $other = $this->playlist(['bpm' => 140, 'arousal' => 0.9, 'valence' => 0.9, 'mode' => 'major', 'mood_tags' => [['name' => 'party', 'score' => 0.9]], 'genre_tags' => [['name' => 'House', 'score' => 0.9]]], 'Daft Punk', '2001-03-12');
        $this->assertNotSame($hash, CoverSignature::forPlaylist($other)->hash());
    }

    public function test_an_owner_override_replaces_single_keys_and_can_be_reset(): void
    {
        Setting::set(CoverScenes::OVERRIDE_SETTING, json_encode(['families' => ['jazz' => ['scene' => 'a tram on a hill at dusk']], 'moods' => ['sad' => ['light' => 'blue hour light']]]));

        $table = CoverScenes::table();
        $this->assertSame('a tram on a hill at dusk', $table['families']['jazz']['scene']);
        $this->assertSame('film noir photograph', $table['families']['jazz']['style'], 'untouched keys stay');
        $this->assertSame('blue hour light', $table['moods']['sad']['light']);
        $this->assertSame('jazz', CoverScenes::familyOf('Bebop'), 'aliases survive an override');

        CoverScenes::reset();
        $this->assertSame('a rainy window of a late night cafe with a single lit table', CoverScenes::table()['families']['jazz']['scene']);
        $this->assertNotNull(File::query());
        $this->assertNotNull(FileAnalysis::query());
    }
}
