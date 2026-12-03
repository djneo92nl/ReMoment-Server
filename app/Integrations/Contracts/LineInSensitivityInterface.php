<?php

namespace App\Integrations\Contracts;

use App\Domain\Device\Settings\ChoiceSetting;

interface LineInSensitivityInterface
{
    public function getLineInSensitivity(): ChoiceSetting;

    /** @throws \InvalidArgumentException for a value the device does not list */
    public function setLineInSensitivity(string $sensitivity): void;
}
