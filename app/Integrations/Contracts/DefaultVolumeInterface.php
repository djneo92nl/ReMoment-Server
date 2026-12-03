<?php

namespace App\Integrations\Contracts;

use App\Domain\Device\Settings\NumberSetting;

interface DefaultVolumeInterface
{
    /** The level the device starts at after standby, with the speaker range it must lie in. */
    public function getDefaultVolume(): NumberSetting;

    /** @throws \App\Integrations\Common\UnsupportedOperationException when the device does not let it be set; \InvalidArgumentException out of range */
    public function setDefaultVolume(int $level): void;
}
