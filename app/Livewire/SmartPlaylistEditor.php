<?php

namespace App\Livewire;

use App\Domain\Library\SmartPlaylist\SmartFields;
use App\Domain\Library\SmartPlaylist\SmartPlaylistBuilder;
use App\Models\Media\Playlist;
use Livewire\Component;

/** Rule editor of a smart playlist: rows of field / operator / value, with a live preview of what they select. */
class SmartPlaylistEditor extends Component
{
    public Playlist $playlist;

    public string $name = '';

    public string $match = 'all';

    /** @var list<array{field: string, operator: string, value: string|int|null}> */
    public array $rules = [];

    public string $sort = 'random';

    public int $limit = SmartPlaylistBuilder::DEFAULT_LIMIT;

    /** No limit: the playlist keeps every match (up to SmartPlaylistBuilder::MAX_LIMIT). */
    public bool $unlimited = false;

    /** `daily` or `on_play` (a fresh selection each time it is played). */
    public string $refresh = SmartPlaylistBuilder::REFRESH_DAILY;

    /** A mood: shown on the clients' Moods shelf, always read from the Local library. */
    public bool $mood = false;

    public string $icon = '';

    public string $color = '';

    public function mount(Playlist $playlist): void
    {
        $this->playlist = $playlist;
        $this->name = $playlist->name;

        $definition = SmartPlaylistBuilder::normalize($playlist->rules);
        $this->match = $definition['match'];
        $this->rules = $definition['rules'];
        $this->sort = $definition['sort'];
        $this->limit = $definition['limit'] ?? SmartPlaylistBuilder::DEFAULT_LIMIT;
        $this->unlimited = $definition['limit'] === null;
        $this->refresh = $definition['refresh'];
        $this->mood = $playlist->kind === 'mood';
        $this->icon = (string) $playlist->icon;
        $this->color = (string) $playlist->color;
    }

    public function addRule(): void
    {
        $field = array_key_first(SmartFields::all());

        $this->rules[] = ['field' => $field, 'operator' => array_key_first(SmartFields::find($field)->operators), 'value' => ''];
    }

    public function removeRule(int $index): void
    {
        unset($this->rules[$index]);
        $this->rules = array_values($this->rules);
    }

    /** A new field has other operators and values: start the row over. */
    public function updatedRules(mixed $value, string $key): void
    {
        [$index, $property] = array_pad(explode('.', $key, 2), 2, null);

        if ($property === 'field' && ($field = SmartFields::find($value)) && isset($this->rules[$index])) {
            $this->rules[$index]['operator'] = array_key_first($field->operators);
            $this->rules[$index]['value'] = '';
        }
    }

    public function save(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9-]*$/'],
            'color' => ['nullable', 'string', 'max:20', 'regex:/^[a-z0-9-]*$/'],
        ]);

        $definition = SmartPlaylistBuilder::normalize($this->definition());

        $this->playlist->update([
            'name' => trim($this->name),
            'rules' => $definition,
            'kind' => $this->mood ? 'mood' : 'playlist',
            'icon' => $this->icon === '' ? null : $this->icon,
            'color' => $this->color === '' ? null : $this->color,
        ]);
        SmartPlaylistBuilder::refresh($this->playlist);

        session()->flash('success', 'Smart playlist saved.');

        $this->redirectRoute('playlists.show', $this->playlist);
    }

    private function definition(): array
    {
        return ['match' => $this->match, 'rules' => $this->rules, 'sort' => $this->sort, 'limit' => $this->unlimited ? null : $this->limit, 'refresh' => $this->refresh];
    }

    public function render()
    {
        $definition = $this->definition();
        $scope = $this->mood ? SmartPlaylistBuilder::MOOD_SCOPE : null;

        return view('livewire.smart-playlist-editor', [
            'fields' => SmartFields::definitions(),
            'sorts' => SmartPlaylistBuilder::SORTS,
            'cap' => $this->unlimited ? SmartPlaylistBuilder::MAX_LIMIT : min($this->limit, SmartPlaylistBuilder::MAX_LIMIT),
            'matches' => SmartPlaylistBuilder::count($definition, $scope),
            'preview' => SmartPlaylistBuilder::preview($definition, 10, $scope),
            'incomplete' => count($this->rules) - count(SmartPlaylistBuilder::normalize($definition)['rules']),
        ]);
    }
}
