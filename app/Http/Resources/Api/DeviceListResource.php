<?php

namespace App\Http\Resources\Api;

use App\Domain\Device\Cache\Battery;
use App\Domain\Device\Cache\MultiRoom;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\NowPlayingSummary;
use App\Domain\Device\VolumeLimits;
use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeviceListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'device_name' => $this->device_name,
            'device_brand_name' => $this->device_brand_name,
            'device_product_type' => $this->device_product_type,
            'device_driver_name' => $this->device_driver_name,
            'ip_address' => $this->ip_address,
            'state' => $this->state?->value,
            'last_seen' => $this->last_seen,
            'capabilities' => DeviceCapabilities::for($this->resource),
            // A feature switched on or off by hand for testing (`ase:feature`), so a test state is never invisible; absent otherwise.
            'ase_features_override' => $this->when(AseFeatureGate::overrides($this->resource) !== [], fn () => AseFeatureGate::overrides($this->resource)),
            'room' => $this->room ? ['id' => $this->room->id, 'name' => $this->room->name] : null,
            'volume_limit' => VolumeLimits::capFor($this->resource),
            'battery' => Battery::get($this->id)?->toArray(),
            'multiroom' => MultiRoom::get($this->id)?->resolve($this->resource),
            'mqtt_topic' => "remoment/player/{$this->id}",
            // The light summary from the cache (docs/reference/rest-api.md); the detail replaces it with the full now_playing.
            'now_playing' => $this->when(!($this instanceof DeviceDetailResource), fn () => NowPlayingSummary::for($this->resource)),
            // ?include=status adds the health of each device (docs/api/devices-technical.md); the default shape is unchanged
            'status' => $this->when($request->query('include') === 'status', fn () => \App\Domain\Device\DeviceStatus::for($this->resource)),
        ];
    }
}
