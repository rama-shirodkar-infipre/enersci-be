<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    /** List devices currently assigned to the signed-in patient. */
    public function myDevices(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $devices = $this->deviceQuery()
            ->where('device_assignments.patient_id', $patientId)
            ->where('device_assignments.status', 'active')
            ->whereNull('device_assignments.assigned_to')
            ->where('device_assignments.assigned_from', '<=', now())
            ->select('devices.*', ...$this->deviceSelectColumns())
            ->orderBy('devices.id')
            ->get();

        return response()->json(['data' => $devices->map(fn (object $device): array => $this->deviceData($device))]);
    }

    /** List the device fleet for an administrator. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'stock_status' => ['sometimes', Rule::in(['available', 'assigned', 'maintenance', 'retired'])],
            'patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'],
        ]);

        $query = $this->deviceQuery();
        if (isset($filters['stock_status'])) {
            $query->where('devices.stock_status', $filters['stock_status']);
        }
        if (isset($filters['patient_id'])) {
            $query->whereExists(fn (Builder $assignments) => $assignments->selectRaw('1')
                ->from('device_assignments as patient_device_history')
                ->whereColumn('patient_device_history.device_id', 'devices.id')
                ->where('patient_device_history.patient_id', $filters['patient_id']));
        }

        return response()->json(
            $query->select('devices.*', ...$this->deviceSelectColumns())
                ->orderBy('devices.id')
                ->paginate(20)
                ->through(fn (object $device): array => $this->deviceData($device)),
        );
    }

    /** Return the full assignment history for an administrator. */
    public function assignmentHistory(Request $request, int $device): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('devices')->where('id', $device)->exists()) {
            return response()->json(['message' => 'Device not found.'], 404);
        }
        $history = DB::table('device_assignments')
            ->leftJoin('users as patients', 'patients.id', '=', 'device_assignments.patient_id')
            ->leftJoin('users as assigners', 'assigners.id', '=', 'device_assignments.assigned_by')
            ->leftJoin('facilities', 'facilities.id', '=', 'device_assignments.facility_id')
            ->where('device_assignments.device_id', $device)
            ->orderByDesc('device_assignments.assigned_from')
            ->select('device_assignments.id', 'device_assignments.patient_id', 'patients.name as patient_name', 'device_assignments.facility_id', 'facilities.name as facility_name', 'device_assignments.assigned_by', 'assigners.name as assigned_by_name', 'device_assignments.assigned_from', 'device_assignments.assigned_to', 'device_assignments.status', 'device_assignments.created_at')
            ->paginate(30);

        return response()->json($history);
    }

    /** Register a physical ECG device after its vendor and model are configured. */
    public function store(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'vendor_id' => ['required', 'integer', 'exists:device_vendors,id'],
            'model_id' => ['required', 'integer', 'exists:device_models,id'],
            'serial_number' => ['required', 'string', 'max:120', Rule::unique('devices', 'serial_number')],
            'vendor_device_id' => ['nullable', 'string', 'max:160', Rule::unique('devices', 'vendor_device_id')],
            'firmware' => ['nullable', 'string', 'max:80'],
        ]);

        $modelMatchesVendor = DB::table('device_models')
            ->join('device_vendors', 'device_vendors.id', '=', 'device_models.vendor_id')
            ->where('device_models.id', $validated['model_id'])
            ->where('device_models.vendor_id', $validated['vendor_id'])
            ->where('device_models.is_active', true)
            ->where('device_vendors.is_active', true)
            ->exists();
        if (! $modelMatchesVendor) {
            return response()->json(['message' => 'Choose an active model belonging to the selected active vendor.'], 422);
        }

        $deviceId = DB::transaction(function () use ($validated, $adminId): int {
            $now = now();
            $deviceId = DB::table('devices')->insertGetId([
                'vendor_id' => $validated['vendor_id'],
                'model_id' => $validated['model_id'],
                'serial_number' => $validated['serial_number'],
                'vendor_device_id' => $validated['vendor_device_id'] ?? null,
                'firmware' => $validated['firmware'] ?? null,
                'stock_status' => 'available',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'device.registered', 'device', $deviceId);

            return $deviceId;
        });

        $device = $this->deviceQuery()->where('devices.id', $deviceId)
            ->select('devices.*', ...$this->deviceSelectColumns())
            ->first();

        return response()->json(['data' => $this->deviceData($device)], 201);
    }

    /** Assign a registered device to one patient. */
    public function assignToPatient(Request $request, int $device): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patient_profiles,user_id'],
            'assigned_from' => ['sometimes', 'date', 'before_or_equal:now'],
        ]);

        $patientId = (int) $validated['patient_id'];
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'Choose an active patient account.'], 422);
        }

        $result = DB::transaction(function () use ($device, $patientId, $validated, $adminId): array|JsonResponse {
            $deviceRecord = DB::table('devices')->where('id', $device)->lockForUpdate()->first();
            if (! $deviceRecord) {
                return response()->json(['message' => 'Device not found.'], 404);
            }

            $activeAssignment = DB::table('device_assignments')
                ->where('device_id', $device)
                ->where('status', 'active')
                ->whereNull('assigned_to')
                ->exists();
            if ($deviceRecord->stock_status !== 'available' || $activeAssignment) {
                return response()->json(['message' => 'This device is already assigned or is not available.'], 409);
            }

            $now = now();
            $assignedFrom = isset($validated['assigned_from'])
                ? Carbon::parse($validated['assigned_from'])->utc()
                : $now;
            $assignmentId = DB::table('device_assignments')->insertGetId([
                'device_id' => $device,
                'patient_id' => $patientId,
                'facility_id' => null,
                'assigned_by' => $adminId,
                'assigned_from' => $assignedFrom,
                'assigned_to' => null,
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('devices')->where('id', $device)->update([
                'stock_status' => 'assigned',
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'device.assigned_to_patient', 'device_assignment', $assignmentId);

            return ['assignment_id' => $assignmentId];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'data' => DB::table('device_assignments')->where('id', $result['assignment_id'])->first(),
        ], 201);
    }

    /** Return a device to the available inventory. */
    public function releaseAssignment(Request $request, int $assignment): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $result = DB::transaction(function () use ($assignment, $adminId): array|JsonResponse {
            $assignmentRecord = DB::table('device_assignments')->where('id', $assignment)->lockForUpdate()->first();
            if (! $assignmentRecord || $assignmentRecord->status !== 'active' || $assignmentRecord->assigned_to !== null) {
                return response()->json(['message' => 'Active device assignment not found.'], 404);
            }

            DB::table('devices')->where('id', $assignmentRecord->device_id)->lockForUpdate()->first();
            $now = now();
            DB::table('device_assignments')->where('id', $assignment)->update([
                'assigned_to' => $now,
                'status' => 'returned',
                'updated_at' => $now,
            ]);
            DB::table('devices')->where('id', $assignmentRecord->device_id)->update([
                'stock_status' => 'available',
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'device.assignment_released', 'device_assignment', $assignment);

            return ['released' => true];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['message' => 'Device assignment released.']);
    }

    private function deviceQuery(): Builder
    {
        return DB::table('devices')
            ->join('device_models', 'device_models.id', '=', 'devices.model_id')
            ->join('device_vendors', 'device_vendors.id', '=', 'devices.vendor_id')
            ->leftJoin('device_assignments', function ($join): void {
                $join->on('device_assignments.device_id', '=', 'devices.id')
                    ->where('device_assignments.status', 'active')
                    ->whereNull('device_assignments.assigned_to');
            })
            ->leftJoin('users', 'users.id', '=', 'device_assignments.patient_id');
    }

    /** @return list<string> */
    private function deviceSelectColumns(): array
    {
        return [
            'device_vendors.id as vendor_id',
            'device_vendors.code as vendor_code',
            'device_vendors.name as vendor_name',
            'device_models.id as model_id',
            'device_models.code as model_code',
            'device_models.name as model_name',
            'device_assignments.id as assignment_id',
            'device_assignments.patient_id as assigned_patient_id',
            'device_assignments.assigned_from',
            'device_assignments.assigned_to',
            'device_assignments.status as assignment_status',
            'users.name as assigned_patient_name',
        ];
    }

    private function deviceData(object $device): array
    {
        return [
            'id' => (int) $device->id,
            'serial_number' => $device->serial_number,
            'vendor_device_id' => $device->vendor_device_id,
            'firmware' => $device->firmware,
            'stock_status' => $device->stock_status,
            'vendor' => [
                'id' => (int) $device->vendor_id,
                'code' => $device->vendor_code,
                'name' => $device->vendor_name,
            ],
            'model' => [
                'id' => (int) $device->model_id,
                'code' => $device->model_code,
                'name' => $device->model_name,
            ],
            'assignment' => $device->assignment_id === null ? null : [
                'id' => (int) $device->assignment_id,
                'patient' => $device->assigned_patient_id === null ? null : [
                    'id' => (int) $device->assigned_patient_id,
                    'name' => $device->assigned_patient_name,
                ],
                'assigned_from' => $device->assigned_from,
                'assigned_to' => $device->assigned_to,
                'status' => $device->assignment_status,
            ],
        ];
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 3)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 2)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, string $resource, int $id): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => $resource,
            'resource_id' => (string) $id,
            'created_at' => now(),
        ]);
    }
}
