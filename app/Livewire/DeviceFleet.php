<?php

namespace App\Livewire;

use App\Domain\Device\DeviceBulk;
use App\Domain\Device\DeviceCapabilities;
use App\Domain\Device\DeviceList;
use App\Domain\Device\DeviceStatus;
use App\Models\Device;
use App\Models\Room;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/devices`: the fleet at a glance (summary strip whose numbers filter), a Cards or Table view, search and filters,
 * grouping by room and bulk actions on a selection (docs/architecture/devices-pages.md). The table is the technical
 * view; the cards stay the default. The view is kept in a plain cookie (read raw, it carries nothing private).
 */
class DeviceFleet extends Component
{
    public const COLUMNS = ['name', 'state', 'uptime', 'latency', 'room'];

    #[Url(as: 'view')]
    public string $view = '';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $state = '';

    #[Url]
    public string $brand = '';

    #[Url]
    public string $room = '';

    #[Url]
    public string $capability = '';

    #[Url]
    public bool $problems = false;

    #[Url(as: 'group')]
    public bool $byRoom = false;

    #[Url]
    public bool $hidden = false;

    #[Url]
    public string $sort = 'state';

    #[Url]
    public string $dir = 'asc';

    /** @var list<int> */
    public array $selected = [];

    public ?string $feedback = null;

    public bool $feedbackIsError = false;

    public function mount(): void
    {
        if (!in_array($this->view, ['cards', 'table'], true)) {
            $cookie = $_COOKIE['devices_view'] ?? '';
            $this->view = in_array($cookie, ['cards', 'table'], true) ? $cookie : 'cards';
        }
    }

    public function sortBy(string $column): void
    {
        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
    }

    /** One of the summary numbers: filter to it. */
    public function filterState(string $state): void
    {
        $this->problems = $state === 'problems';
        $this->state = in_array($state, ['playing', 'paused', 'standby', 'unreachable'], true) ? $state : '';
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'state', 'brand', 'room', 'capability', 'problems');
    }

    public function bulk(string $action, ?int $roomId = null): void
    {
        $ids = array_map('intval', $this->selected);
        if ($ids === []) {
            return;
        }
        if ($action === 'restart_listeners') {
            abort_unless(auth()->check(), 403);
        }

        $result = match ($action) {
            'standby' => DeviceBulk::standby($ids),
            'pause' => DeviceBulk::pause($ids),
            'hide' => DeviceBulk::hide($ids),
            'unhide' => DeviceBulk::hide($ids, false),
            'restart_listeners' => DeviceBulk::restartListeners($ids),
            'room' => DeviceBulk::assignRoom($ids, $roomId ? Room::find($roomId) : null),
            default => abort(422),
        };

        $this->feedbackIsError = $result['failed'] > 0;
        $this->feedback = "{$result['done']} done".($result['failed'] ? ", {$result['failed']} failed" : '').'.';
        if (in_array($action, ['hide', 'unhide', 'room'], true)) {
            $this->selected = [];
        }
    }

    public function render(): View
    {
        $all = DeviceList::visible($this->hidden);
        $table = $this->view === 'table';

        // Statuses are only worked out where they are shown or filtered on.
        $needStatus = $table || $this->problems;
        $rows = $all->map(fn (Device $device) => [
            'device' => $device,
            'status' => $needStatus ? DeviceStatus::for($device) : null,
            'state' => $device->state?->value ?? 'unreachable',
        ]);

        $summary = $this->summary($all);

        $rows = $rows->filter(function (array $row) {
            /** @var Device $device */
            $device = $row['device'];

            return ($this->search === '' || str_contains(mb_strtolower($device->device_name.' '.$device->ip_address.' '.$device->device_product_type), mb_strtolower($this->search)))
                && ($this->state === '' || $row['state'] === $this->state)
                && ($this->brand === '' || $device->device_brand_name === $this->brand)
                && ($this->room === '' || (string) $device->room_id === $this->room || ($this->room === 'none' && $device->room_id === null))
                && (!$this->problems || ($row['status']['problem'] ?? null) !== null)
                && ($this->capability === '' || in_array($this->capability, DeviceCapabilities::for($device), true));
        });

        if ($table) {
            $rows = $this->sorted($rows)->values();
        }

        return view('livewire.device-fleet', [
            'rows' => $rows->values(),
            'summary' => $summary,
            'brands' => $all->pluck('device_brand_name')->filter()->unique()->sort()->values(),
            'rooms' => Room::orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'hiddenCount' => DeviceList::hiddenCount(),
            'admin' => auth()->check(),
            'filtering' => $this->search !== '' || $this->state !== '' || $this->brand !== '' || $this->room !== '' || $this->capability !== '' || $this->problems,
            'groups' => $this->byRoom && !$table ? $rows->groupBy(fn ($row) => $row['device']->room?->name ?? '')->sortBy(fn ($g, $name) => $name === '' ? 'zzz' : $name) : null,
        ]);
    }

    /** @return array{total: int, playing: int, paused: int, standby: int, unreachable: int, problems: int, expected_offline: int} */
    private function summary($all): array
    {
        $fleet = DeviceStatus::fleet();
        $counts = $fleet['counts'];

        return [
            'total' => $all->count(),
            'playing' => $counts['playing'],
            'paused' => $counts['paused'],
            'standby' => $counts['standby'],
            'unreachable' => $counts['unreachable'],
            'problems' => $counts['problems'],
            'expected_offline' => $counts['expected_offline'],
        ];
    }

    private function sorted($rows)
    {
        $key = fn (array $row) => match ($this->sort) {
            'name' => mb_strtolower($row['device']->device_name),
            'uptime' => $row['status']['uptime']['h24'] ?? -1,
            'latency' => $row['status']['latency_ms']['p50'] ?? PHP_INT_MAX,
            'room' => mb_strtolower($row['device']->room?->name ?? '~'),
            default => ['playing' => 0, 'paused' => 1, 'standby' => 2, 'unreachable' => 3][$row['state']] ?? 4,
        };

        return $this->dir === 'desc' ? $rows->sortByDesc($key) : $rows->sortBy($key);
    }
}
