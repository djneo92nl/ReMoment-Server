<?php

namespace App\Domain\Ai;

use Illuminate\Http\JsonResponse;

/** An AI action that could not be done, with the API's error code and a message that is safe to show to a guest. */
final class AiException extends \RuntimeException
{
    private function __construct(public readonly string $error, public readonly int $status, string $message)
    {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('ai_not_configured', 422, 'No AI provider is set up. Add a key at Settings › Services & keys.');
    }

    public static function dailyLimit(int $limit): self
    {
        return new self('ai_daily_limit', 429, "The daily limit of {$limit} AI requests is reached. It starts again at midnight.");
    }

    public static function namesNotShared(): self
    {
        return new self('ai_names_not_shared', 422, 'Hand-picked playlists send artist and track names to the AI provider, which is switched off in the settings.');
    }

    public static function failed(string $message): self
    {
        return new self('ai_failed', 502, $message);
    }

    public static function noMatch(): self
    {
        return new self('ai_no_match', 422, 'Nothing in the library fits that request. Try describing it more broadly.');
    }

    public static function notEnoughPlays(int $needed): self
    {
        return new self('ai_not_enough_plays', 422, "There are fewer than {$needed} plays in this period, too few to say something about.");
    }

    /** Expected outcomes, not faults: the client logs what the provider answered. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage()], $this->status);
    }
}
