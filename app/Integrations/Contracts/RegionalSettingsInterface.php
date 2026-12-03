<?php

namespace App\Integrations\Contracts;

use App\Domain\Device\Settings\RegionalSettings;

interface RegionalSettingsInterface
{
    public function getRegionalSettings(): RegionalSettings;

    /**
     * @param  array{country?: string, language?: string, region?: string, date_time_mode?: string}  $changes  only what the device offers
     *
     * @throws \InvalidArgumentException for a value the device does not list
     */
    public function setRegionalSettings(array $changes): void;
}
