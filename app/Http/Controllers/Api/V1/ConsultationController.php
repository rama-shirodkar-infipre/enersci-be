<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use App\Services\PlatformConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ConsultationController extends Controller
{
    /** Create an idempotent patient consultation request. */
    public function store(Request $request, PlatformConfigurationService $configuration): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $input = $request->all();
        $input['idempotency_key'] = $request->header('Idempotency-Key');

        $validated = Validator::make($input, [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'service_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
            'service_mode_id' => ['required', 'integer', 'exists:service_modes,id'],
            'slot_hold_id' => ['required', 'integer', 'exists:slot_holds,id'],
            'patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'locale_id' => ['nullable', 'integer', 'exists:locales,id'],
            'starts_at' => ['prohibited'],
            'timezone' => ['prohibited'],
            'ecg_recording_ids' => ['sometimes', 'array', 'max:5'],
            'ecg_recording_ids.*' => ['integer', 'distinct'],
        ])->validate();

        $subjectPatientId = (int) ($validated['patient_id'] ?? $user->id);
        if ($subjectPatientId !== (int) $user->id && ! DB::table('patient_relationships')
            ->where('patient_id', $user->id)
            ->where('related_patient_id', $subjectPatientId)
            ->where('is_active', true)
            ->exists()) {
            return response()->json(['message' => 'You can only request a consultation for yourself or an active linked family member.'], 403);
        }

        $recordingIds = collect($validated['ecg_recording_ids'] ?? [])
            ->map(fn (int|string $recordingId): int => (int) $recordingId)
            ->sort()
            ->values()
            ->all();
        $result = DB::transaction(function () use ($validated, $recordingIds, $user, $subjectPatientId, $configuration): array|JsonResponse {
            $profile = DB::table('patient_profiles')
                ->where('user_id', $subjectPatientId)
                ->lockForUpdate()
                ->first();

            if (! $profile) {
                return response()->json([
                    'message' => 'Complete your patient profile before requesting a consultation.',
                ], 409);
            }

            $existing = DB::table('consultations')
                ->where('patient_id', $subjectPatientId)
                ->where(function ($query) use ($user): void {
                    $query->where('created_by', $user->id)
                        ->orWhere(function ($selfQuery) use ($user): void {
                            $selfQuery->whereNull('created_by')->where('patient_id', $user->id);
                        });
                })
                ->where('idempotency_key', $validated['idempotency_key'])
                ->first();

            if ($existing) {
                $existingHold = DB::table('slot_holds')->where('consultation_id', $existing->id)->first();
                $existingRecordingIds = DB::table('consultation_ecg_recordings')
                    ->where('consultation_id', $existing->id)
                    ->orderBy('recording_id')
                    ->pluck('recording_id')
                    ->map(fn (int|string $recordingId): int => (int) $recordingId)
                    ->all();

                if (! $existingHold || (int) $existingHold->id !== (int) $validated['slot_hold_id']
                    || ! $this->matchesRequest($existing, $validated, $recordingIds, $existingHold->starts_at, $existingHold->timezone, $existingRecordingIds, $existingHold->booking_type ?? 'scheduled')) {
                    return response()->json([
                        'message' => 'This idempotency key was already used for a different consultation request.',
                    ], 409);
                }

                return [
                    'consultation' => $existing,
                    'recording_ids' => $existingRecordingIds,
                ];
            }

            $slotHold = DB::table('slot_holds')->where('id', $validated['slot_hold_id'])->lockForUpdate()->first();
            if (! $slotHold || (int) $slotHold->patient_id !== $subjectPatientId
                || ((int) ($slotHold->created_by ?? $slotHold->patient_id) !== (int) $user->id)
                || (int) $slotHold->service_tier_id !== (int) $validated['service_tier_id']
                || $slotHold->state !== 'held'
                || Carbon::parse($slotHold->expires_at)->lessThanOrEqualTo(now())
                || Carbon::parse($slotHold->starts_at, 'UTC')->lessThanOrEqualTo(now())) {
                return response()->json(['message' => 'Choose an active slot hold that belongs to you and matches this service tier.'], 409);
            }

            $clinicianRegionId = DB::table('clinician_profiles')->where('user_id', $slotHold->clinician_id)->value('region_id');
            if (! $configuration->enabledForRegion($clinicianRegionId === null ? null : (int) $clinicianRegionId)) {
                return response()->json(['message' => 'Consultation service is unavailable in this region.'], 409);
            }

            $doctorHasTierSpecialty = DB::table('service_tier_specialties')
                ->join('clinician_specialties', 'clinician_specialties.specialty_id', '=', 'service_tier_specialties.specialty_id')
                ->where('service_tier_specialties.service_tier_id', $slotHold->service_tier_id)
                ->where('clinician_specialties.clinician_id', $slotHold->clinician_id)
                ->exists();
            $doctorStillEligible = DB::table('clinician_profiles')
                ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
                ->join('role_assignments', 'role_assignments.user_id', '=', 'users.id')
                ->join('clinician_service_tiers', 'clinician_service_tiers.clinician_id', '=', 'users.id')
                ->where('users.id', $slotHold->clinician_id)
                ->where('users.status', 'active')
                ->where('clinician_profiles.verification_status', 'verified')
                ->where('role_assignments.role_id', 4)
                ->where('clinician_service_tiers.service_tier_id', $slotHold->service_tier_id)
                ->where('clinician_service_tiers.is_active', true)
                ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
                ->where(fn ($query) => $query->whereNull('clinician_service_tiers.eligible_from')->orWhere('clinician_service_tiers.eligible_from', '<=', now()->toDateString()))
                ->where(fn ($query) => $query->whereNull('clinician_service_tiers.eligible_to')->orWhere('clinician_service_tiers.eligible_to', '>=', now()->toDateString()))
                ->exists();
            if (! $doctorHasTierSpecialty || ! $doctorStillEligible) {
                return response()->json(['message' => 'The held doctor no longer matches this service tier specialty.'], 409);
            }

            if (! DB::table('service_tiers')->where('id', $validated['service_tier_id'])->where('is_enabled', true)->exists()) {
                return response()->json([
                    'message' => 'Choose an enabled service tier.',
                    'errors' => ['service_tier_id' => ['Choose an enabled service tier.']],
                ], 422);
            }

            if (! DB::table('service_modes')->where('id', $validated['service_mode_id'])->where('is_active', true)->exists()) {
                return response()->json([
                    'message' => 'Choose an active service mode.',
                    'errors' => ['service_mode_id' => ['Choose an active service mode.']],
                ], 422);
            }

            if (isset($validated['locale_id'])
                && ! DB::table('locales')->where('id', $validated['locale_id'])->where('is_active', true)->exists()) {
                return response()->json([
                    'message' => 'Choose an active locale.',
                    'errors' => ['locale_id' => ['Choose an active locale.']],
                ], 422);
            }

            if ($recordingIds !== []) {
                if (! $configuration->hasEcgUploadConsent((int) $user->id, $subjectPatientId)) {
                    return response()->json([
                        'message' => 'Accept the current ECG data processing policy before attaching ECG records.',
                        'required_policy_type' => 'ecg_data_processing',
                    ], 409);
                }
                $availableRecordingCount = DB::table('ecg_recordings')
                    ->where('patient_id', $subjectPatientId)
                    ->when($subjectPatientId !== (int) $user->id, fn ($query) => $query->where('uploaded_by', $user->id))
                    ->whereIn('id', $recordingIds)
                    ->where('state', 'available')
                    ->count();

                if ($availableRecordingCount !== count($recordingIds)) {
                    return response()->json([
                        'message' => 'Choose only available ECG recordings you can attach for the selected patient.',
                        'errors' => ['ecg_recording_ids' => ['One or more recordings are unavailable.']],
                    ], 422);
                }
            }

            $now = now();
            $consultationId = DB::table('consultations')->insertGetId([
                'patient_id' => $subjectPatientId,
                'created_by' => $user->id,
                'clinician_id' => $slotHold->clinician_id,
                'service_tier_id' => $validated['service_tier_id'],
                'service_mode_id' => $validated['service_mode_id'],
                'booking_type' => $slotHold->booking_type ?? 'scheduled',
                'state' => 'requested',
                'reason' => $validated['reason'] ?? null,
                'locale_id' => $validated['locale_id'] ?? null,
                'requested_at' => $now,
                'starts_at' => $slotHold->starts_at,
                'ends_at' => $slotHold->ends_at,
                'timezone' => $slotHold->timezone,
                'idempotency_key' => $validated['idempotency_key'],
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('slot_holds')->where('id', $slotHold->id)->update([
                'state' => 'booked',
                'consultation_id' => $consultationId,
                'updated_at' => $now,
            ]);

            foreach ($recordingIds as $recordingId) {
                DB::table('consultation_ecg_recordings')->insert([
                    'consultation_id' => $consultationId,
                    'recording_id' => $recordingId,
                    'attached_by' => $user->id,
                    'created_at' => $now,
                ]);
            }

            DB::table('consultation_events')->insert([
                'consultation_id' => $consultationId,
                'event_type' => 'consultation.requested',
                'from_state' => null,
                'to_state' => 'requested',
                'actor_id' => $user->id,
                'version' => 1,
                'created_at' => $now,
            ]);

            DB::table('outbox_messages')->insert([
                'event_type' => 'consultation.requested',
                'resource_type' => 'consultation',
                'resource_id' => (string) $consultationId,
                'payload' => json_encode([
                    'consultation_id' => $consultationId,
                    'patient_id' => $subjectPatientId,
                    'created_by' => $user->id,
                ], JSON_THROW_ON_ERROR),
                'available_at' => $now,
                'created_at' => $now,
            ]);

            return [
                'consultation' => DB::table('consultations')->where('id', $consultationId)->first(),
                'recording_ids' => $recordingIds,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $eventKey = 'consultation:'.$result['consultation']->id.':requested';
        app(NotificationService::class)->notifyAdmins(
            'consultation.requested', $eventKey, ['consultation_id' => $result['consultation']->id],
        );
        if ($result['consultation']->clinician_id !== null) {
            app(NotificationService::class)->notify(
                'consultation.requested', [(int) $result['consultation']->clinician_id], $eventKey,
                ['consultation_id' => $result['consultation']->id],
            );
        }

        return response()->json([
            'data' => $this->consultationData($result['consultation'], $result['recording_ids']),
        ], 201);
    }

    /** List the signed-in patient's consultations. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $filters = $request->validate([
            'status' => ['sometimes', 'in:active,completed'],
        ]);

        $query = DB::table('consultations')
            ->join('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
            ->join('service_modes', 'service_modes.id', '=', 'consultations.service_mode_id')
            ->leftJoin('locales', 'locales.id', '=', 'consultations.locale_id')
            ->leftJoin('users as consultation_patients', 'consultation_patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as consultation_creators', 'consultation_creators.id', '=', 'consultations.created_by')
            ->leftJoin('users as consultation_clinicians', 'consultation_clinicians.id', '=', 'consultations.clinician_id')
            ->leftJoin('patient_relationships', function ($join): void {
                $join->on('patient_relationships.patient_id', '=', 'consultations.created_by')
                    ->on('patient_relationships.related_patient_id', '=', 'consultations.patient_id')
                    ->where('patient_relationships.is_active', true);
            })
            ->leftJoin('relationship_types', 'relationship_types.id', '=', 'patient_relationships.relationship_type_id')
            ->where(fn ($query) => $query->where('consultations.patient_id', $user->id)
                ->orWhere('consultations.created_by', $user->id))
            ->select(
                'consultations.id',
                'consultations.patient_id',
                'consultations.created_by',
                'consultation_patients.name as patient_name',
                'consultation_patients.email as patient_email',
                'consultation_patients.phone as patient_phone',
                'consultation_creators.name as creator_name',
                'consultation_clinicians.name as clinician_name',
                'relationship_types.id as relationship_type_id',
                'relationship_types.code as relationship_code',
                'relationship_types.name as relationship_name',
                'consultations.state',
                'consultations.version',
                'consultations.service_tier_id',
                'service_tiers.code as service_tier_code',
                'service_tiers.name as service_tier_name',
                'consultations.service_mode_id',
                'service_modes.code as service_mode_code',
                'service_modes.name as service_mode_name',
                'consultations.clinician_id',
                'consultations.reason',
                'consultations.locale_id',
                'locales.code as locale_code',
                'locales.name as locale_name',
                'consultations.requested_at',
                'consultations.starts_at',
                'consultations.ends_at',
                'consultations.timezone',
                'consultations.created_at',
                'consultations.updated_at',
            )
            ->orderByDesc('consultations.requested_at')
            ->orderByDesc('consultations.id');

        if (($filters['status'] ?? null) === 'active') {
            $query->whereNotIn('consultations.state', [
                'completed', 'report_released', 'cancelled', 'declined', 'timed_out', 'no_show', 'expired',
            ]);
        } elseif (($filters['status'] ?? null) === 'completed') {
            $query->whereIn('consultations.state', ['completed', 'report_due', 'report_released']);
        }

        return response()->json(
            $query->paginate(20)->through(
                fn (object $consultation): array => $this->consultationListData($consultation),
            ),
        );
    }

    /** List all consultations for the admin directory, with optional patient and state filters. */
    public function adminRequests(Request $request): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'],
            'status' => ['sometimes', 'string', 'max:40'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        $requests = DB::table('consultations')
            ->join('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
            ->join('service_modes', 'service_modes.id', '=', 'consultations.service_mode_id')
            ->leftJoin('locales', 'locales.id', '=', 'consultations.locale_id')
            ->join('users as patients', 'patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
            ->when(isset($filters['patient_id']), fn ($query) => $query->where('consultations.patient_id', $filters['patient_id']))
            ->when(isset($filters['status']), fn ($query) => $query->where('consultations.state', $filters['status']))
            ->when(isset($filters['from']), fn ($query) => $query->where('consultations.requested_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($query) => $query->where('consultations.requested_at', '<=', $filters['to']))
            ->select(
                'consultations.id',
                'consultations.patient_id',
                'patients.name as patient_name',
                'patients.email as patient_email',
                'patients.phone as patient_phone',
                'consultations.clinician_id',
                'clinicians.name as clinician_name',
                'consultations.state',
                'consultations.version',
                'consultations.service_tier_id',
                'service_tiers.code as service_tier_code',
                'service_tiers.name as service_tier_name',
                'consultations.service_mode_id',
                'service_modes.code as service_mode_code',
                'service_modes.name as service_mode_name',
                'consultations.locale_id',
                'locales.code as locale_code',
                'locales.name as locale_name',
                'consultations.reason',
                'consultations.requested_at',
                'consultations.starts_at',
                'consultations.ends_at',
                'consultations.timezone',
                'consultations.created_at',
                'consultations.updated_at',
            )
            ->orderByDesc('consultations.requested_at')
            ->orderBy('consultations.id')
            ->paginate(20);

        return response()->json($requests);
    }

    /** List consultation requests assigned to the signed-in cardiologist. */
    public function clinicianRequests(Request $request): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId)) {
            return response()->json(['message' => 'This account does not have the Cardiologist role.'], 403);
        }

        if (! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified clinician profile is required.'], 403);
        }

        $requests = DB::table('consultations')
            ->join('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
            ->join('service_modes', 'service_modes.id', '=', 'consultations.service_mode_id')
            ->leftJoin('locales', 'locales.id', '=', 'consultations.locale_id')
            ->leftJoin('users as consultation_patients', 'consultation_patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as consultation_creators', 'consultation_creators.id', '=', 'consultations.created_by')
            ->leftJoin('users as consultation_clinicians', 'consultation_clinicians.id', '=', 'consultations.clinician_id')
            ->leftJoin('patient_relationships', function ($join): void {
                $join->on('patient_relationships.patient_id', '=', 'consultations.created_by')
                    ->on('patient_relationships.related_patient_id', '=', 'consultations.patient_id')
                    ->where('patient_relationships.is_active', true);
            })
            ->leftJoin('relationship_types', 'relationship_types.id', '=', 'patient_relationships.relationship_type_id')
            ->join('consultation_assignments', 'consultation_assignments.consultation_id', '=', 'consultations.id')
            ->where('consultations.clinician_id', $clinicianId)
            ->where('consultations.state', 'assigned')
            ->where('consultation_assignments.clinician_id', $clinicianId)
            ->where('consultation_assignments.state', 'assigned')
            ->whereNull('consultation_assignments.ended_at')
            ->select(
                'consultations.id',
                'consultations.patient_id',
                'consultations.created_by',
                'consultation_patients.name as patient_name',
                'consultation_patients.email as patient_email',
                'consultation_patients.phone as patient_phone',
                'consultation_creators.name as creator_name',
                'consultation_clinicians.name as clinician_name',
                'relationship_types.id as relationship_type_id',
                'relationship_types.code as relationship_code',
                'relationship_types.name as relationship_name',
                'consultations.clinician_id',
                'consultations.state',
                'consultations.version',
                'consultations.service_tier_id',
                'service_tiers.code as service_tier_code',
                'service_tiers.name as service_tier_name',
                'consultations.service_mode_id',
                'service_modes.code as service_mode_code',
                'service_modes.name as service_mode_name',
                'consultations.locale_id',
                'locales.code as locale_code',
                'locales.name as locale_name',
                'consultations.reason',
                'consultations.requested_at',
                'consultations.starts_at',
                'consultations.ends_at',
                'consultations.timezone',
                'consultations.created_at',
                'consultations.updated_at',
            )
            ->orderBy('consultations.requested_at')
            ->orderBy('consultations.id')
            ->paginate(20);

        return response()->json(
            $requests->through(
                fn (object $consultation): array => $this->consultationListData($consultation),
            ),
        );
    }

    /** List every consultation assigned to the signed-in verified clinician. */
    public function clinicianConsultations(Request $request): JsonResponse
    {
        $clinicianId = $request->user()->id;
        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified clinician profile is required.'], 403);
        }

        $filters = $request->validate([
            'state' => ['sometimes', 'string', 'max:40'],
            'status' => ['sometimes', 'string', 'max:40'],
        ]);
        $state = $filters['state'] ?? $filters['status'] ?? null;
        $query = DB::table('consultations')
            ->join('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
            ->join('service_modes', 'service_modes.id', '=', 'consultations.service_mode_id')
            ->leftJoin('locales', 'locales.id', '=', 'consultations.locale_id')
            ->leftJoin('users as consultation_patients', 'consultation_patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as consultation_creators', 'consultation_creators.id', '=', 'consultations.created_by')
            ->leftJoin('users as consultation_clinicians', 'consultation_clinicians.id', '=', 'consultations.clinician_id')
            ->leftJoin('patient_relationships', function ($join): void {
                $join->on('patient_relationships.patient_id', '=', 'consultations.created_by')
                    ->on('patient_relationships.related_patient_id', '=', 'consultations.patient_id')
                    ->where('patient_relationships.is_active', true);
            })
            ->leftJoin('relationship_types', 'relationship_types.id', '=', 'patient_relationships.relationship_type_id')
            ->where('consultations.clinician_id', $clinicianId)
            ->select(
                'consultations.id', 'consultations.patient_id', 'consultations.created_by',
                'consultation_patients.name as patient_name', 'consultation_patients.email as patient_email',
                'consultation_patients.phone as patient_phone', 'consultation_creators.name as creator_name',
                'consultation_clinicians.name as clinician_name', 'relationship_types.id as relationship_type_id',
                'relationship_types.code as relationship_code', 'relationship_types.name as relationship_name',
                'consultations.clinician_id', 'consultations.state', 'consultations.version',
                'consultations.service_tier_id', 'service_tiers.code as service_tier_code',
                'service_tiers.name as service_tier_name', 'consultations.service_mode_id',
                'service_modes.code as service_mode_code', 'service_modes.name as service_mode_name',
                'consultations.locale_id', 'locales.code as locale_code', 'locales.name as locale_name',
                'consultations.reason', 'consultations.requested_at', 'consultations.starts_at',
                'consultations.ends_at', 'consultations.timezone', 'consultations.created_at', 'consultations.updated_at',
            )
            ->orderByDesc('consultations.requested_at');
        if ($state !== null) {
            $query->where('consultations.state', $state);
        }

        return response()->json($query->paginate(20)->through(
            fn (object $consultation): array => $this->consultationListData($consultation),
        ));
    }

    /** Assign a pending consultation to a verified and eligible cardiologist. */
    public function assign(Request $request, int $consultation): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'clinician_id' => ['required', 'integer', 'exists:clinician_profiles,user_id'],
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $result = DB::transaction(function () use ($consultation, $validated, $request): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'requested') {
                return response()->json(['message' => 'Only requested consultations can be assigned.'], 409);
            }

            $clinicianId = (int) $validated['clinician_id'];
            if ($record->clinician_id !== null && (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'A doctor selected for a booked slot must remain assigned to that consultation.'], 422);
            }
            if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
                return response()->json(['message' => 'Choose an active cardiologist with a verified profile.'], 422);
            }

            $isEligibleForTier = DB::table('clinician_service_tiers')
                ->where('clinician_id', $clinicianId)
                ->where('service_tier_id', $record->service_tier_id)
                ->where('is_active', true)
                ->where(function ($query): void {
                    $query->whereNull('eligible_from')->orWhere('eligible_from', '<=', now()->toDateString());
                })
                ->where(function ($query): void {
                    $query->whereNull('eligible_to')->orWhere('eligible_to', '>=', now()->toDateString());
                })
                ->exists();

            if (! $isEligibleForTier) {
                return response()->json(['message' => 'This cardiologist is not eligible for the selected service tier.'], 422);
            }

            $hasTierSpecialty = DB::table('service_tier_specialties')
                ->join('clinician_specialties', 'clinician_specialties.specialty_id', '=', 'service_tier_specialties.specialty_id')
                ->where('service_tier_specialties.service_tier_id', $record->service_tier_id)
                ->where('clinician_specialties.clinician_id', $clinicianId)
                ->exists();
            if (! $hasTierSpecialty) {
                return response()->json(['message' => 'This cardiologist does not have a specialty required by the service tier.'], 422);
            }

            $now = now();
            $nextVersion = (int) $record->version + 1;

            DB::table('consultations')->where('id', $record->id)->update([
                'clinician_id' => $clinicianId,
                'state' => 'assigned',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            DB::table('consultation_assignments')->insert([
                'consultation_id' => $record->id,
                'clinician_id' => $clinicianId,
                'assigned_by' => $request->user()->id,
                'state' => 'assigned',
                'reason' => $validated['reason'] ?? null,
                'assigned_at' => $now,
                'created_at' => $now,
            ]);

            $this->recordTransition($record->id, 'consultation.assigned', $record->state, 'assigned', $request->user()->id, $validated['reason'] ?? null, $nextVersion);

            return ['consultation' => DB::table('consultations')->where('id', $record->id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        app(NotificationService::class)->notify(
            'consultation.assigned', [(int) $validated['clinician_id']],
            'consultation:'.$consultation.':assigned:v'.$result['consultation']->version,
            ['consultation_id' => $consultation],
        );

        return response()->json(['data' => $result['consultation']]);
    }

    /** Accept an assigned request as the assigned cardiologist. */
    public function accept(Request $request, int $consultation, PlatformConfigurationService $configuration): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId)) {
            return response()->json(['message' => 'This account does not have the Cardiologist role.'], 403);
        }

        if (! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified clinician profile is required.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($consultation, $validated, $clinicianId, $configuration): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'assigned') {
                return response()->json(['message' => 'Only assigned consultations can be accepted.'], 409);
            }

            $now = now();
            $assignment = DB::table('consultation_assignments')
                ->where('consultation_id', $record->id)
                ->where('clinician_id', $clinicianId)
                ->where('state', 'assigned')
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->first();
            $timeoutMinutes = $configuration->ruleMinutes('assignment_timeout', 1440);
            $assignmentDeadline = $assignment === null
                ? null
                : ($record->booking_type === 'scheduled' && $record->starts_at !== null
                    // Scheduled bookings stay acceptable up to the scheduled start time (stored in UTC),
                    // even if an admin-saved assignment_timeout rule is only a few minutes.
                    ? \Illuminate\Support\Carbon::parse($record->starts_at, 'UTC')
                    : \Illuminate\Support\Carbon::parse($assignment->assigned_at)->addMinutes($timeoutMinutes));
            if ($assignmentDeadline !== null && $now->greaterThanOrEqualTo($assignmentDeadline)) {
                $nextVersion = (int) $record->version + 1;
                DB::table('consultation_assignments')->where('id', $assignment->id)->update([
                    'state' => 'timed_out',
                    'ended_at' => $now,
                ]);
                DB::table('consultations')->where('id', $record->id)->update([
                    'state' => 'timed_out',
                    'version' => $nextVersion,
                    'updated_at' => $now,
                ]);
                $this->recordTransition($record->id, 'consultation.assignment_timed_out', $record->state, 'timed_out', $clinicianId, 'The administrator-defined response window elapsed.', $nextVersion);

                return response()->json(['message' => 'The consultation assignment timed out. The patient must request a new appointment.'], 409);
            }

            $nextVersion = (int) $record->version + 1;

            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'accepted',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            DB::table('consultation_assignments')
                ->where('consultation_id', $record->id)
                ->where('clinician_id', $clinicianId)
                ->where('state', 'assigned')
                ->whereNull('ended_at')
                ->update(['state' => 'accepted']);

            $this->recordTransition($record->id, 'consultation.accepted', $record->state, 'accepted', $clinicianId, null, $nextVersion);

            return ['consultation' => DB::table('consultations')->where('id', $record->id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        app(NotificationService::class)->notify(
            'consultation.accepted', [(int) $result['consultation']->patient_id],
            'consultation:'.$consultation.':accepted:v'.$result['consultation']->version,
            ['consultation_id' => $consultation],
        );

        return response()->json(['data' => $result['consultation']]);
    }

    /** Decline an assigned request so it can return to the admin assignment queue. */
    public function decline(Request $request, int $consultation): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId)) {
            return response()->json(['message' => 'This account does not have the Cardiologist role.'], 403);
        }

        if (! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified clinician profile is required.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $result = DB::transaction(function () use ($consultation, $validated, $clinicianId): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'assigned') {
                return response()->json(['message' => 'Only assigned consultations can be declined.'], 409);
            }

            $now = now();
            $nextVersion = (int) $record->version + 1;

            DB::table('consultations')->where('id', $record->id)->update([
                'clinician_id' => null,
                'state' => 'requested',
                'starts_at' => null,
                'ends_at' => null,
                'timezone' => null,
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            DB::table('slot_holds')->where('consultation_id', $record->id)->update([
                'state' => 'released',
                'updated_at' => $now,
            ]);

            DB::table('consultation_assignments')
                ->where('consultation_id', $record->id)
                ->where('clinician_id', $clinicianId)
                ->where('state', 'assigned')
                ->whereNull('ended_at')
                ->update([
                    'state' => 'declined',
                    'reason' => $validated['reason'],
                    'ended_at' => $now,
                ]);

            $this->recordTransition($record->id, 'consultation.declined', $record->state, 'requested', $clinicianId, $validated['reason'], $nextVersion);

            return ['consultation' => DB::table('consultations')->where('id', $record->id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $eventKey = 'consultation:'.$consultation.':declined:v'.$result['consultation']->version;
        app(NotificationService::class)->notifyAdmins(
            'consultation.declined', $eventKey, ['consultation_id' => $consultation],
        );
        app(NotificationService::class)->notify(
            'consultation.declined', [(int) $result['consultation']->patient_id], $eventKey,
            ['consultation_id' => $consultation],
        );

        return response()->json(['data' => $result['consultation']]);
    }

    /** Let a patient cancel their request before a clinician accepts it. */
    public function cancel(Request $request, int $consultation): JsonResponse
    {
        $patientId = $request->user()->id;

        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $result = DB::transaction(function () use ($consultation, $validated, $patientId): array|JsonResponse {
            $record = DB::table('consultations')
                ->where('id', $consultation)
                ->where(fn ($query) => $query->where('patient_id', $patientId)->orWhere('created_by', $patientId))
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if (! in_array($record->state, ['requested', 'assigned'], true)) {
                return response()->json(['message' => 'This consultation can no longer be cancelled here.'], 409);
            }

            $now = now();
            $nextVersion = (int) $record->version + 1;

            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'cancelled',
                'cancelled_by' => $patientId,
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            DB::table('slot_holds')->where('consultation_id', $record->id)->update([
                'state' => 'released',
                'updated_at' => $now,
            ]);

            DB::table('consultation_assignments')
                ->where('consultation_id', $record->id)
                ->where('state', 'assigned')
                ->whereNull('ended_at')
                ->update(['state' => 'cancelled', 'reason' => $validated['reason'], 'ended_at' => $now]);

            $this->recordTransition($record->id, 'consultation.cancelled', $record->state, 'cancelled', $patientId, $validated['reason'], $nextVersion);

            return ['consultation' => DB::table('consultations')->where('id', $record->id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['consultation']]);
    }

    /** @param list<int> $recordingIds */
    private function consultationData(object $consultation, array $recordingIds): array
    {
        return [
            'id' => $consultation->id,
            'patient_id' => (int) $consultation->patient_id,
            'created_by' => $consultation->created_by === null ? null : (int) $consultation->created_by,
            'state' => $consultation->state,
            'version' => (int) $consultation->version,
            'service_tier_id' => $consultation->service_tier_id,
            'service_mode_id' => $consultation->service_mode_id,
            'booking_type' => $consultation->booking_type ?? 'scheduled',
            'clinician_id' => $consultation->clinician_id,
            'reason' => $consultation->reason,
            'locale_id' => $consultation->locale_id,
            'requested_at' => $consultation->requested_at,
            'starts_at' => $consultation->starts_at,
            'ends_at' => $consultation->ends_at,
            'timezone' => $consultation->timezone,
            'ecg_recording_ids' => $recordingIds,
            'created_at' => $consultation->created_at,
            'updated_at' => $consultation->updated_at,
        ];
    }

    private function consultationListData(object $consultation): array
    {
        return [
            'id' => (int) $consultation->id,
            'patient_id' => (int) $consultation->patient_id,
            'created_by' => $consultation->created_by === null ? null : (int) $consultation->created_by,
            'created_by_patient' => $consultation->created_by === null ? null : [
                'id' => (int) $consultation->created_by,
                'name' => $consultation->creator_name,
            ],
            'patient' => [
                'id' => (int) $consultation->patient_id,
                'name' => $consultation->patient_name,
                'email' => $consultation->patient_email,
                'phone' => $consultation->patient_phone,
            ],
            'relationship' => $consultation->relationship_type_id === null ? null : [
                'id' => (int) $consultation->relationship_type_id,
                'code' => $consultation->relationship_code,
                'name' => $consultation->relationship_name,
            ],
            'clinician_id' => $consultation->clinician_id === null ? null : (int) $consultation->clinician_id,
            'clinician' => $consultation->clinician_id === null ? null : [
                'id' => (int) $consultation->clinician_id,
                'name' => $consultation->clinician_name,
            ],
            'state' => $consultation->state,
            'version' => (int) $consultation->version,
            'service_tier' => [
                'id' => (int) $consultation->service_tier_id,
                'code' => $consultation->service_tier_code,
                'name' => $consultation->service_tier_name,
            ],
            'service_mode' => [
                'id' => (int) $consultation->service_mode_id,
                'code' => $consultation->service_mode_code,
                'name' => $consultation->service_mode_name,
            ],
            'locale' => $consultation->locale_id === null ? null : [
                'id' => (int) $consultation->locale_id,
                'code' => $consultation->locale_code,
                'name' => $consultation->locale_name,
            ],
            'reason' => $consultation->reason,
            'requested_at' => $consultation->requested_at,
            'starts_at' => $consultation->starts_at,
            'ends_at' => $consultation->ends_at,
            'timezone' => $consultation->timezone,
            'created_at' => $consultation->created_at,
            'updated_at' => $consultation->updated_at,
        ];
    }

    /** @param list<int> $recordingIds
     * @param  list<int>  $existingRecordingIds
     */
    private function matchesRequest(
        object $consultation,
        array $validated,
        array $recordingIds,
        string $startsAt,
        ?string $timezone,
        array $existingRecordingIds,
        string $bookingType = 'scheduled',
    ): bool {
        return (int) $consultation->service_tier_id === (int) $validated['service_tier_id']
            && (int) $consultation->service_mode_id === (int) $validated['service_mode_id']
            && $consultation->reason === ($validated['reason'] ?? null)
            && ($consultation->locale_id === null ? null : (int) $consultation->locale_id)
                === (isset($validated['locale_id']) ? (int) $validated['locale_id'] : null)
            && $consultation->starts_at === $startsAt
            && ($consultation->booking_type ?? 'scheduled') === $bookingType
            && $consultation->timezone === $timezone
            && $existingRecordingIds === $recordingIds;
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 3)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }

    private function isClinician(int $userId): bool
    {
        return $this->hasActiveRole($userId, 4);
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return $this->hasActiveRole($userId, 2);
    }

    private function hasVerifiedClinicianProfile(int $userId): bool
    {
        return DB::table('clinician_profiles')
            ->where('user_id', $userId)
            ->where('verification_status', 'verified')
            ->exists();
    }

    private function hasActiveRole(int $userId, int $roleId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }

    private function versionConflict(int $currentVersion): JsonResponse
    {
        return response()->json([
            'message' => 'This consultation has changed. Reload it and try again.',
            'current_version' => $currentVersion,
        ], 409);
    }

    private function recordTransition(
        int $consultationId,
        string $eventType,
        ?string $fromState,
        string $toState,
        int $actorId,
        ?string $reason,
        int $version,
    ): void {
        $now = now();

        DB::table('consultation_events')->insert([
            'consultation_id' => $consultationId,
            'event_type' => $eventType,
            'from_state' => $fromState,
            'to_state' => $toState,
            'actor_id' => $actorId,
            'reason' => $reason,
            'version' => $version,
            'created_at' => $now,
        ]);

        DB::table('outbox_messages')->insert([
            'event_type' => $eventType,
            'resource_type' => 'consultation',
            'resource_id' => (string) $consultationId,
            'payload' => json_encode([
                'consultation_id' => $consultationId,
                'state' => $toState,
                'version' => $version,
            ], JSON_THROW_ON_ERROR),
            'available_at' => $now,
            'created_at' => $now,
        ]);
    }
}
