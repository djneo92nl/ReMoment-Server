<?php

namespace App\Integrations\BangOlufsen\Ase\Connectors;

use App\Domain\Device\Settings\MediaServer;
use App\Domain\Device\Settings\MediaServersState;
use App\Domain\DlnaServer\DlnaServerSettings;
use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use App\Integrations\Common\HttpConnector;
use App\Integrations\Common\UnsupportedOperationException;
use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The DLNA servers the speaker can harvest (`BeoDevice/dlnaSettings`), verified by hand on a BeoSound Moment
 * 2026-12-03 (docs/architecture/ase-moment-features.md): `PUT BeoDevice/dlnaSettings/{server}` with
 * `{"dlnaSettings":{"selected":true}}` selects a server (the others are deselected and the speaker scans it), and
 * `{"dlnaSettings":{"action":"harvest"}}` has the selected one read again. Any other body shape is a 400.
 */
trait MediaServerControls
{
    abstract protected function deviceApiClient(): HttpConnector;

    public function getMediaServers(): MediaServersState
    {
        AseFeatureGate::assert($this->device, 'device_media_server');

        $profile = $this->deviceApiClient()->getStrict('BeoDevice/dlnaSettings')['profile'] ?? [];
        $own = (string) Setting::get(DlnaServerSettings::UDN);

        $servers = [];
        foreach ($profile['dlnaSettings']['server'] ?? [] as $entry) {
            $udn = (string) ($entry['udn'] ?? '');
            $status = (string) ($entry['status'] ?? '');

            $servers[] = new MediaServer(
                id: Str::after($udn, 'uuid:'),
                name: (string) ($entry['friendlyName'] ?? ''),
                ip: $entry['ip'] ?? null,
                selected: (bool) ($entry['selected'] ?? false),
                status: $status,
                scanning: str_contains($status, 'InProgress'),
                canHarvest: in_array('harvest', $entry['_capabilities']['value']['action'] ?? [], true),
                thisServer: $own !== '' && strcasecmp($udn, $own) === 0,
                path: basename((string) ($entry['_links']['/relation/modify']['href'] ?? rawurlencode((string) ($entry['id'] ?? $udn)))),
            );
        }

        return new MediaServersState($servers, (bool) ($profile['expertMode'] ?? false), (bool) ($profile['browseForArtistImages'] ?? false));
    }

    public function selectMediaServer(string $id): void
    {
        $server = $this->mediaServer($id);

        if ($server->selected) {
            return;
        }

        $this->deviceApiClient()->putStrict('BeoDevice/dlnaSettings/'.$server->path, ['dlnaSettings' => ['selected' => true]]);

        if (!$this->mediaServer($id)->selected) {
            throw new \RuntimeException("The speaker did not select {$server->name}.");
        }
    }

    public function harvestMediaServer(string $id): void
    {
        $server = $this->mediaServer($id);

        if (!$server->canHarvest) {
            throw new UnsupportedOperationException("The speaker offers no harvest on {$server->name}: select it first.");
        }

        $this->deviceApiClient()->putStrict('BeoDevice/dlnaSettings/'.$server->path, ['dlnaSettings' => ['action' => 'harvest']]);
    }

    private function mediaServer(string $id): MediaServer
    {
        return $this->getMediaServers()->find($id) ?? throw new \InvalidArgumentException("The speaker knows no media server {$id}.");
    }
}
