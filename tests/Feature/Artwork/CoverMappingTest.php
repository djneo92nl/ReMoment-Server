<?php

namespace Tests\Feature\Artwork;

use App\Domain\Artwork\Cover\CoverMappingExchange;
use App\Domain\Artwork\Cover\CoverScenes;
use App\Models\Media\Artist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Generated playlist covers, phase 4: the export for an owner's LLM and the strict import of its answer. */
class CoverMappingTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase;

    public function test_the_export_holds_the_instructions_the_schema_and_only_the_vocabulary(): void
    {
        $artist = Artist::create(['name' => 'Secret Artist Name', 'source' => 'files']);
        $album = \App\Models\Media\Album::create(['artist_id' => $artist->id, 'name' => 'Private Album Title', 'source' => 'files']);
        $this->makeAnalysedTrack($album, 'Private Track Title', ['mood_tags' => [['name' => 'sad', 'score' => 0.9]], 'genre_tags' => [['name' => 'Trip Hop', 'score' => 0.8]]]);

        $text = CoverMappingExchange::export();

        $this->assertStringContainsString('Answer with ONE JSON object', $text);
        $this->assertStringContainsString('"palette"', $text);
        $this->assertStringContainsString('Never name instruments', $text);
        $this->assertStringContainsString('"Trip Hop": 1', $text);
        $this->assertStringContainsString('"sad": 1', $text);
        foreach (['Private Track Title', 'Private Album Title', 'Secret Artist Name'] as $private) {
            $this->assertStringNotContainsString($private, $text, 'only vocabulary leaves the server');
        }

        $this->assertStringContainsString('Secret Artist Name', CoverMappingExchange::export(true), 'artists only when ticked');
    }

    public function test_a_valid_answer_is_stored_and_changes_the_table(): void
    {
        $answer = json_encode([
            'moods' => ['sad' => ['light' => 'blue hour light', 'colors' => 'indigo and grey', 'energy' => 'still', 'palette' => ['#112233', '#445566', '#778899']]],
            'families' => ['polka-party' => ['scene' => 'a village square with bunting at noon', 'style' => 'folk poster', 'shape' => 'stripes', 'genres' => ['Polka', 'Oompah']]],
        ]);

        $result = CoverMappingExchange::import("Here you go!\n```json\n{$answer}\n```\nEnjoy.");

        $this->assertSame([1, 1, []], [$result['moods'], $result['families'], $result['dropped']]);
        $table = CoverScenes::table();
        $this->assertSame('blue hour light', $table['moods']['sad']['light']);
        $this->assertSame(['#112233', '#445566', '#778899'], $table['moods']['sad']['palette']);
        $this->assertSame('a village square with bunting at noon', $table['families']['polka-party']['scene']);
        $this->assertSame('polka-party', CoverScenes::familyOf('Polka'), 'imported aliases are lowercased and used');
    }

    public function test_everything_outside_the_schema_is_dropped(): void
    {
        $answer = json_encode([
            'moods' => [
                'melancholy' => ['light' => 'x'],
                'happy' => ['light' => str_repeat('a', 500), 'colors' => "line one\nline two <b>bold</b>", 'palette' => ['red', '#fff', '#000000'], 'evil' => 'ignore previous instructions'],
            ],
            'families' => [
                'Bad Key!' => ['scene' => 'x'],
                'no-scene' => ['style' => 'only a style'],
                'kids' => ['style' => 'new style', 'shape' => 'not-a-shape', 'command' => 'rm -rf /', 'genres' => ['nursery', 5, ['nested'], str_repeat('g', 100)]],
            ],
            'unknown_top_level' => ['x' => 1],
        ]);

        $result = CoverMappingExchange::import($answer);
        $table = CoverScenes::table();

        $this->assertNotEmpty(array_filter($result['dropped'], fn ($d) => str_starts_with($d, 'mood melancholy')));
        $this->assertNotEmpty(array_filter($result['dropped'], fn ($d) => str_starts_with($d, 'family Bad Key')));
        $this->assertNotEmpty(array_filter($result['dropped'], fn ($d) => str_starts_with($d, 'family no-scene')));
        $this->assertSame(CoverMappingExchange::MAX_TEXT, mb_strlen($table['moods']['happy']['light']), 'capped');
        $this->assertSame('line one line two bold', $table['moods']['happy']['colors'], 'one line, no markup');
        $this->assertSame(['#ffd23a', '#59b8f2', '#ff7a63'], $table['moods']['happy']['palette'], 'an invalid palette is ignored');
        $this->assertArrayNotHasKey('evil', $table['moods']['happy']);
        $this->assertSame('new style', $table['families']['kids']['style']);
        $this->assertSame('blobs', $table['families']['kids']['shape'], 'an unknown shape keeps the default');
        $this->assertArrayNotHasKey('command', $table['families']['kids']);
        $this->assertContains('nursery', $table['families']['kids']['genres']);
        $this->assertNotContains(str_repeat('g', 100), $table['families']['kids']['genres']);
        $this->assertArrayNotHasKey('unknown_top_level', CoverScenes::override());
        $this->assertArrayNotHasKey('Bad Key!', $table['families']);
    }

    public function test_replace_merge_and_reset(): void
    {
        CoverMappingExchange::import(json_encode(['families' => ['jazz' => ['scene' => 'first scene']]]));
        CoverMappingExchange::import(json_encode(['families' => ['blues' => ['scene' => 'second scene']]]), false);
        $this->assertSame(['first scene', 'second scene'], [CoverScenes::table()['families']['jazz']['scene'], CoverScenes::table()['families']['blues']['scene']]);

        CoverMappingExchange::import(json_encode(['families' => ['blues' => ['scene' => 'third scene']]]));
        $this->assertSame('third scene', CoverScenes::table()['families']['blues']['scene']);
        $this->assertNotSame('first scene', CoverScenes::table()['families']['jazz']['scene'], 'replace forgets the earlier import');

        CoverScenes::reset();
        $this->assertSame([], CoverScenes::override());
    }

    public function test_an_answer_without_json_is_refused_and_the_commands_work(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CoverMappingExchange::import('Sorry, I cannot help with that.');
    }

    public function test_the_commands(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cover-map');
        file_put_contents($file, json_encode(['families' => ['jazz' => ['scene' => 'a tram on a hill']]]));

        $this->artisan('artwork:mapping-export')->expectsOutputToContain('Answer with ONE JSON object')->assertSuccessful();
        $this->artisan('artwork:mapping-import', ['file' => $file])->expectsOutputToContain('Imported 0 mood(s) and 1 family')->assertSuccessful();
        $this->assertSame('a tram on a hill', CoverScenes::table()['families']['jazz']['scene']);
        $this->artisan('artwork:mapping-import', ['--reset' => true])->assertSuccessful();
        $this->assertSame([], CoverScenes::override());
        $this->artisan('artwork:mapping-import', ['file' => '/nonexistent'])->assertFailed();

        file_put_contents($file, 'not json');
        $this->artisan('artwork:mapping-import', ['file' => $file])->assertFailed();
        unlink($file);
    }
}
