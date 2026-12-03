<?php

namespace Tests\Support;

use App\Integrations\BangOlufsen\Ase\MusicPlayerDriver;
use App\Models\Device;

/** The ASE music driver talking to a FakeAseConnector, for a path that builds its own driver (the REST API). Set `$connector` first. */
class FakeAseMusicPlayerDriver extends MusicPlayerDriver
{
    public static ?FakeAseConnector $connector = null;

    public function __construct(Device $device)
    {
        parent::__construct($device);

        $this->deviceApi = self::$connector ?? new FakeAseConnector;
    }
}
