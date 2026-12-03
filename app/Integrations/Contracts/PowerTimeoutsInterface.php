<?php

namespace App\Integrations\Contracts;

use App\Domain\Device\Settings\PowerTimeouts;

interface PowerTimeoutsInterface
{
    public function getPowerTimeouts(): PowerTimeouts;

    /**
     * @param  array{idle?: int, play?: int}  $changes  minutes
     *
     * @throws \InvalidArgumentException outside the range the device gives (it would ignore it and still answer 200)
     */
    public function setPowerTimeouts(array $changes): void;
}
