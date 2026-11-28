<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A feature an admin made from the request console, for one device or for every device of a model. */
class DeviceFeature extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['descriptor' => 'array'];
    }
}
