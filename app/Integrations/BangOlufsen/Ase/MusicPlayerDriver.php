<?php

namespace App\Integrations\BangOlufsen\Ase;

use App\Integrations\BangOlufsen\Ase\Connectors\BluetoothControls;
use App\Integrations\BangOlufsen\Ase\Connectors\ContentControls;
use App\Integrations\BangOlufsen\Ase\Connectors\DeviceControls;
use App\Integrations\BangOlufsen\Ase\Connectors\DeviceInfoControls;
use App\Integrations\BangOlufsen\Ase\Connectors\DeviceSettingsControls;
use App\Integrations\BangOlufsen\Ase\Connectors\LibraryPlayback;
use App\Integrations\BangOlufsen\Ase\Connectors\MediaControls;
use App\Integrations\BangOlufsen\Ase\Connectors\MediaServerControls;
use App\Integrations\BangOlufsen\Ase\Connectors\MultiRoomControls;
use App\Integrations\BangOlufsen\Ase\Connectors\NetworkControls;
use App\Integrations\BangOlufsen\Ase\Connectors\PlaybackModeControls;
use App\Integrations\BangOlufsen\Ase\Connectors\PlayQueueControls;
use App\Integrations\BangOlufsen\Ase\Connectors\SleepTimerControls;
use App\Integrations\BangOlufsen\Ase\Connectors\SoundAdjustmentControls;
use App\Integrations\BangOlufsen\Ase\Connectors\SourceControls;
use App\Integrations\BangOlufsen\Ase\Connectors\VolumeControls;
use App\Integrations\BangOlufsen\Ase\Connectors\WiredSpeakerControls;
use App\Integrations\BangOlufsen\Ase\Connectors\WirelessSpeakerControls;
use App\Integrations\Common\HttpConnector;
use App\Integrations\Contracts\BluetoothInterface;
use App\Integrations\Contracts\DefaultVolumeInterface;
use App\Integrations\Contracts\DeviceInfoInterface;
use App\Integrations\Contracts\DeviceMediaServerInterface;
use App\Integrations\Contracts\LibraryPlaybackInterface;
use App\Integrations\Contracts\LineInSensitivityInterface;
use App\Integrations\Contracts\MediaControlsInterface;
use App\Integrations\Contracts\MultiRoomInterface;
use App\Integrations\Contracts\MultiRoomStatusInterface;
use App\Integrations\Contracts\MusicPlayerDriverInterface;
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
use App\Integrations\Contracts\RepeatInterface;
use App\Integrations\Contracts\ReportsActiveSource;
use App\Integrations\Contracts\SeekInterface;
use App\Integrations\Contracts\SessionHostInterface;
use App\Integrations\Contracts\ShuffleInterface;
use App\Integrations\Contracts\SleepTimerInterface;
use App\Integrations\Contracts\SoundAdjustmentInterface;
use App\Integrations\Contracts\SourceActivationInterface;
use App\Integrations\Contracts\SourcesInterface;
use App\Integrations\Contracts\VolumeControlInterface;
use App\Integrations\Contracts\WiredSpeakersInterface;
use App\Integrations\Contracts\WirelessSpeakersInterface;
use App\Models\Device;
use App\Models\RadioStation;

class MusicPlayerDriver implements BluetoothInterface, DefaultVolumeInterface, DeviceInfoInterface, DeviceMediaServerInterface, LibraryPlaybackInterface, LineInSensitivityInterface, MediaControlsInterface, MultiRoomInterface, MultiRoomStatusInterface, MusicPlayerDriverInterface, NetworkSettingsInterface, PlayStreamUrlInterface, PowerInterface, PowerTimeoutsInterface, QueueAddInterface, QueueClearInterface, QueueInterface, QueueJumpInterface, QueueMoveInterface, QueuePlayNextInterface, QueueRemoveInterface, RadioControlInterface, RegionalSettingsInterface, RepeatInterface, ReportsActiveSource, SeekInterface, SessionHostInterface, ShuffleInterface, SleepTimerInterface, SoundAdjustmentInterface, SourceActivationInterface, SourcesInterface, VolumeControlInterface, WiredSpeakersInterface, WirelessSpeakersInterface
{
    use BluetoothControls;
    use ContentControls;
    use DeviceControls;
    use DeviceInfoControls;
    use DeviceSettingsControls;
    use LibraryPlayback;
    use MediaControls;
    use MediaServerControls;
    use MultiRoomControls;
    use NetworkControls;
    use PlaybackModeControls;
    use PlayQueueControls;
    use SleepTimerControls;
    use SoundAdjustmentControls;
    use SourceControls;
    use VolumeControls;
    use WiredSpeakerControls;
    use WirelessSpeakerControls;

    public HttpConnector $deviceApi;

    public function __construct(public Device $device)
    {
        $this->deviceApi = new HttpConnector($device->ip_address.':8080');
    }

    public function deviceApiClient(): HttpConnector
    {
        return $this->deviceApi;
    }

    public function radioPlatform(): string
    {
        return 'beoradio';
    }

    public function canPlayRadioStation(RadioStation $station): bool
    {
        return $station->getMeta('beoradio') !== null || $station->streamUrl() !== null;
    }

    public function playRadioStation(RadioStation $station): void
    {
        // BeoRadio first; a station with only a stream URL is played like a DLNA stream (unverified on hardware).
        if (($id = $station->getMeta('beoradio')) !== null) {
            $this->playBeoRadioStation($id);

            return;
        }

        $this->playStreamUrl($station->streamUrl() ?? throw new \RuntimeException('This station has no stream URL.'), $station->name);
    }
}
