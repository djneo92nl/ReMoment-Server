<?php

namespace App\Models;

use App\Domain\Device\DeviceCache;
use App\Domain\Library\LibraryPlayback;
use App\Integrations\Contracts\MusicPlayerDriverInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * $params
 *
 * @property string ip_address
 */
class Device extends Model
{
    use HasFactory;

    protected $driver = null;

    public $fillable = [
        'ip_address',
        'device_brand_name',
        'device_product_type',
        'device_name',
        'device_driver',
        'device_driver_name',
        'last_seen',
        'hidden',
        'expected_offline',
        'room_id',
    ];

    public $casts = [
        'last_seen' => 'datetime',
        'hidden' => 'boolean',
        'expected_offline' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A deleted device takes its links with it (ON DELETE CASCADE does not fire model events): the cached index of hosts is stale.
        static::deleted(fn () => \App\Domain\SubDevices\LinkIndex::forget());

        // An address changed by hand or by discovery: the control URLs stored for a UPnP renderer name the old host.
        // Point them at the new one (keeping port and path: some renderers, like the Streamium's :7123, do not answer
        // searches, so the stored URL is the only way to them) and let the listener start again at the new address.
        static::updated(function (self $device) {
            if (!$device->wasChanged('ip_address')) {
                return;
            }

            $old = (string) $device->getOriginal('ip_address');

            if ($old !== '' && $device->ip_address) {
                foreach ($device->meta()->where('key', 'like', 'upnp%')->get() as $meta) {
                    $moved = preg_replace('#//'.preg_quote($old, '#').'(?=[:/]|$)#', '//'.$device->ip_address, (string) $meta->value);

                    if ($moved !== $meta->value) {
                        $meta->update(['value' => $moved]);
                    }
                }
            }

            \App\Domain\Device\ListenerStatus::recordIpChange($device->id, (string) $device->device_name, $device->getOriginal('ip_address'), $device->ip_address);
            \App\Domain\Device\ListenerStatus::requestRestart($device->id);
        });
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'ip_address' => $this->ip_address,
            'device_name' => $this->device_name,
            'device_brand_name' => $this->device_brand_name ?? '',
            'device_driver_name' => $this->device_driver_name ?? '',
            'device_product_type' => $this->device_product_type ?? '',
            'device_driver' => $this->device_driver ?? '',
            'last_seen' => $this->last_seen ?? '',
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function loadDriver()
    {

        if (!class_exists($this->device_driver)) {
            throw new \Exception('Device Product Driver Not Found');
        }
        //        if (!$this->device_driver instanceof MusicPlayerDriverInterface) {
        //            throw new \LogicException('Invalid driver class');
        //        }

        $driver = app()->make(
            $this->device_driver,
            [
                'device' => $this,
            ]
        );

        $this->driver = $driver;
    }

    public function getDriverAttribute()
    {

        if ($this->driver === null) {
            $this->loadDriver();
        }

        return $this->driver;
    }

    public function getStateAttribute(): ?\App\Domain\Device\State
    {
        return DeviceCache::getState($this->id);
    }

    /** The cached state, but Unreachable while no listener is running for it (nothing keeps the state fresh). */
    public function liveState(): \App\Domain\Device\State
    {
        return DeviceCache::isListenerRunning($this->id)
            ? ($this->state ?? \App\Domain\Device\State::Unreachable)
            : \App\Domain\Device\State::Unreachable;
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function meta(): HasMany
    {
        return $this->hasMany(DeviceMeta::class);
    }

    public function deviceSources(): HasMany
    {
        return $this->hasMany(DeviceSource::class);
    }

    public static function libraryCapable(): Collection
    {
        return static::all()->filter(
            fn (self $device) => LibraryPlayback::availableFor($device)
        )->values();
    }
}
