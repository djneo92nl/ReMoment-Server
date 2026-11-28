<?php

namespace App\Http\Controllers\Api;

use App\Domain\Owner\CurrentOwner;
use App\Domain\Owner\Ownerships;
use App\Http\Controllers\Controller;
use App\Models\Media\Track;
use Illuminate\Http\JsonResponse;

/**
 * Whose library a track is in (docs/api/owners.md, multi-user phase 2). Reading is open; adding to and removing from "my"
 * library needs an owner (`owner.required`): a guest reads and plays but writes to no library.
 */
class OwnershipController extends Controller
{
    public function __construct(private Ownerships $ownerships, private CurrentOwner $current) {}

    public function owners(Track $track): JsonResponse
    {
        return response()->json(['data' => $this->ownerships->ownersOf($track)->map->toApi()->values()]);
    }

    /** "Add to my library": a link, no bytes move. */
    public function add(Track $track): JsonResponse
    {
        $added = $this->ownerships->add($this->current->get(), $track);

        return response()->json(['status' => 'ok', 'added' => $added, 'owners' => $this->ownerships->ownersOf($track)->map->toApi()->values()], $added ? 201 : 200);
    }

    /** "Remove from my library": the link only; the files go when nobody else has the track. */
    public function remove(Track $track): JsonResponse
    {
        $result = $this->ownerships->remove($this->current->get(), $track);
        if (!$result['removed']) {
            return response()->json(['error' => 'not_in_library', 'message' => 'This track is not in your library.'], 404);
        }

        return response()->json(['status' => 'ok', 'deleted' => $result['deleted']]);
    }
}
