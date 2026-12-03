<?php

namespace App\Domain\Device\Settings;

final readonly class MediaServersState
{
    /** @param  MediaServer[]  $servers */
    public function __construct(
        public array $servers,
        public bool $expertMode,
        public bool $browseForArtistImages,
    ) {}

    public function find(string $id): ?MediaServer
    {
        foreach ($this->servers as $server) {
            if (strcasecmp($server->id, $id) === 0) {
                return $server;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        return [
            'servers' => array_map(fn (MediaServer $s) => $s->toArray(), $this->servers),
            'expert_mode' => $this->expertMode,
            'browse_for_artist_images' => $this->browseForArtistImages,
        ];
    }
}
