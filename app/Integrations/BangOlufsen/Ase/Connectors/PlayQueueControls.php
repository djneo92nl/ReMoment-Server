<?php

namespace App\Integrations\BangOlufsen\Ase\Connectors;

use App\Domain\Artwork\LibraryArtwork;
use App\Domain\Device\QueueItem;
use App\Domain\Library\DlnaTrackLookup;
use App\Integrations\Common\AddsToDlnaQueue;
use App\Integrations\Common\UnsupportedOperationException;
use App\Models\Media\Track;
use Illuminate\Support\Collection;

/**
 * "Up next" from the device's own play queue. An item only carries the stream URL it was started
 * with (the device keeps no name, artist or cover for a DLNA track), so each is looked up in the
 * library by that URL; an item the library doesn't know is left out.
 */
trait PlayQueueControls
{
    use AddsToDlnaQueue;

    abstract protected function deviceApiClient(): \App\Integrations\Common\HttpConnector;

    /** @return QueueItem[] */
    public function getUpNext(int $limit = 20): array
    {
        // Offsets count from the playing item (0); the ones ahead of it are positive.
        $queue = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => 1, 'count' => max(1, $limit)])['playQueue'] ?? [];

        $items = [];
        foreach ($queue['playQueueItem'] ?? [] as $item) {
            $url = $item['track']['dlna']['url'] ?? null;
            $track = $url ? DlnaTrackLookup::byUrl($url) : null;

            if ($track === null) {
                continue;
            }

            $items[] = new QueueItem(
                name: $track->name,
                artist: $track->artist?->name,
                album: $track->album?->name,
                image: LibraryArtwork::coverUrl($track->images) ?? LibraryArtwork::coverUrl($track->album?->images),
                duration: $track->duration,
                uri: $url,
            );
        }

        return array_slice($items, 0, $limit);
    }

    /**
     * The stream URL of the queue item a now-playing notification names; null when it has none or is not the playing
     * one (or the next: the notification can be ahead of the queue's own pointer).
     */
    public function playingItemUrl(string $itemId): ?string
    {
        $items = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => 0, 'count' => 2])['playQueue']['playQueueItem'] ?? [];

        return collect($items)->firstWhere('id', $itemId)['track']['dlna']['url'] ?? null;
    }

    /**
     * Empties the speaker's play queue, item by item through the ids it lists (its own `delete` links), so
     * what it played before cannot play on after the library content. Best effort: a queue that cannot be
     * read or an item that cannot be removed never blocks playback.
     */
    public function clearPlayQueue(): void
    {
        try {
            $queue = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue')['playQueue'] ?? [];
            $total = (int) ($queue['total'] ?? 0);

            if ($total === 0) {
                return;
            }

            // Offsets count from the playing item, so the queue starts at a negative one.
            $items = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => (int) ($queue['startOffset'] ?? 0), 'count' => $total])['playQueue']['playQueueItem'] ?? [];
        } catch (\Throwable) {
            return;
        }

        foreach ($items as $item) {
            if (!empty($item['id'])) {
                try {
                    $this->deviceApiClient()->deleteStrict('BeoZone/Zone/PlayQueue/'.$item['id']);
                } catch (\Throwable) {
                    // keep clearing the rest
                }
            }
        }
    }

    /**
     * Puts tracks right after the playing one. The speaker has no insert: its `insert` and `move` links (`PlayQueue?id=N`,
     * `PlayQueue/plid-X?id=N`) **replace the queue from item N to the end** (probed on a BeoSound Moment 2026-12-03,
     * docs/architecture/ase-moment-features.md), so they are never used. Instead the tracks and then the old tail are
     * appended, and the old tail deleted (see rewriteTail()).
     */
    public function playNext(Collection $tracks): void
    {
        $playable = $tracks->filter(fn (Track $track) => (bool) $track->getDlnaUrl())->values();

        if ($playable->isEmpty()) {
            throw new \InvalidArgumentException('None of these tracks have a playable DLNA stream.');
        }

        $tail = $this->queueEntries(1000);
        $new = $playable->map(fn (Track $track) => ['url' => $track->getDlnaUrl(), 'track' => $track])->all();

        if ($tail === []) {
            foreach ($new as $item) {
                $this->enqueueDlna($item['url'], $item['track']);
            }

            return;
        }

        $this->rewriteTail($tail, [...$new, ...array_map(fn ($entry) => ['url' => $entry['url'], 'track' => null], $tail)]);
    }

    public function removeFromQueue(int $position, ?string $expect = null): void
    {
        $entry = $this->queueEntryAt($position, $expect);

        $this->deviceApiClient()->deleteStrict('BeoZone/Zone/PlayQueue/'.$entry['id']);
    }

    /**
     * Moves an item so it ends up at the position of the one at `$to` (before it when moving up, after it when moving
     * down). The speaker's own `move` link replaces the queue from the target on (see playNext()), so the queue after the
     * playing item is rewritten in the new order instead.
     */
    public function moveInQueue(int $from, int $to, ?string $expect = null): void
    {
        $entry = $this->queueEntryAt($from, $expect);
        $target = $this->queueEntryAt($to);

        if ($entry['id'] === $target['id']) {
            return;
        }

        $tail = $this->queueEntries(1000);
        $rest = array_values(array_filter($tail, fn ($e) => $e['id'] !== $entry['id']));
        $at = array_search($target['id'], array_column($rest, 'id'), true) + ($to < $from ? 0 : 1);
        array_splice($rest, $at, 0, [$entry]);

        $this->rewriteTail($tail, array_map(fn ($e) => ['url' => $e['url'], 'track' => null], $rest));
    }

    /** Empties the queue after the playing item. */
    public function clearQueue(): void
    {
        foreach ($this->queueEntries(1000) as $entry) {
            $this->deviceApiClient()->deleteStrict('BeoZone/Zone/PlayQueue/'.$entry['id']);
        }
    }

    /**
     * Gives the queue after the playing item a new order. Appending is the one write that is safe, so the new order is
     * appended first and the old items are deleted after: a failure halfway leaves duplicates, never a lost track. An item
     * with no DLNA url (Deezer, radio) cannot be put back, so it is refused before anything is written.
     *
     * @param  array<int, array{id: string, url: ?string}>  $tail  the items after the playing one, as listed now
     * @param  list<array{url: string, track: ?Track}>  $order  what the queue after the playing item becomes
     */
    private function rewriteTail(array $tail, array $order): void
    {
        foreach ($tail as $entry) {
            if (!$entry['url']) {
                throw new UnsupportedOperationException('The queue holds an item that is not a plain DLNA stream, so it cannot be reordered safely.');
            }
        }

        foreach ($order as $item) {
            $this->enqueueDlna($item['url'], $item['track']);
        }

        foreach ($tail as $entry) {
            $this->deviceApiClient()->deleteStrict('BeoZone/Zone/PlayQueue/'.$entry['id']);
        }
    }

    /**
     * The items after the playing one as the speaker lists them (all of them, also the ones the library doesn't know).
     *
     * @return array<int, array{id: string, url: ?string}>
     */
    private function queueEntries(int $count): array
    {
        $items = $this->deviceApiClient()->getStrict('BeoZone/Zone/PlayQueue', ['offset' => 1, 'count' => max(1, $count)])['playQueue']['playQueueItem'] ?? [];

        return collect($items)
            ->filter(fn ($item) => !empty($item['id']))
            ->map(fn ($item) => ['id' => $item['id'], 'url' => $item['track']['dlna']['url'] ?? null])
            ->values()
            ->all();
    }

    /**
     * The entry of up-next position `$position`: positions count what getUpNext() lists, which leaves out items the
     * library doesn't know. `$expect` is the url listed there.
     *
     * @return array{id: string, url: ?string}
     */
    private function queueEntryAt(int $position, ?string $expect = null): array
    {
        $known = array_values(array_filter($this->queueEntries(1000), fn ($entry) => $entry['url'] && DlnaTrackLookup::byUrl($entry['url']) !== null));
        $entry = $position >= 1 ? ($known[$position - 1] ?? null) : null;

        if ($entry === null) {
            throw new \InvalidArgumentException("There is no queue position {$position}.");
        }

        if ($expect !== null && $entry['url'] !== $expect) {
            throw new \InvalidArgumentException('The queue has changed; reload it and try again.');
        }

        return $entry;
    }
}
