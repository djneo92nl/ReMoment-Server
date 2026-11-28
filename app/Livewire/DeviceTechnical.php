<?php

namespace App\Livewire;

use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\DeviceCapabilityReasons;
use App\Domain\Device\DeviceDiagnose;
use App\Domain\Device\DeviceDiagnostics;
use App\Domain\Device\DeviceEvents;
use App\Domain\Device\DeviceStatus;
use App\Domain\Device\DriverLint;
use App\Domain\Features\CustomFeatures;
use App\Domain\Features\FeatureCatalogue;
use App\Domain\Features\FeatureException;
use App\Domain\Features\FeatureRunner;
use App\Domain\Features\RequestConsole;
use App\Models\Device;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The technical page of a device (`/devices/{id}/technical`, docs/architecture/devices-pages.md): health, the
 * reachability ladder, connection, timeline, capabilities with reasons, live cache values, latency, meta and
 * "Use this device". Reading is open like the rest of `/devices`; the buttons (ladder, restart listener, refresh,
 * find again, expected offline) need the admin login.
 */
class DeviceTechnical extends Component
{
    public int $deviceId;

    /** The kinds shown in the timeline; empty = all. */
    public array $kinds = [];

    public ?array $ladder = null;

    public ?string $notice = null;

    public bool $failed = false;

    /** Feature inputs by feature key then parameter name; results of reads and runs by key. */
    public array $inputs = [];

    public array $featureResults = [];

    /** The request console (admin): a GET and what to make of the answer. */
    public string $consolePath = '/';

    public ?int $consolePort = null;

    public ?array $consoleResult = null;

    public string $newLabel = '';

    public string $newPointer = '';

    public string $newKind = 'readonly';

    public function mount(Device $device): void
    {
        $this->deviceId = $device->id;
    }

    public function diagnose(): void
    {
        $this->authorizeAdmin();
        $this->ladder = DeviceDiagnose::run($this->device());
    }

    public function restartListener(): void
    {
        $this->authorizeAdmin();
        DeviceDiagnostics::restartListener($this->device());
        $this->say('Restart requested: the listener manager picks it up within a few seconds.');
    }

    public function refreshDevice(): void
    {
        $this->authorizeAdmin();

        try {
            $result = DeviceDiagnostics::refresh($this->device());
            $this->say($result['sources'] === null ? 'Cached values cleared.' : "Cached values cleared, {$result['sources']} sources read.");
        } catch (\Throwable $e) {
            $this->say('The device did not respond: '.$e->getMessage(), true);
        }
    }

    public function rediscover(): void
    {
        $this->authorizeAdmin();
        $result = DeviceDiagnostics::rediscover($this->device());

        $this->say(match (true) {
            !$result['found'] => 'The device was not found on the network.',
            $result['changed'] => "Found again at {$result['ip_address']}; the address was updated.",
            default => "Found again at {$result['ip_address']}: the address is unchanged.",
        }, !$result['found']);
    }

    public function toggleExpectedOffline(): void
    {
        $this->authorizeAdmin();
        $device = $this->device();
        $device->update(['expected_offline' => !$device->expected_offline]);
        $this->say($device->expected_offline ? 'Marked as expected offline: it is left out of fleet health and alerts.' : 'Counted in fleet health again.');
    }

    public function render(): View
    {
        $device = $this->device();
        $capabilities = DeviceCapabilities::for($device);

        return view('livewire.device-technical', [
            'device' => $device,
            'status' => DeviceStatus::for($device),
            'strip' => DeviceStatus::strip($device->id),
            'events' => DeviceEvents::recent($device->id, $this->kinds ?: null, null, 40),
            'reasons' => DeviceCapabilityReasons::for($device),
            'lint' => DriverLint::for($device),
            'diagnostics' => DeviceDiagnostics::for($device),
            'usage' => DeviceDiagnostics::useThisDevice($device, $capabilities),
            'admin' => auth()->check(),
            'kindOptions' => DeviceEvents::KINDS,
            'features' => collect(FeatureCatalogue::for($device))->filter(fn ($row) => $row['supported'])->groupBy(fn ($row) => $row['feature']->group)->sortKeys(),
            'featuresScanned' => FeatureCatalogue::scanned($device),
            'pointers' => $this->pointers($this->consoleResult),
        ]);
    }

