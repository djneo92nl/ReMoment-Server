<?php

namespace Tests\Feature;

use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\HardwareFeatures;
use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use App\Integrations\BangOlufsen\Ase\MusicPlayerDriver as AseDriver;
use App\Integrations\BangOlufsen\Ase\VideoPlayerDriver as AseVideoDriver;
use App\Integrations\Common\UnsupportedOperationException;
use App\Integrations\Sonos\MusicPlayerDriver as SonosDriver;
use App\Integrations\Spotify\MusicPlayerDriver as SpotifyDriver;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The per-model gate of the ASE tablet-app features (docs/architecture/ase-moment-features.md). */
class AseFeatureGateTest extends TestCase
{
    use RefreshDatabase;

    private function ase(string $product): Device
    {
        return Device::factory()->driver(AseDriver::class, 'ASE')->create(['device_product_type' => $product]);
    }

    public function test_the_moment_has_the_verified_features_and_another_model_has_none(): void
    {
        $moment = $this->ase('BeoSound Moment');
        $essence = $this->ase('BeoSound Essence');

        foreach (['queue_jump', 'seek', 'shuffle', 'repeat'] as $feature) {
            $this->assertTrue(HardwareFeatures::allows($moment, $feature), $feature);
            $this->assertFalse(HardwareFeatures::allows($essence, $feature), $feature);
        }

        // Listed nowhere yet: not verified on any model.
        $this->assertFalse(HardwareFeatures::allows($moment, 'vote'));
        $this->assertFalse(HardwareFeatures::allows($moment, 'device_content'));
    }

    public function test_a_video_box_and_an_unknown_model_are_gated_too(): void
    {
        $v1 = Device::factory()->driver(AseVideoDriver::class, 'ASE')->create(['device_product_type' => 'Beoplay V1']);
        $unknown = $this->ase('Something new');

        $this->assertFalse(HardwareFeatures::allows($v1, 'seek'));
        $this->assertFalse(HardwareFeatures::allows($unknown, 'seek'));
    }

    public function test_sonos_and_spotify_keep_seek_shuffle_and_repeat(): void
    {
        foreach ([SonosDriver::class, SpotifyDriver::class] as $driver) {
            $device = Device::factory()->driver($driver)->create(['device_product_type' => 'Whatever']);

            foreach (['seek', 'shuffle', 'repeat', 'queue_jump'] as $capability) {
                $this->assertTrue(HardwareFeatures::allows($device, $capability), "{$driver} {$capability}");
            }
        }

        $sonos = Device::factory()->driver(SonosDriver::class)->create();
        $this->assertContains('seek', DeviceCapabilities::for($sonos));
        $this->assertContains('shuffle', DeviceCapabilities::for($sonos));
        $this->assertContains('repeat', DeviceCapabilities::for($sonos));
    }

    public function test_an_override_wins_over_the_model_list_both_ways(): void
    {
        $essence = $this->ase('BeoSound Essence');
        $moment = $this->ase('BeoSound Moment');

        AseFeatureGate::setOverride($essence, 'seek', true);
        AseFeatureGate::setOverride($moment, 'seek', false);
        $this->assertTrue(HardwareFeatures::allows($essence->fresh(), 'seek'));
        $this->assertFalse(HardwareFeatures::allows($moment->fresh(), 'seek'));
        $this->assertTrue(HardwareFeatures::allows($moment->fresh(), 'shuffle'), 'other features keep the model setting');

        AseFeatureGate::setOverride($essence, 'seek', null);
        AseFeatureGate::setOverride($moment, 'seek', null);
        $this->assertFalse(HardwareFeatures::allows($essence->fresh(), 'seek'));
        $this->assertTrue(HardwareFeatures::allows($moment->fresh(), 'seek'));
        $this->assertSame(0, $essence->meta()->where('key', AseFeatureGate::OVERRIDE_KEY)->count(), 'an emptied override leaves no row');
    }

    public function test_an_unknown_feature_and_a_non_ase_device_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AseFeatureGate::setOverride($this->ase('BeoSound Moment'), 'teleport', true);
    }

    public function test_a_sonos_device_cannot_carry_an_override(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AseFeatureGate::setOverride(Device::factory()->driver(SonosDriver::class)->create(), 'seek', false);
    }

    public function test_the_driver_side_guard_throws_unsupported(): void
    {
        $moment = $this->ase('BeoSound Moment');
        $essence = $this->ase('BeoSound Essence');

        AseFeatureGate::assert($moment, 'seek');

        $this->expectException(UnsupportedOperationException::class);
        AseFeatureGate::assert($essence, 'seek');
    }

    public function test_the_command_sets_lists_and_resets_an_override_and_the_api_shows_it(): void
    {
        $essence = $this->ase('BeoSound Essence');

        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'seek', '--on' => true])->assertExitCode(0);
        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'teleport', '--on' => true])->assertExitCode(1);
        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'seek'])->assertExitCode(1);
        $this->artisan('ase:feature', ['device' => $essence->id])->assertExitCode(0);
        $this->artisan('ase:feature', ['device' => '999', 'feature' => 'seek', '--on' => true])->assertExitCode(1);

        $this->getJson('/api/devices/'.$essence->id)->assertOk()->assertJsonPath('data.ase_features_override', ['seek' => true]);

        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'seek', '--reset' => true])->assertExitCode(0);
        $this->getJson('/api/devices/'.$essence->id)->assertOk()->assertJsonMissingPath('data.ase_features_override');
    }
}
