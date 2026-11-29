<?php

namespace Tests\Feature\Api;

use App\Domain\DlnaServer\DlnaServerSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SignsInAsAdmin;
use Tests\TestCase;

class DlnaServerSettingsApiTest extends TestCase
{
    use RefreshDatabase, SignsInAsAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['profile.current' => 'standard']);
    }

    public function test_it_needs_the_admin_token(): void
    {
        $this->assertNeedsAdminToken([['GET', '/api/admin/dlna-server'], ['PUT', '/api/admin/dlna-server']]);
    }

    public function test_read_and_change_the_settings(): void
    {
        $headers = $this->adminHeaders();

        $this->getJson('/api/admin/dlna-server', $headers)->assertOk()->assertJson(['enabled' => false, 'name' => 'ReMoment']);
        $this->putJson('/api/admin/dlna-server', ['enabled' => true, 'name' => 'Living room'], $headers)->assertOk()->assertJson(['enabled' => true, 'name' => 'Living room']);
        $this->assertTrue(DlnaServerSettings::enabled());
        $this->putJson('/api/admin/dlna-server', ['enabled' => false], $headers)->assertOk()->assertJson(['enabled' => false, 'name' => 'Living room']);
    }

    public function test_it_is_not_available_in_the_control_profile(): void
    {
        config(['profile.current' => 'control']);

        $this->getJson('/api/admin/dlna-server', $this->adminHeaders())->assertStatus(422);
    }
}
