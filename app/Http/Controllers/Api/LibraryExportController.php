<?php

namespace App\Http\Controllers\Api;

use App\Domain\Import\LibraryExport;
use App\Http\Controllers\Controller;
use App\Models\Media\Track;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The source side of an import from another ReMoment server (docs/api/library-export.md), admin token only. */
class LibraryExportController extends Controller
{
    public function manifest(): JsonResponse
    {
        return response()->json(['data' => LibraryExport::manifest()]);
    }

    /** Cursor-paged records, in id order: `?cursor=` is the `next_cursor` of the previous page, `?embeddings=0` leaves the vectors out. */
    public function tracks(Request $request): JsonResponse
    {
        $data = $request->validate(['cursor' => ['nullable', 'integer', 'min:0'], 'limit' => ['nullable', 'integer', 'min:1', 'max:500'], 'embeddings' => ['nullable', 'boolean']]);

        return response()->json(LibraryExport::page((int) ($data['cursor'] ?? 0), (int) ($data['limit'] ?? 200), (bool) ($data['embeddings'] ?? true)));
    }

    public function track(int $trackId): JsonResponse
    {
        $record = LibraryExport::record(Track::with('album.artist', 'artist')->findOrFail($trackId));
        abort_if($record === null, 404);

        return response()->json(['data' => $record]);
    }
}
