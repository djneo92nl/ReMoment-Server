<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    protected $fillable = ['name', 'icon', 'sort_order', 'max_volume'];

    protected $casts = [
        'sort_order' => 'integer',
        'max_volume' => 'integer',
    ];

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }
}
