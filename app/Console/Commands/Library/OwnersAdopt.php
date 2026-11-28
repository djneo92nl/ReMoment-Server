<?php

namespace App\Console\Commands\Library;

use App\Domain\Owner\Owners;
use App\Domain\Owner\Ownerships;
use App\Domain\Profile\Profile;
use App\Models\LibraryOwner;
use Illuminate\Console\Command;

class OwnersAdopt extends Command
{
    protected $signature = 'owners:adopt {name : The profile that inherits the existing library (made when it does not exist)}
        {--undo : Take the existing library out of that profile again (the links only; nothing is deleted)}';

    protected $description = 'Give a profile every local track nobody owns yet: the first profile inheriting the library that existed before profiles';

    public function handle(Owners $owners, Ownerships $ownerships): int
    {
        if (!Profile::allows('library')) {
            $this->error('Profiles need the library, which this profile does not run.');

            return self::FAILURE;
        }

        $owner = LibraryOwner::whereRaw('lower(name) = ?', [mb_strtolower(trim($this->argument('name')))])->first();

        if ($this->option('undo')) {
            if ($owner === null) {
                $this->error('No such profile.');

                return self::FAILURE;
            }
            $this->info($ownerships->release($owner).' track(s) taken out of '.$owner->name."'s library; the files stay.");

            return self::SUCCESS;
        }

        try {
            $owner ??= $owners->create($this->argument('name'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($ownerships->adoptUnowned($owner)." track(s) added to {$owner->name}'s library.");

        return self::SUCCESS;
    }
}
