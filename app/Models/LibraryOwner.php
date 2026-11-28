<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Whose library, playlists and history these are (docs/architecture/multi-user.md, decided 2026-11-28: the word in code is
 * "owner", because "profile" already means the install profile control/standard/full). Not an account: no registration, no
 * roles, no password, and never admin rights; the admin gate stays the one shared login. The PIN is optional.
 */
class LibraryOwner extends Model
{
    protected $fillable = ['name', 'slug', 'color', 'pin_hash', 'exposed', 'is_house'];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return ['exposed' => 'boolean', 'is_house' => 'boolean'];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(OwnerToken::class);
    }

    public function hasPin(): bool
    {
        return $this->pin_hash !== null;
    }

    /** @return array{id: int, name: string, slug: string, color: ?string, protected: bool, house: bool, exposed: bool} */
    public function toApi(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'slug' => $this->slug, 'color' => $this->color, 'protected' => $this->hasPin(), 'house' => $this->is_house, 'exposed' => $this->exposed];
    }
}
