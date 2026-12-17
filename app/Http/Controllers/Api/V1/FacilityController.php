<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LocalizedContentService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FacilityController extends Controller
{
    /** Show facilities that have been verified and are active. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'district_id' => ['sometimes', 'integer', 'exists:districts,id'],
            'type_id' => ['sometimes', 'integer', 'exists:facility_types,id'],
            'capability_id' => ['sometimes', 'integer', 'exists:facility_capabilities,id'],
            'accepting_patients' => ['sometimes', 'boolean'],
        ]);

        $facilities = $this->facilityQuery()
            ->where('facilities.is_active', true)
            ->whereNotNull('facilities.verified_at')
            ->when(isset($filters['search']), fn (Builder $query) => $query->where('facilities.name', 'like', '%'.$filters['search'].'%'))
            ->when(isset($filters['region_id']), fn (Builder $query) => $query->where('facilities.region_id', $filters['region_id']))
            ->when(isset($filters['district_id']), fn (Builder $query) => $query->where('facilities.district_id', $filters['district_id']))
            ->when(isset($filters['type_id']), fn (Builder $query) => $query->where('facilities.type_id', $filters['type_id']))
            ->when(isset($filters['accepting_patients']), fn (Builder $query) => $query->where('facilities.accepting_patients', $filters['accepting_patients']))
            ->when(isset($filters['capability_id']), fn (Builder $query) => $query->whereExists(function ($subquery) use ($filters): void {
                $subquery->selectRaw('1')
                    ->from('facility_capability_assignments')
                    ->whereColumn('facility_capability_assignments.facility_id', 'facilities.id')
                    ->where('facility_capability_assignments.capability_id', $filters['capability_id'])
                    ->where('facility_capability_assignments.is_available', true)
                    ->whereNotNull('facility_capability_assignments.verified_at');
            }))
            ->orderBy('facilities.name')
            ->orderBy('facilities.id')
            ->paginate(20);

        return response()->json($facilities->through(fn (object $facility): array => $this->facilitySummary($facility)));
    }

    /** Show one verified facility with its public contacts, hours, and clinicians. */
    public function show(Request $request, int $facility): JsonResponse
    {
        $record = $this->facilityQuery()
            ->where('facilities.id', $facility)
            ->where('facilities.is_active', true)
            ->whereNotNull('facilities.verified_at')
            ->first();
        if (! $record) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        return response()->json(['data' => $this->facilityData($record, false)]);
    }

    /** List facilities for an admin, including inactive and unverified ones. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'type_id' => ['sometimes', 'integer', 'exists:facility_types,id'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'capability_id' => ['sometimes', 'integer', 'exists:facility_capabilities,id'],
            'is_active' => ['sometimes', 'boolean'],
            'verified' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'in:name,nearest,emergency_capable,device_count'],
            'latitude' => ['required_if:sort,nearest', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['required_if:sort,nearest', 'nullable', 'numeric', 'between:-180,180'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $search = trim($filters['search'] ?? '');
        $facilitiesQuery = $this->facilityQuery()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $query->where(function (Builder $query) use ($term): void {
                    $query->where('facilities.name', 'like', $term)
                        ->orWhere('regions.name', 'like', $term)
                        ->orWhere('facility_types.name', 'like', $term)
                        ->orWhereExists(function (Builder $capabilities) use ($term): void {
                            $capabilities->selectRaw('1')
                                ->from('facility_capability_assignments')
                                ->join('facility_capabilities', 'facility_capabilities.id', '=', 'facility_capability_assignments.capability_id')
                                ->whereColumn('facility_capability_assignments.facility_id', 'facilities.id')
                                ->where('facility_capability_assignments.is_available', true)
                                ->where('facility_capabilities.name', 'like', $term);
                        });
                });
            })
            ->when(isset($filters['type_id']), fn (Builder $query) => $query->where('facilities.type_id', $filters['type_id']))
            ->when(isset($filters['region_id']), fn (Builder $query) => $query->where('facilities.region_id', $filters['region_id']))
            ->when(isset($filters['capability_id']), fn (Builder $query) => $query->whereExists(function (Builder $capabilities) use ($filters): void {
                $capabilities->selectRaw('1')
                    ->from('facility_capability_assignments')
                    ->whereColumn('facility_capability_assignments.facility_id', 'facilities.id')
                    ->where('facility_capability_assignments.capability_id', $filters['capability_id'])
                    ->where('facility_capability_assignments.is_available', true);
            }))
            ->when(isset($filters['is_active']), fn (Builder $query) => $query->where('facilities.is_active', $filters['is_active']))
            ->when(isset($filters['verified']), function (Builder $query) use ($filters): void {
                $filters['verified']
                    ? $query->whereNotNull('facilities.verified_at')
                    : $query->whereNull('facilities.verified_at');
            });

        $sort = $filters['sort'] ?? 'name';
        if ($sort === 'nearest') {
            $facilitiesQuery->whereNotNull('facilities.latitude')->whereNotNull('facilities.longitude')
                ->orderByRaw(
                    '(6371 * acos(cos(radians(?)) * cos(radians(facilities.latitude)) * cos(radians(facilities.longitude) - radians(?)) + sin(radians(?)) * sin(radians(facilities.latitude))))',
                    [$filters['latitude'], $filters['longitude'], $filters['latitude']],
                );
        } elseif ($sort === 'emergency_capable') {
            $facilitiesQuery->orderByRaw("EXISTS (SELECT 1 FROM facility_capability_assignments fca JOIN facility_capabilities fc ON fc.id = fca.capability_id WHERE fca.facility_id = facilities.id AND fca.is_available = 1 AND fc.code = 'emergency_care') DESC");
        } elseif ($sort === 'device_count') {
            $facilitiesQuery->orderByRaw("(SELECT COUNT(*) FROM facility_device_assignments fda WHERE fda.facility_id = facilities.id AND fda.status = 'active') DESC");
        }

        $facilities = $facilitiesQuery->orderBy('facilities.name')
            ->orderBy('facilities.id')
            ->paginate($filters['per_page'] ?? 20);

        $rows = $this->adminFacilitySummaries($facilities->getCollection());
        $response = $facilities->through(fn (object $facility): array => $rows[(int) $facility->id]);
        $responseData = $response->toArray();
        $responseData['summary'] = $this->facilityNetworkSummary();

        return response()->json($responseData);
    }

    /** Show full facility details to an admin, including unchecked contacts. */
    public function adminShow(Request $request, int $facility): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $record = $this->facilityQuery()->where('facilities.id', $facility)->first();
        if (! $record) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        return response()->json(['data' => $this->facilityData($record, true)]);
    }

    /** Create a facility record; an admin must verify it before it appears publicly. */
    public function store(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate($this->facilityRules(true) + [
            'coordinator' => ['sometimes', 'array'],
            'coordinator.name' => ['required_with:coordinator', 'string', 'min:2', 'max:160'],
            'coordinator.phone' => ['required_with:coordinator', 'string', 'max:25'],
            'coordinator.email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ]);
        $masterError = $this->activeFacilityMastersError($validated['type_id'], $validated['region_id']);
        if ($masterError) {
            return $masterError;
        }
        $locationError = $this->locationValidationError($validated);
        if ($locationError) {
            return $locationError;
        }
        $districtError = $this->districtValidationError($validated['region_id'], $validated['district_id'] ?? null);
        if ($districtError) {
            return $districtError;
        }

        $facilityId = DB::transaction(function () use ($validated, $request): int {
            $now = now();
            $facilityId = DB::table('facilities')->insertGetId([
                'type_id' => $validated['type_id'],
                'name' => $validated['name'],
                'region_id' => $validated['region_id'],
                'district_id' => $validated['district_id'] ?? null,
                'address' => $validated['address'] ?? null,
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'timezone' => $validated['timezone'] ?? 'Asia/Kolkata',
                'verified_at' => null,
                'accepting_patients' => $validated['accepting_patients'] ?? false,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (isset($validated['coordinator'])) {
                DB::table('facility_contacts')->insert([
                    'facility_id' => $facilityId,
                    'name' => trim($validated['coordinator']['name']),
                    'role_title' => 'Facility Coordinator',
                    'phone' => $validated['coordinator']['phone'],
                    'email' => $validated['coordinator']['email'] ?? null,
                    'verified_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->recordAudit((int) $request->user()->id, 'facility.created', 'facility', $facilityId);

            return $facilityId;
        });

        return response()->json([
            'message' => 'Facility created. An admin must verify it before it is listed for patients.',
            'data' => $this->adminFacilityData($facilityId),
        ], 201);
    }

    /** Update the facility's address and operating status. */
    public function update(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $existing = DB::table('facilities')->where('id', $facility)->first();
        if (! $existing) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $validated = $request->validate($this->facilityRules(false));
        if ($validated === []) {
            return response()->json(['message' => 'Provide at least one field to update.'], 422);
        }
        $regionId = (int) ($validated['region_id'] ?? $existing->region_id);
        $typeId = (int) ($validated['type_id'] ?? $existing->type_id);
        $masterError = $this->activeFacilityMastersError($typeId, $regionId);
        if ($masterError) {
            return $masterError;
        }
        $districtId = $validated['district_id'] ?? $existing->district_id;
        $locationError = $this->locationValidationError($validated, $existing);
        if ($locationError) {
            return $locationError;
        }
        $districtError = $this->districtValidationError($regionId, $districtId);
        if ($districtError) {
            return $districtError;
        }

        $validated['updated_at'] = now();
        DB::transaction(function () use ($validated, $facility, $userId): void {
            DB::table('facilities')->where('id', $facility)->update($validated);
            $this->recordAudit($userId, 'facility.updated', 'facility', $facility);
        });

        return response()->json(['data' => $this->adminFacilityData($facility)]);
    }

    /** Verify a facility after an admin has checked its details. */
    public function verify(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        DB::table('facilities')->where('id', $facility)->update(['verified_at' => now(), 'updated_at' => now()]);
        $this->recordAudit($userId, 'facility.verified', 'facility', $facility);

        return response()->json(['data' => $this->adminFacilityData($facility)]);
    }

    /** Deactivate a facility when it has no referral that still needs coordination. */
    public function deactivate(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $updated = DB::transaction(function () use ($facility, $userId): JsonResponse|bool {
            $record = DB::table('facilities')->where('id', $facility)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Facility not found.'], 404);
            }
            $hasActiveReferrals = DB::table('referrals')
                ->where('destination_facility_id', $facility)
                ->whereIn('status', ['submitted', 'accepted', 'arrived'])
                ->exists();
            if ($hasActiveReferrals) {
                return response()->json(['message' => 'Finish or redirect active referrals before deactivating this facility.'], 409);
            }

            DB::table('facilities')->where('id', $facility)->update([
                'is_active' => false,
                'accepting_patients' => false,
                'updated_at' => now(),
            ]);
            $this->recordAudit($userId, 'facility.deactivated', 'facility', $facility);

            return true;
        });

        if ($updated instanceof JsonResponse) {
            return $updated;
        }

        return response()->json(['data' => $this->adminFacilityData($facility)]);
    }

    /** Add a facility contact; admins can verify contact details after checking them. */
    public function addContact(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'role_title' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        if (empty($validated['phone']) && empty($validated['email'])) {
            return response()->json(['message' => 'Provide a phone number, an email address, or both.'], 422);
        }

        $contactId = DB::table('facility_contacts')->insertGetId([
            'facility_id' => $facility,
            'name' => $validated['name'],
            'role_title' => $validated['role_title'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => $validated['email'] ?? null,
            'verified_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->recordAudit($userId, 'facility.contact_added', 'facility_contact', $contactId);

        return response()->json(['data' => DB::table('facility_contacts')->where('id', $contactId)->first()], 201);
    }

    /** Correct a contact's details; it must be verified again after an edit. */
    public function updateContact(Request $request, int $facility, int $contact): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $existing = DB::table('facility_contacts')->where('id', $contact)->where('facility_id', $facility)->first();
        if (! $existing) {
            return response()->json(['message' => 'Facility contact not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'role_title' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ]);
        if ($validated === []) {
            return response()->json(['message' => 'Provide at least one field to update.'], 422);
        }

        $phone = array_key_exists('phone', $validated) ? $validated['phone'] : $existing->phone;
        $email = array_key_exists('email', $validated) ? $validated['email'] : $existing->email;
        if (empty($phone) && empty($email)) {
            return response()->json(['message' => 'A facility contact must have a phone number, an email address, or both.'], 422);
        }

        $validated['verified_at'] = null;
        $validated['updated_at'] = now();
        DB::table('facility_contacts')->where('id', $contact)->update($validated);
        $this->recordAudit($userId, 'facility.contact_updated', 'facility_contact', $contact);

        return response()->json(['data' => DB::table('facility_contacts')->where('id', $contact)->first()]);
    }

    /** Mark a facility contact as checked by an admin. */
    public function verifyContact(Request $request, int $contact): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = DB::table('facility_contacts')->where('id', $contact)->first();
        if (! $record) {
            return response()->json(['message' => 'Facility contact not found.'], 404);
        }

        DB::table('facility_contacts')->where('id', $contact)->update(['verified_at' => now(), 'updated_at' => now()]);
        $this->recordAudit($userId, 'facility.contact_verified', 'facility_contact', $contact);

        return response()->json(['data' => DB::table('facility_contacts')->where('id', $contact)->first()]);
    }

    /** Assign an available ECG device to a facility. */
    public function assignDevice(Request $request, int $facility): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'device_id' => ['required', 'integer', 'exists:devices,id'],
            'custodian_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);

        $result = DB::transaction(function () use ($facility, $validated, $adminId): array|JsonResponse {
            $facilityRecord = DB::table('facilities')->where('id', $facility)->lockForUpdate()->first();
            if (! $facilityRecord) {
                return response()->json(['message' => 'Facility not found.'], 404);
            }
            if (! $facilityRecord->is_active) {
                return response()->json(['message' => 'An inactive facility cannot receive devices.'], 409);
            }

            $device = DB::table('devices')->where('id', $validated['device_id'])->lockForUpdate()->first();
            if (! $device) {
                return response()->json(['message' => 'Device not found.'], 404);
            }
            if ($device->stock_status !== 'available') {
                return response()->json(['message' => 'Only an available device can be assigned to a facility.'], 409);
            }

            $hasActiveFacilityAssignment = DB::table('facility_device_assignments')
                ->where('device_id', $device->id)
                ->where('status', 'active')
                ->exists();
            $hasActivePatientAssignment = DB::table('device_assignments')
                ->where('device_id', $device->id)
                ->where('status', 'active')
                ->whereNull('assigned_to')
                ->exists();
            if ($hasActiveFacilityAssignment || $hasActivePatientAssignment) {
                return response()->json(['message' => 'This device already has an active assignment.'], 409);
            }

            $now = now();
            $assignmentId = DB::table('facility_device_assignments')->insertGetId([
                'facility_id' => $facility,
                'device_id' => $device->id,
                'custodian_id' => $validated['custodian_id'] ?? null,
                'status' => 'active',
                'assigned_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('devices')->where('id', $device->id)->update([
                'stock_status' => 'assigned',
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'facility.device_assigned', 'facility_device_assignment', $assignmentId);

            return ['assignment_id' => $assignmentId];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->adminFacilityData($facility)], 201);
    }

    /** Replace a facility's available service capabilities. */
    public function setCapabilities(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $validated = $request->validate([
            'capability_ids' => ['present', 'array', 'max:100'],
            'capability_ids.*' => ['integer', 'distinct', 'exists:facility_capabilities,id'],
        ]);
        foreach ($validated['capability_ids'] as $capabilityId) {
            if (! DB::table('facility_capabilities')->where('id', $capabilityId)->where('is_active', true)->exists()) {
                return response()->json(['message' => 'Choose only active facility capabilities.'], 422);
            }
        }

        DB::transaction(function () use ($facility, $validated, $userId): void {
            DB::table('facility_capability_assignments')
                ->where('facility_id', $facility)
                ->update(['is_available' => false]);
            foreach ($validated['capability_ids'] as $capabilityId) {
                DB::table('facility_capability_assignments')->updateOrInsert(
                    ['facility_id' => $facility, 'capability_id' => $capabilityId],
                    ['is_available' => true, 'verified_at' => now()],
                );
            }
            $this->recordAudit($userId, 'facility.capabilities_updated', 'facility', $facility);
        });

        return response()->json(['data' => $this->adminFacilityData($facility)]);
    }

    /** Save or update facility hours. Days not sent in this request stay unchanged. */
    public function saveHours(Request $request, int $facility): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $validated = $request->validate([
            'hours' => ['required', 'array', 'min:1', 'max:7'],
            'hours.*.day_of_week' => ['required', 'integer', 'between:0,6', 'distinct'],
            'hours.*.is_closed' => ['required', 'boolean'],
            'hours.*.opens_at' => ['nullable', 'date_format:H:i'],
            'hours.*.closes_at' => ['nullable', 'date_format:H:i'],
        ]);

        foreach ($validated['hours'] as $hours) {
            if (! $hours['is_closed'] && (empty($hours['opens_at']) || empty($hours['closes_at']) || $hours['opens_at'] >= $hours['closes_at'])) {
                return response()->json(['message' => 'Open days need an opening time earlier than the closing time.'], 422);
            }
        }

        DB::transaction(function () use ($facility, $validated, $userId): void {
            foreach ($validated['hours'] as $hours) {
                $values = [
                    'opens_at' => $hours['is_closed'] ? null : $hours['opens_at'],
                    'closes_at' => $hours['is_closed'] ? null : $hours['closes_at'],
                    'is_closed' => $hours['is_closed'],
                    'updated_at' => now(),
                ];
                $hoursAlreadyExist = DB::table('facility_hours')
                    ->where('facility_id', $facility)
                    ->where('day_of_week', $hours['day_of_week'])
                    ->exists();
                if (! $hoursAlreadyExist) {
                    $values['created_at'] = now();
                }

                DB::table('facility_hours')->updateOrInsert(
                    ['facility_id' => $facility, 'day_of_week' => $hours['day_of_week']],
                    $values,
                );
            }
            $this->recordAudit($userId, 'facility.hours_updated', 'facility', $facility);
        });

        return response()->json(['data' => $this->adminFacilityData($facility)]);
    }

    /** List current and past affiliations for an approved clinician. */
    public function myAffiliations(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified clinician profile is required.'], 403);
        }

        $affiliations = $this->affiliationQuery()
            ->where('clinician_facility_affiliations.clinician_id', $clinicianId)
            ->orderByDesc('clinician_facility_affiliations.starts_at')
            ->get();

        return response()->json(['data' => $affiliations->map(fn (object $affiliation): array => $this->affiliationData($affiliation))]);
    }

    /** Let admins review the full affiliation history for a facility. */
    public function adminAffiliations(Request $request, int $facility): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $affiliations = $this->affiliationQuery()
            ->where('clinician_facility_affiliations.facility_id', $facility)
            ->orderByDesc('clinician_facility_affiliations.starts_at')
            ->get();

        return response()->json(['data' => $affiliations->map(fn (object $affiliation): array => $this->affiliationData($affiliation))]);
    }

    /** List clinicians linked to a facility; public visibility is limited to verified clinicians. */
    public function facilityClinicians(Request $request, int $facility): JsonResponse
    {
        $facilityExists = DB::table('facilities')->where('id', $facility)->where('is_active', true)->whereNotNull('verified_at')->exists();
        if (! $facilityExists) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $today = now()->toDateString();
        $clinicians = DB::table('clinician_facility_affiliations')
            ->join('clinician_profiles', 'clinician_profiles.user_id', '=', 'clinician_facility_affiliations.clinician_id')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('clinician_facility_affiliations.facility_id', $facility)
            ->where('clinician_profiles.verification_status', 'verified')
            ->where('users.status', 'active')
            ->where(fn ($query) => $query->whereNull('clinician_facility_affiliations.starts_at')->orWhere('clinician_facility_affiliations.starts_at', '<=', $today))
            ->where(fn ($query) => $query->whereNull('clinician_facility_affiliations.ends_at')->orWhere('clinician_facility_affiliations.ends_at', '>=', $today))
            ->orderBy('clinician_profiles.public_name')
            ->get([
                'clinician_profiles.user_id',
                'clinician_profiles.public_name',
                'clinician_profiles.professional_title',
                'clinician_facility_affiliations.starts_at',
                'clinician_facility_affiliations.ends_at',
            ])
            ->map(fn (object $clinician): array => [
                'id' => (int) $clinician->user_id,
                'public_name' => $clinician->public_name,
                'professional_title' => $clinician->professional_title,
                'affiliated_from' => $clinician->starts_at,
                'affiliated_until' => $clinician->ends_at,
            ]);

        return response()->json(['data' => $clinicians]);
    }

    /** An admin records a verified clinician's relationship with a facility. */
    public function addAffiliation(Request $request, int $facility): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'clinician_id' => ['required', 'integer', 'exists:clinician_profiles,user_id'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
        ]);

        if (! $this->hasVerifiedClinicianProfile((int) $validated['clinician_id'])
            || ! $this->hasActiveRole((int) $validated['clinician_id'], 4)) {
            return response()->json(['message' => 'Only an active, verified clinician can be affiliated.'], 422);
        }

        $startsAt = $validated['starts_at'] ?? now()->toDateString();
        $endsAt = $validated['ends_at'] ?? null;
        $result = DB::transaction(function () use ($facility, $validated, $startsAt, $endsAt, $adminId): int|JsonResponse {
            $facilityRecord = DB::table('facilities')->where('id', $facility)->lockForUpdate()->first();
            if (! $facilityRecord || ! $facilityRecord->is_active || $facilityRecord->verified_at === null) {
                return response()->json(['message' => 'Verify the facility before adding clinicians.'], 409);
            }

            DB::table('clinician_profiles')->where('user_id', $validated['clinician_id'])->lockForUpdate()->first();
            $existing = DB::table('clinician_facility_affiliations')
                ->where('clinician_id', $validated['clinician_id'])
                ->where('facility_id', $facility)
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $endsAt ?? '9999-12-31'))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $startsAt))
                ->exists();
            if ($existing) {
                return response()->json(['message' => 'This clinician already has an affiliation that overlaps those dates.'], 409);
            }

            $affiliationId = DB::table('clinician_facility_affiliations')->insertGetId([
                'clinician_id' => $validated['clinician_id'],
                'facility_id' => $facility,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'facility.clinician_affiliated', 'clinician_facility_affiliation', $affiliationId);

            return $affiliationId;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $affiliation = $this->affiliationQuery()->where('clinician_facility_affiliations.id', $result)->first();

        return response()->json(['data' => $this->affiliationData($affiliation)], 201);
    }

    /** End an affiliation while keeping its history. */
    public function endAffiliation(Request $request, int $affiliation): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate(['ends_at' => ['nullable', 'date']]);
        $record = DB::table('clinician_facility_affiliations')->where('id', $affiliation)->first();
        if (! $record) {
            return response()->json(['message' => 'Clinician facility affiliation not found.'], 404);
        }
        if ($record->ends_at !== null) {
            return response()->json(['message' => 'This affiliation already has an end date.'], 409);
        }

        $endsAt = $validated['ends_at'] ?? now()->toDateString();
        if ($endsAt < ($record->starts_at ?? '0001-01-01')) {
            return response()->json(['message' => 'The end date cannot be before the start date.'], 422);
        }

        DB::table('clinician_facility_affiliations')->where('id', $affiliation)->update([
            'ends_at' => $endsAt,
            'updated_at' => now(),
        ]);
        $this->recordAudit($adminId, 'facility.clinician_affiliation_ended', 'clinician_facility_affiliation', $affiliation);

        $updated = $this->affiliationQuery()->where('clinician_facility_affiliations.id', $affiliation)->first();

        return response()->json(['data' => $this->affiliationData($updated)]);
    }

    /** Let admins assign an existing account to one verified facility. */
    public function staffIndex(Request $request, int $facility): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('facilities')->where('id', $facility)->exists()) {
            return response()->json(['message' => 'Facility not found.'], 404);
        }

        $staff = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('users', 'users.id', '=', 'role_assignments.user_id')
            ->where('roles.code', 'facility_admin')
            ->where('role_assignments.scope_type', 'facility')
            ->where('role_assignments.scope_id', $facility)
            ->orderBy('users.name')
            ->get([
                'role_assignments.id as assignment_id',
                'role_assignments.user_id',
                'role_assignments.starts_at',
                'role_assignments.ends_at',
                'users.name',
                'users.email',
                'users.status as account_status',
            ])
            ->map(fn (object $staffMember): array => [
                'assignment_id' => (int) $staffMember->assignment_id,
                'user' => [
                    'id' => (int) $staffMember->user_id,
                    'name' => $staffMember->name,
                    'email' => $staffMember->email,
                    'status' => $staffMember->account_status,
                ],
                'starts_at' => $staffMember->starts_at,
                'ends_at' => $staffMember->ends_at,
                'is_active' => ($staffMember->starts_at === null || $staffMember->starts_at <= now()->toDateTimeString())
                    && ($staffMember->ends_at === null || $staffMember->ends_at > now()->toDateTimeString())
                    && $staffMember->account_status === 'active',
            ]);

        return response()->json(['data' => $staff]);
    }

    /** Create or assign a facility staff account. */
    public function addStaff(Request $request, int $facility): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $creatingUser = ! $request->filled('user_id');
        if ($creatingUser) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['nullable', 'required_without:phone', 'email', 'max:255', 'unique:users,email'],
                'phone' => ['nullable', 'required_without:email', 'regex:/^\+[1-9]\d{7,14}$/', 'unique:users,phone'],
                'password' => ['required', 'string', 'min:8', 'confirmed'],
            ]);
        } else {
            $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
            if (! DB::table('users')->where('id', $validated['user_id'])->where('status', 'active')->exists()) {
                return response()->json(['message' => 'Choose an active user account.'], 422);
            }
        }

        $roleId = $this->facilityAdminRoleId();
        if ($roleId === null) {
            return response()->json(['message' => 'The facility staff role is not active.'], 409);
        }

        $result = DB::transaction(function () use ($facility, $validated, $adminId, $roleId, $creatingUser): array|JsonResponse {
            $facilityRecord = DB::table('facilities')->where('id', $facility)->lockForUpdate()->first();
            if (! $facilityRecord || ! $facilityRecord->is_active || $facilityRecord->verified_at === null) {
                return response()->json(['message' => 'Verify and activate the facility before assigning staff.'], 409);
            }

            $userId = $creatingUser
                ? (int) User::query()->create([
                    'name' => $validated['name'],
                    'email' => isset($validated['email']) ? Str::lower(trim($validated['email'])) : null,
                    'phone' => $validated['phone'] ?? null,
                    'password' => $validated['password'],
                    'status' => 'active',
                ])->id
                : (int) $validated['user_id'];

            $existing = DB::table('role_assignments')
                ->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->where('scope_type', 'facility')
                ->where('scope_id', $facility)
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->exists();
            if ($existing) {
                return response()->json(['message' => 'This user already has active access to this facility.'], 409);
            }

            $assignmentId = DB::table('role_assignments')->insertGetId([
                'user_id' => $userId,
                'role_id' => $roleId,
                'scope_type' => 'facility',
                'scope_id' => $facility,
                'assigned_by' => $adminId,
                'starts_at' => now(),
                'ends_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'facility.staff_assigned', 'role_assignment', $assignmentId);

            return ['assignment_id' => $assignmentId, 'user_id' => $userId];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => $creatingUser ? 'Facility staff account created and assigned.' : 'Facility staff access assigned.',
            'data' => DB::table('role_assignments')->where('id', $result['assignment_id'])->first(),
            'user' => DB::table('users')->where('id', $result['user_id'])->first(['id', 'name', 'email', 'phone', 'status']),
            'role' => 'facility_admin',
        ], 201);
    }

    /** Revoke one staff member's access while keeping the assignment history. */
    public function revokeStaff(Request $request, int $assignment): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $roleId = $this->facilityAdminRoleId();
        $record = DB::table('role_assignments')
            ->where('id', $assignment)
            ->where('role_id', $roleId)
            ->where('scope_type', 'facility')
            ->first();
        if (! $record) {
            return response()->json(['message' => 'Facility staff assignment not found.'], 404);
        }
        if ($record->ends_at !== null && $record->ends_at <= now()->toDateTimeString()) {
            return response()->json(['message' => 'This facility staff assignment is already inactive.'], 409);
        }

        DB::table('role_assignments')->where('id', $assignment)->update([
            'ends_at' => now(),
            'updated_at' => now(),
        ]);
        $this->recordAudit($adminId, 'facility.staff_access_revoked', 'role_assignment', $assignment);

        return response()->json(['message' => 'Facility staff access revoked.']);
    }

    /** List referral work only for facilities assigned to the signed-in staff member. */
    public function staffReferrals(Request $request): JsonResponse
    {
        $facilityIds = $this->facilityIdsForStaff((int) $request->user()->id);
        if ($facilityIds === []) {
            return response()->json(['message' => 'Facility staff access is required.'], 403);
        }

        $referrals = $this->facilityReferralQuery()
            ->whereIn('referrals.destination_facility_id', $facilityIds)
            ->orderByRaw("CASE WHEN referrals.status IN ('submitted', 'accepted', 'arrived') THEN 0 ELSE 1 END")
            ->orderBy('referrals.created_at')
            ->paginate(20);

        return response()->json($referrals->through(fn (object $referral): array => $this->facilityReferralSummary($referral)));
    }

    /** Show one referral only when the signed-in staff member belongs to its facility. */
    public function staffReferral(Request $request, int $referral): JsonResponse
    {
        $item = $this->facilityReferralQuery()->where('referrals.id', $referral)->first();
        if (! $item || ! $this->hasFacilityAdminAccess((int) $request->user()->id, (int) $item->destination_facility_id)) {
            return response()->json(['message' => 'Referral not found.'], 404);
        }

        $data = $this->facilityReferralSummary($item);
        $data['events'] = DB::table('referral_events')
            ->leftJoin('users', 'users.id', '=', 'referral_events.actor_id')
            ->where('referral_events.referral_id', $referral)
            ->orderBy('referral_events.id')
            ->get(['referral_events.event_type', 'referral_events.reason', 'referral_events.created_at', 'users.name as actor_name'])
            ->map(fn (object $event): array => [
                'type' => $event->event_type,
                'reason' => $event->reason,
                'actor_name' => $event->actor_name,
                'created_at' => $event->created_at,
            ])->all();

        return response()->json(['data' => $data]);
    }

    private function facilityQuery(): Builder
    {
        return DB::table('facilities')
            ->join('facility_types', 'facility_types.id', '=', 'facilities.type_id')
            ->join('regions', 'regions.id', '=', 'facilities.region_id')
            ->leftJoin('districts', 'districts.id', '=', 'facilities.district_id')
            ->select(
                'facilities.*',
                'facility_types.code as type_code',
                'facility_types.name as type_name',
                'regions.code as region_code',
                'regions.name as region_name',
                'districts.code as district_code',
                'districts.name as district_name',
            );
    }

    private function facilityReferralQuery(): Builder
    {
        return DB::table('referrals')
            ->join('facilities', 'facilities.id', '=', 'referrals.destination_facility_id')
            ->join('facility_types', 'facility_types.id', '=', 'facilities.type_id')
            ->join('users as patients', 'patients.id', '=', 'referrals.patient_id')
            ->leftJoin('referral_service_types', 'referral_service_types.id', '=', 'referrals.service_type_id')
            ->select(
                'referrals.*',
                'facilities.name as facility_name',
                'facility_types.name as facility_type_name',
                'patients.name as patient_name',
                'referral_service_types.code as service_code',
                'referral_service_types.name as service_name',
            );
    }

    private function facilityReferralSummary(object $referral): array
    {
        return [
            'id' => (int) $referral->id,
            'patient' => ['id' => (int) $referral->patient_id, 'name' => $referral->patient_name],
            'emergency_case_id' => $referral->emergency_case_id === null ? null : (int) $referral->emergency_case_id,
            'consultation_id' => $referral->consultation_id === null ? null : (int) $referral->consultation_id,
            'destination_facility' => [
                'id' => (int) $referral->destination_facility_id,
                'name' => $referral->facility_name,
                'type' => $referral->facility_type_name,
            ],
            'service_type' => $referral->service_type_id === null ? null : [
                'id' => (int) $referral->service_type_id,
                'code' => $referral->service_code,
                'name' => $referral->service_name,
            ],
            'clinical_summary' => $referral->clinical_summary,
            'status' => $referral->status,
            'accepted_at' => $referral->accepted_at,
            'arrived_at' => $referral->arrived_at,
            'closed_at' => $referral->closed_at,
            'created_at' => $referral->created_at,
        ];
    }

    /** @return list<int> */
    private function facilityIdsForStaff(int $userId): array
    {
        $roleId = $this->facilityAdminRoleId();
        if ($roleId === null || ! DB::table('users')->where('id', $userId)->where('status', 'active')->exists()) {
            return [];
        }

        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where('scope_type', 'facility')
            ->whereNotNull('scope_id')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->pluck('scope_id')
            ->map(fn (mixed $facilityId): int => (int) $facilityId)
            ->all();
    }

    private function hasFacilityAdminAccess(int $userId, int $facilityId): bool
    {
        $roleId = $this->facilityAdminRoleId();

        return $roleId !== null
            && DB::table('users')->where('id', $userId)->where('status', 'active')->exists()
            && DB::table('role_assignments')
                ->where('user_id', $userId)
                ->where('role_id', $roleId)
                ->where('scope_type', 'facility')
                ->where('scope_id', $facilityId)
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->exists();
    }

    private function facilityAdminRoleId(): ?int
    {
        $roleId = DB::table('roles')->where('code', 'facility_admin')->where('is_active', true)->value('id');

        return $roleId === null ? null : (int) $roleId;
    }

    private function facilitySummary(object $facility): array
    {
        $data = [
            'id' => (int) $facility->id,
            'name' => $facility->name,
            'type' => ['id' => (int) $facility->type_id, 'code' => $facility->type_code, 'name' => $facility->type_name],
            'region' => ['id' => (int) $facility->region_id, 'code' => $facility->region_code, 'name' => $facility->region_name],
            'district' => $facility->district_id === null ? null : [
                'id' => (int) $facility->district_id,
                'code' => $facility->district_code,
                'name' => $facility->district_name,
            ],
            'address' => $facility->address,
            'location' => $facility->latitude === null ? null : [
                'latitude' => (float) $facility->latitude,
                'longitude' => (float) $facility->longitude,
            ],
            'timezone' => $facility->timezone,
            'verified_at' => $facility->verified_at,
            'accepting_patients' => (bool) $facility->accepting_patients,
            'is_active' => (bool) $facility->is_active,
        ];
        $localizer = app(LocalizedContentService::class);
        $data = $localizer->localizeMany('facilities', [$data], ['name', 'address'])[0];
        $data['type']['name'] = $localizer->localizeMany('facility-types', [[
            'id' => $data['type']['id'], 'name' => $data['type']['name'],
        ]], ['name'])[0]['name'];
        $data['region']['name'] = $localizer->localizeMany('regions', [[
            'id' => $data['region']['id'], 'name' => $data['region']['name'],
        ]], ['name'])[0]['name'];

        return $data;
    }

    /** Build facility list rows with the operational fields used by the admin directory. */
    private function adminFacilitySummaries(Collection $facilities): array
    {
        $facilityIds = $facilities->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if ($facilityIds === []) {
            return [];
        }

        $capabilities = DB::table('facility_capability_assignments')
            ->join('facility_capabilities', 'facility_capabilities.id', '=', 'facility_capability_assignments.capability_id')
            ->whereIn('facility_capability_assignments.facility_id', $facilityIds)
            ->where('facility_capability_assignments.is_available', true)
            ->where('facility_capabilities.is_active', true)
            ->orderBy('facility_capabilities.name')
            ->get([
                'facility_capability_assignments.facility_id',
                'facility_capabilities.id',
                'facility_capabilities.code',
                'facility_capabilities.name',
            ])->groupBy('facility_id');

        $deviceCounts = DB::table('facility_device_assignments')
            ->whereIn('facility_id', $facilityIds)
            ->where('status', 'active')
            ->select('facility_id', DB::raw('COUNT(*) as total'))
            ->groupBy('facility_id')
            ->pluck('total', 'facility_id');

        $specialistCounts = DB::table('clinician_facility_affiliations')
            ->join('clinician_profiles', 'clinician_profiles.user_id', '=', 'clinician_facility_affiliations.clinician_id')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->whereIn('clinician_facility_affiliations.facility_id', $facilityIds)
            ->where('clinician_profiles.verification_status', 'verified')
            ->where('users.status', 'active')
            ->where(fn (Builder $query) => $query->whereNull('clinician_facility_affiliations.starts_at')->orWhere('clinician_facility_affiliations.starts_at', '<=', now()->toDateString()))
            ->where(fn (Builder $query) => $query->whereNull('clinician_facility_affiliations.ends_at')->orWhere('clinician_facility_affiliations.ends_at', '>=', now()->toDateString()))
            ->select('clinician_facility_affiliations.facility_id', DB::raw('COUNT(DISTINCT clinician_facility_affiliations.clinician_id) as total'))
            ->groupBy('clinician_facility_affiliations.facility_id')
            ->pluck('total', 'facility_id');

        $referrals = DB::table('referrals')
            ->whereIn('destination_facility_id', $facilityIds)
            ->select('destination_facility_id', 'status', DB::raw('COUNT(*) as total'))
            ->groupBy('destination_facility_id', 'status')
            ->get()
            ->groupBy('destination_facility_id');

        $latestReferralStatuses = DB::table('referrals')
            ->whereIn('destination_facility_id', $facilityIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['destination_facility_id', 'status'])
            ->unique('destination_facility_id')
            ->keyBy('destination_facility_id');

        $rows = [];
        foreach ($facilities as $facility) {
            $facilityId = (int) $facility->id;
            $capabilityRows = $capabilities->get($facilityId, collect());
            $referralRows = $referrals->get($facilityId, collect());
            $referralCounts = $referralRows->mapWithKeys(fn (object $row): array => [$row->status => (int) $row->total])->all();

            $rows[$facilityId] = array_merge($this->facilitySummary($facility), [
                'capabilities' => $capabilityRows->map(fn (object $capability): array => [
                    'id' => (int) $capability->id,
                    'code' => $capability->code,
                    'name' => $capability->name,
                ])->values()->all(),
                'device_count' => (int) ($deviceCounts[$facilityId] ?? 0),
                'specialist_support' => [
                    'enabled' => (int) ($specialistCounts[$facilityId] ?? 0) > 0,
                    'clinician_count' => (int) ($specialistCounts[$facilityId] ?? 0),
                ],
                'referral_status' => [
                    'active_count' => (int) ($referralCounts['submitted'] ?? 0)
                        + (int) ($referralCounts['accepted'] ?? 0)
                        + (int) ($referralCounts['arrived'] ?? 0),
                    'latest_status' => $latestReferralStatuses->get($facilityId)?->status,
                    'by_status' => $referralCounts,
                ],
            ]);
        }

        return $rows;
    }

    /** Return summary metrics shown above the admin facility directory. */
    private function facilityNetworkSummary(): array
    {
        $connected = DB::table('facilities')->where('is_active', true)->whereNotNull('verified_at');

        return [
            'connected_facilities' => (clone $connected)->count(),
            'emergency_capable' => DB::table('facility_capability_assignments')
                ->join('facility_capabilities', 'facility_capabilities.id', '=', 'facility_capability_assignments.capability_id')
                ->join('facilities', 'facilities.id', '=', 'facility_capability_assignments.facility_id')
                ->where('facility_capability_assignments.is_available', true)
                ->whereNotNull('facility_capability_assignments.verified_at')
                ->where('facility_capabilities.code', 'emergency_care')
                ->where('facilities.is_active', true)
                ->whereNotNull('facilities.verified_at')
                ->distinct('facilities.id')->count('facilities.id'),
            'institutional_devices' => DB::table('facility_device_assignments')
                ->join('facilities', 'facilities.id', '=', 'facility_device_assignments.facility_id')
                ->where('facility_device_assignments.status', 'active')
                ->where('facilities.is_active', true)
                ->whereNotNull('facilities.verified_at')
                ->count(),
            'remote_support_enabled' => DB::table('clinician_facility_affiliations')
                ->join('clinician_profiles', 'clinician_profiles.user_id', '=', 'clinician_facility_affiliations.clinician_id')
                ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
                ->join('facilities', 'facilities.id', '=', 'clinician_facility_affiliations.facility_id')
                ->where('clinician_profiles.verification_status', 'verified')
                ->where('users.status', 'active')
                ->where('facilities.is_active', true)
                ->whereNotNull('facilities.verified_at')
                ->where(fn (Builder $query) => $query->whereNull('clinician_facility_affiliations.starts_at')->orWhere('clinician_facility_affiliations.starts_at', '<=', now()->toDateString()))
                ->where(fn (Builder $query) => $query->whereNull('clinician_facility_affiliations.ends_at')->orWhere('clinician_facility_affiliations.ends_at', '>=', now()->toDateString()))
                ->distinct('facilities.id')->count('facilities.id'),
        ];
    }

    private function facilityData(object $facility, bool $includeUnverifiedContacts): array
    {
        $data = $this->facilitySummary($facility);
        $data['contacts'] = DB::table('facility_contacts')
            ->where('facility_id', $facility->id)
            ->when(! $includeUnverifiedContacts, fn (Builder $query) => $query->whereNotNull('verified_at'))
            ->orderBy('id')
            ->get(['id', 'name', 'role_title', 'phone', 'email', 'verified_at'])
            ->map(fn (object $contact): array => [
                'id' => (int) $contact->id,
                'name' => $contact->name,
                'role_title' => $contact->role_title,
                'phone' => $contact->phone,
                'email' => $contact->email,
                'verified_at' => $contact->verified_at,
            ])->all();
        $data['hours'] = DB::table('facility_hours')
            ->where('facility_id', $facility->id)
            ->orderBy('day_of_week')
            ->get(['day_of_week', 'opens_at', 'closes_at', 'is_closed'])
            ->map(fn (object $hours): array => [
                'day_of_week' => (int) $hours->day_of_week,
                'opens_at' => $hours->opens_at,
                'closes_at' => $hours->closes_at,
                'is_closed' => (bool) $hours->is_closed,
            ])->all();
        $data['capabilities'] = DB::table('facility_capability_assignments')
            ->join('facility_capabilities', 'facility_capabilities.id', '=', 'facility_capability_assignments.capability_id')
            ->where('facility_capability_assignments.facility_id', $facility->id)
            ->where('facility_capability_assignments.is_available', true)
            ->where('facility_capabilities.is_active', true)
            ->when(! $includeUnverifiedContacts, fn (Builder $query) => $query->whereNotNull('facility_capability_assignments.verified_at'))
            ->orderBy('facility_capabilities.name')
            ->get([
                'facility_capabilities.id',
                'facility_capabilities.code',
                'facility_capabilities.name',
                'facility_capability_assignments.verified_at',
            ])
            ->map(fn (object $capability): array => [
                'id' => (int) $capability->id,
                'code' => $capability->code,
                'name' => $capability->name,
                'verified_at' => $capability->verified_at,
            ])->all();
        $data['capabilities'] = app(LocalizedContentService::class)->localizeMany('facility-capabilities', $data['capabilities'], ['name']);
        $data['clinicians'] = DB::table('clinician_facility_affiliations')
            ->join('clinician_profiles', 'clinician_profiles.user_id', '=', 'clinician_facility_affiliations.clinician_id')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('clinician_facility_affiliations.facility_id', $facility->id)
            ->where('clinician_profiles.verification_status', 'verified')
            ->where('users.status', 'active')
            ->where(fn ($query) => $query->whereNull('clinician_facility_affiliations.starts_at')->orWhere('clinician_facility_affiliations.starts_at', '<=', now()->toDateString()))
            ->where(fn ($query) => $query->whereNull('clinician_facility_affiliations.ends_at')->orWhere('clinician_facility_affiliations.ends_at', '>=', now()->toDateString()))
            ->orderBy('clinician_profiles.public_name')
            ->get([
                'clinician_profiles.user_id as id',
                'clinician_profiles.public_name',
                'clinician_profiles.professional_title',
                'clinician_facility_affiliations.starts_at',
                'clinician_facility_affiliations.ends_at',
            ])
            ->map(fn (object $clinician): array => [
                'id' => (int) $clinician->id,
                'public_name' => $clinician->public_name,
                'professional_title' => $clinician->professional_title,
                'starts_at' => $clinician->starts_at,
                'ends_at' => $clinician->ends_at,
            ])->all();

        if ($includeUnverifiedContacts) {
            $data['institutional_devices'] = DB::table('facility_device_assignments')
                ->join('devices', 'devices.id', '=', 'facility_device_assignments.device_id')
                ->join('device_models', 'device_models.id', '=', 'devices.model_id')
                ->join('device_vendors', 'device_vendors.id', '=', 'devices.vendor_id')
                ->leftJoin('users as custodians', 'custodians.id', '=', 'facility_device_assignments.custodian_id')
                ->where('facility_device_assignments.facility_id', $facility->id)
                ->where('facility_device_assignments.status', 'active')
                ->orderBy('devices.serial_number')
                ->get([
                    'facility_device_assignments.id as assignment_id',
                    'facility_device_assignments.assigned_at',
                    'facility_device_assignments.custodian_id',
                    'custodians.name as custodian_name',
                    'devices.id as device_id',
                    'devices.serial_number',
                    'devices.firmware',
                    'device_models.code as model_code',
                    'device_models.name as model_name',
                    'device_vendors.code as vendor_code',
                    'device_vendors.name as vendor_name',
                ])->map(fn (object $device): array => [
                    'assignment_id' => (int) $device->assignment_id,
                    'assigned_at' => $device->assigned_at,
                    'custodian' => $device->custodian_id === null ? null : [
                        'id' => (int) $device->custodian_id,
                        'name' => $device->custodian_name,
                    ],
                    'device' => [
                        'id' => (int) $device->device_id,
                        'serial_number' => $device->serial_number,
                        'firmware' => $device->firmware,
                        'model' => ['code' => $device->model_code, 'name' => $device->model_name],
                        'vendor' => ['code' => $device->vendor_code, 'name' => $device->vendor_name],
                    ],
                ])->all();

            $data['referral_summary'] = DB::table('referrals')
                ->where('destination_facility_id', $facility->id)
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->get()
                ->mapWithKeys(fn (object $row): array => [$row->status => (int) $row->total])
                ->all();
            $data['specialist_support'] = [
                'enabled' => count($data['clinicians']) > 0,
                'clinician_count' => count($data['clinicians']),
            ];
        }

        return $data;
    }

    private function adminFacilityData(int $facilityId): array
    {
        return $this->facilityData($this->facilityQuery()->where('facilities.id', $facilityId)->first(), true);
    }

    private function facilityRules(bool $creating): array
    {
        return [
            'type_id' => [$creating ? 'required' : 'sometimes', 'integer', 'exists:facility_types,id'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:180'],
            'region_id' => [$creating ? 'required' : 'sometimes', 'integer', 'exists:regions,id'],
            'district_id' => ['sometimes', 'nullable', 'integer', 'exists:districts,id'],
            'address' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'timezone' => ['sometimes', 'timezone'],
            'accepting_patients' => ['sometimes', 'boolean'],
        ];
    }

    private function locationValidationError(array $validated, ?object $existing = null): ?JsonResponse
    {
        $latitude = array_key_exists('latitude', $validated) ? $validated['latitude'] : $existing?->latitude;
        $longitude = array_key_exists('longitude', $validated) ? $validated['longitude'] : $existing?->longitude;

        if (($latitude === null) !== ($longitude === null)) {
            return response()->json(['message' => 'Send both latitude and longitude, or leave both empty.'], 422);
        }

        return null;
    }

    private function districtValidationError(int $regionId, mixed $districtId): ?JsonResponse
    {
        if ($districtId !== null && ! DB::table('districts')->where('id', $districtId)->where('region_id', $regionId)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose a district that belongs to the selected region.'], 422);
        }

        return null;
    }

    private function activeFacilityMastersError(int $typeId, int $regionId): ?JsonResponse
    {
        if (! DB::table('facility_types')->where('id', $typeId)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active facility type.'], 422);
        }
        if (! DB::table('regions')->where('id', $regionId)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active region.'], 422);
        }

        return null;
    }

    private function affiliationQuery(): Builder
    {
        return DB::table('clinician_facility_affiliations')
            ->join('facilities', 'facilities.id', '=', 'clinician_facility_affiliations.facility_id')
            ->join('clinician_profiles', 'clinician_profiles.user_id', '=', 'clinician_facility_affiliations.clinician_id')
            ->select(
                'clinician_facility_affiliations.*',
                'facilities.name as facility_name',
                'clinician_profiles.public_name as clinician_name',
                'clinician_profiles.professional_title',
            );
    }

    private function affiliationData(object $affiliation): array
    {
        return [
            'id' => (int) $affiliation->id,
            'clinician' => [
                'id' => (int) $affiliation->clinician_id,
                'public_name' => $affiliation->clinician_name,
                'professional_title' => $affiliation->professional_title,
            ],
            'facility' => ['id' => (int) $affiliation->facility_id, 'name' => $affiliation->facility_name],
            'starts_at' => $affiliation->starts_at,
            'ends_at' => $affiliation->ends_at,
        ];
    }

    private function hasVerifiedClinicianProfile(int $userId): bool
    {
        return DB::table('users')->where('id', $userId)->where('status', 'active')->exists()
            && $this->hasActiveRole($userId, 4)
            && DB::table('clinician_profiles')->where('user_id', $userId)
                ->where('verification_status', 'verified')->exists();
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return $this->hasActiveRole($userId, 2);
    }

    private function hasActiveRole(int $userId, int $roleId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, string $resourceType, int $resourceId): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => (string) $resourceId,
            'created_at' => now(),
        ]);
    }
}
