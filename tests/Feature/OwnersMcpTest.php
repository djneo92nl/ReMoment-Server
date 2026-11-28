<?php

namespace Tests\Feature;

use App\Domain\Owner\Owners;
use App\Mcp\Servers\ReMomentServer;
use App\Mcp\Tools\Owners as OwnersTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OwnersMcpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    public function test_list_is_open_and_the_rest_needs_the_admin_token(): void
    {
        app(Owners::class)->create('Anna');

        ReMomentServer::tool(OwnersTool::class, ['action' => 'list'])->assertOk()->assertSee('anna');
        ReMomentServer::tool(OwnersTool::class, ['action' => 'create', 'name' => 'Bob'])->assertHasErrors(['unauthenticated']);
    }

    public function test_the_admin_manages_owners(): void
    {
        \App\Models\User::factory()->create();
        [, $plain] = \App\Models\AdminToken::issue('test');
        request()->headers->set('Authorization', 'Bearer '.$plain);

        ReMomentServer::tool(OwnersTool::class, ['action' => 'create', 'name' => 'Bob', 'pin' => '1234'])->assertOk()->assertSee('bob');
        ReMomentServer::tool(OwnersTool::class, ['action' => 'create'])->assertHasErrors(['name is required']);
    }
}
