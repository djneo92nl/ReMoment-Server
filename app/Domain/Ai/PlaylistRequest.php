<?php

namespace App\Domain\Ai;

/** What someone asked for: words, and how the playlist should be made. */
final readonly class PlaylistRequest
{
    public const MAX_PROMPT = 500;

    public const MAX_TRACKS = 500;

    /** @param  bool  $pick  the AI picks the tracks by name (a fixed playlist) instead of writing rules (a smart one) */
    public function __construct(
        public string $prompt,
        public bool $mood = false,
        public bool $pick = false,
        public ?int $limit = null,
    ) {}
}
