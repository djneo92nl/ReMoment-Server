<?php

namespace App\Domain\Ai;

use App\Domain\Credentials\ServiceCredentials;
use App\Domain\Profile\Profile;
use Illuminate\Support\Facades\Cache;

/** Whether the AI assistant is on, what it may send, and the household's daily limit (docs/architecture/ai.md). */
final class Ai
{
    public const SERVICE = 'ai';

    /** A key is set and the profile has a library to work on. */
    public static function enabled(): bool
    {
        return Profile::allows('library') && ServiceCredentials::configured(self::SERVICE);
    }

    /** Whether artist and track names may leave the server. Off unless the admin switched it on. */
    public static function sharesNames(): bool
    {
        return ServiceCredentials::value(self::SERVICE, 'share_names') === '1';
    }

    public static function dailyLimit(): int
    {
        return max(0, (int) ServiceCredentials::value(self::SERVICE, 'daily_limit'));
    }

    public static function usedToday(): int
    {
        return min(self::dailyLimit(), (int) Cache::get(self::counterKey(), 0));
    }

    /**
     * Counts one action against today's limit, before anything is sent. A failed action stays counted: the provider may bill it.
     *
     * @throws AiException when AI is off or the limit is reached
     */
    public static function reserve(): void
    {
        if (!self::enabled()) {
            throw AiException::notConfigured();
        }

        Cache::add(self::counterKey(), 0, now()->endOfDay());
        if (Cache::increment(self::counterKey()) > self::dailyLimit()) {
            Cache::decrement(self::counterKey());

            throw AiException::dailyLimit(self::dailyLimit());
        }
    }

    /** @return array{enabled: bool, shares_names: bool, daily_limit: int, used_today: int} */
    public static function status(): array
    {
        return ['enabled' => self::enabled(), 'shares_names' => self::sharesNames(), 'daily_limit' => self::dailyLimit(), 'used_today' => self::usedToday()];
    }

    private static function counterKey(): string
    {
        return 'ai:actions:'.now()->format('Y-m-d');
    }
}
