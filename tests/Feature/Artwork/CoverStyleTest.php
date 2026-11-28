<?php

namespace Tests\Feature\Artwork;

use App\Domain\Library\PlaylistEditor;
use App\Livewire\PlaylistManager;
use App\Models\Media\Playlist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Choosing how a playlist's cover is made: editor, REST, web. */
class CoverStyleTest extends TestCase
{
    use RefreshDatabase;

    private function playlist(?array $images = null): Playlist
    {
        return Playlist::create(['name' => 'Evening', 'source' => 'local', 'images' => $images]);
    }

    public function test_the_editor_sets_the_style_and_a_new_seed(): void
    {
        $editor = app(PlaylistEditor::class);
        $playlist = $this->playlist();

        $this->assertTrue($editor->setCoverStyle($playlist, 'generated'));
        $this->assertSame(['generated', 0], [$playlist->fresh()->cover_style, (int) $playlist->fresh()->cover_seed]);

        $this->assertTrue($editor->setCoverStyle($playlist, 'generated', true));
        $this->assertSame(1, (int) $playlist->fresh()->cover_seed);

        $this->assertFalse($editor->setCoverStyle($playlist, 'banana'));
        $this->assertFalse($editor->setCoverStyle($playlist, 'own'), 'no image of its own');
        $this->assertSame('generated', $playlist->fresh()->cover_style);

        $withImage = $this->playlist([['url' => 'https://x.test/p.jpg']]);
        $this->assertTrue($editor->setCoverStyle($withImage, 'own'));
    }

    public function test_the_rest_route_sets_the_style_and_validates(): void
    {
        $playlist = $this->playlist();

        $this->putJson("/api/library/playlists/{$playlist->id}/cover", ['style' => 'generated', 'new_seed' => true])
            ->assertOk()->assertJsonPath('cover_style', 'generated')->assertJsonPath('cover_seed', 1);

        $this->putJson("/api/library/playlists/{$playlist->id}/cover", ['style' => 'own'])->assertStatus(422)->assertJsonPath('error', 'unsupported');
        $this->putJson("/api/library/playlists/{$playlist->id}/cover", ['style' => 'banana'])->assertStatus(422);
        $this->putJson('/api/library/playlists/999/cover', ['style' => 'mosaic'])->assertNotFound();
    }

    public function test_the_playlist_page_has_the_select_and_changes_it(): void
    {
        $this->actingAs(User::factory()->create());
        $playlist = $this->playlist();

        $this->get('/playlists/'.$playlist->id)->assertOk()->assertSee('Generated from its sound');

        Livewire::test(PlaylistManager::class, ['playlist' => $playlist])
            ->assertSet('coverStyle', 'mosaic')
            ->assertDontSee('Another variant')
            ->set('coverStyle', 'generated')
            ->assertSee('Another variant')
            ->call('newCover');

        $this->assertSame(['generated', 1], [$playlist->fresh()->cover_style, (int) $playlist->fresh()->cover_seed]);

        Livewire::test(PlaylistManager::class, ['playlist' => $playlist->fresh()])->set('coverStyle', 'own')->assertSet('coverStyle', 'generated');
    }
}
