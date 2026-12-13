<?php

namespace App\Mcp\Tools;

use App\Domain\Library\IdAliases;
use App\Domain\Library\LibraryPlayback;
use App\Domain\Library\PlaylistEditor;
use App\Domain\Library\SmartPlaylist\SmartPlaylistBuilder;
use App\Models\Media\Album;
use App\Models\Media\Playlist;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create and edit playlists made on this server (Spotify playlists are read-only). actions: create (name, smart=true for a rule-based playlist, mood=true for a mood: a smart playlist of the own analysed files shown on the Moods shelf), rename (id, name), delete (id, confirm=true), add_tracks / remove_tracks (id, track_ids), move_track (id, track_id, direction -1 up / +1 down), set_cover (id, cover_style = mosaic|generated|own, new_seed=true for another generated variant; docs/architecture/playlist-covers.md), set_rules (id, rules = {match: all|any, rules: [{field, operator, value}], sort, limit (a cap, 1 to 4000; null = no limit), refresh: daily|on_play}; smart playlists only, re-selects the tracks), set_mood (id, mood true/false, icon, color: free keys; smart playlists only). Read playlists with browse_library kind=playlist; sorts are: random, recently_added, most_played, least_played, last_played, newest, …')]
class ManagePlaylist extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'rename', 'delete', 'add_tracks', 'remove_tracks', 'move_track', 'set_rules', 'set_cover', 'set_mood'])->required(),
            'id' => $schema->integer()->description('Playlist id (all actions but create)'),
            'name' => $schema->string()->max(255),
            'smart' => $schema->boolean()->description('create: a rule-based playlist'),
            'mood' => $schema->boolean()->description('create: a mood (implies smart) / set_mood: make it a mood or an ordinary playlist again'),
            'icon' => $schema->string()->max(40)->description('set_mood: icon key (a-z, 0-9, -); empty clears'),
            'color' => $schema->string()->max(20)->description('set_mood: colour key (a-z, 0-9, -); empty clears'),
            'track_ids' => $schema->array()->items($schema->integer())->description('add_tracks / remove_tracks'),
            'album_id' => $schema->integer()->description('add_tracks: add the album\'s tracks in album order instead of track_ids'),
            'source' => $schema->string()->enum(['files', 'dlna', 'spotify'])->description('add_tracks with album_id: only the tracks of this source'),
            'track_id' => $schema->integer()->description('move_track'),
            'direction' => $schema->integer()->description('move_track: -1 or 1')->min(-1)->max(1),
            'rules' => $schema->object()->description('set_rules: the smart playlist definition'),
            'confirm' => $schema->boolean()->description('delete: must be true'),
            'cover_style' => $schema->string()->enum(['mosaic', 'generated', 'own'])->description('set_cover'),
            'new_seed' => $schema->boolean()->description('set_cover: draw another generated variant'),
        ];
    }

    public function handle(Request $request, PlaylistEditor $editor): Response
    {
        $ids = app(IdAliases::class);
        $raw = $request->all();
        foreach (['track_ids' => 'track'] as $key => $entity) {
            if (is_array($raw[$key] ?? null)) {
                $raw[$key] = array_map(fn ($v) => is_numeric($v) ? $ids->resolve($entity, (int) $v) : $v, $raw[$key]);
            }
        }
        foreach (['id' => 'playlist', 'album_id' => 'album', 'track_id' => 'track'] as $key => $entity) {
            if (isset($raw[$key]) && is_numeric($raw[$key])) {
                $raw[$key] = $ids->resolve($entity, (int) $raw[$key]);
            }
        }
        $request->merge($raw);

        $data = $request->validate([
            'action' => 'required|in:create,rename,delete,add_tracks,remove_tracks,move_track,set_rules,set_cover,set_mood',
            'id' => 'nullable|integer', 'name' => 'nullable|string|max:255', 'smart' => 'nullable|boolean', 'mood' => 'nullable|boolean', 'icon' => 'nullable|string|max:40', 'color' => 'nullable|string|max:20',
            'track_ids' => 'nullable|array', 'track_ids.*' => 'integer|exists:tracks,id',
            'album_id' => 'nullable|integer|exists:albums,id', 'source' => 'nullable|in:files,dlna,spotify',
            'track_id' => 'nullable|integer', 'direction' => 'nullable|integer|in:-1,1',
            'rules' => 'nullable|array', 'confirm' => 'nullable|boolean',
            'cover_style' => 'nullable|in:mosaic,generated,own', 'new_seed' => 'nullable|boolean',
        ]);

        if ($data['action'] === 'create') {
            if (trim($data['name'] ?? '') === '') {
                return Response::error('invalid (422): create needs a name.');
            }

            $playlist = $editor->create($data['name'], (bool) ($data['smart'] ?? false), (bool) ($data['mood'] ?? false));

            return Response::json(['status' => 'ok', ...$this->summary($playlist)]);
        }

        $playlist = isset($data['id']) ? Playlist::find($data['id']) : null;
        if (!$playlist) {
            return Response::error('not_found (404): no playlist with that id.');
        }

        if ($playlist->source !== 'local' && $playlist->source !== 'smart') {
            return Response::error('unsupported (422): only playlists made here can be edited.');
        }

        switch ($data['action']) {
            case 'rename':
                if (!$editor->rename($playlist, $data['name'] ?? '')) {
                    return Response::error('invalid (422): rename needs a name.');
                }
                break;
            case 'delete':
                if (empty($data['confirm'])) {
                    return Response::error("confirmation_required (422): deleting \"{$playlist->name}\" cannot be undone; call again with confirm=true.");
                }
                $editor->delete($playlist);

                return Response::json(['status' => 'ok', 'deleted' => $playlist->id]);
            case 'add_tracks':
            case 'remove_tracks':
                if ($playlist->isSmart()) {
                    return Response::error('unsupported (422): the tracks of a smart playlist come from its rules; use set_rules.');
                }
                if ($data['action'] === 'add_tracks' && !empty($data['album_id'])) {
                    $tracks = LibraryPlayback::albumTracks(Album::findOrFail($data['album_id']));
                    if (!empty($data['source'])) {
                        $tracks = $tracks->filter(fn ($t) => in_array($data['source'], $t->sources(), true));
                    }
                    $data['track_ids'] = $tracks->pluck('id')->map(fn ($id) => (int) $id)->all();
                }
                foreach ($data['track_ids'] ?? [] as $trackId) {
                    $data['action'] === 'add_tracks' ? $editor->addTrack($playlist, $trackId) : $editor->removeTrack($playlist, $trackId);
                }
                break;
            case 'move_track':
                if ($playlist->isSmart() || !isset($data['track_id'], $data['direction'])) {
                    return Response::error('invalid (422): move_track needs track_id and direction on a normal playlist.');
                }
                $editor->moveTrack($playlist, $data['track_id'], $data['direction']);
                break;
            case 'set_cover':
                if (empty($data['cover_style']) || !$editor->setCoverStyle($playlist, $data['cover_style'], (bool) ($data['new_seed'] ?? false))) {
                    return Response::error('invalid (422): set_cover needs cover_style: mosaic, generated, or own when the playlist has an image of its own.');
                }
                break;
            case 'set_mood':
                $ok = array_key_exists('mood', $data) || array_key_exists('icon', $data) || array_key_exists('color', $data)
                    ? $editor->setMood($playlist, array_key_exists('mood', $data) ? (bool) $data['mood'] : null, array_key_exists('icon', $data) ? $data['icon'] : false, array_key_exists('color', $data) ? $data['color'] : false)
                    : false;
                if (!$ok) {
                    return Response::error('invalid (422): set_mood needs a smart playlist and at least one of mood, icon, color (keys are a-z, 0-9 and -).');
                }
                break;
            case 'set_rules':
                if (!$playlist->isSmart()) {
                    return Response::error('unsupported (422): only smart playlists have rules.');
                }
                $editor->setRules($playlist, $data['rules'] ?? SmartPlaylistBuilder::defaults());
                break;
        }

        return Response::json(['status' => 'ok', ...$this->summary($playlist->fresh())]);
    }

    private function summary(Playlist $playlist): array
    {
        return [
            'id' => $playlist->id, 'name' => $playlist->name, 'source' => $playlist->source,
            'kind' => $playlist->kind === 'mood' ? 'mood' : 'playlist', 'icon' => $playlist->icon, 'color' => $playlist->color,
            'track_count' => $playlist->tracks()->count(), 'rules' => $playlist->rules,
        ];
    }
}
