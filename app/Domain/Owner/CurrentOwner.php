<?php

namespace App\Domain\Owner;

use App\Models\LibraryOwner;

/**
 * Who is asking, for this request (null: a guest, who still sees everything local and writes to no library). Set by the
 * `owner` middleware, read anywhere through `app(CurrentOwner::class)->get()`. It never grants admin rights.
 */
final class CurrentOwner
{
    private ?LibraryOwner $owner = null;

    public function set(?LibraryOwner $owner): void
    {
        $this->owner = $owner;
    }

    public function get(): ?LibraryOwner
    {
        return $this->owner;
    }

    public function isGuest(): bool
    {
        return $this->owner === null;
    }
}
