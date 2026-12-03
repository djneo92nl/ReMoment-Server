<?php

namespace App\Integrations\BangOlufsen\Ase\Console;

use App\Integrations\BangOlufsen\Ase\AseFeatureGate;
use App\Models\Device;
use Illuminate\Console\Command;

class AseFeature extends Command
{
    protected $signature = 'ase:feature
        {device : Device id or IP address}
        {feature? : One of the ASE feature keys (none: list them all)}
        {--on : Turn the feature on for this device}
        {--off : Turn the feature off for this device}
        {--reset : Back to the model\'s setting in config/devices.php}';

    protected $description = 'Try an ASE tablet-app feature on one device (a test override); the model list in config/devices.php only gets a feature once it is verified';

    public function handle(): int
    {
        $target = (string) $this->argument('device');
        $device = ctype_digit($target) ? Device::find((int) $target) : Device::where('ip_address', $target)->first();

        if ($device === null) {
            $this->error("No device {$target}.");

            return self::FAILURE;
        }

        $feature = $this->argument('feature');
        $flags = array_filter([$this->option('on'), $this->option('off'), $this->option('reset')]);

        if ($feature === null) {
            $this->table(['Feature', 'Model', 'Override', 'Effective'], array_map(fn (string $key) => [
                $key,
                in_array($key, AseFeatureGate::modelFeatures($device), true) ? 'yes' : '-',
                isset(AseFeatureGate::overrides($device)[$key]) ? (AseFeatureGate::overrides($device)[$key] ? 'on' : 'off') : '',
                AseFeatureGate::enabled($device, $key) ? 'ON' : 'off',
            ], AseFeatureGate::FEATURES));

            return self::SUCCESS;
        }

        if (count($flags) !== 1) {
            $this->error('Give exactly one of --on, --off, --reset.');

            return self::FAILURE;
        }

        try {
            AseFeatureGate::setOverride($device, $feature, $this->option('reset') ? null : ($this->option('on') ? true : false));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$device->device_name}: {$feature} is now ".(AseFeatureGate::enabled($device, $feature) ? 'on' : 'off').'.');

        return self::SUCCESS;
    }
}
