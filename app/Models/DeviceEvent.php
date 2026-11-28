<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One transition in a device's life, written only through App\Domain\Device\DeviceEvents. */
class DeviceEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return array{id: int, device_id: int, kind: string, data: array, at: string} */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'device_id' => $this->device_id,
            'kind' => $this->kind,
            'data' => $this->data ?? (object) [],
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
