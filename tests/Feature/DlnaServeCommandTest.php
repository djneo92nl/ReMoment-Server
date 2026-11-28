<?php

namespace Tests\Feature;

use App\Domain\DlnaServer\DlnaServerSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DlnaServeCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_idles_and_exits_with_the_once_flag_while_the_server_is_off(): void
    {
        $this->assertFalse(DlnaServerSettings::enabled());

        $this->artisan('dlna:serve --once')->expectsOutputToContain('switched off')->assertSuccessful();
    }
}
