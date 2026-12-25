<?php

namespace App\Http\Controllers\Api;

use App\Domain\Ai\Ai;
use App\Domain\Ai\ListeningAnalyst;
use App\Domain\Ai\PlaylistMaker;
use App\Domain\Ai\PlaylistRequest;
use App\Domain\Library\LeadingSource;
use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\LibrarySources;
use App\Domain\Library\NotPlayableException;
use App\Domain\Library\PlaybackFailedException;
use App\Domain\Library\SmartPlaylist\SmartPlaylistDescriber;
use App\Domain\Stats\ListeningInsights;
use App\Http\Controllers\Api\Concerns\GuardsDeviceAccess;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The AI assistant (docs/api/ai.md). Open like playlists and stats; App\Domain\Ai\Ai holds the household's daily limit. */
class AiController extends Controller
{
    use GuardsDeviceAccess;

    public function status(): JsonResponse
    {
        return response()->json(Ai::status());
    }

    public function playlist(Request $request, PlaylistMaker $maker): JsonResponse
    {
        $playlist = $maker->make($this->wish($request));

        return response()->json([
            'id' => $playlist->id,
            'name' => $playlist->name,
            'description' => $playlist->description,
            'kind' => $playlist->isMood() ? 'mood' : 'playlist',
            'smart' => $playlist->isSmart(),
            'icon' => $playlist->icon,
            'color' => $playlist->color,
            'track_count' => $playlist->tracks()->count(),
            'rules_summary' => $playlist->isSmart() ? SmartPlaylistDescriber::summary($playlist->rules) : null,
        ], 201);
    }

    /** Just play: fills the device's queue from the same request, without making a playlist. */
    public function play(Request $request, Device $device, PlaylistMaker $maker): JsonResponse
    {
        $wish = $this->wish($request);

        // Before the provider is asked, so a speaker that can't play costs nothing.
        if ($error = $this->assertReachable($device)) {
            return $error;
        }
        if (!LibraryPlayback::availableFor($device)) {
            return $this->unsupported('library_playback');
        }

        try {
            return response()->json(['status' => 'ok'] + $maker->play($wish, $device));
        } catch (NotPlayableException $e) {
            return response()->json(['error' => 'not_playable', 'message' => $e->getMessage()], 422);
        } catch (PlaybackFailedException $e) {
            return response()->json(['error' => 'driver_error', 'message' => $e->getMessage()], 502);
        }
    }

    private function wish(Request $request): PlaylistRequest
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:3', 'max:'.PlaylistRequest::MAX_PROMPT],
            'kind' => ['nullable', 'in:playlist,mood'],
            'method' => ['nullable', 'in:rules,pick'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.PlaylistRequest::MAX_TRACKS],
        ]);

        return new PlaylistRequest(
            trim($data['prompt']),
            mood: ($data['kind'] ?? null) === 'mood',
            pick: ($data['method'] ?? null) === 'pick',
            limit: isset($data['limit']) ? (int) $data['limit'] : null,
        );
    }

    /** The analysis made earlier today, without asking the provider. */
    public function cachedAnalysis(Request $request, ListeningAnalyst $analyst): JsonResponse
    {
        [$days, $hidden] = $this->period($request);

        return response()->json(['data' => $analyst->cached($days, $hidden)]);
    }

    public function analysis(Request $request, ListeningAnalyst $analyst): JsonResponse
    {
        [$days, $hidden] = $this->period($request);

        return response()->json(['data' => $analyst->analyse($days, $hidden, $request->boolean('refresh'))]);
    }

    /** @return array{0: int, 1: list<string>} */
    private function period(Request $request): array
    {
        $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:'.ListeningInsights::MAX_DAYS],
            'client' => ['nullable', 'string', 'max:100'],
            'scope' => ['nullable', 'in:'.implode(',', LeadingSource::apiScopes())],
            'refresh' => ['nullable', 'boolean'],
        ]);
        $client = $request->filled('client') ? Client::byApiToken((string) $request->input('client')) : null;

        return [$request->integer('days', ListeningInsights::DEFAULT_DAYS), LibrarySources::hiddenForRequest($client, $request->input('scope'))];
    }
}
