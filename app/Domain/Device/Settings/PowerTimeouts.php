<?php

namespace App\Domain\Device\Settings;

/** Minutes of silence (idle) and of playing (play) after which the device goes to standby; 0 switches the rule off. */
final readonly class PowerTimeouts
{
    public function __construct(public NumberSetting $idle, public NumberSetting $play) {}

    public function toArray(): array
    {
        return ['idle' => $this->idle->toArray(), 'play' => $this->play->toArray()];
    }
}
