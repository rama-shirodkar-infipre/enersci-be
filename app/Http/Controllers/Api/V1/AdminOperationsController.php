<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\StaffAccessApprovedNotification;
use App\Services\NotificationService;
use App\Services\SpecialistDirectoryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class AdminOperationsController extends Controller
{
    public function clinicians(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $filters = $request->validate(['status' => ['sometimes', Rule::in(['unverified', 'pending', 'verified', 'rejected'])], 'search' => ['sometimes', 'string', 'max:120']]);
        $query = DB::table('clinician_profiles')->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('role_assignments')->whereColumn('role_assignments.user_id', 'users.id')->where('role_assignments.role_id', 4)->where(fn (Builder $a) => $a->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))->where(fn (Builder $a) => $a->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now())))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('clinician_profiles.verification_status', $filters['status']))
            ->when(isset($filters['search']), fn (Builder $q) => $q->where(fn (Builder $s) => $s->where('users.name', 'like', '%'.$filters['search'].'%')->orWhere('users.email', 'like', '%'.$filters['search'].'%')->orWhere('clinician_profiles.public_name', 'like', '%'.$filters['search'].'%')))
            ->select('users.id', 'users.name', 'users.email', 'users.phone', 'users.status as account_status', 'clinician_profiles.public_name', 'clinician_profiles.professional_title', 'clinician_profiles.biography', 'clinician_profiles.region_id', 'clinician_profiles.verification_status', 'clinician_profiles.created_at');

        $directory = app(SpecialistDirectoryService::class);

        return response()->json($query->orderBy('users.name')->paginate(20)->through(fn (object $profile): array => $directory->present($profile)));
    }

    /** Full specialist directory for the Admin Specialist Network screen. */
    public function specialists(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $filters = $request->validate([
            'service_tier_id' => ['sometimes', 'integer', 'exists:service_tiers,id'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = DB::table('clinician_profiles')->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('users.status', 'active')->where('clinician_profiles.verification_status', 'verified')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('role_assignments')->whereColumn('role_assignments.user_id', 'users.id')->where('role_assignments.role_id', 4)
                ->where(fn (Builder $active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn (Builder $active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now())))
            ->when(isset($filters['service_tier_id']), fn (Builder $q) => $q->whereExists(fn (Builder $tier) => $tier->selectRaw('1')->from('clinician_service_tiers')
                ->join('service_tiers', 'service_tiers.id', '=', 'clinician_service_tiers.service_tier_id')
                ->whereColumn('clinician_service_tiers.clinician_id', 'users.id')->where('clinician_service_tiers.service_tier_id', $filters['service_tier_id'])
                ->where('clinician_service_tiers.is_active', true)->where('service_tiers.is_enabled', true)
                ->where(fn (Builder $dates) => $dates->whereNull('clinician_service_tiers.eligible_from')->orWhere('clinician_service_tiers.eligible_from', '<=', now()->toDateString()))
                ->where(fn (Builder $dates) => $dates->whereNull('clinician_service_tiers.eligible_to')->orWhere('clinician_service_tiers.eligible_to', '>=', now()->toDateString()))))
            ->when(isset($filters['search']), fn (Builder $q) => $q->where(fn (Builder $s) => $s->where('users.name', 'like', '%'.$filters['search'].'%')
                ->orWhere('users.email', 'like', '%'.$filters['search'].'%')->orWhere('users.phone', 'like', '%'.$filters['search'].'%')
                ->orWhere('clinician_profiles.public_name', 'like', '%'.$filters['search'].'%')
                ->orWhere('clinician_profiles.professional_title', 'like', '%'.$filters['search'].'%')
                ->orWhereExists(fn (Builder $region) => $region->selectRaw('1')->from('regions')->whereColumn('regions.id', 'clinician_profiles.region_id')->where('regions.name', 'like', '%'.$filters['search'].'%'))
                ->orWhereExists(fn (Builder $tier) => $tier->selectRaw('1')->from('clinician_service_tiers')->join('service_tiers', 'service_tiers.id', '=', 'clinician_service_tiers.service_tier_id')->whereColumn('clinician_service_tiers.clinician_id', 'users.id')->where('service_tiers.name', 'like', '%'.$filters['search'].'%'))
                ->orWhereExists(fn (Builder $spec) => $spec->selectRaw('1')->from('clinician_specialties')->join('specialties', 'specialties.id', '=', 'clinician_specialties.specialty_id')->whereColumn('clinician_specialties.clinician_id', 'users.id')->where('specialties.name', 'like', '%'.$filters['search'].'%'))
                ->orWhereExists(fn (Builder $lang) => $lang->selectRaw('1')->from('clinician_languages')->join('languages', 'languages.id', '=', 'clinician_languages.language_id')->whereColumn('clinician_languages.clinician_id', 'users.id')->where('languages.name', 'like', '%'.$filters['search'].'%'))))
            ->select('users.id', 'users.name', 'users.email', 'users.phone', 'users.status as account_status', 'clinician_profiles.public_name', 'clinician_profiles.professional_title', 'clinician_profiles.biography', 'clinician_profiles.region_id', 'clinician_profiles.verification_status');
        $directory = app(SpecialistDirectoryService::class);

        return response()->json($query->distinct()->orderBy('users.name')->paginate(20)->through(fn (object $profile): array => $directory->present($profile)));
    }

    public function clinician(Request $request, int $clinician): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $profile = DB::table('clinician_profiles')->join('users', 'users.id', '=', 'clinician_profiles.user_id')->where('clinician_profiles.user_id', $clinician)->select('users.id', 'users.name', 'users.email', 'users.phone', 'users.status as account_status', 'clinician_profiles.*')->first();
        if (! $profile) {
            return response()->json(['message' => 'Clinician profile not found.'], 404);
        }
        $profile = (object) array_merge((array) $profile, app(SpecialistDirectoryService::class)->present($profile));
        $profile->credentials = DB::table('clinician_credentials')
            ->where('clinician_id', $clinician)
            ->orderByDesc('created_at')
            ->get(['id', 'issuer', 'registration_number', 'document_type', 'issued_at', 'expires_at', 'current_revision', 'state', 'created_at'])
            ->map(function (object $credential): array {
                $credential->id = (int) $credential->id;
                $credential->current_revision = (int) $credential->current_revision;
                $credential->revisions = DB::table('credential_revisions')
                    ->leftJoin('uploads', 'uploads.id', '=', 'credential_revisions.upload_id')
                    ->where('credential_revisions.credential_id', $credential->id)
                    ->orderByDesc('credential_revisions.revision')
                    ->get([
                        'credential_revisions.revision',
                        'credential_revisions.checksum',
                        'credential_revisions.submitted_at',
                        'credential_revisions.created_at',
                        'uploads.id as upload_id',
                        'uploads.original_name',
                        'uploads.mime_type',
                        'uploads.size_bytes',
                        'uploads.scan_status',
                        'uploads.upload_status',
                    ])
                    ->map(function (object $revision) use ($credential): array {
                        return [
                            'revision' => (int) $revision->revision,
                            'checksum' => $revision->checksum,
                            'submitted_at' => $revision->submitted_at,
                            'created_at' => $revision->created_at,
                            'document' => $revision->upload_id === null ? null : [
                                'id' => (int) $revision->upload_id,
                                'file_name' => $revision->original_name,
                                'mime_type' => $revision->mime_type,
                                'size_bytes' => $revision->size_bytes === null ? null : (int) $revision->size_bytes,
                                'scan_status' => $revision->scan_status,
                                'upload_status' => $revision->upload_status,
                                'download_url' => '/api/v1/admin/clinician-credentials/'.$credential->id.'/revisions/'.$revision->revision.'/document',
                            ],
                        ];
                    });
                $credential->review_decisions = DB::table('credential_review_decisions')
                    ->where('credential_id', $credential->id)
                    ->orderByDesc('reviewed_at')
                    ->get(['decision', 'reason', 'reviewed_at', 'valid_until']);

                return (array) $credential;
            })
            ->values();
        $profile->facilities = DB::table('clinician_facility_affiliations')->join('facilities', 'facilities.id', '=', 'clinician_facility_affiliations.facility_id')->where('clinician_id', $clinician)->get(['facilities.id', 'facilities.name', 'clinician_facility_affiliations.starts_at', 'clinician_facility_affiliations.ends_at']);

        return response()->json(['data' => $profile]);
    }

    /** Return editable catalogs through the clinician module permission boundary. */
    public function clinicianAssignmentOptions(Request $request, int $clinician): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('clinician_profiles')->where('user_id', $clinician)->exists()) {
            return response()->json(['message' => 'Clinician profile not found.'], 404);
        }

        return response()->json(['data' => [
            'service_tiers' => DB::table('service_tiers')->where('is_enabled', true)->orderBy('id')->get(['id', 'code', 'name']),
            'specialties' => DB::table('specialties')->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name']),
        ]]);
    }

    /** Update a cardiologist's operational service tiers and specialties. */
    public function updateClinicianAssignments(Request $request, int $clinician): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'service_tier_ids' => ['required', 'array'],
            'service_tier_ids.*' => ['integer', 'distinct', 'exists:service_tiers,id'],
            'specialty_ids' => ['required', 'array', 'min:1'],
            'specialty_ids.*' => ['integer', 'distinct', 'exists:specialties,id'],
        ]);

        $profile = DB::table('clinician_profiles')->where('user_id', $clinician)->first();
        if (! $profile) {
            return response()->json(['message' => 'Clinician profile not found.'], 404);
        }

        $tierIds = array_map('intval', $validated['service_tier_ids']);
        $specialtyIds = array_map('intval', $validated['specialty_ids']);
        if ($tierIds !== [] && DB::table('service_tiers')->whereIn('id', $tierIds)->where('is_enabled', true)->count() !== count($tierIds)) {
            return response()->json(['message' => 'Select only enabled service tiers.'], 422);
        }
        if (DB::table('specialties')->whereIn('id', $specialtyIds)->where('is_active', true)->count() !== count($specialtyIds)) {
            return response()->json(['message' => 'Select only active specialties.'], 422);
        }

        foreach ($tierIds as $tierId) {
            $compatible = DB::table('service_tier_specialties')
                ->where('service_tier_id', $tierId)
                ->whereIn('specialty_id', $specialtyIds)
                ->exists();
            if (! $compatible) {
                return response()->json([
                    'message' => 'Each assigned service tier must match at least one specialty assigned to this cardiologist.',
                    'errors' => ['service_tier_ids' => ['Check the tier specialties in Service Tier Master and the cardiologist specialties.']],
                ], 422);
            }
        }

        DB::transaction(function () use ($request, $clinician, $tierIds, $specialtyIds): void {
            DB::table('clinician_specialties')->where('clinician_id', $clinician)->delete();
            foreach ($specialtyIds as $specialtyId) {
                DB::table('clinician_specialties')->insert([
                    'clinician_id' => $clinician,
                    'specialty_id' => $specialtyId,
                ]);
            }

            DB::table('clinician_service_tiers')->where('clinician_id', $clinician)->delete();
            foreach ($tierIds as $tierId) {
                DB::table('clinician_service_tiers')->insert([
                    'clinician_id' => $clinician,
                    'service_tier_id' => $tierId,
                    'eligible_from' => null,
                    'eligible_to' => null,
                    'is_active' => true,
                ]);
            }

            $this->audit((int) $request->user()->id, 'clinician.assignments.updated', 'clinician_profile', (string) $clinician, [
                'service_tier_ids' => $tierIds,
                'specialty_ids' => $specialtyIds,
            ], $request);
        });

        $updated = DB::table('clinician_profiles')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->leftJoin('regions', 'regions.id', '=', 'clinician_profiles.region_id')
            ->where('clinician_profiles.user_id', $clinician)
            ->first([
                'users.id', 'users.name', 'users.email', 'users.phone', 'users.status as account_status',
                'clinician_profiles.public_name', 'clinician_profiles.professional_title', 'clinician_profiles.biography',
                'clinician_profiles.region_id', 'regions.name as region_name', 'clinician_profiles.verification_status',
            ]);

        return response()->json([
            'message' => 'Cardiologist assignments updated.',
            'data' => app(SpecialistDirectoryService::class)->present($updated),
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $filters = $request->validate(['patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'], 'status' => ['sometimes', 'string', 'max:30']]);
        $query = DB::table('clinical_reports')->join('consultations', 'consultations.id', '=', 'clinical_reports.consultation_id')->join('users as patients', 'patients.id', '=', 'consultations.patient_id')->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')->leftJoin('clinical_report_versions', function ($join): void {
            $join->on('clinical_report_versions.report_id', '=', 'clinical_reports.id')->on('clinical_report_versions.version_number', '=', 'clinical_reports.current_version');
        })
            ->when(isset($filters['patient_id']), fn (Builder $q) => $q->where('consultations.patient_id', $filters['patient_id']))->when(isset($filters['status']), fn (Builder $q) => $q->where('clinical_reports.state', $filters['status']))
            ->select('clinical_reports.id', 'clinical_reports.consultation_id', 'clinical_reports.current_version', 'clinical_reports.state', 'clinical_reports.created_at', 'clinical_reports.updated_at', 'consultations.patient_id', 'patients.name as patient_name', 'consultations.clinician_id', 'clinicians.name as clinician_name', 'consultations.state as consultation_state', 'consultations.starts_at', 'clinical_report_versions.content', 'clinical_report_versions.author_id', 'clinical_report_versions.signed_at', 'clinical_report_versions.released_at', 'clinical_report_versions.created_at as version_created_at');

        return response()->json($query->orderByDesc('clinical_reports.updated_at')->paginate(20));
    }

    public function users(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $f = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', 'max:30'],
            'role_id' => ['sometimes', 'integer', 'exists:roles,id'],
            'user_type' => ['sometimes', Rule::in(['staff', 'all'])],
            'scope_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'scope_id' => ['sometimes', 'nullable', 'integer'],
            'mfa_required' => ['sometimes', 'boolean'],
        ]);
        $userType = $f['user_type'] ?? 'staff';
        $q = DB::table('users')
            ->when(isset($f['search']), fn (Builder $q) => $q->where(fn (Builder $s) => $s->where('name', 'like', '%'.$f['search'].'%')->orWhere('email', 'like', '%'.$f['search'].'%')->orWhere('phone', 'like', '%'.$f['search'].'%')))
            ->when(isset($f['status']), fn (Builder $q) => $q->where('status', $f['status']))
            ->when(array_key_exists('scope_type', $f) || array_key_exists('scope_id', $f), fn (Builder $q) => $q->whereExists(fn (Builder $scope) => $scope->selectRaw('1')->from('role_assignments as access_scope')->whereColumn('access_scope.user_id', 'users.id')->when(array_key_exists('scope_type', $f), fn (Builder $scope) => $f['scope_type'] === null ? $scope->whereNull('access_scope.scope_type') : $scope->where('access_scope.scope_type', $f['scope_type']))->when(array_key_exists('scope_id', $f), fn (Builder $scope) => $f['scope_id'] === null ? $scope->whereNull('access_scope.scope_id') : $scope->where('access_scope.scope_id', $f['scope_id']))->where(fn (Builder $active) => $active->whereNull('access_scope.starts_at')->orWhere('access_scope.starts_at', '<=', now()))->where(fn (Builder $active) => $active->whereNull('access_scope.ends_at')->orWhere('access_scope.ends_at', '>', now()))))
            ->when(isset($f['mfa_required']), fn (Builder $q) => $q->where('users.mfa_required', $f['mfa_required']))
            ->when(isset($f['role_id']), fn (Builder $q) => $q->whereExists(fn (Builder $a) => $a->selectRaw('1')->from('role_assignments')->whereColumn('role_assignments.user_id', 'users.id')->where('role_assignments.role_id', $f['role_id'])->where(fn (Builder $active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))->where(fn (Builder $active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))))
            ->when($userType === 'staff', fn (Builder $q) => $q->whereExists(fn (Builder $assignment) => $assignment->selectRaw('1')
                ->from('role_assignments')
                ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                ->whereColumn('role_assignments.user_id', 'users.id')
                ->where('roles.is_active', true)
                ->whereNotIn('roles.code', ['patient', 'cardiologist'])
                ->where(fn (Builder $active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn (Builder $active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))))
            ->select('users.id', 'users.name', 'users.email', 'users.phone', 'users.status', 'users.mfa_required', 'users.preferred_locale_id', 'users.created_at');

        return response()->json($q->orderBy('name')->paginate(20)->through(fn (object $u): array => $this->userData($u)));
    }

    public function storeUser(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $v = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120'], 'email' => ['nullable', 'required_without:phone', 'email', 'max:255', 'unique:users,email'], 'phone' => ['nullable', 'required_without:email', 'string', 'max:25', 'unique:users,phone'], 'password' => ['required', 'string', 'min:8', 'confirmed'], 'role_ids' => ['required', 'array', 'min:1'], 'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'], 'scope_type' => ['nullable', 'string', 'max:40'], 'scope_id' => ['nullable', 'integer'], 'mfa_required' => ['sometimes', 'boolean']]);
        $user = DB::transaction(function () use ($v, $adminId, $request): User {
            $user = User::query()->create(['name' => $v['name'], 'email' => $v['email'] ?? null, 'phone' => $v['phone'] ?? null, 'password' => $v['password'], 'status' => 'active', 'mfa_required' => $v['mfa_required'] ?? false]);
            foreach ($v['role_ids'] as $roleId) {
                DB::table('role_assignments')->insert(['user_id' => $user->id, 'role_id' => $roleId, 'scope_type' => $v['scope_type'] ?? null, 'scope_id' => $v['scope_id'] ?? null, 'assigned_by' => $adminId, 'starts_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->audit($adminId, 'admin.user_created', 'user', (string) $user->id, ['role_ids' => $v['role_ids']], $request);

            return $user;
        });

        return response()->json(['data' => $this->userData($user)], 201);
    }

    public function inviteUser(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $values = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'],
            'scope_type' => ['nullable', 'string', 'max:40'],
            'scope_id' => ['nullable', 'integer'],
            'mfa_required' => ['sometimes', 'boolean'],
        ]);
        $assignableRoles = DB::table('roles')->whereIn('id', $values['role_ids'])->where('is_active', true)->whereNotIn('code', ['patient', 'cardiologist'])->count();
        if ($assignableRoles !== count($values['role_ids'])) {
            return response()->json(['message' => 'Invitations can only be assigned to active staff roles.'], 422);
        }
        $user = DB::transaction(function () use ($values, $adminId, $request): User {
            $user = User::query()->create([
                'name' => $values['name'],
                'email' => Str::lower(trim($values['email'])),
                'password' => Str::random(64),
                'status' => 'pending_verification',
                'mfa_required' => (bool) ($values['mfa_required'] ?? false),
            ]);
            foreach ($values['role_ids'] as $roleId) {
                DB::table('role_assignments')->insert([
                    'user_id' => $user->id,
                    'role_id' => $roleId,
                    'scope_type' => $values['scope_type'] ?? null,
                    'scope_id' => $values['scope_id'] ?? null,
                    'assigned_by' => $adminId,
                    'starts_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $this->initializeUserTimeline((int) $user->id);
            $this->audit($adminId, 'admin.user_invited', 'user', (string) $user->id, ['role_ids' => $values['role_ids']], $request);

            return $user;
        });

        try {
            $resetStatus = app(NotificationService::class)->isChannelEnabled('user.invitation_sent', 'email')
                ? Password::sendResetLink(['email' => $user->email])
                : null;
        } catch (Throwable $exception) {
            Log::error('Staff invitation email could not be sent.', [
                'user_id' => $user->id,
                'exception_type' => $exception::class,
                'message' => $this->redactMailFailure($exception->getMessage(), $user->email),
            ]);
            $resetStatus = null;
        }
        if ($resetStatus !== Password::RESET_LINK_SENT) {
            return response()->json([
                'message' => 'The account was created, but the invitation email could not be sent.',
                'data' => $this->userData($user),
                'invitation_sent' => false,
            ], 202);
        }

        $this->completeUserTimelineStep((int) $user->id, 'invitation_sent', ['email' => $user->email]);
        $this->audit($adminId, 'admin.user_invitation_sent', 'user', (string) $user->id, [], $request);

        return response()->json([
            'message' => 'Invitation sent. The user can set a password using the emailed link.',
            'data' => $this->userData($user),
            'invitation_sent' => true,
        ], 201);
    }

    public function showUser(Request $request, int $user): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = User::query()->find($user);
        if (! $record) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        return response()->json(['data' => $this->userData($record)]);
    }

    public function resendUserInvitation(Request $request, int $user): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = User::query()->find($user);
        if (! $record || $record->status !== 'pending_verification' || $record->email === null) {
            return response()->json(['message' => 'A pending staff invitation was not found.'], 404);
        }

        try {
            $status = app(NotificationService::class)->isChannelEnabled('user.invitation_sent', 'email')
                ? Password::sendResetLink(['email' => $record->email])
                : null;
        } catch (Throwable $exception) {
            Log::error('Staff invitation resend email could not be sent.', [
                'user_id' => $user,
                'exception_type' => $exception::class,
                'message' => $this->redactMailFailure($exception->getMessage(), $record->email),
            ]);
            $status = null;
        }
        if ($status !== Password::RESET_LINK_SENT) {
            return response()->json(['message' => 'The invitation email could not be sent.'], 503);
        }
        $this->completeUserTimelineStep($user, 'invitation_sent', ['email' => $record->email]);
        $this->audit((int) $request->user()->id, 'admin.user_invitation_resent', 'user', (string) $user, [], $request);

        return response()->json(['message' => 'Invitation email sent.', 'data' => $this->userData($record)]);
    }

    public function approveUser(Request $request, int $user): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = User::query()->find($user);
        if (! $record || $record->status !== 'pending_verification') {
            return response()->json(['message' => 'A pending staff account was not found.'], 404);
        }
        $this->initializeUserTimeline($user);
        $ready = DB::table('user_onboarding_steps')
            ->where('user_id', $user)
            ->whereIn('step_key', $record->mfa_required
                ? ['invitation_sent', 'password_changed', 'mfa_enabled']
                : ['invitation_sent', 'password_changed'])
            ->where('status', 'done')
            ->count();
        $requiredSteps = $record->mfa_required ? 3 : 2;
        if ($ready !== $requiredSteps) {
            return response()->json(['message' => $record->mfa_required
                ? 'The invitation, password, and authenticator setup must be completed before approval.'
                : 'The invitation and password steps must be completed before approval.'], 409);
        }

        $accessEmailEnabled = app(NotificationService::class)->isChannelEnabled('user.access_approved', 'email');
        try {
            if ($accessEmailEnabled) {
                $record->notify(new StaffAccessApprovedNotification);
            }
        } catch (Throwable $exception) {
            Log::error('Staff access approval email could not be sent.', [
                'user_id' => $user,
                'exception_type' => $exception::class,
                'message' => $this->redactMailFailure($exception->getMessage(), $record->email),
            ]);

            return response()->json([
                'message' => 'User details were approved, but the access email could not be sent. Retry approval to send the email.',
                'data' => $this->userData($record),
                'access_email_sent' => false,
            ], 202);
        }

        DB::transaction(function () use ($record, $user, $adminId, $request): void {
            $this->completeUserTimelineStep($user, 'admin_approved', ['approved_by' => $adminId]);
            $record->forceFill(['status' => 'active'])->save();
            $this->completeUserTimelineStep($user, 'user_verified', ['verified_by' => $adminId]);
            $this->completeUserTimelineStep($user, 'platform_access', ['enabled_by' => $adminId]);
            $this->audit($adminId, 'admin.user_approved', 'user', (string) $user, [], $request);
            $this->audit($adminId, 'admin.user_verified', 'user', (string) $user, [], $request);
            $this->audit($adminId, 'admin.user_access_enabled', 'user', (string) $user, [], $request);
        });

        return response()->json([
            'message' => $accessEmailEnabled
                ? 'User approved, verified, and access enabled. The user has been emailed.'
                : 'User approved, verified, and access enabled. The approval email is disabled in notification settings.',
            'data' => $this->userData($record->fresh()),
            'access_email_sent' => $accessEmailEnabled,
        ]);
    }

    public function updateUser(Request $request, int $user): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = User::query()->find($user);
        if (! $record) {
            return response()->json(['message' => 'User not found.'], 404);
        }
        $v = $request->validate(['name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'], 'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)], 'phone' => ['sometimes', 'nullable', 'string', 'max:25', Rule::unique('users', 'phone')->ignore($user)], 'status' => ['sometimes', 'required', Rule::in(['active', 'inactive', 'suspended'])], 'role_ids' => ['sometimes', 'array'], 'role_ids.*' => ['integer', 'distinct', 'exists:roles,id'], 'scope_type' => ['sometimes', 'nullable', 'string', 'max:40'], 'scope_id' => ['sometimes', 'nullable', 'integer'], 'mfa_required' => ['sometimes', 'boolean']]);
        if ($user === $adminId && isset($v['status']) && $v['status'] !== 'active') {
            return response()->json(['message' => 'You cannot deactivate your own account.'], 422);
        }
        if ($record->status === 'pending_verification' && ($v['status'] ?? null) === 'active') {
            return response()->json(['message' => 'Approve the completed onboarding flow to enable this user account.'], 409);
        }
        if ($record->status === 'pending_verification' && ($v['mfa_required'] ?? true) === false) {
            return response()->json(['message' => 'MFA is required to complete staff onboarding.'], 409);
        }
        DB::transaction(function () use ($record, $v, $adminId, $request, $user): void {
            $record->fill(array_intersect_key($v, array_flip(['name', 'email', 'phone', 'status', 'mfa_required'])))->save();
            if (array_key_exists('role_ids', $v)) {
                $currentScope = DB::table('role_assignments')->where('user_id', $user)->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->orderByDesc('id')->first(['scope_type', 'scope_id']);
                DB::table('role_assignments')->where('user_id', $user)->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->update(['ends_at' => now(), 'updated_at' => now()]);
                foreach ($v['role_ids'] as $roleId) {
                    DB::table('role_assignments')->insert(['user_id' => $user, 'role_id' => $roleId, 'scope_type' => array_key_exists('scope_type', $v) ? $v['scope_type'] : $currentScope?->scope_type, 'scope_id' => array_key_exists('scope_id', $v) ? $v['scope_id'] : $currentScope?->scope_id, 'assigned_by' => $adminId, 'starts_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                }
            } elseif (array_key_exists('scope_type', $v) || array_key_exists('scope_id', $v)) {
                DB::table('role_assignments')->where('user_id', $user)->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->update(array_intersect_key($v, array_flip(['scope_type', 'scope_id'])) + ['updated_at' => now()]);
            }
            $this->audit($adminId, 'admin.user_updated', 'user', (string) $user, ['fields' => array_keys($v)], $request);
        });

        return response()->json(['data' => $this->userData($record->fresh())]);
    }

    public function permissions(Request $request): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $roles = DB::table('roles')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'description', 'scope'])->map(fn (object $r): array => ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'description' => $r->description, 'scope' => $r->scope, 'permissions' => DB::table('role_permissions')->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')->where('role_permissions.role_id', $r->id)->orderBy('permissions.name')->get(['permissions.id', 'permissions.code', 'permissions.name', 'permissions.description'])]);

        return response()->json(['data' => ['permissions' => DB::table('permissions')->orderBy('name')->get(['id', 'code', 'name', 'description']), 'roles' => $roles]]);
    }

    public function updateRolePermissions(Request $request, int $role): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdministrator($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $v = $request->validate(['permission_ids' => ['required', 'array'], 'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id']]);
        if (! DB::table('roles')->where('id', $role)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Active role not found.'], 404);
        }
        DB::transaction(function () use ($role, $v, $adminId, $request): void {
            DB::table('role_permissions')->where('role_id', $role)->delete();
            foreach ($v['permission_ids'] as $id) {
                DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id, 'created_at' => now()]);
            }
            $this->audit($adminId, 'admin.role_permissions_updated', 'role', (string) $role, ['permission_ids' => $v['permission_ids']], $request);
        });

        return response()->json(['message' => 'Role permissions updated.']);
    }

    public function storeRole(Request $request): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $values = $request->validate(['code' => ['required', 'string', 'max:50', 'alpha_dash', 'unique:roles,code'], 'name' => ['required', 'string', 'max:100'], 'description' => ['nullable', 'string', 'max:255'], 'scope' => ['nullable', Rule::in(['all_regions', 'assigned_regions', 'own_records', 'national_read_only'])], 'permission_ids' => ['sometimes', 'array'], 'permission_ids.*' => ['integer', 'distinct', 'exists:permissions,id']]);
        $roleId = DB::transaction(function () use ($values, $request): int {
            $id = ((int) DB::table('roles')->max('id')) + 1;
            DB::table('roles')->insert(['id' => $id, 'code' => $values['code'], 'name' => $values['name'], 'description' => $values['description'] ?? null, 'scope' => $values['scope'] ?? null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($values['permission_ids'] ?? [] as $permissionId) {
                DB::table('role_permissions')->insert(['role_id' => $id, 'permission_id' => $permissionId, 'created_at' => now()]);
            }
            $this->audit((int) $request->user()->id, 'admin.role_created', 'role', (string) $id, ['code' => $values['code']], $request);

            return $id;
        });

        return response()->json(['data' => DB::table('roles')->where('id', $roleId)->first()], 201);
    }

    public function updateRole(Request $request, int $role): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('roles')->where('id', $role)->exists()) {
            return response()->json(['message' => 'Role not found.'], 404);
        }
        $values = $request->validate(['name' => ['sometimes', 'required', 'string', 'max:100'], 'description' => ['sometimes', 'nullable', 'string', 'max:255'], 'scope' => ['sometimes', 'nullable', Rule::in(['all_regions', 'assigned_regions', 'own_records', 'national_read_only'])], 'is_active' => ['sometimes', 'boolean']]);
        DB::table('roles')->where('id', $role)->update($values + ['updated_at' => now()]);
        $this->audit((int) $request->user()->id, 'admin.role_updated', 'role', (string) $role, ['fields' => array_keys($values)], $request);

        return response()->json(['data' => DB::table('roles')->where('id', $role)->first()]);
    }

    public function auditEvents(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $f = $request->validate(['actor_id' => ['sometimes', 'integer'], 'action' => ['sometimes', 'string', 'max:120'], 'resource_type' => ['sometimes', 'string', 'max:100'], 'resource_id' => ['sometimes', 'string', 'max:80'], 'from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date', 'after_or_equal:from']]);
        $q = DB::table('audit_events')
            ->leftJoin('users', 'users.id', '=', 'audit_events.actor_id')
            ->when(isset($f['actor_id']), fn (Builder $q) => $q->where('audit_events.actor_id', $f['actor_id']))
            ->when(isset($f['action']), fn (Builder $q) => $q->where('audit_events.action', $f['action']))
            ->when(isset($f['resource_type']), fn (Builder $q) => $q->where('audit_events.resource_type', $f['resource_type']))
            ->when(isset($f['resource_id']), fn (Builder $q) => $q->where('audit_events.resource_id', $f['resource_id']))
            ->when(isset($f['from']), fn (Builder $q) => $q->where('audit_events.created_at', '>=', $f['from']))
            ->when(isset($f['to']), fn (Builder $q) => $q->where('audit_events.created_at', '<=', $f['to']))
            ->select('audit_events.*', 'users.name as actor_name', 'users.email as actor_email')
            ->selectRaw('(SELECT GROUP_CONCAT(DISTINCT audit_roles.name) FROM role_assignments AS audit_role_assignments JOIN roles AS audit_roles ON audit_roles.id = audit_role_assignments.role_id WHERE audit_role_assignments.user_id = audit_events.actor_id AND audit_roles.is_active = 1 AND (audit_role_assignments.starts_at IS NULL OR audit_role_assignments.starts_at <= audit_events.created_at) AND (audit_role_assignments.ends_at IS NULL OR audit_role_assignments.ends_at > audit_events.created_at)) AS actor_roles');

        return response()->json($q->orderByDesc('audit_events.created_at')->paginate(50));
    }

    public function routingRules(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = DB::table('business_settings')->where('scope_type', 'specialist_routing')->whereNull('scope_id')
            ->where('setting_key', 'routing_rules')
            ->where(fn (Builder $q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))
            ->orderByDesc('version')->first();
        $rules = $record ? json_decode($record->setting_value, true) : null;
        if (! is_array($rules)) {
            $tiers = DB::table('service_tiers')->where('is_enabled', true)->orderBy('id')->pluck('id');
            $rules = [
                'initial_tier_id' => $tiers->first() === null ? null : (int) $tiers->first(),
                'critical_tier_id' => $tiers->last() === null ? null : (int) $tiers->last(),
                'max_acceptance_minutes' => 5,
                'fallback_action' => 'escalate_to_coordinator',
            ];
        }

        return response()->json(['data' => $rules, 'version' => $record ? (int) $record->version : 0]);
    }

    public function saveRoutingRules(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $values = $request->validate([
            'initial_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
            'critical_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
            'max_acceptance_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'fallback_action' => ['required', 'string', 'min:2', 'max:120'],
        ]);
        if (! DB::table('service_tiers')->where('id', $values['initial_tier_id'])->where('is_enabled', true)->exists()
            || ! DB::table('service_tiers')->where('id', $values['critical_tier_id'])->where('is_enabled', true)->exists()) {
            return response()->json(['message' => 'Both routing tiers must be enabled.'], 422);
        }
        $now = now();
        $data = [
            'initial_tier_id' => (int) $values['initial_tier_id'],
            'critical_tier_id' => (int) $values['critical_tier_id'],
            'max_acceptance_minutes' => (int) $values['max_acceptance_minutes'],
            'fallback_action' => trim($values['fallback_action']),
        ];
        $id = DB::transaction(function () use ($adminId, $data, $now): int {
            $current = DB::table('business_settings')->where('scope_type', 'specialist_routing')->whereNull('scope_id')
                ->where('setting_key', 'routing_rules')->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
                ->orderByDesc('version')->lockForUpdate()->first();
            if ($current) {
                DB::table('business_settings')->where('id', $current->id)->update(['effective_to' => $now, 'updated_at' => $now]);
            }

            return DB::table('business_settings')->insertGetId([
                'scope_type' => 'specialist_routing', 'scope_id' => null, 'setting_key' => 'routing_rules',
                'setting_value' => json_encode($data, JSON_THROW_ON_ERROR), 'version' => ((int) ($current->version ?? 0)) + 1,
                'effective_from' => $now, 'effective_to' => null, 'changed_by' => $adminId,
                'reason' => 'Updated Specialist Network routing rules', 'created_at' => $now, 'updated_at' => $now,
            ]);
        });
        $this->audit($adminId, 'admin.specialist_routing_rules_updated', 'business_setting', (string) $id, $data, $request);

        return response()->json(['data' => $data, 'version' => DB::table('business_settings')->where('id', $id)->value('version')]);
    }

    public function settings(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $f = $request->validate(['scope_type' => ['sometimes', 'string', 'max:40'], 'scope_id' => ['sometimes', 'integer'], 'setting_key' => ['sometimes', 'string', 'max:120']]);

        return response()->json(DB::table('business_settings')->when(isset($f['scope_type']), fn (Builder $q) => $q->where('scope_type', $f['scope_type']))->when(isset($f['scope_id']), fn (Builder $q) => $q->where('scope_id', $f['scope_id']))->when(isset($f['setting_key']), fn (Builder $q) => $q->where('setting_key', $f['setting_key']))->orderBy('scope_type')->orderBy('scope_id')->orderBy('setting_key')->paginate(50));
    }

    public function saveSetting(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $v = $request->validate(['scope_type' => ['required', 'string', 'max:40'], 'scope_id' => ['nullable', 'integer'], 'setting_key' => ['required', 'string', 'max:120'], 'setting_value' => ['required'], 'effective_from' => ['nullable', 'date'], 'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'], 'reason' => ['required', 'string', 'max:500']]);
        $value = json_encode($v['setting_value'], JSON_THROW_ON_ERROR);
        $id = DB::transaction(function () use ($v, $adminId, $value): int {
            $currentQuery = DB::table('business_settings')->where('scope_type', $v['scope_type'])->where('setting_key', $v['setting_key']);
            if (isset($v['scope_id'])) {
                $currentQuery->where('scope_id', $v['scope_id']);
            } else {
                $currentQuery->whereNull('scope_id');
            }
            $current = $currentQuery->where(fn (Builder $query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now()))->orderByDesc('version')->lockForUpdate()->first();
            $now = now();
            if ($current) {
                DB::table('business_settings')->where('id', $current->id)->update(['effective_to' => $v['effective_from'] ?? $now, 'updated_at' => $now]);
            }

            return DB::table('business_settings')->insertGetId(['scope_type' => $v['scope_type'], 'scope_id' => $v['scope_id'] ?? null, 'setting_key' => $v['setting_key'], 'setting_value' => $value, 'version' => ((int) ($current->version ?? 0)) + 1, 'effective_from' => $v['effective_from'] ?? $now, 'effective_to' => $v['effective_to'] ?? null, 'changed_by' => $adminId, 'reason' => $v['reason'], 'created_at' => $now, 'updated_at' => $now]);
        });
        $this->audit($adminId, 'admin.setting_created', 'business_setting', (string) $id, ['scope_type' => $v['scope_type'], 'setting_key' => $v['setting_key']], $request);

        return response()->json(['data' => DB::table('business_settings')->where('id', $id)->first()], 201);
    }

    public function integrations(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $page = DB::table('integration_configs')->orderBy('provider_code')->orderBy('environment')->paginate(30);

        return response()->json($page->through(function (object $c): array {
            $c->secret_configured = (bool) $c->secret_reference;
            unset($c->secret_reference);
            $c->latest_test = DB::table('integration_test_results')->where('integration_config_id', $c->id)->orderByDesc('tested_at')->first(['state', 'message', 'tested_at']);

            return (array) $c;
        }));
    }

    public function saveIntegration(Request $request, ?int $integration = null): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $required = $request->isMethod('post') ? 'required' : 'sometimes|required';
        $v = $request->validate(['provider_code' => [$required, 'string', 'max:60'], 'environment' => [$required, 'string', 'max:20'], 'capabilities' => ['sometimes', 'nullable', 'array'], 'endpoint_url' => ['sometimes', 'nullable', 'url', 'max:500'], 'secret_reference' => ['sometimes', 'nullable', 'string', 'max:255'], 'timeout_seconds' => ['sometimes', 'integer', 'min:1', 'max:600'], 'retry_policy' => ['sometimes', 'nullable', 'array'], 'is_enabled' => ['sometimes', 'boolean']]);
        $providerCode = $v['provider_code'] ?? DB::table('integration_configs')->where('id', $integration)->value('provider_code');
        $environment = $v['environment'] ?? DB::table('integration_configs')->where('id', $integration)->value('environment');
        $duplicate = DB::table('integration_configs')->where('provider_code', $providerCode)->where('environment', $environment)->when($integration !== null, fn (Builder $query) => $query->where('id', '<>', $integration))->exists();
        if ($duplicate) {
            return response()->json(['message' => 'An integration already exists for this provider and environment.'], 422);
        }
        $now = now();
        $values = ['updated_by' => $adminId, 'updated_at' => $now];
        foreach (['provider_code', 'environment', 'endpoint_url', 'timeout_seconds', 'is_enabled', 'secret_reference'] as $field) {
            if (array_key_exists($field, $v)) {
                $values[$field] = $v[$field];
            }
        }
        if (array_key_exists('capabilities', $v)) {
            $values['capabilities'] = $v['capabilities'] === null ? null : json_encode($v['capabilities'], JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('retry_policy', $v)) {
            $values['retry_policy'] = $v['retry_policy'] === null ? null : json_encode($v['retry_policy'], JSON_THROW_ON_ERROR);
        }
        if ($integration === null) {
            $values += ['timeout_seconds' => 20, 'is_enabled' => false, 'created_at' => $now];
            $integration = DB::table('integration_configs')->insertGetId($values);
        } else {
            $updated = DB::table('integration_configs')->where('id', $integration)->update($values);
            if ($updated === 0 && ! DB::table('integration_configs')->where('id', $integration)->exists()) {
                return response()->json(['message' => 'Integration configuration not found.'], 404);
            }
        }
        $auditConfig = DB::table('integration_configs')->where('id', $integration)->first(['provider_code', 'environment']);
        $this->audit($adminId, 'admin.integration_config_updated', 'integration_config', (string) $integration, ['provider_code' => $auditConfig->provider_code, 'environment' => $auditConfig->environment], $request);
        $config = DB::table('integration_configs')->where('id', $integration)->first();
        $config->secret_configured = (bool) $config->secret_reference;
        unset($config->secret_reference);

        return response()->json(['data' => $config], $request->isMethod('post') ? 201 : 200);
    }

    public function testIntegration(Request $request, int $integration): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $c = DB::table('integration_configs')->where('id', $integration)->first();
        if (! $c) {
            return response()->json(['message' => 'Integration configuration not found.'], 404);
        }
        $missing = [];
        if (! $c->endpoint_url) {
            $missing[] = 'endpoint_url';
        } if (! $c->secret_reference) {
            $missing[] = 'secret_reference';
        }
        $state = $missing === [] ? 'configured' : 'failed';
        $message = $missing === [] ? 'Configuration fields are present. No external provider connection was attempted.' : 'Missing configuration: '.implode(', ', $missing).'.';
        $id = DB::table('integration_test_results')->insertGetId(['integration_config_id' => $integration, 'state' => $state, 'message' => $message, 'tested_by' => $adminId, 'tested_at' => now()]);
        $this->audit($adminId, 'admin.integration_config_checked', 'integration_config', (string) $integration, ['state' => $state], $request);

        return response()->json(['data' => DB::table('integration_test_results')->where('id', $id)->first()]);
    }

    private function userData(object $user): array
    {
        $id = (int) $user->id;
        $timeline = $this->userTimeline($id, (string) $user->status);
        $lastActiveAt = DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $id)->max('last_used_at');
        $scope = DB::table('role_assignments')->where('user_id', $id)->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->orderByDesc('id')->first(['scope_type', 'scope_id']);
        $scopeName = $scope?->scope_type === 'region' && $scope->scope_id !== null
            ? DB::table('regions')->where('id', $scope->scope_id)->value('name')
            : $scope?->scope_type;

        return ['id' => $id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'status' => $user->status, 'mfa_required' => (bool) ($user->mfa_required ?? false), 'scope_type' => $scope?->scope_type, 'scope_id' => $scope?->scope_id === null ? null : (int) $scope->scope_id, 'scope_name' => $scopeName, 'last_active_at' => $lastActiveAt, 'preferred_locale_id' => $user->preferred_locale_id ?? null, 'created_at' => $user->created_at, 'roles' => DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')->where('role_assignments.user_id', $id)->where(fn (Builder $q) => $q->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))->where(fn (Builder $q) => $q->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))->orderBy('roles.name')->get(['roles.id', 'roles.code', 'roles.name', 'role_assignments.scope_type', 'role_assignments.scope_id']), 'timeline' => $timeline];
    }

    /** @return list<array{step: string, label: string, status: string, completed_at: ?string, details: ?array}> */
    private function userTimeline(int $userId, string $status): array
    {
        if (! $this->isStaffUser($userId)) {
            return [];
        }
        $this->initializeUserTimeline($userId);
        if ($status === 'active') {
            $access = DB::table('user_onboarding_steps')->where('user_id', $userId)->where('step_key', 'platform_access')->first();
            if ($access && $access->status !== 'done') {
                $this->completeUserTimelineStep($userId, 'platform_access', ['source' => 'Account was already active when timeline tracking was added.']);
            }
        }
        $labels = [
            'invitation_sent' => 'Admin created user and sent invitation',
            'password_changed' => 'User set password from email',
            'mfa_enabled' => 'User enabled MFA',
            'admin_approved' => 'Admin approved user details',
            'user_verified' => 'User verified',
            'platform_access' => 'User can access the platform',
        ];

        return DB::table('user_onboarding_steps')->where('user_id', $userId)->orderBy('id')->get()->map(fn (object $step): array => [
            'step' => $step->step_key,
            'label' => $labels[$step->step_key] ?? $step->step_key,
            'status' => $step->status,
            'completed_at' => $step->completed_at,
            'details' => $step->details === null ? null : json_decode($step->details, true),
        ])->all();
    }

    private function initializeUserTimeline(int $userId): void
    {
        if (! $this->isStaffUser($userId)) {
            return;
        }
        $now = now();
        $requiresMfa = (bool) DB::table('users')->where('id', $userId)->value('mfa_required');
        foreach (['invitation_sent', 'password_changed', 'mfa_enabled', 'admin_approved', 'user_verified', 'platform_access'] as $step) {
            DB::table('user_onboarding_steps')->insertOrIgnore([
                'user_id' => $userId,
                'step_key' => $step,
                'status' => $step === 'mfa_enabled' && ! $requiresMfa ? 'not_required' : 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if (! $requiresMfa) {
            DB::table('user_onboarding_steps')->where('user_id', $userId)->where('step_key', 'mfa_enabled')->where('status', 'pending')->update([
                'status' => 'not_required',
                'updated_at' => $now,
            ]);
        }
    }

    /** @param array<string, mixed> $details */
    private function completeUserTimelineStep(int $userId, string $step, array $details = []): void
    {
        $this->initializeUserTimeline($userId);
        $record = DB::table('user_onboarding_steps')->where('user_id', $userId)->where('step_key', $step)->first();
        if (! $record || $record->status === 'done') {
            return;
        }
        DB::table('user_onboarding_steps')->where('id', $record->id)->update([
            'status' => 'done',
            'completed_at' => now(),
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
    }

    private function isStaffUser(int $userId): bool
    {
        return DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->where('roles.is_active', true)
            ->whereNotIn('roles.code', ['patient', 'cardiologist'])
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->exists();
    }

    private function redactMailFailure(string $message, string $recipient): string
    {
        $sensitiveValues = array_filter([
            $recipient,
            (string) config('mail.mailers.smtp.username'),
            (string) config('mail.mailers.smtp.password'),
        ]);

        return Str::replace($sensitiveValues, '[redacted]', $message);
    }

    /** @param array<string, mixed> $details */
    private function audit(int $actorId, string $action, string $type, string $resourceId, array $details, Request $request): void
    {
        DB::table('audit_events')->insert(['actor_id' => $actorId, 'action' => $action, 'resource_type' => $type, 'resource_id' => $resourceId, 'ip_address' => $request->ip(), 'trace_id' => $request->header('X-Trace-Id'), 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 2)->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
    }

    private function isAdministrator(int $userId): bool
    {
        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->whereIn('roles.code', ['admin', 'super_admin'])
            ->where('roles.is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->exists();
    }
}
