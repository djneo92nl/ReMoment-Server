<?php

namespace App\Domain\Device;

use App\Integrations\Contracts\BatteryInterface;
use App\Integrations\Contracts\BluetoothInterface;
use App\Integrations\Contracts\DefaultVolumeInterface;
use App\Integrations\Contracts\DeviceInfoInterface;
use App\Integrations\Contracts\DeviceMediaServerInterface;
use App\Integrations\Contracts\DigitsInterface;
use App\Integrations\Contracts\LibraryPlaybackInterface;
use App\Integrations\Contracts\LikeInterface;
use App\Integrations\Contracts\LineInSensitivityInterface;
use App\Integrations\Contracts\MediaControlsInterface;
use App\Integrations\Contracts\MultiRoomInterface;
use App\Integrations\Contracts\NetworkSettingsInterface;
use App\Integrations\Contracts\PlayStreamUrlInterface;
use App\Integrations\Contracts\PowerInterface;
use App\Integrations\Contracts\PowerTimeoutsInterface;
use App\Integrations\Contracts\QueueAddInterface;
use App\Integrations\Contracts\QueueClearInterface;
use App\Integrations\Contracts\QueueInterface;
use App\Integrations\Contracts\QueueJumpInterface;
use App\Integrations\Contracts\QueueMoveInterface;
use App\Integrations\Contracts\QueuePlayNextInterface;
use App\Integrations\Contracts\QueueRemoveInterface;
use App\Integrations\Contracts\RadioControlInterface;
use App\Integrations\Contracts\RegionalSettingsInterface;
use App\Integrations\Contracts\RemoteControlInterface;
use App\Integrations\Contracts\RepeatInterface;
use App\Integrations\Contracts\SeekInterface;
use App\Integrations\Contracts\ShuffleInterface;
use App\Integrations\Contracts\SleepTimerInterface;
use App\Integrations\Contracts\SoundAdjustmentInterface;
use App\Integrations\Contracts\SourceActivationInterface;
use App\Integrations\Contracts\SourcesInterface;
use App\Integrations\Contracts\VolumeControlInterface;
use App\Integrations\Contracts\WiredSpeakersInterface;
use App\Integrations\Contracts\WirelessSpeakersInterface;

/**
 * Maps driver contracts to the capability strings exposed by the REST API.
 * Resolved from the driver class name, so no driver (and no network
 * connection to the device) is instantiated.
 */
final class Capabilities
{
    private const MAP = [
        'media_controls' => MediaControlsInterface::class,
        'volume_control' => VolumeControlInterface::class,
        'radio_control' => RadioControlInterface::class,
        'source_control' => SourcesInterface::class,
        'source_activation' => SourceActivationInterface::class,
        'multi_room' => MultiRoomInterface::class,
        'library_playback' => LibraryPlaybackInterface::class,
        'seek' => SeekInterface::class,
        'queue' => QueueInterface::class,
        'queue_jump' => QueueJumpInterface::class,
        'queue_add' => QueueAddInterface::class,
        'queue_next' => QueuePlayNextInterface::class,
        'queue_remove' => QueueRemoveInterface::class,
        'queue_move' => QueueMoveInterface::class,
        'queue_clear' => QueueClearInterface::class,
        'shuffle' => ShuffleInterface::class,
        'repeat' => RepeatInterface::class,
        'like' => LikeInterface::class,
        'power' => PowerInterface::class,
        'sound_adjustment' => SoundAdjustmentInterface::class,
        'bluetooth' => BluetoothInterface::class,
        'device_info' => DeviceInfoInterface::class,
        'battery' => BatteryInterface::class,
        'network_settings' => NetworkSettingsInterface::class,
        'wireless_speakers' => WirelessSpeakersInterface::class,
        'wired_speakers' => WiredSpeakersInterface::class,
        'sleep_timer' => SleepTimerInterface::class,
        'device_media_server' => DeviceMediaServerInterface::class,
        'default_volume' => DefaultVolumeInterface::class,
        'regional_settings' => RegionalSettingsInterface::class,
        'power_timeouts' => PowerTimeoutsInterface::class,
        'line_in_sensitivity' => LineInSensitivityInterface::class,
        'digits' => DigitsInterface::class,
        'remote_control' => RemoteControlInterface::class,
        'stream_url' => PlayStreamUrlInterface::class,
    ];

    /** Every capability that has a driver contract, in the canonical order. @return string[] */
    public static function names(): array
    {
        return array_keys(self::MAP);
    }

    /** The driver contract behind a capability, null for an unknown one (or a dynamic one like source_controls). */
    public static function contractFor(string $capability): ?string
    {
        return self::MAP[$capability] ?? null;
    }

    /** Not a driver contract: `source_controls` while the active source has controls (see SourceControls), `move_playback` while something movable plays (see PlaybackCapture), `sync_group` for a device that can follow a leader (see SyncGroups), `sub_devices` for a host with a link (see DeviceLinks). */
    private const DYNAMIC = ['source_controls', 'move_playback', 'sync_group', 'sub_devices'];

    /**
     * @param  string[]  $contracts
     * @return string[]
     */
    public static function forContracts(array $contracts): array
    {
        return array_keys(array_intersect(self::MAP, $contracts));
    }

    /**
     * Unique capabilities in the canonical order.
     *
     * @param  string[]  $capabilities
     * @return string[]
     */
    public static function sort(array $capabilities): array
    {
        return array_values(array_intersect([...array_keys(self::MAP), ...self::DYNAMIC], $capabilities));
    }

    /** @return string[] */
    public static function forDriver(?string $driverClass): array
    {
        if (!$driverClass) {
            return [];
        }

        return array_keys(array_filter(
            self::MAP,
            fn (string $contract) => is_a($driverClass, $contract, true)
        ));
    }
}
