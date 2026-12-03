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

    /** A model that lists `vote` as verified, as config/devices.php will once something is. */
    private function listVoteOnTheMoment(): void
    {
        config(['devices.Bang & Olufsen.BeoSound Moment.ase_features' => ['vote']]);
    }

    public function test_a_model_has_the_features_it_lists_and_another_model_has_none(): void
    {
        $this->listVoteOnTheMoment();
        $moment = $this->ase('BeoSound Moment');
        $essence = $this->ase('BeoSound Essence');

        $this->assertTrue(HardwareFeatures::allows($moment, 'vote'));
        $this->assertFalse(HardwareFeatures::allows($essence, 'vote'));
        $this->assertFalse(HardwareFeatures::allows($moment, 'device_content'), 'not listed: not on');
    }

    public function test_queue_jump_seek_shuffle_and_repeat_are_not_gated_on_any_ase_model(): void
    {
        foreach (['BeoSound Moment', 'BeoSound Essence', 'Beoplay M5', 'Beoplay M3', 'Something new'] as $product) {
            $device = $this->ase($product);

            foreach (['queue_jump', 'seek', 'shuffle', 'repeat'] as $capability) {
                $this->assertTrue(HardwareFeatures::allows($device, $capability), "{$product} {$capability}");
            }
        }
    }

    public function test_a_video_box_and_an_unknown_model_are_gated_too(): void
    {
        $this->listVoteOnTheMoment();
        $v1 = Device::factory()->driver(AseVideoDriver::class, 'ASE')->create(['device_product_type' => 'Beoplay V1']);

        $this->assertFalse(HardwareFeatures::allows($v1, 'vote'));
        $this->assertFalse(HardwareFeatures::allows($this->ase('Something new'), 'vote'));
    }

    public function test_sonos_and_spotify_are_not_gated_at_all(): void
    {
        foreach ([SonosDriver::class, SpotifyDriver::class] as $driver) {
            $device = Device::factory()->driver($driver)->create(['device_product_type' => 'Whatever']);

            foreach (['seek', 'shuffle', 'repeat', 'queue_jump', 'vote', 'device_content'] as $capability) {
                $this->assertTrue(HardwareFeatures::allows($device, $capability), "{$driver} {$capability}");
            }
        }

        $sonos = Device::factory()->driver(SonosDriver::class)->create();
        foreach (['seek', 'shuffle', 'repeat'] as $capability) {
            $this->assertContains($capability, DeviceCapabilities::for($sonos));
        }
    }

    public function test_an_override_wins_over_the_model_list_both_ways(): void
    {
        $this->listVoteOnTheMoment();
        $essence = $this->ase('BeoSound Essence');
        $moment = $this->ase('BeoSound Moment');

        AseFeatureGate::setOverride($essence, 'vote', true);
        AseFeatureGate::setOverride($moment, 'vote', false);
        $this->assertTrue(HardwareFeatures::allows($essence->fresh(), 'vote'));
        $this->assertFalse(HardwareFeatures::allows($moment->fresh(), 'vote'));

        AseFeatureGate::setOverride($essence, 'vote', null);
        AseFeatureGate::setOverride($moment, 'vote', null);
        $this->assertFalse(HardwareFeatures::allows($essence->fresh(), 'vote'));
        $this->assertTrue(HardwareFeatures::allows($moment->fresh(), 'vote'));
        $this->assertSame(0, $essence->meta()->where('key', AseFeatureGate::OVERRIDE_KEY)->count(), 'an emptied override leaves no row');
    }

    public function test_an_unknown_feature_is_rejected_and_the_four_ungated_ones_are_not_features(): void
    {
        $this->assertFalse(AseFeatureGate::enabled($this->ase('BeoSound Moment'), 'seek'));

        $this->expectException(\InvalidArgumentException::class);
        AseFeatureGate::setOverride($this->ase('BeoSound Moment'), 'teleport', true);
    }

    public function test_a_sonos_device_cannot_carry_an_override(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AseFeatureGate::setOverride(Device::factory()->driver(SonosDriver::class)->create(), 'vote', false);
    }

    public function test_the_driver_side_guard_throws_unsupported(): void
    {
        $this->listVoteOnTheMoment();

        AseFeatureGate::assert($this->ase('BeoSound Moment'), 'vote');

        $this->expectException(UnsupportedOperationException::class);
        AseFeatureGate::assert($this->ase('BeoSound Essence'), 'vote');
    }

    public function test_the_command_sets_lists_and_resets_an_override_and_the_api_shows_it(): void
    {
        $essence = $this->ase('BeoSound Essence');

        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'vote', '--on' => true])->assertExitCode(0);
        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'teleport', '--on' => true])->assertExitCode(1);
        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'vote'])->assertExitCode(1);
        $this->artisan('ase:feature', ['device' => $essence->id])->assertExitCode(0);
        $this->artisan('ase:feature', ['device' => '999', 'feature' => 'vote', '--on' => true])->assertExitCode(1);

        $this->getJson('/api/devices/'.$essence->id)->assertOk()->assertJsonPath('data.ase_features_override', ['vote' => true]);

        $this->artisan('ase:feature', ['device' => $essence->id, 'feature' => 'vote', '--reset' => true])->assertExitCode(0);
        $this->getJson('/api/devices/'.$essence->id)->assertOk()->assertJsonMissingPath('data.ase_features_override');
    }
}
