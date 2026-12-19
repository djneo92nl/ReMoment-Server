<?php

namespace App\Models;

use App\Models\Media\Track;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One source track in a library import: the row is the report, the resume point and the idempotence key. */
class ImportItem extends Model
{
    public const KIND_DLNA = 'dlna';

    public const KIND_REMOMENT = 'remoment';

    /** A track picked from another server of the same cloud account: the file is fetched through the agent's local door. */
    public const KIND_CLOUD = 'cloud';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['batch', 'kind', 'source_id', 'source_key', 'track_id', 'status', 'reason', 'title', 'url', 'filename', 'item', 'bytes', 'started_at', 'finished_at'];

    protected $casts = ['item' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function track(): BelongsTo
    {
        return $this->belongsTo(Track::class);
    }

    public function finish(string $status, ?string $reason = null, array $attributes = []): void
    {
        $this->update(['status' => $status, 'reason' => $reason, 'finished_at' => now()] + $attributes);
    }
}
