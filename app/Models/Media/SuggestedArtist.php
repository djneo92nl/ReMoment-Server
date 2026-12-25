<?php

namespace App\Models\Media;

use Illuminate\Database\Eloquent\Model;

/** An artist the library lacks, suggested because people play it together with what is played here (ListenBrainz) (docs/architecture/streaming-discovery.md). */
class SuggestedArtist extends Model
{
    protected $table = 'suggested_artists';

    protected $guarded = [];

    protected $casts = ['score' => 'float', 'seeds' => 'array', 'spotify_checked_at' => 'datetime', 'dismissed_at' => 'datetime'];
}
