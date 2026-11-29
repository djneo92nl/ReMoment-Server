<?php

namespace App\Domain\Import;

use App\Domain\Storage\AudioTags;
use App\Jobs\AcquireFile;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use App\Models\Media\Metadata;
use App\Models\Media\Track;
use App\Models\Setting;
use App\Models\StorageLocation;
use App\Services\Dlna\DlnaContentDirectoryClient;
use Illuminate\Support\Str;

/**
 * Import from a DLNA server into the local library (docs/architecture/import-and-dlna-server.md, part A).
 *
 * `plan()` browses and decides, without moving a byte: counts, bytes, free space and the skips with their reasons.
 * `start()` writes the plan into `import_items` and queues one AcquireFile job per item.
 */
class DlnaImporter
{
    /** Source key of the item in `import_items`: stable across rescans of the same server. */
    private static function key(array $item): string
    {
        return $item['id'];
    }

    public static function allowTranscodes(): bool
    {
        $setting = Setting::get('import_allow_transcodes');

        return $setting === null ? (bool) config('import.allow_transcodes') : filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array{root?: ?string, album?: ?string, limit?: ?int, allow_transcodes?: ?bool, owner_id?: ?int}  $options  `owner_id`: the library owner the imported tracks go to (none: nobody)
     * @return array{
     *     server: string, total: int, importable: int, bytes: int, free_bytes: ?int, min_free_bytes: int, enough_space: bool,
     *     skipped: array<string, int>, skips: list<array{title: string, reason: string}>, skipped_items: list<array>, items: list<array>
     * }
     *
     * @throws \InvalidArgumentException when the folder does not exist
     */
    public function plan(DlnaServer $server, array $options = []): array
    {
        $allowTranscodes = $options['allow_transcodes'] ?? self::allowTranscodes();
        $limit = isset($options['limit']) ? max(1, (int) $options['limit']) : null;
        $ownerId = !empty($options['owner_id']) ? (int) $options['owner_id'] : null;

        $items = [];
        $skips = [];
        $bytes = 0;
        $total = 0;

        foreach ($this->candidates($server, $options['root'] ?? null) as $item) {
            if (!empty($options['album']) && mb_stripos((string) $item['album'], $options['album']) === false) {
                continue;
            }

            $total++;
            $title = (string) ($item['title'] ?: $item['id']);
            $picked = DlnaResourcePicker::pick($item['resources'] ?? []);

            $reason = match (true) {
                $picked === null => 'no_resource',
                $picked['transcode_only'] && !$allowTranscodes => 'transcode_only',
                !AudioTags::isAudio(DlnaResourcePicker::filename($item, $picked['resource'])) => 'not_audio',
                $this->alreadyLocal($server, $item) => 'already_local',
                $limit !== null && count($items) >= $limit => 'over_limit',
                default => null,
            };

            if ($reason !== null) {
                $skips[] = ['title' => $title, 'reason' => $reason, 'key' => self::key($item)];

                continue;
            }

            $resource = $picked['resource'];
            $bytes += (int) ($resource['size'] ?? 0);
            $items[] = [
                'key' => self::key($item),
                'title' => $title,
                'url' => $resource['url'],
                'filename' => DlnaResourcePicker::filename($item, $resource),
                'bytes' => $resource['size'] ?? null,
                'transcoded' => $picked['transcode_only'],
                'item' => $this->snapshot($item) + ($ownerId ? ['owner_id' => $ownerId] : []),
            ];
        }

        $free = $this->freeBytes();
        $minFree = (int) config('import.min_free_mb') * 1024 * 1024;

        return [
            'server' => $server->friendly_name,
            'total' => $total,
            'importable' => count($items),
            'bytes' => $bytes,
            'free_bytes' => $free,
            'min_free_bytes' => $minFree,
            // Unknown free space (an S3 location) never blocks: the transfer itself fails if the bucket is full.
            'enough_space' => $free === null || $bytes + $minFree <= $free,
            'skipped' => collect($skips)->countBy('reason')->all(),
            'skips' => array_map(fn ($s) => ['title' => $s['title'], 'reason' => $s['reason']], $skips),
            'skipped_items' => $skips,
            'items' => $items,
        ];
    }

    /**
     * Runs the plan: one `import_items` row per importable item, one AcquireFile job each.
     *
     * @return array{batch: string, queued: int, skipped: int, plan: array}
     *
     * @throws \RuntimeException when the library location is missing or the planned bytes do not fit
     */
    public function start(DlnaServer $server, array $options = []): array
    {
        if (StorageLocation::library() === null) {
            throw new \RuntimeException('Add a library storage location first.');
        }

        $plan = $this->plan($server, $options);
        if (!$plan['enough_space']) {
            throw new \RuntimeException(sprintf(
                'Not enough free space: %s planned, %s free, %s kept spare (IMPORT_MIN_FREE_MB).',
                self::mb($plan['bytes']), self::mb((int) $plan['free_bytes']), self::mb($plan['min_free_bytes']),
            ));
        }

        $batch = (string) Str::ulid();
        $queued = 0;

        foreach ($plan['items'] as $planned) {
            $row = ImportItem::firstOrNew(['kind' => ImportItem::KIND_DLNA, 'source_id' => $server->id, 'source_key' => $planned['key']]);

            // A finished or running item is not fetched twice; a failed, skipped or cancelled one is tried again in the new batch.
            if ($row->exists && in_array($row->status, [ImportItem::DONE, ImportItem::RUNNING, ImportItem::QUEUED], true)) {
                continue;
            }

            $row->fill([
                'batch' => $batch, 'status' => ImportItem::QUEUED, 'reason' => null, 'title' => $planned['title'], 'url' => $planned['url'],
                'filename' => $planned['filename'], 'item' => $planned['item'], 'bytes' => $planned['bytes'],
                'started_at' => null, 'finished_at' => null,
            ])->save();

            AcquireFile::dispatch($row->id);
            $queued++;
        }

        // The skips are part of the report, but never overwrite an item that is queued, running or done.
        foreach ($plan['skipped_items'] as $skip) {
            $row = ImportItem::firstOrNew(['kind' => ImportItem::KIND_DLNA, 'source_id' => $server->id, 'source_key' => $skip['key']]);
            if ($row->exists && in_array($row->status, [ImportItem::DONE, ImportItem::RUNNING, ImportItem::QUEUED], true)) {
                continue;
            }

            $row->fill(['batch' => $batch, 'status' => ImportItem::SKIPPED, 'reason' => $skip['reason'], 'title' => $skip['title'], 'finished_at' => now()])->save();
        }

        return ['batch' => $batch, 'queued' => $queued, 'skipped' => array_sum($plan['skipped']), 'plan' => collect($plan)->except(['items', 'skipped_items'])->all()];
    }

    /** @return \Generator<array> every audio item below the root folder, one by one */
    private function candidates(DlnaServer $server, ?string $root): \Generator
    {
        $client = new DlnaContentDirectoryClient($server->control_url);
        $visited = [];
        $stack = [$this->resolveRoot($client, $root)];

        while ($stack !== []) {
            $id = array_shift($stack);
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;

            $result = $client->browseChildren($id);
            yield from $result['items'];

            foreach ($result['containers'] as $container) {
                $stack[] = $container['id'];
            }
        }
    }

    private function resolveRoot(DlnaContentDirectoryClient $client, ?string $root): string
    {
        $id = '0';

        foreach (array_filter(explode('/', (string) $root), fn ($segment) => $segment !== '') as $segment) {
            $containers = $client->browseChildren($id)['containers'];

            $match = collect($containers)->first(fn (array $c) => $c['id'] === $segment || mb_strtolower($c['title']) === mb_strtolower($segment));
            if ($match === null) {
                $available = collect($containers)->pluck('title')->implode(', ') ?: 'none';

                throw new \InvalidArgumentException("No folder '{$segment}' here. Available: {$available}.");
            }

            $id = $match['id'];
        }

        return $id;
    }

    /** A track the scan made from this item already plays from a file of our own. */
    private function alreadyLocal(DlnaServer $server, array $item): bool
    {
        $urls = array_filter(array_column($item['resources'] ?? [], 'url'));
        if ($urls === []) {
            return false;
        }

        $trackIds = Metadata::where('key', 'dlna_url')->where('source', 'dlna:'.$server->id)
            ->whereIn('value', $urls)->where('metadatable_type', (new Track)->getMorphClass())->pluck('metadatable_id');

        return $trackIds->isNotEmpty() && Track::whereIn('id', $trackIds)->get()->contains(fn (Track $t) => $t->isOwnFile());
    }

    /** What the AcquireFile job needs later without browsing again (tag fallback, report). */
    private function snapshot(array $item): array
    {
        return collect($item)->only(['id', 'title', 'artist', 'album', 'track_number', 'disc_number', 'genres', 'album_artist', 'released_at', 'album_art', 'duration'])
            ->map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v)->all();
    }

    private function freeBytes(): ?int
    {
        $library = StorageLocation::library();
        if ($library === null || !$library->isLocal()) {
            return null;
        }

        $root = $library->config['root'] ?? '';
        $free = $root !== '' && is_dir($root) ? @disk_free_space($root) : false;

        return $free === false ? null : (int) $free;
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1024 / 1024, 0).' MB';
    }
}
