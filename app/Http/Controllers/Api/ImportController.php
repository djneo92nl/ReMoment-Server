<?php

namespace App\Http\Controllers\Api;

use App\Domain\Import\DlnaImporter;
use App\Http\Controllers\Controller;
use App\Models\DlnaServer;
use App\Models\ImportItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Library import for apps (docs/api/import.md), admin token only: plan, start, follow and cancel a batch. */
class ImportController extends Controller
{
    public function __construct(private DlnaImporter $importer) {}

    /** Pre-flight: what would be imported, how big, how much room there is, what is skipped and why. Moves nothing. */
    public function plan(Request $request): JsonResponse
    {
        [$server, $options] = $this->input($request);

        try {
            $plan = $this->importer->plan($server, $options);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'unknown_folder', 'message' => $e->getMessage()], 422);
        }

        // The items carry the download URLs and tags; the pre-flight only reports (a sample is enough to check names).
        $plan['sample'] = array_map(fn ($i) => ['title' => $i['title'], 'filename' => $i['filename'], 'bytes' => $i['bytes'], 'transcoded' => $i['transcoded']], array_slice($plan['items'], 0, 10));
        unset($plan['items'], $plan['skipped_items']);
        $plan['skips'] = array_slice($plan['skips'], 0, 50);

        return response()->json(['data' => $plan]);
    }

    public function store(Request $request): JsonResponse
    {
        [$server, $options] = $this->input($request);

        try {
            $result = $this->importer->start($server, $options);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'unknown_folder', 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => 'cannot_import', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => ['batch' => $result['batch'], 'queued' => $result['queued'], 'skipped' => $result['skipped']]], 202);
    }

    /** The newest batches with their counts per status. */
    public function index(): JsonResponse
    {
        $batches = ImportItem::selectRaw('batch, min(created_at) as started_at, count(*) as total')
            ->groupBy('batch')->orderByDesc('started_at')->limit(50)->get();

        return response()->json(['data' => $batches->map(fn ($b) => ['batch' => $b->batch, 'started_at' => $b->started_at, 'total' => (int) $b->total] + $this->summary($b->batch))->values()]);
    }

    public function show(string $batch): JsonResponse
    {
        $items = ImportItem::where('batch', $batch)->orderBy('id')->get();
        abort_if($items->isEmpty(), 404);

        return response()->json(['data' => ['batch' => $batch, 'total' => $items->count()] + $this->summary($batch) + [
            'items' => $items->map(fn (ImportItem $i) => ['id' => $i->id, 'title' => $i->title, 'status' => $i->status, 'reason' => $i->reason, 'track_id' => $i->track_id, 'bytes' => $i->bytes])->values(),
        ]]);
    }

    /** Cancels what is still queued; a running download finishes. */
    public function destroy(string $batch): JsonResponse
    {
        $cancelled = ImportItem::where('batch', $batch)->where('status', ImportItem::QUEUED)
            ->update(['status' => ImportItem::CANCELLED, 'reason' => 'cancelled', 'finished_at' => now()]);

        return response()->json(['status' => 'ok', 'cancelled' => $cancelled]);
    }

    /** @return array{0: DlnaServer, 1: array} */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'server_id' => ['required', 'integer', 'exists:dlna_servers,id'],
            'root' => ['nullable', 'string', 'max:500'],
            'album' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'allow_transcodes' => ['nullable', 'boolean'],
        ]);

        return [DlnaServer::findOrFail($data['server_id']), array_filter(collect($data)->except('server_id')->all(), fn ($v) => $v !== null)];
    }

    /** @return array{counts: array<string, int>} */
    private function summary(string $batch): array
    {
        return ['counts' => ImportItem::where('batch', $batch)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all()];
    }
}
