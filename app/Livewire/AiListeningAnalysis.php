<?php

namespace App\Livewire;

use App\Domain\Ai\Ai;
use App\Domain\Ai\AiException;
use App\Domain\Ai\ListeningAnalyst;
use App\Domain\Ai\PlaylistMaker;
use App\Domain\Ai\PlaylistRequest;
use App\Domain\Library\LibrarySources;
use App\Domain\Stats\ListeningInsights;
use Livewire\Component;

/** The AI card on /stats: the listening of the last 90 days in words, asked for with a button, never by itself (docs/architecture/ai.md). */
class AiListeningAnalysis extends Component
{
    public ?string $error = null;

    public function analyse(ListeningAnalyst $analyst, bool $fresh = false): void
    {
        $this->attempt(fn () => $analyst->analyse(ListeningInsights::DEFAULT_DAYS, LibrarySources::hiddenForRequest(null), $fresh));
    }

    /** Makes the playlist of one of the ideas; the index points into today's answer, so the text never comes from the browser. */
    public function makeIdea(int $index, ListeningAnalyst $analyst, PlaylistMaker $maker): void
    {
        $prompt = $this->today($analyst)['ideas'][$index]['prompt'] ?? null;
        if ($prompt === null) {
            return;
        }

        $this->attempt(function () use ($maker, $prompt) {
            $playlist = $maker->make(new PlaylistRequest($prompt));
            session()->flash('success', 'Created "'.$playlist->name.'".');
            $this->redirectRoute('playlists.show', $playlist);
        });
    }

    public function render(ListeningAnalyst $analyst)
    {
        return view('livewire.ai-listening-analysis', ['analysis' => $this->today($analyst), 'ai' => Ai::status(), 'days' => ListeningInsights::DEFAULT_DAYS]);
    }

    private function today(ListeningAnalyst $analyst): ?array
    {
        return $analyst->cached(ListeningInsights::DEFAULT_DAYS, LibrarySources::hiddenForRequest(null));
    }

    private function attempt(\Closure $action): void
    {
        $this->error = null;

        try {
            $action();
        } catch (AiException $e) {
            $this->error = $e->getMessage();
        }
    }
}