    private function device(): Device
    {
        return Device::findOrFail($this->deviceId);
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->check(), 403);
        $this->notice = null;
    }

    private function say(string $message, bool $failed = false): void
    {
        $this->notice = $message;
        $this->failed = $failed;
    }

    // --- features ----------------------------------------------------------------------------------------------

    public function readFeature(string $key): void
    {
        $this->runFeatureCall($key, fn ($feature) => ['ok' => true, 'value' => FeatureRunner::read($this->device(), $feature)]);
    }

    public function runFeature(string $key): void
    {
        $this->runFeatureCall($key, function ($feature) use ($key) {
            $params = [];
            foreach ($feature->params as $name => $schema) {
                $given = $this->inputs[$key][$name] ?? null;
                // An unchecked toggle sends false, an untouched field nothing.
                $params[$name] = $given === null && ($schema['type'] ?? '') === 'boolean' ? false : $given;
            }
            $result = FeatureRunner::invoke($this->device(), $feature, array_filter($params, fn ($v) => $v !== null && $v !== ''), auth()->check());

            return ['ok' => true, 'value' => $result['value']];
        });
    }

    public function scanFeatures(): void
    {
        $this->authorizeAdmin();

        try {
            $result = FeatureCatalogue::scan($this->device());
            $this->say($result['count'] === 0 ? 'The device describes no features of its own (manifests and custom features still apply).' : "{$result['count']} features found ({$result['sources']['0']}".(count($result['sources']) > 1 ? ', '.$result['sources'][1] : '').').');
        } catch (\Throwable $e) {
            $this->say('The scan failed: '.$e->getMessage(), true);
        }
    }

    /** "Worked on my hardware": a label, never a permission. */
    public function markWorked(string $key): void
    {
        $this->authorizeAdmin();
        CustomFeatures::override($this->device(), $key, ['household_verified' => true]);
    }

    public function hideFeature(string $key): void
    {
        $this->authorizeAdmin();
        CustomFeatures::override($this->device(), $key, ['hidden' => true]);
    }

    public function consoleGet(): void
    {
        $this->authorizeAdmin();
        $this->consoleResult = null;

        try {
            $this->consoleResult = RequestConsole::get($this->device(), $this->consolePath, $this->consolePort ?: null);
        } catch (\InvalidArgumentException $e) {
            $this->say($e->getMessage(), true);
        }
    }

    public function pickPointer(string $pointer): void
    {
        $this->newPointer = $pointer;
    }

    public function makeFeature(): void
    {
        $this->authorizeAdmin();

        try {
            $feature = CustomFeatures::make($this->device(), [
                'label' => $this->newLabel, 'kind' => 'readonly',
                'read' => array_filter(['path' => $this->consolePath, 'pointer' => $this->newPointer ?: null, 'port' => $this->consolePort ?: null]),
            ]);
            $this->say("Feature {$feature->label} made: it is in the list above.");
            $this->reset('newLabel', 'newPointer');
        } catch (\InvalidArgumentException $e) {
            $this->say($e->getMessage(), true);
        }
    }

    /** @return array<string, string> pointer => preview of every scalar in a console answer (the first 60) */
    private function pointers(?array $result): array
    {
        $out = [];
        $walk = function ($node, string $pointer) use (&$walk, &$out) {
            if (count($out) >= 60) {
                return;
            }
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $walk($v, $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $k));
                }
            } else {
                $out[$pointer] = mb_substr(var_export($node, true), 0, 60);
            }
        };
        if (is_array($result['json'] ?? null)) {
            $walk($result['json'], '');
        }

        return $out;
    }

    private function runFeatureCall(string $key, \Closure $call): void
    {
        $row = FeatureCatalogue::find($this->device(), $key);
        if ($row === null || !$row['supported']) {
            $this->featureResults[$key] = ['ok' => false, 'message' => $row['reason'] ?? 'Unknown feature.'];

            return;
        }

        try {
            $this->featureResults[$key] = $call($row['feature']);
        } catch (FeatureException $e) {
            $this->featureResults[$key] = ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
