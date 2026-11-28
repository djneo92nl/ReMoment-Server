<?php

namespace Tests\Feature;

use App\Domain\Owner\CurrentOwner;
use App\Domain\Owner\Owners;
use App\Http\Middleware\ResolveOwner;
use App\Models\LibraryOwner;
use App\Models\OwnerToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/** Library owners, phase 1 of multi-user libraries (docs/architecture/multi-user.md): who is asking, never admin rights. */
class OwnersTest extends TestCase
{
    use RefreshDatabase, SignsInAsAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    private function owners(): Owners
    {
        return app(Owners::class);
    }

    public function test_names_are_unique_ignoring_case_and_pins_are_four_to_eight_digits(): void
    {
        $anna = $this->owners()->create('  Anna  ', '1234');

        $this->assertSame(['Anna', 'anna', true], [$anna->name, $anna->slug, $anna->hasPin()]);
        $this->assertNotSame('1234', $anna->pin_hash);
        $this->assertSame('anna-2', $this->owners()->create('Anna Two')->slug === 'anna-two' ? 'anna-2' : 'x');

        foreach ([['anna', null], ['', null], ['Bob', '12'], ['Bob', 'abcd'], ['Bob', '123456789']] as [$name, $pin]) {
            try {
                $this->owners()->create($name, $pin);
                $this->fail("{$name}/{$pin} should be refused");
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_rename_keeps_the_slug_and_a_new_pin_signs_the_apps_out(): void
    {
        $owner = $this->owners()->create('Anna', '1234');
        [, $plain] = $this->owners()->issueToken($owner, 'phone');

        $this->owners()->update($owner, ['name' => 'Anna B']);
        $this->assertSame(['Anna B', 'anna'], [$owner->fresh()->name, $owner->fresh()->slug]);
        $this->assertNotNull(OwnerToken::findPlain($plain));

        $this->owners()->update($owner, ['pin' => '9999']);
        $this->assertNull(OwnerToken::findPlain($plain));
        $this->assertTrue($this->owners()->checkPin($owner->fresh(), '9999', '10.0.0.1'));

        $this->owners()->update($owner, ['clear_pin' => true]);
        $this->assertFalse($owner->fresh()->hasPin());
    }

    public function test_the_house_owner_is_made_once_and_cannot_be_deleted(): void
    {
        $house = $this->owners()->house();

        $this->assertTrue($house->is_house);
        $this->assertSame($house->id, $this->owners()->house()->id);
        $this->assertFalse($this->owners()->delete($house));
        $this->assertTrue($this->owners()->delete($this->owners()->create('Anna')));
    }

    public function test_the_pin_check_is_rate_limited(): void
    {
        $owner = $this->owners()->create('Anna', '1234');

        $this->assertTrue($this->owners()->checkPin($this->owners()->create('Open'), null, '10.0.0.1'), 'no PIN, no check');
        for ($i = 0; $i < Owners::MAX_PIN_ATTEMPTS; $i++) {
            $this->assertFalse($this->owners()->checkPin($owner, '0000', '10.0.0.9'));
        }
        $this->assertIsInt($this->owners()->checkPin($owner, '1234', '10.0.0.9'), 'locked out even with the right PIN');
        $this->assertTrue($this->owners()->checkPin($owner, '1234', '10.0.0.10'), 'another address is not');
    }

    public function test_the_api_lists_owners_and_resolves_who_is_asking(): void
    {
        $anna = $this->owners()->create('Anna');
        $kid = $this->owners()->create('Kid', '1234');
        $this->owners()->house();

        $this->getJson('/api/owners')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.name', 'Anna')->assertJsonPath('data.1.protected', true)->assertJsonPath('data.2.house', true)
            ->assertJsonMissingPath('data.0.pin_hash');

        $this->getJson('/api/owner')->assertOk()->assertJsonPath('data', null);
        $this->getJson('/api/owner', ['X-Owner' => 'anna'])->assertJsonPath('data.slug', 'anna');
        $this->getJson('/api/owner', ['X-Owner' => 'kid'])->assertJsonPath('data', null);   // a PIN cannot be skipped with a header
        $this->getJson('/api/owner', ['X-Owner' => 'nobody'])->assertJsonPath('data', null);

        $token = $this->postJson('/api/owners/kid/login', ['pin' => '1234', 'device_name' => 'ESP32'])->assertOk()->assertJsonPath('owner.slug', 'kid')->json('token');
        $this->assertStringStartsWith('rmo_', $token);
        $this->getJson('/api/owner', ['Authorization' => 'Bearer '.$token])->assertJsonPath('data.slug', 'kid');
        $this->getJson('/api/owner', ['Authorization' => 'Bearer rmo_bogus'])->assertJsonPath('data', null);
        $this->assertNotNull(OwnerToken::first()->last_used_at);
        $this->assertNotNull($anna);
    }

    public function test_an_owner_token_never_opens_the_admin_routes(): void
    {
        $this->owners()->create('Kid', '1234');
        $token = $this->postJson('/api/owners/kid/login', ['pin' => '1234'])->json('token');

        $this->postJson('/api/admin/owners', ['name' => 'Sneaky'], ['Authorization' => 'Bearer '.$token])->assertStatus(401);
        $this->postJson('/api/admin/owners', ['name' => 'Sneaky'], ['X-Owner' => 'kid'])->assertStatus(401);
        $this->assertSame(1, LibraryOwner::count());
    }

    public function test_the_pin_login_answers_wrong_unknown_and_too_many(): void
    {
        $this->owners()->create('Kid', '1234');

        $this->postJson('/api/owners/kid/login', ['pin' => '0000'])->assertStatus(401)->assertJsonPath('error', 'invalid_pin');
        $this->postJson('/api/owners/nobody/login', ['pin' => '1234'])->assertNotFound();
        foreach (range(1, Owners::MAX_PIN_ATTEMPTS) as $_) {
            $this->postJson('/api/owners/kid/login', ['pin' => '0000']);
        }
        $this->postJson('/api/owners/kid/login', ['pin' => '1234'])->assertStatus(429)->assertJsonPath('error', 'too_many_attempts');
    }

    public function test_the_admin_manages_owners_through_the_api(): void
    {
        $existing = $this->owners()->create('Existing');
        $this->assertNeedsAdminToken([['POST', '/api/admin/owners'], ['PUT', "/api/admin/owners/{$existing->id}"], ['DELETE', "/api/admin/owners/{$existing->id}"]]);
        $headers = $this->adminHeaders();

        $id = $this->postJson('/api/admin/owners', ['name' => 'Anna', 'pin' => '1234', 'color' => '#AABBCC'], $headers)->assertCreated()->assertJsonPath('data.color', '#aabbcc')->json('data.id');
        $this->postJson('/api/admin/owners', ['name' => 'anna'], $headers)->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->postJson('/api/admin/owners', ['name' => 'Bob', 'pin' => '12'], $headers)->assertStatus(422);

        $this->putJson("/api/admin/owners/{$id}", ['name' => 'Anna B', 'exposed' => true], $headers)->assertOk()->assertJsonPath('data.name', 'Anna B')->assertJsonPath('data.exposed', true);
        $this->putJson("/api/admin/owners/{$id}", ['clear_pin' => true], $headers)->assertOk()->assertJsonPath('data.protected', false);

        $house = $this->owners()->house();
        $this->deleteJson("/api/admin/owners/{$house->id}", [], $headers)->assertStatus(422);
        $this->deleteJson("/api/admin/owners/{$id}", [], $headers)->assertOk();
        $this->assertSame(2, LibraryOwner::count());
    }

    public function test_a_guest_is_refused_where_an_owner_is_required(): void
    {
        Route::middleware(['web', 'owner.required'])->get('/__owner-only', fn () => response()->json(['who' => app(CurrentOwner::class)->get()->name]));
        Route::middleware(['api', 'owner.required'])->get('/api/__owner-only', fn () => response()->json(['ok' => true]));
        $this->owners()->create('Anna');

        $this->getJson('/api/__owner-only')->assertStatus(401)->assertJsonPath('error', 'owner_required');
        $this->getJson('/api/__owner-only', ['X-Owner' => 'anna'])->assertOk();
        $this->get('/__owner-only')->assertRedirect(route('owners.index'));
        $this->withCookie(ResolveOwner::COOKIE, 'anna')->get('/__owner-only')->assertOk()->assertJson(['who' => 'Anna']);
    }

    public function test_the_web_chooser_sets_the_cookie_after_the_pin(): void
    {
        $this->owners()->create('Anna');
        $this->owners()->create('Kid', '1234');

        $this->get('/owners')->assertOk()->assertSee('Anna')->assertSee('Asks for a PIN')->assertSee('Guest');

        $this->post('/owners', ['owner' => 'kid', 'pin' => '0000'])->assertSessionHasErrors('pin')->assertCookieMissing(ResolveOwner::COOKIE);
        $this->post('/owners', ['owner' => 'kid', 'pin' => '1234'])->assertRedirect()->assertCookie(ResolveOwner::COOKIE);
        $this->post('/owners', ['owner' => 'anna'])->assertRedirect()->assertCookie(ResolveOwner::COOKIE);
        $this->post('/owners', ['owner' => 'nobody'])->assertSessionHasErrors('owner');

        $this->delete('/owners')->assertRedirect(route('owners.index'));
    }

    public function test_the_chosen_owner_shows_in_the_navigation(): void
    {
        $this->owners()->create('Anna');

        $this->get('/devices')->assertOk()->assertSee('Guest');
        $this->withCookie(ResolveOwner::COOKIE, 'anna')->get('/devices')->assertOk()->assertSee('Anna');
    }

    public function test_the_admin_page_adds_changes_and_deletes_profiles(): void
    {
        $this->get('/settings/owners')->assertRedirect();   // behind the admin login
        $this->actingAs(User::factory()->create());

        $this->get('/settings/owners')->assertOk()->assertSee('Add a profile')->assertSee('not an account');
        $this->post('/settings/owners', ['name' => 'Anna', 'pin' => '1234'])->assertRedirect();
        $anna = LibraryOwner::where('slug', 'anna')->firstOrFail();
        $this->assertTrue($anna->hasPin());

        $this->post('/settings/owners', ['name' => 'anna'])->assertSessionHasErrors('name');
        $this->put('/settings/owners/'.$anna->id, ['name' => 'Anna B', 'clear_pin' => '1'])->assertRedirect();
        $this->assertSame(['Anna B', false], [$anna->fresh()->name, $anna->fresh()->hasPin()]);
        $this->get('/settings')->assertSee('1 profile with a library');

        $this->delete('/settings/owners/'.$anna->id)->assertRedirect();
        $this->assertNull(LibraryOwner::find($anna->id));
    }

    public function test_control_installs_have_no_owners(): void
    {
        config(['profile.current' => 'control']);

        $this->getJson('/api/owners')->assertStatus(422)->assertJsonPath('error', 'not_available_in_profile');
        $this->get('/owners')->assertRedirectContains('/not-in-profile');
    }
}
