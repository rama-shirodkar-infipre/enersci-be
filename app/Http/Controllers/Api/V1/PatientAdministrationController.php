<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PatientAdministrationController extends Controller
{
    /** Search patient accounts for authorized administrators. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'identity_status' => ['sometimes', 'in:unverified,verified,rejected'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $patients = $this->patientQuery()
            ->when(isset($filters['search']), function (Builder $query) use ($filters): void {
                $search = '%'.trim($filters['search']).'%';
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('users.name', 'like', $search)
                        ->orWhere('users.email', 'like', $search)
                        ->orWhere('users.phone', 'like', $search);
                });
            })
            ->when(isset($filters['identity_status']), fn (Builder $query) => $query->where('patient_profiles.identity_status', $filters['identity_status']))
            ->when(isset($filters['region_id']), fn (Builder $query) => $query->where('patient_profiles.region_id', $filters['region_id']))
            ->orderBy('users.name')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json($patients->through(fn (object $patient): array => $this->patientData($patient)));
    }

    /** Register a patient account and its profile from the admin workspace. */
    public function store(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['nullable', 'required_without:phone', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'required_without:email', 'regex:/^\\+[1-9]\\d{7,14}$/', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'birth_date' => ['nullable', 'date', 'before_or_equal:today'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'district_id' => ['nullable', 'integer', 'exists:districts,id'],
            'address' => ['nullable', 'string', 'max:2000'],
            'preferred_locale_id' => ['nullable', 'integer', 'exists:locales,id'],
        ]);

        if (! empty($validated['district_id']) && ! DB::table('districts')
            ->where('id', $validated['district_id'])
            ->where('region_id', $validated['region_id'] ?? null)
            ->exists()) {
            return response()->json([
                'message' => 'The selected district does not belong to the selected region.',
                'errors' => ['district_id' => ['Choose a district in the selected region.']],
            ], 422);
        }

        $patientRoleId = DB::table('roles')->where('code', 'patient')->where('is_active', true)->value('id');
        if ($patientRoleId === null) {
            return response()->json(['message' => 'The Patient role is not active.'], 409);
        }

        $patientId = DB::transaction(function () use ($validated, $adminId, $patientRoleId): int {
            $user = User::query()->create([
                'name' => trim($validated['name']),
                'email' => isset($validated['email']) ? Str::lower(trim($validated['email'])) : null,
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['password'],
                'preferred_locale_id' => $validated['preferred_locale_id'] ?? null,
                'status' => 'active',
            ]);
            $now = now();

            DB::table('role_assignments')->insert([
                'user_id' => $user->id,
                'role_id' => $patientRoleId,
                'assigned_by' => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('patient_profiles')->insert([
                'user_id' => $user->id,
                'birth_date' => $validated['birth_date'] ?? null,
                'region_id' => $validated['region_id'] ?? null,
                'district_id' => $validated['district_id'] ?? null,
                'address' => $validated['address'] ?? null,
                'identity_status' => 'unverified',
                'profile_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'patient.registered_by_admin', 'patient', (int) $user->id);

            return (int) $user->id;
        });

        return response()->json([
            'message' => 'Patient account created. Identity verification is still pending.',
            'data' => $this->patientDetails($patientId),
        ], 201);
    }

    /** Show one patient's account, profile, contacts, and accepted policies to an admin. */
    public function show(Request $request, int $patient): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        if (! $this->isPatient($patient)) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }

        return response()->json(['data' => $this->patientDetails($patient)]);
    }

    /** Record an administrator's identity review decision. */
    public function verify(Request $request, int $patient): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:verified,rejected'],
            'reason' => ['required_if:status,rejected', 'nullable', 'string', 'max:1000'],
        ]);
        if (! DB::table('patient_profiles')->where('user_id', $patient)->exists()) {
            return response()->json(['message' => 'Patient profile not found.'], 404);
        }

        DB::transaction(function () use ($validated, $patient, $adminId): void {
            DB::table('patient_profiles')->where('user_id', $patient)->update([
                'identity_status' => $validated['status'],
                'profile_version' => DB::raw('profile_version + 1'),
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'patient.identity_'.$validated['status'], 'patient', $patient, $validated['reason'] ?? null);
        });

        return response()->json(['message' => 'Patient identity status updated.', 'data' => $this->patientDetails($patient)]);
    }

    /** Return the currently published policy versions. */
    public function policies(Request $request): JsonResponse
    {
        $filters = $request->validate(['locale_id' => ['sometimes', 'integer', 'exists:locales,id']]);

        $policies = $this->currentPublishedPoliciesQuery()
            ->when(isset($filters['locale_id']), fn (Builder $query) => $query->where('policies.locale_id', $filters['locale_id']))
            ->orderBy('policy_types.code')
            ->orderByDesc('policies.published_at')
            ->get([
                'policies.id', 'policies.version', 'policies.content', 'policies.content_digest',
                'policies.published_at', 'policy_types.code as type_code', 'policy_types.name as type_name',
                'policy_types.requires_acceptance', 'locales.id as locale_id', 'locales.code as locale_code',
            ]);

        return response()->json(['data' => $policies]);
    }

    /** Return the newest published version of one policy type. */
    public function showPolicy(Request $request, string $key): JsonResponse
    {
        $filters = $request->validate(['locale_id' => ['sometimes', 'integer', 'exists:locales,id']]);
        $policy = $this->currentPublishedPoliciesQuery()
            ->where('policy_types.code', $key)
            ->when(isset($filters['locale_id']), fn (Builder $query) => $query->where('policies.locale_id', $filters['locale_id']))
            ->orderByDesc('policies.published_at')
            ->first();
        if (! $policy) {
            return response()->json(['message' => 'Published policy not found.'], 404);
        }

        return response()->json(['data' => $policy]);
    }

    /** Record the signed-in patient's acceptance of a published policy. */
    public function acceptConsent(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isPatient($userId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $validated = $request->validate([
            'policy_id' => ['required', 'integer', 'exists:policies,id'],
            'channel' => ['required', 'in:mobile,web'],
            'method' => ['required', 'in:checkbox,electronic_signature'],
        ]);
        $result = DB::transaction(function () use ($validated, $userId): array|JsonResponse {
            $policy = $this->currentPublishedPoliciesQuery()
                ->where('policies.id', $validated['policy_id'])
                ->lockForUpdate()
                ->first();
            if (! $policy) {
                return response()->json(['message' => 'Only a currently published policy can be accepted.'], 422);
            }

            $existing = DB::table('consents')
                ->where('user_id', $userId)
                ->where('policy_id', $validated['policy_id'])
                ->lockForUpdate()
                ->first();
            if ($existing) {
                if ($existing->withdrawn_at !== null) {
                    DB::table('consents')->where('id', $existing->id)->update([
                        'accepted_at' => now(),
                        'withdrawn_at' => null,
                    ]);
                    $this->recordAudit($userId, 'patient.policy_reaccepted', 'consent', (int) $existing->id);

                    return ['consent_id' => (int) $existing->id, 'created' => true];
                }

                return ['consent_id' => (int) $existing->id, 'created' => false];
            }

            $consentId = DB::table('consents')->insertGetId([
                'user_id' => $userId,
                'policy_id' => $validated['policy_id'],
                'channel' => $validated['channel'],
                'method' => $validated['method'],
                'accepted_at' => now(),
                'created_at' => now(),
            ]);
            $this->recordAudit($userId, 'patient.policy_accepted', 'consent', $consentId);

            return ['consent_id' => $consentId, 'created' => true];
        });
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'data' => DB::table('consents')->where('id', $result['consent_id'])->first(),
        ], $result['created'] ? 201 : 200);
    }

    /** List the signed-in patient's recorded policy acceptances. */
    public function myConsents(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isPatient($userId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $consents = DB::table('consents')
            ->join('policies', 'policies.id', '=', 'consents.policy_id')
            ->join('policy_types', 'policy_types.id', '=', 'policies.policy_type_id')
            ->join('locales', 'locales.id', '=', 'policies.locale_id')
            ->where('consents.user_id', $userId)
            ->orderByDesc('consents.accepted_at')
            ->get([
                'consents.id', 'consents.channel', 'consents.method', 'consents.accepted_at', 'consents.withdrawn_at',
                'policies.id as policy_id', 'policies.version', 'policy_types.code as type_code',
                'policy_types.name as type_name', 'locales.code as locale',
            ]);

        return response()->json(['data' => $consents]);
    }

    /** Withdraw the signed-in patient's acceptance of one policy. */
    public function withdrawConsent(Request $request, int $consent): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isPatient($userId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $consentRecord = DB::table('consents')
            ->where('id', $consent)
            ->where('user_id', $userId)
            ->first();
        if (! $consentRecord) {
            return response()->json(['message' => 'Consent record not found.'], 404);
        }
        if ($consentRecord->withdrawn_at !== null) {
            return response()->json(['message' => 'This consent has already been withdrawn.'], 409);
        }

        DB::table('consents')->where('id', $consent)->update(['withdrawn_at' => now()]);
        $this->recordAudit($userId, 'patient.policy_consent_withdrawn', 'consent', $consent);

        return response()->json([
            'message' => 'Consent withdrawn.',
            'data' => DB::table('consents')->where('id', $consent)->first(),
        ]);
    }

    /** List emergency contacts for the signed-in patient. */
    public function emergencyContacts(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        return response()->json(['data' => DB::table('emergency_contacts')->where('patient_id', $patientId)->orderBy('id')->get()]);
    }

    /** Save an emergency contact after the patient confirms they have permission. */
    public function storeEmergencyContact(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }
        if (! DB::table('patient_profiles')->where('user_id', $patientId)->exists()) {
            return response()->json(['message' => 'Save your patient profile before adding an emergency contact.'], 409);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'relationship' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'regex:/^\\+[1-9]\\d{7,14}$/'],
            'authorization_confirmed' => ['required', 'accepted'],
        ]);
        $contactId = DB::table('emergency_contacts')->insertGetId([
            'patient_id' => $patientId,
            'name' => trim($validated['name']),
            'relationship' => trim($validated['relationship']),
            'phone' => $validated['phone'],
            'authorized_at' => now(),
            'visibility' => 'restricted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->recordAudit($patientId, 'patient.emergency_contact_added', 'emergency_contact', $contactId);

        return response()->json(['data' => DB::table('emergency_contacts')->where('id', $contactId)->first()], 201);
    }

    /** Update an emergency contact owned by the signed-in patient. */
    public function updateEmergencyContact(Request $request, int $contact): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $record = DB::table('emergency_contacts')->where('id', $contact)->where('patient_id', $patientId)->first();
        if (! $record) {
            return response()->json(['message' => 'Emergency contact not found.'], 404);
        }
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:160'],
            'relationship' => ['sometimes', 'required', 'string', 'max:80'],
            'phone' => ['sometimes', 'required', 'regex:/^\\+[1-9]\\d{7,14}$/'],
            'authorization_confirmed' => ['required', 'accepted'],
        ]);
        $values = array_intersect_key($validated, array_flip(['name', 'relationship', 'phone']));
        if ($values === []) {
            return response()->json(['message' => 'Provide at least one contact field to update.'], 422);
        }
        $values['authorized_at'] = now();
        $values['updated_at'] = now();
        DB::table('emergency_contacts')->where('id', $contact)->update($values);
        $this->recordAudit($patientId, 'patient.emergency_contact_updated', 'emergency_contact', $contact);

        return response()->json(['data' => DB::table('emergency_contacts')->where('id', $contact)->first()]);
    }

    /** Remove an emergency contact owned by the signed-in patient. */
    public function deleteEmergencyContact(Request $request, int $contact): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }
        $deleted = DB::table('emergency_contacts')->where('id', $contact)->where('patient_id', $patientId)->delete();
        if ($deleted === 0) {
            return response()->json(['message' => 'Emergency contact not found.'], 404);
        }
        $this->recordAudit($patientId, 'patient.emergency_contact_deleted', 'emergency_contact', $contact);

        return response()->json(['message' => 'Emergency contact removed.']);
    }

    private function patientQuery(): Builder
    {
        return DB::table('users')
            ->leftJoin('patient_profiles', 'patient_profiles.user_id', '=', 'users.id')
            ->leftJoin('regions', 'regions.id', '=', 'patient_profiles.region_id')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')->from('role_assignments')
                    ->whereColumn('role_assignments.user_id', 'users.id')
                    ->where('role_assignments.role_id', 3)
                    ->where(fn (Builder $query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                    ->where(fn (Builder $query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()));
            })
            ->select(
                'users.id', 'users.name', 'users.email', 'users.phone', 'users.status', 'users.created_at as registered_at',
                'patient_profiles.birth_date', 'patient_profiles.identity_status', 'patient_profiles.region_id',
                'patient_profiles.district_id', 'patient_profiles.address', 'patient_profiles.profile_version',
                'regions.code as region_code', 'regions.name as region_name',
            );
    }

    private function currentPublishedPoliciesQuery(): Builder
    {
        return DB::table('policies')
            ->join('policy_types', 'policy_types.id', '=', 'policies.policy_type_id')
            ->join('locales', 'locales.id', '=', 'policies.locale_id')
            ->where('policies.state', 'published')
            ->whereNotNull('policies.published_at')
            ->where('policies.published_at', '<=', now())
            ->where('policy_types.is_active', true)
            ->where('locales.is_active', true)
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('policies as newer_policies')
                    ->whereColumn('newer_policies.policy_type_id', 'policies.policy_type_id')
                    ->whereColumn('newer_policies.locale_id', 'policies.locale_id')
                    ->where('newer_policies.state', 'published')
                    ->whereNotNull('newer_policies.published_at')
                    ->where('newer_policies.published_at', '<=', now())
                    ->where(function (Builder $query): void {
                        $query->whereColumn('newer_policies.published_at', '>', 'policies.published_at')
                            ->orWhere(function (Builder $query): void {
                                $query->whereColumn('newer_policies.published_at', '=', 'policies.published_at')
                                    ->whereColumn('newer_policies.id', '>', 'policies.id');
                            });
                    });
            })
            ->select(
                'policies.id', 'policies.version', 'policies.content', 'policies.content_digest',
                'policies.published_at', 'policy_types.code as type_code', 'policy_types.name as type_name',
                'policy_types.requires_acceptance', 'locales.id as locale_id', 'locales.code as locale_code',
            );
    }

    private function patientData(object $patient): array
    {
        return [
            'id' => (int) $patient->id,
            'name' => $patient->name,
            'email' => $patient->email,
            'phone' => $patient->phone,
            'account_status' => $patient->status,
            'identity_status' => $patient->identity_status,
            'birth_date' => $patient->birth_date,
            'region' => $patient->region_id === null ? null : [
                'id' => (int) $patient->region_id,
                'code' => $patient->region_code,
                'name' => $patient->region_name,
            ],
            'district_id' => $patient->district_id === null ? null : (int) $patient->district_id,
            'address' => $patient->address,
            'profile_version' => $patient->profile_version === null ? null : (int) $patient->profile_version,
            'registered_at' => $patient->registered_at,
        ];
    }

    private function patientDetails(int $patientId): array
    {
        $patient = $this->patientQuery()->where('users.id', $patientId)->first();
        if (! $patient) {
            return [];
        }
        $data = $this->patientData($patient);
        $data['emergency_contacts'] = DB::table('emergency_contacts')->where('patient_id', $patientId)->get();
        $data['consents'] = DB::table('consents')
            ->join('policies', 'policies.id', '=', 'consents.policy_id')
            ->join('policy_types', 'policy_types.id', '=', 'policies.policy_type_id')
            ->where('consents.user_id', $patientId)
            ->get(['consents.id', 'consents.accepted_at', 'consents.withdrawn_at', 'policies.version', 'policy_types.code as type_code']);

        return $data;
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 3)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function isAdmin(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 2)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, string $resourceType, int $resourceId, ?string $reason = null): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => (string) $resourceId,
            'purpose' => $reason,
            'created_at' => now(),
        ]);
    }
}
