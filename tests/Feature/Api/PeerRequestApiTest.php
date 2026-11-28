<?php

namespace Tests\Feature\Api;

use App\Models\AdminToken;
use App\Models\PeerRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

/** The approval handshake between two ReMoment servers (docs/api/peer-requests.md). */
class PeerRequestApiTest extends TestCase
{
    use RefreshDatabase, SignsInAsAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    private function ask(string $name = 'Pi in the attic'): array
    {
        $r = $this->postJson('/api/peer-requests', ['name' => $name])->assertStatus(202)->assertJsonPath('status', 'pending');

        return [$r->json('id'), $r->json('secret')];
    }

    public function test_the_admin_routes_need_the_token(): void
    {
        $this->assertNeedsAdminToken([['GET', '/api/admin/peer-requests'], ['POST', '/api/admin/peer-requests/x/approve'], ['POST', '/api/admin/peer-requests/x/deny']]);
    }

    public function test_the_full_handshake_hands_the_token_out_once(): void
    {
        [$id, $secret] = $this->ask();
        $headers = $this->adminHeaders();

        $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => $secret])->assertOk()->assertJsonPath('status', 'pending')->assertJsonMissingPath('token');
        $this->getJson('/api/admin/peer-requests', $headers)->assertOk()->assertJsonPath('data.0.name', 'Pi in the attic')->assertJsonMissingPath('data.0.secret_hash');

        $this->postJson("/api/admin/peer-requests/{$id}/approve", [], $headers)->assertOk()->assertJsonPath('data.status', 'approved');

        $token = $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => $secret])->assertOk()->assertJsonPath('status', 'approved')->json('token');
        $this->assertStringStartsWith('rmt_', $token);
        $this->getJson('/api/admin/me', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->assertSame('Import peer: Pi in the attic', AdminToken::findPlain($token)->name);

        $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => $secret])->assertOk()->assertJsonPath('token', null);
        $this->assertNull(PeerRequest::find($id)->token);
    }

    public function test_a_denied_request_gets_nothing_and_a_wrong_secret_is_unknown(): void
    {
        [$id, $secret] = $this->ask();
        $headers = $this->adminHeaders();

        $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => 'nope'])->assertNotFound();
        $this->getJson("/api/peer-requests/{$id}")->assertNotFound();

        $this->postJson("/api/admin/peer-requests/{$id}/deny", [], $headers)->assertOk()->assertJsonPath('data.status', 'denied');
        $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => $secret])->assertOk()->assertJsonPath('status', 'denied')->assertJsonMissingPath('token');
        $this->postJson("/api/admin/peer-requests/{$id}/approve", [], $headers)->assertNotFound();
        $this->assertSame(0, AdminToken::where('name', 'like', 'Import peer%')->count());
    }

    public function test_an_old_request_expires_and_cannot_be_approved(): void
    {
        [$id, $secret] = $this->ask();
        PeerRequest::whereKey($id)->update(['created_at' => now()->subMinutes(PeerRequest::TTL_MINUTES + 1)]);

        $this->getJson("/api/peer-requests/{$id}", ['X-Peer-Secret' => $secret])->assertOk()->assertJsonPath('status', 'expired');
        $this->postJson("/api/admin/peer-requests/{$id}/approve", [], $this->adminHeaders())->assertNotFound();
    }

    public function test_only_ten_requests_wait_at_a_time(): void
    {
        foreach (range(1, 10) as $n) {
            PeerRequest::open("peer {$n}", '10.0.0.1');
        }

        $this->postJson('/api/peer-requests', ['name' => 'one too many'])->assertStatus(429);
    }

    public function test_the_admin_decides_on_the_users_page(): void
    {
        [$id] = $this->ask('Kitchen server');
        $this->actingAs(User::factory()->create());

        $this->get('/settings/users')->assertOk()->assertSee('Servers asking for access')->assertSee('Kitchen server');

        $this->post("/settings/peer-requests/{$id}", ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('approved', PeerRequest::find($id)->status);
        $this->get('/settings/users')->assertDontSee('Servers asking for access');
    }
}
