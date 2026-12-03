<?php

namespace App\Domain\Device\Settings;

/** A number the device lets you set within a range (default volume, power timeouts). */
final readonly class NumberSetting
{
    public function __construct(public AdjustmentRange $range, public bool $writable = true) {}

    public function toArray(): array
    {
        return [...$this->range->toArray(), 'writable' => $this->writable];
    }
}
