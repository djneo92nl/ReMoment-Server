<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What a household changed about a feature: hide, relabel, regroup, re-risk, pin, "worked on my hardware". */
class FeatureOverride extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hidden' => 'boolean', 'pinned' => 'boolean', 'household_verified' => 'boolean'];
    }
}
