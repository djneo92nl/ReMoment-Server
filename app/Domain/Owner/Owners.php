<?php

namespace App\Domain\Owner;

use App\Models\LibraryOwner;
use App\Models\OwnerToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Creating, changing and deleting library owners, and the PIN login (docs/architecture/multi-user.md). Admin acts; nobody registers. */
class Owners
{
    public const MAX_PIN_ATTEMPTS = 5;

    /** @throws \InvalidArgumentException a name that is empty or taken, a PIN that is not 4-8 digits */
    public function create(string $name, ?string $pin = null, ?string $color = null): LibraryOwner
    {
        $name = $this->cleanName($name);
        $this->assertFree($name);
        $this->assertPin($pin);

        return LibraryOwner::create(['name' => $name, 'slug' => $this->slugFor($name), 'color' => $this->cleanColor($color), 'pin_hash' => $pin !== null && $pin !== '' ? Hash::make($pin) : null]);
    }

    /** @param  array{name?: string, color?: ?string, pin?: ?string, clear_pin?: bool, exposed?: bool}  $changes */
    public function update(LibraryOwner $owner, array $changes): LibraryOwner
    {
        if (isset($changes['name']) && $this->cleanName($changes['name']) !== $owner->name) {
            $name = $this->cleanName($changes['name']);
            $this->assertFree($name, $owner);
            // The slug stays: apps and cookies refer to it.
            $owner->name = $name;
        }
        if (array_key_exists('color', $changes)) {
            $owner->color = $this->cleanColor($changes['color']);
        }
        if (!empty($changes['clear_pin'])) {
            $owner->pin_hash = null;
            $owner->tokens()->delete();
        } elseif (isset($changes['pin']) && $changes['pin'] !== '') {
            $this->assertPin($changes['pin']);
            $owner->pin_hash = Hash::make($changes['pin']);
            // A new PIN signs every app out of this owner.
            $owner->tokens()->delete();
        }
        if (isset($changes['exposed'])) {
            $owner->exposed = (bool) $changes['exposed'];
        }
        $owner->save();

        return $owner;
    }

    /** @return bool false for the House owner, which always exists once made */
    public function delete(LibraryOwner $owner): bool
    {
        if ($owner->is_house) {
            return false;
        }

        // The library of a deleted profile goes to House: nothing is lost (decided 2026-11-28).
        app(Ownerships::class)->handOverToHouse($owner);
        $owner->delete();

        return true;
    }

    /** The shared owner of what nobody owns (decided 2026-11-28); made on first use. */
    public function house(): LibraryOwner
    {
        return LibraryOwner::where('is_house', true)->first()
            ?? LibraryOwner::create(['name' => 'House', 'slug' => $this->slugFor('House'), 'is_house' => true]);
    }

    /**
     * Checks a PIN (rate limited per address and owner). True for an owner without a PIN.
     *
     * @return bool|int true when right, false when wrong, or the seconds to wait when locked out
     */
    public function checkPin(LibraryOwner $owner, ?string $pin, string $ip): bool|int
    {
        if (!$owner->hasPin()) {
            return true;
        }

        $key = 'owner-pin|'.$owner->id.'|'.$ip;
        if (RateLimiter::tooManyAttempts($key, self::MAX_PIN_ATTEMPTS)) {
            return RateLimiter::availableIn($key);
        }

        if ($pin !== null && Hash::check($pin, $owner->pin_hash)) {
            RateLimiter::clear($key);

            return true;
        }

        RateLimiter::hit($key, 300);

        return false;
    }

    /** @return array{0: OwnerToken, 1: string} */
    public function issueToken(LibraryOwner $owner, ?string $deviceName): array
    {
        return OwnerToken::issue($owner, $deviceName);
    }

    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags($name)) ?? '');
        if ($name === '' || mb_strlen($name) > 60) {
            throw new \InvalidArgumentException('A name of 1 to 60 characters is needed.');
        }

        return $name;
    }

    private function assertFree(string $name, ?LibraryOwner $except = null): void
    {
        $taken = LibraryOwner::whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists();
        if ($taken) {
            throw new \InvalidArgumentException('That name is taken.');
        }
    }

    private function assertPin(?string $pin): void
    {
        if ($pin !== null && $pin !== '' && !preg_match('/^\d{4,8}$/', $pin)) {
            throw new \InvalidArgumentException('A PIN is 4 to 8 digits.');
        }
    }

    private function cleanColor(?string $color): ?string
    {
        return $color !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : null;
    }

    private function slugFor(string $name): string
    {
        $base = Str::slug($name) ?: 'owner';
        $slug = $base;
        for ($i = 2; LibraryOwner::where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
