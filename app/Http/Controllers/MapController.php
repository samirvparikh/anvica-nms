<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\DeviceInterface;
use App\Models\TopologyLink;
use App\Models\User;
use App\Services\TopologyService;
use App\Services\UserScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class MapController extends Controller
{
    public function __construct(
        protected UserScopeService $userScope,
        protected TopologyService $topology,
    ) {}

    /**
     * Live topology window + site overview (sites derived from user-scoped devices).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $customerId = $isAdmin ? ($request->integer('user_id') ?: null) : null;

        $devices = $this->userScope
            ->devicesQuery($user, $customerId)
            ->orderBy('location')
            ->orderBy('name')
            ->get();

        $sites = $this->sitesFromDevices($devices);

        $links = TopologyLink::query()
            ->with(['sourceDevice', 'targetDevice'])
            ->whereIn('source_device_id', $devices->pluck('id')->all() ?: [-1])
            ->whereIn('target_device_id', $devices->pluck('id')->all() ?: [-1])
            ->latest()
            ->get();

        $interfacesByDevice = DeviceInterface::query()
            ->whereIn('device_id', $devices->pluck('id')->all() ?: [-1])
            ->orderBy('interface_name')
            ->get(['device_id', 'interface_name'])
            ->groupBy('device_id')
            ->map(fn ($group) => $group->pluck('interface_name')->unique()->values());

        return view('maps.index', [
            'sites' => $sites,
            'devices' => $devices,
            'links' => $links,
            'linkTypes' => TopologyLink::TYPES,
            'interfacesByDevice' => $interfacesByDevice,
            'isAdmin' => $isAdmin,
            'customerId' => $customerId,
            'customers' => $isAdmin ? User::query()->customers()->orderBy('name')->get() : collect(),
        ]);
    }

    /**
     * Live graph JSON polled by the topology window.
     */
    public function topology(Request $request): JsonResponse
    {
        $user = $request->user();
        $customerId = $user->isAdmin() ? ($request->integer('user_id') ?: null) : null;

        return response()->json($this->topology->graph($user, $customerId));
    }

    public function savePositions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'positions' => 'required|array|max:2000',
            'positions.*.id' => 'required|integer',
            'positions.*.x' => 'required|numeric|between:-100000,100000',
            'positions.*.y' => 'required|numeric|between:-100000,100000',
        ]);

        $allowed = array_flip($this->userScope->deviceIds($request->user()));
        $saved = 0;

        foreach ($validated['positions'] as $position) {
            if (! isset($allowed[(int) $position['id']])) {
                continue;
            }

            $saved += Device::query()->whereKey($position['id'])->update([
                'topology_x' => round((float) $position['x'], 2),
                'topology_y' => round((float) $position['y'], 2),
            ]);
        }

        return response()->json(['saved' => $saved]);
    }

    /**
     * Save (or clear) a device's installed location from the live map.
     */
    public function saveGeoPosition(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id' => 'required|integer',
            'lat' => 'nullable|required_with:lng|numeric|between:-90,90',
            'lng' => 'nullable|required_with:lat|numeric|between:-180,180',
        ]);

        $allowed = array_flip($this->userScope->deviceIds($request->user()));
        abort_unless(isset($allowed[(int) $validated['id']]), 404);

        $value = isset($validated['lat'], $validated['lng'])
            ? Device::formatCoordinates((float) $validated['lat'], (float) $validated['lng'])
            : null;

        Device::query()->whereKey($validated['id'])->update(['gps_coordinates' => $value]);

        return response()->json(['saved' => true, 'gps_coordinates' => $value]);
    }

    public function storeLink(Request $request)
    {
        $deviceIds = $this->userScope->deviceIds($request->user());

        $validated = $request->validate([
            'source_device_id' => ['required', 'integer', Rule::in($deviceIds)],
            'target_device_id' => ['required', 'integer', 'different:source_device_id', Rule::in($deviceIds)],
            'source_interface' => 'nullable|string|max:191',
            'target_interface' => 'nullable|string|max:191',
            'link_type' => ['required', Rule::in(array_keys(TopologyLink::TYPES))],
            'capacity_mbps' => 'nullable|integer|min:1|max:10000000',
            'label' => 'nullable|string|max:191',
        ], [], [
            'source_device_id' => 'source device',
            'target_device_id' => 'target device',
        ]);

        TopologyLink::create($validated);

        return redirect()->route('maps.index')->with('success', 'Topology link added.');
    }

    public function destroyLink(Request $request, TopologyLink $link)
    {
        $deviceIds = array_flip($this->userScope->deviceIds($request->user()));
        abort_unless(isset($deviceIds[$link->source_device_id]) || isset($deviceIds[$link->target_device_id]), 404);

        $link->delete();

        return redirect()->route('maps.index')->with('success', 'Topology link removed.');
    }

    /**
     * @param  Collection<int, Device>  $devices
     * @return Collection<int, object{name: string, up_devices: int, total_devices: int, x_pos: int, y_pos: int}>
     */
    private function sitesFromDevices(Collection $devices): Collection
    {
        if ($devices->isEmpty()) {
            return collect();
        }

        $grouped = $devices->groupBy(function (Device $device) {
            $location = trim((string) $device->location);

            return $location !== '' ? $location : 'Unassigned';
        });

        $count = $grouped->count();
        $cols = max(1, (int) ceil(sqrt($count)));
        $rows = max(1, (int) ceil($count / $cols));
        $index = 0;

        return $grouped->map(function (Collection $locationDevices, string $location) use ($cols, $rows, &$index) {
            $row = intdiv($index, $cols);
            $col = $index % $cols;
            $index++;

            $xPos = $cols > 1 ? 12 + (int) round($col * (76 / ($cols - 1))) : 50;
            $yPos = $rows > 1 ? 12 + (int) round($row * (76 / ($rows - 1))) : 50;

            return (object) [
                'name' => $location,
                'total_devices' => $locationDevices->count(),
                'up_devices' => $locationDevices
                    ->where('health_status', Device::HEALTH_UP)
                    ->count(),
                'down_devices' => $locationDevices
                    ->where('health_status', Device::HEALTH_DOWN)
                    ->count(),
                'x_pos' => $xPos,
                'y_pos' => $yPos,
            ];
        })->values();
    }
}
