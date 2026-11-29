<?php

namespace Tests\Feature;

use App\Domain\Owner\Owners;
use App\Domain\Owner\Ownerships;
use App\Domain\Storage\LibraryFiles;
use App\Jobs\ProcessLibraryUpload;
use App\Models\File;
use App\Models\LibraryOwner;
use App\Models\Media\Album;
use App\Models\Media\Artist;
use App\Models\Media\Track;
use App\Models\StorageLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Fs;
use Tests\Support\MakesLibraryTracks;
use Tests\TestCase;

/** Multi-user phase 2: who has which track in their library. */
class OwnershipTest extends TestCase
{
    use MakesLibraryTracks, RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
        Cache::flush();
        $this->base = sys_get_temp_dir().'/remoment-own-'.uniqid();
        Fs::makeDirectory($this->base.'/library', 0777, true);
        StorageLocation::create(['name' => 'library', 'driver' => 'local', 'role' => 'library', 'config' => ['root' => $this->base.'/library']]);
    }

    protected function tearDown(): void
    {
        Fs::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function owner(string $name = 'Anna'): LibraryOwner
    {
        return app(Owners::class)->create($name);
    }

    private function track(string $name = 'Yellow'): Track
    {
        $artist = Artist::firstOrCreate(['name' => 'Coldplay'], ['source' => 'files']);
        $album = Album::firstOrCreate(['artist_id' => $artist->id, 'name' => 'Parachutes', 'source' => 'files']);

        return $this->makeAnalysedTrack($album, $name);
    }

    private function wav(int $samples = 8000): string
    {
        $data = str_repeat(chr(0x80), $samples);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8).'data'.pack('V', strlen($data)).$data;
    }

    public function test_add_and_ownership_are_per_track_and_idempotent(): void
    {
        $track = $this->track();
        [$anna, $bob] = [$this->owner('Anna'), $this->owner('Bob')];

        $this->assertTrue(app(Ownerships::class)->add($anna, $track));
        $this->assertFalse(app(Ownerships::class)->add($anna, $track));
        app(Ownerships::class)->add($bob, $track);

        $this->assertSame(['Anna', 'Bob'], app(Ownerships::class)->ownersOf($track)->pluck('name')->all());
        $this->assertSame(1, app(Ownerships::class)->tracksOf($anna)->count());
    }

    public function test_removing_the_last_link_deletes_the_track_and_others_keep_it(): void
    {
        $track = $this->track();
        [$anna, $bob] = [$this->owner('Anna'), $this->owner('Bob')];
        app(Ownerships::class)->add($anna, $track);
        app(Ownerships::class)->add($bob, $track);

        $this->assertSame(['removed' => true, 'deleted' => false], app(Ownerships::class)->remove($anna, $track));
        $this->assertNotNull(Track::find($track->id));
        $this->assertSame(['removed' => false, 'deleted' => false], app(Ownerships::class)->remove($anna, $track));

        $this->assertSame(['removed' => true, 'deleted' => true], app(Ownerships::class)->remove($bob, $track));
        $this->assertNull(Track::find($track->id));
    }

    public function test_a_track_nobody_owned_is_never_deleted_by_a_removal(): void
    {
        $track = $this->track();

        $this->assertSame(['removed' => false, 'deleted' => false], app(Ownerships::class)->remove($this->owner(), $track));
        $this->assertNotNull(Track::find($track->id));
    }

    public function test_adopt_gives_the_first_profile_every_unowned_local_track_and_can_be_undone(): void
    {
        $a = $this->track('One');
        $b = $this->track('Two');
        $this->makeLibraryTrack($a->album, 'Only on the NAS', true, null, null, 'dlna:1');
        $anna = $this->owner('Anna');
        app(Ownerships::class)->add($this->owner('Bob'), $b);

        $this->artisan('owners:adopt', ['name' => 'Anna'])->expectsOutputToContain('1 track(s) added')->assertSuccessful();

        $this->assertSame([$a->id], app(Ownerships::class)->tracksOf($anna)->pluck('tracks.id')->all(), 'a track somebody owns is left alone, a DLNA-only one is not local');
        $this->artisan('owners:adopt', ['name' => 'Anna', '--undo' => true])->expectsOutputToContain('1 track(s) taken out')->assertSuccessful();
        $this->assertSame(0, app(Ownerships::class)->tracksOf($anna)->count());
        $this->artisan('owners:adopt', ['name' => 'Nobody', '--undo' => true])->assertFailed();

        $this->artisan('owners:adopt', ['name' => 'Carl'])->assertSuccessful();   // made on the way
        $this->assertNotNull(LibraryOwner::where('slug', 'carl')->first());
    }

    public function test_deleting_a_profile_hands_its_tracks_to_house(): void
    {
        $track = $this->track();
        $anna = $this->owner('Anna');
        app(Ownerships::class)->add($anna, $track);

        $this->assertTrue(app(Owners::class)->delete($anna));

        $this->assertSame(['House'], app(Ownerships::class)->ownersOf($track)->pluck('name')->all());
        $this->assertSame(1, DB::table('library_ownerships')->count());
    }

    public function test_an_upload_claims_the_track_and_a_duplicate_only_adds_a_link(): void
    {
        [$anna, $bob] = [$this->owner('Anna'), $this->owner('Bob')];
        $files = app(LibraryFiles::class);

        $first = $files->upload('song.wav', $this->stream($this->wav()), $anna);
        $second = $files->upload('copy.wav', $this->stream($this->wav()), $bob);

        $this->assertSame($first->id, $second->id, 'same bytes, one file');
        $this->assertSame(1, File::count());
        $track = $first->tracks()->firstOrFail();
        $this->assertSame(['Anna', 'Bob'], app(Ownerships::class)->ownersOf($track)->pluck('name')->all());
        $this->assertCount(1, Fs::allFiles($this->base.'/library'));
    }

    public function test_the_browser_upload_job_records_the_owner_and_the_duplicate(): void
    {
        $anna = $this->owner('Anna');
        $files = app(LibraryFiles::class);
        $existing = $files->upload('song.wav', $this->stream($this->wav()));
        $this->assertSame(0, DB::table('library_ownerships')->count(), 'no owner given: nobody owns it');

        [$location, $path] = $files->stageUpload('again.wav', $this->stream($this->wav()));
        $id = \App\Domain\Storage\LibraryUploads::start('again.wav', 8044)['id'];
        (new ProcessLibraryUpload($id, $location->id, $path, $anna->id))->handle($files);

        $row = \App\Domain\Storage\LibraryUploads::find($id);
        $this->assertTrue($row['duplicate']);
        $this->assertSame('Anna', $row['owner']);
        $this->assertSame(['Anna'], app(Ownerships::class)->ownersOf($existing->tracks()->firstOrFail())->pluck('name')->all());
        $this->assertSame(1, File::count());
        Bus::fake();
    }

    public function test_the_api_adds_and_removes_as_the_acting_owner_and_refuses_a_guest(): void
    {
        $track = $this->track();
        $this->owner('Anna');
        $this->owner('Bob');

        $this->postJson("/api/library/tracks/{$track->id}/ownership")->assertStatus(401)->assertJsonPath('error', 'owner_required');
        $this->deleteJson("/api/library/tracks/{$track->id}/ownership")->assertStatus(401);

        $this->postJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'anna'])->assertCreated()->assertJsonPath('owners.0.slug', 'anna');
        $this->postJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'anna'])->assertOk()->assertJsonPath('added', false);
        $this->postJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'bob'])->assertCreated();
        $this->getJson("/api/library/tracks/{$track->id}/owners")->assertOk()->assertJsonCount(2, 'data');

        $this->deleteJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'bob'])->assertOk()->assertJsonPath('deleted', false);
        $this->deleteJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'bob'])->assertNotFound()->assertJsonPath('error', 'not_in_library');
        $this->deleteJson("/api/library/tracks/{$track->id}/ownership", [], ['X-Owner' => 'anna'])->assertOk()->assertJsonPath('deleted', true);
        $this->assertNull(Track::find($track->id));
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    private function scanOneFile(string $name = 'one.wav'): void
    {
        file_put_contents($this->base.'/library/'.$name, $this->wav(8000 + strlen($name) * 10));
        app(\App\Services\Local\LocalLibraryScanner::class)->scan(StorageLocation::library());
    }

    public function test_a_scan_leaves_tracks_unowned_while_there_are_no_profiles(): void
    {
        $this->scanOneFile();

        $this->assertSame(1, File::count());
        $this->assertSame(0, DB::table('library_ownerships')->count());
        $this->assertNull(LibraryOwner::where('is_house', true)->first(), 'no House appears by itself');
    }

    public function test_a_scan_puts_new_files_with_house_or_the_locations_owner(): void
    {
        $anna = $this->owner('Anna');

        $this->scanOneFile('one.wav');
        $this->assertSame(['House'], app(Ownerships::class)->ownersOf(File::firstOrFail()->tracks()->firstOrFail())->pluck('name')->all());

        StorageLocation::library()->update(['library_owner_id' => $anna->id]);
        $this->scanOneFile('another-one.wav');
        $second = File::where('path', 'like', '%another%')->orWhere('path', 'like', '%Unknown%')->get()->last();
        $this->assertContains('Anna', DB::table('library_ownerships')->join('library_owners', 'library_owners.id', '=', 'library_ownerships.library_owner_id')->pluck('name')->all());
        $this->assertNotNull($second);

        // A rescan adds no link to files already seen.
        $before = DB::table('library_ownerships')->count();
        app(\App\Services\Local\LocalLibraryScanner::class)->scan(StorageLocation::library());
        $this->assertSame($before, DB::table('library_ownerships')->count());
    }
}
