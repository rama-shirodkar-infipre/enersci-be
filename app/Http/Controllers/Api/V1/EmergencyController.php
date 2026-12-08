<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EmergencyController extends Controller
{
    /** A patient opens an emergency case and gets the same case back on a retry. */
    public function store(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->hasActiveRole($patientId, 3)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $validated = $request->validate([
            'trigger_type_id' => ['required', 'integer', 'exists:emergency_trigger_types,id'],
            'recording_id' => ['nullable', 'integer', 'exists:ecg_recordings,id'],
            'dedupe_key' => ['required', 'string', 'max:160'],
            'symptoms' => ['nullable', 'string', 'max:2000'],
            'onset_at' => ['nullable', 'date', 'before_or_equal:now'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'location_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'location_recorded_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        if (isset($validated['latitude']) !== isset($validated['longitude'])) {
            return response()->json(['message' => 'Send both latitude and longitude, or leave both empty.'], 422);
        }

        if (! DB::table('emergency_trigger_types')
            ->where('id', $validated['trigger_type_id'])
            ->where('is_active', true)
            ->exists()) {
            return response()->json(['message' => 'Choose an active emergency trigger type.'], 422);
        }

        if (isset($validated['recording_id']) && ! DB::table('ecg_recordings')
            ->where('id', $validated['recording_id'])
            ->where('patient_id', $patientId)
            ->where('state', 'available')
            ->exists()) {
            return response()->json(['message' => 'Choose an available ECG recording belonging to your account.'], 422);
        }

        $existing = DB::table('emergency_cases')->where('dedupe_key', $validated['dedupe_key'])->first();
        if ($existing) {
            if ((int) $existing->patient_id !== $patientId) {
                return response()->json(['message' => 'This request key is already in use.'], 409);
            }
            if (! $this->requestMatchesExistingCase($existing, $validated)) {
                return response()->json(['message' => 'This request key was already used for different emergency details.'], 409);
            }

            return response()->json(['data' => $this->emergencyData((int) $existing->id)]);
        }

        try {
            $caseId = DB::transaction(function () use ($validated, $patientId): int {
                $now = now();
                $caseId = DB::table('emergency_cases')->insertGetId([
                    'patient_id' => $patientId,
                    'trigger_type_id' => $validated['trigger_type_id'],
                    'urgency_id' => null,
                    'recording_id' => $validated['recording_id'] ?? null,
                    'status' => 'open',
                    'dedupe_key' => $validated['dedupe_key'],
                    'symptoms' => $validated['symptoms'] ?? null,
                    'onset_at' => $this->databaseDate($validated['onset_at'] ?? null),
                    'latitude' => $validated['latitude'] ?? null,
                    'longitude' => $validated['longitude'] ?? null,
                    'location_accuracy_m' => $validated['location_accuracy_m'] ?? null,
                    'location_recorded_at' => $this->databaseDate($validated['location_recorded_at'] ?? null),
                    'version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->recordCaseEvent($caseId, 'opened', $patientId);
                $this->recordAudit($patientId, 'emergency.opened', 'emergency_case', $caseId);

                return $caseId;
            });
        } catch (QueryException $exception) {
            $existing = DB::table('emergency_cases')->where('dedupe_key', $validated['dedupe_key'])->first();
            if (! $existing) {
                throw $exception;
            }
            if ((int) $existing->patient_id !== $patientId || ! $this->requestMatchesExistingCase($existing, $validated)) {
                return response()->json(['message' => 'This request key is already in use for different emergency details.'], 409);
            }

            return response()->json(['data' => $this->emergencyData((int) $existing->id)]);
        }

        $eventKey = 'emergency:'.$caseId.':opened';
        app(NotificationService::class)->notifyAdmins(
            'emergency.created', $eventKey, ['emergency_id' => $caseId],
        );
        app(NotificationService::class)->notifyVerifiedClinicians(
            'emergency.created', $eventKey, ['emergency_id' => $caseId],
        );

        return response()->json(['data' => $this->emergencyData($caseId)], 201);
    }

    /** List the signed-in patient's own emergency cases. */
    public function myCases(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->hasActiveRole($patientId, 3)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $cases = $this->caseQuery()
            ->where('emergency_cases.patient_id', $patientId)
            ->orderByDesc('emergency_cases.created_at')
            ->paginate(20);

        return response()->json($cases->through(fn (object $case): array => $this->caseSummary($case)));
    }

    /** Show a case to its patient, the clinician who acknowledged it, or an admin. */
    public function show(Request $request, int $emergency): JsonResponse
    {
        $case = DB::table('emergency_cases')->where('id', $emergency)->first();
        if (! $case) {
            return response()->json(['message' => 'Emergency case not found.'], 404);
        }

        $userId = (int) $request->user()->id;
        if ((int) $case->patient_id !== $userId
            && (int) $case->acknowledged_by !== $userId
            && ! $this->hasActiveRole($userId, 2)) {
            return response()->json(['message' => 'Emergency case not found.'], 404);
        }

        return response()->json(['data' => $this->emergencyData($emergency)]);
    }

    /** Show a minimal queue to verified clinicians; details appear after acknowledgment. */
    public function clinicianQueue(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $cases = $this->caseQuery()
            ->where(function ($query) use ($clinicianId): void {
                $query->where('emergency_cases.status', 'open')
                    ->orWhere('emergency_cases.acknowledged_by', $clinicianId);
            })
            ->orderByRaw("CASE WHEN emergency_cases.status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('emergency_cases.created_at')
            ->paginate(20);

        return response()->json($cases->through(function (object $case) use ($clinicianId): array {
            $summary = $this->caseSummary($case);
            if ($case->status === 'open' || (int) $case->acknowledged_by !== $clinicianId) {
                unset($summary['patient_id'], $summary['symptoms'], $summary['recording_id']);
            }

            return $summary;
        }));
    }

    /** Show every case to an admin for monitoring and handover. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->hasActiveRole((int) $request->user()->id, 2)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $cases = $this->caseQuery()
            ->orderByRaw("CASE WHEN emergency_cases.status IN ('open', 'acknowledged', 'referred') THEN 0 ELSE 1 END")
            ->orderByDesc('emergency_cases.created_at')
            ->paginate(20);

        return response()->json($cases->through(fn (object $case): array => $this->caseSummary($case)));
    }

    /** A verified clinician claims an open case for review. */
    public function acknowledge(Request $request, int $emergency): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $result = DB::transaction(function () use ($emergency, $clinicianId): JsonResponse|bool {
            $case = DB::table('emergency_cases')->where('id', $emergency)->lockForUpdate()->first();
            if (! $case) {
                return response()->json(['message' => 'Emergency case not found.'], 404);
            }
            if ($case->status !== 'open') {
                return response()->json(['message' => 'Only an open emergency case can be acknowledged.'], 409);
            }

            DB::table('emergency_cases')->where('id', $emergency)->update([
                'status' => 'acknowledged',
                'acknowledged_by' => $clinicianId,
                'acknowledged_at' => now(),
                'version' => (int) $case->version + 1,
                'updated_at' => now(),
            ]);
            $this->recordCaseEvent($emergency, 'acknowledged', $clinicianId);
            $this->recordAudit($clinicianId, 'emergency.acknowledged', 'emergency_case', $emergency);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $patientId = (int) DB::table('emergency_cases')->where('id', $emergency)->value('patient_id');
        app(NotificationService::class)->notify(
            'emergency.acknowledged', [$patientId], 'emergency:'.$emergency.':acknowledged',
            ['emergency_id' => $emergency],
        );

        return response()->json(['data' => $this->emergencyData($emergency)]);
    }

    /** Save the clinician's review and chosen clinical disposition. */
    public function triage(Request $request, int $emergency): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $validated = $request->validate([
            'disposition_id' => ['required', 'integer', 'exists:clinical_dispositions,id'],
            'urgency_id' => ['required', 'integer', 'exists:emergency_urgency_levels,id'],
            'recording_id' => ['nullable', 'integer', 'exists:ecg_recordings,id'],
            'clinical_note' => ['nullable', 'string', 'max:4000'],
        ]);

        $disposition = DB::table('clinical_dispositions')
            ->where('id', $validated['disposition_id'])
            ->where('is_active', true)
            ->first();
        if (! $disposition || ! DB::table('emergency_urgency_levels')
            ->where('id', $validated['urgency_id'])
            ->where('is_active', true)
            ->exists()) {
            return response()->json(['message' => 'Choose active triage disposition and urgency values.'], 422);
        }
        if ($disposition->code === 'resolved' && empty($validated['clinical_note'])) {
            return response()->json(['message' => 'Add a clinical note when resolving a case during triage.'], 422);
        }

        $result = DB::transaction(function () use ($validated, $disposition, $emergency, $clinicianId): JsonResponse|bool {
            $case = DB::table('emergency_cases')->where('id', $emergency)->lockForUpdate()->first();
            if (! $case || (int) $case->acknowledged_by !== $clinicianId) {
                return response()->json(['message' => 'Emergency case not found.'], 404);
            }
            if (! in_array($case->status, ['acknowledged', 'triaged', 'monitoring'], true)) {
                return response()->json(['message' => 'This case cannot be triaged in its current state.'], 409);
            }

            $recordingId = $validated['recording_id'] ?? $case->recording_id;
            if ($recordingId !== null && ! DB::table('ecg_recordings')
                ->where('id', $recordingId)
                ->where('patient_id', $case->patient_id)
                ->where('state', 'available')
                ->exists()) {
                return response()->json(['message' => 'Choose an available ECG recording for this patient.'], 422);
            }

            $now = now();
            DB::table('emergency_triages')->insert([
                'emergency_case_id' => $emergency,
                'clinician_id' => $clinicianId,
                'recording_id' => $recordingId,
                'disposition_id' => $disposition->id,
                'clinical_note' => $validated['clinical_note'] ?? null,
                'referral_recommended' => (bool) $disposition->requires_referral,
                'reviewed_at' => $now,
                'created_at' => $now,
            ]);

            $newStatus = $disposition->requires_referral
                ? 'triaged'
                : ($disposition->code === 'resolved' ? 'resolved' : 'monitoring');
            DB::table('emergency_cases')->where('id', $emergency)->update([
                'recording_id' => $recordingId,
                'urgency_id' => $validated['urgency_id'],
                'status' => $newStatus,
                'resolved_at' => $newStatus === 'resolved' ? $now : null,
                'version' => (int) $case->version + 1,
                'updated_at' => $now,
            ]);
            $this->recordCaseEvent($emergency, $newStatus, $clinicianId, ['disposition' => $disposition->code]);
            $this->recordAudit($clinicianId, 'emergency.'.$newStatus, 'emergency_case', $emergency);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $caseVersion = (int) DB::table('emergency_cases')->where('id', $emergency)->value('version');
        $patientId = (int) DB::table('emergency_cases')->where('id', $emergency)->value('patient_id');
        app(NotificationService::class)->notify(
            'emergency.triaged', [$patientId], 'emergency:'.$emergency.':triaged:v'.$caseVersion,
            ['emergency_id' => $emergency],
        );

        return response()->json(['data' => $this->emergencyData($emergency)]);
    }

    /** Close a case after a clinician or admin has recorded the outcome. */
    public function resolve(Request $request, int $emergency): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $result = DB::transaction(function () use ($emergency, $userId, $validated): JsonResponse|bool {
            $case = DB::table('emergency_cases')->where('id', $emergency)->lockForUpdate()->first();
            if (! $case) {
                return response()->json(['message' => 'Emergency case not found.'], 404);
            }
            if (! $this->hasActiveRole($userId, 2)
                && ((int) $case->acknowledged_by !== $userId || ! $this->isVerifiedClinician($userId))) {
                return response()->json(['message' => 'Emergency case not found.'], 404);
            }
            if (! in_array($case->status, ['acknowledged', 'triaged', 'monitoring', 'referred'], true)) {
                return response()->json(['message' => 'This case cannot be resolved in its current state.'], 409);
            }

            $now = now();
            DB::table('emergency_cases')->where('id', $emergency)->update([
                'status' => 'resolved',
                'resolved_at' => $now,
                'version' => (int) $case->version + 1,
                'updated_at' => $now,
            ]);
            $this->recordCaseEvent($emergency, 'resolved', $userId, ['reason' => $validated['reason']]);
            $this->recordAudit($userId, 'emergency.resolved', 'emergency_case', $emergency);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $patientId = (int) DB::table('emergency_cases')->where('id', $emergency)->value('patient_id');
        app(NotificationService::class)->notify(
            'emergency.resolved', [$patientId], 'emergency:'.$emergency.':resolved',
            ['emergency_id' => $emergency],
        );

        return response()->json(['data' => $this->emergencyData($emergency)]);
    }

    /** A clinician refers a reviewed case or consultation to a receiving facility. */
    public function createReferral(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate([
            'emergency_case_id' => ['nullable', 'integer', 'exists:emergency_cases,id'],
            'consultation_id' => ['nullable', 'integer', 'exists:consultations,id'],
            'destination_facility_id' => ['required', 'integer', 'exists:facilities,id'],
            'service_type_id' => ['nullable', 'integer', 'exists:referral_service_types,id'],
            'clinical_summary' => ['required', 'string', 'max:4000'],
        ]);

        if (isset($validated['emergency_case_id']) === isset($validated['consultation_id'])) {
            return response()->json(['message' => 'Provide exactly one emergency_case_id or consultation_id.'], 422);
        }

        $facility = DB::table('facilities')
            ->where('id', $validated['destination_facility_id'])
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->where('accepting_patients', true)
            ->first();
        if (! $facility) {
            return response()->json(['message' => 'Choose a verified facility that is accepting patients.'], 422);
        }

        if (isset($validated['service_type_id']) && ! DB::table('referral_service_types')
            ->where('id', $validated['service_type_id'])
            ->where('is_active', true)
            ->exists()) {
            return response()->json(['message' => 'Choose an active referral service type.'], 422);
        }

        $patientId = null;
        $emergency = null;
        $consultation = null;

        if (isset($validated['emergency_case_id'])) {
            $emergency = DB::table('emergency_cases')->where('id', $validated['emergency_case_id'])->first();
            if (! $emergency
                || ((int) $emergency->acknowledged_by !== $userId && ! $this->hasActiveRole($userId, 2))
                || ! DB::table('emergency_triages')->where('emergency_case_id', $emergency->id)
                    ->where('referral_recommended', true)->exists()) {
                return response()->json(['message' => 'Only the reviewing clinician can refer a triaged case.'], 403);
            }
            if (! in_array($emergency->status, ['triaged', 'monitoring'], true)) {
                return response()->json(['message' => 'This emergency case is not ready for a referral.'], 409);
            }
            if (DB::table('referrals')->where('emergency_case_id', $emergency->id)
                ->whereIn('status', ['submitted', 'accepted', 'arrived'])->exists()) {
                return response()->json(['message' => 'This emergency case already has a referral that is still active.'], 409);
            }
            $patientId = (int) $emergency->patient_id;
        } else {
            $consultation = DB::table('consultations')->where('id', $validated['consultation_id'])->first();
            if (! $consultation
                || ((int) $consultation->clinician_id !== $userId && ! $this->hasActiveRole($userId, 2))) {
                return response()->json(['message' => 'Only the assigned clinician can refer this consultation.'], 403);
            }
            if (DB::table('referrals')->where('consultation_id', $consultation->id)
                ->whereIn('status', ['submitted', 'accepted', 'arrived'])->exists()) {
                return response()->json(['message' => 'This consultation already has a referral that is still active.'], 409);
            }
            $patientId = (int) $consultation->patient_id;
        }

        $result = DB::transaction(function () use ($validated, $userId, $patientId, $emergency, $consultation): int|JsonResponse {
            $facility = DB::table('facilities')
                ->where('id', $validated['destination_facility_id'])
                ->lockForUpdate()
                ->first();
            if (! $facility || ! $facility->is_active || $facility->verified_at === null || ! $facility->accepting_patients) {
                return response()->json(['message' => 'The destination facility is no longer available for referrals.'], 409);
            }

            if ($emergency) {
                $emergency = DB::table('emergency_cases')->where('id', $emergency->id)->lockForUpdate()->first();
                if (! $emergency || ((int) $emergency->acknowledged_by !== $userId && ! $this->hasActiveRole($userId, 2))) {
                    return response()->json(['message' => 'Emergency case not found.'], 404);
                }
                if (! in_array($emergency->status, ['triaged', 'monitoring'], true)
                    || DB::table('referrals')->where('emergency_case_id', $emergency->id)
                        ->whereIn('status', ['submitted', 'accepted', 'arrived'])->exists()) {
                    return response()->json(['message' => 'This emergency case is not ready for another referral.'], 409);
                }
                if (! DB::table('emergency_triages')->where('emergency_case_id', $emergency->id)
                    ->where('referral_recommended', true)->exists()) {
                    return response()->json(['message' => 'A clinician must recommend a referral before one is submitted.'], 409);
                }
                $patientId = (int) $emergency->patient_id;
            }

            if ($consultation) {
                $consultation = DB::table('consultations')->where('id', $consultation->id)->lockForUpdate()->first();
                if (! $consultation || ((int) $consultation->clinician_id !== $userId && ! $this->hasActiveRole($userId, 2))) {
                    return response()->json(['message' => 'Consultation not found.'], 404);
                }
                if (DB::table('referrals')->where('consultation_id', $consultation->id)
                    ->whereIn('status', ['submitted', 'accepted', 'arrived'])->exists()) {
                    return response()->json(['message' => 'This consultation already has a referral that is still active.'], 409);
                }
                $patientId = (int) $consultation->patient_id;
            }

            $now = now();
            $referralId = DB::table('referrals')->insertGetId([
                'patient_id' => $patientId,
                'emergency_case_id' => $emergency?->id,
                'consultation_id' => $consultation?->id,
                'destination_facility_id' => $validated['destination_facility_id'],
                'service_type_id' => $validated['service_type_id'] ?? null,
                'clinical_summary' => $validated['clinical_summary'],
                'status' => 'submitted',
                'submitted_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('referral_events')->insert([
                'referral_id' => $referralId,
                'event_type' => 'submitted',
                'actor_id' => $userId,
                'reason' => null,
                'created_at' => $now,
            ]);

            if ($emergency) {
                DB::table('emergency_cases')->where('id', $emergency->id)->update([
                    'status' => 'referred',
                    'version' => (int) $emergency->version + 1,
                    'updated_at' => $now,
                ]);
                $this->recordCaseEvent((int) $emergency->id, 'referral_submitted', $userId, ['referral_id' => $referralId]);
            }

            $this->recordAudit($userId, 'referral.submitted', 'referral', $referralId);

            return $referralId;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $eventKey = 'referral:'.$result.':submitted';
        app(NotificationService::class)->notifyFacilityStaff(
            (int) $validated['destination_facility_id'], 'referral.submitted', $eventKey,
            ['referral_id' => $result],
        );
        app(NotificationService::class)->notify(
            'referral.submitted', [(int) $patientId], $eventKey, ['referral_id' => $result],
        );

        return response()->json(['data' => $this->referralData($result)], 201);
    }

    /** List the signed-in user's referrals. */
    public function myReferrals(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $query = $this->referralQuery()->where(function ($query) use ($userId): void {
            $query->where('referrals.patient_id', $userId)
                ->orWhere('referrals.submitted_by', $userId);
        });

        $referrals = $query->orderByDesc('referrals.created_at')->paginate(20);

        return response()->json($referrals->through(fn (object $referral): array => $this->referralSummary($referral)));
    }

    /** Admin view of referral work awaiting facility coordination. */
    public function adminReferrals(Request $request): JsonResponse
    {
        if (! $this->hasActiveRole((int) $request->user()->id, 2)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $referrals = $this->referralQuery()
            ->orderByRaw("CASE WHEN referrals.status IN ('submitted', 'accepted', 'arrived') THEN 0 ELSE 1 END")
            ->orderBy('referrals.created_at')
            ->paginate(20);

        return response()->json($referrals->through(fn (object $referral): array => $this->referralSummary($referral)));
    }

    /** Move a referral through submitted, accepted, arrived and closed states. */
    public function transitionReferral(Request $request, int $referral): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate([
            'action' => ['required', Rule::in(['accept', 'decline', 'arrive', 'close', 'cancel'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (in_array($validated['action'], ['decline', 'cancel'], true) && empty($validated['reason'])) {
            return response()->json(['message' => 'Add a reason when declining or cancelling a referral.'], 422);
        }

        $result = DB::transaction(function () use ($referral, $userId, $validated): JsonResponse|bool {
            $item = DB::table('referrals')->where('id', $referral)->lockForUpdate()->first();
            if (! $item) {
                return response()->json(['message' => 'Referral not found.'], 404);
            }

            $isAdmin = $this->hasActiveRole($userId, 2);
            $isPatient = (int) $item->patient_id === $userId;
            $isFacilityStaff = $this->hasFacilityStaffAccess($userId, (int) $item->destination_facility_id);
            $action = $validated['action'];
            $facilityAction = in_array($action, ['accept', 'decline', 'arrive', 'close'], true);
            $patientAction = $isPatient && $action === 'cancel' && $item->status === 'submitted';
            if (! $isAdmin && ! ($isFacilityStaff && $facilityAction) && ! $patientAction) {
                return response()->json(['message' => 'Referral not found.'], 404);
            }

            $nextStatus = match ($action) {
                'accept' => $item->status === 'submitted' ? 'accepted' : null,
                'decline' => $item->status === 'submitted' ? 'declined' : null,
                'arrive' => $item->status === 'accepted' ? 'arrived' : null,
                'close' => $item->status === 'arrived' ? 'closed' : null,
                'cancel' => in_array($item->status, ['submitted', 'accepted'], true) ? 'cancelled' : null,
            };

            if ($nextStatus === null) {
                return response()->json(['message' => 'This referral cannot take that action in its current state.'], 409);
            }

            $now = now();
            $updates = ['status' => $nextStatus, 'updated_at' => $now];
            if ($nextStatus === 'accepted') {
                $updates['accepted_at'] = $now;
            } elseif ($nextStatus === 'arrived') {
                $updates['arrived_at'] = $now;
            } elseif (in_array($nextStatus, ['closed', 'declined', 'cancelled'], true)) {
                $updates['closed_at'] = $now;
            }
            if ($action === 'decline' || $action === 'cancel') {
                $updates['cancellation_reason'] = $validated['reason'];
            }

            DB::table('referrals')->where('id', $referral)->update($updates);
            DB::table('referral_events')->insert([
                'referral_id' => $referral,
                'event_type' => $nextStatus,
                'actor_id' => $userId,
                'reason' => $validated['reason'] ?? null,
                'created_at' => $now,
            ]);
            if (in_array($nextStatus, ['declined', 'cancelled'], true) && $item->emergency_case_id !== null) {
                $case = DB::table('emergency_cases')
                    ->where('id', $item->emergency_case_id)
                    ->lockForUpdate()
                    ->first();
                if ($case && $case->status === 'referred') {
                    DB::table('emergency_cases')->where('id', $case->id)->update([
                        'status' => 'triaged',
                        'version' => (int) $case->version + 1,
                        'updated_at' => $now,
                    ]);
                    $this->recordCaseEvent((int) $case->id, 'referral_returned_to_triage', $userId, ['referral_id' => $referral]);
                }
            }
            $this->recordAudit($userId, 'referral.'.$nextStatus, 'referral', $referral);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $referralRecord = DB::table('referrals')->where('id', $referral)->first();
        $eventKey = 'referral:'.$referral.':'.$referralRecord->status;
        app(NotificationService::class)->notify(
            'referral.updated', array_filter([(int) $referralRecord->patient_id, (int) $referralRecord->submitted_by]),
            $eventKey, ['referral_id' => $referral, 'status' => $referralRecord->status],
        );
        app(NotificationService::class)->notifyFacilityStaff(
            (int) $referralRecord->destination_facility_id, 'referral.updated', $eventKey,
            ['referral_id' => $referral, 'status' => $referralRecord->status],
        );

        return response()->json(['data' => $this->referralData($referral)]);
    }

    private function caseQuery(): Builder
    {
        return DB::table('emergency_cases')
            ->join('emergency_trigger_types', 'emergency_trigger_types.id', '=', 'emergency_cases.trigger_type_id')
            ->leftJoin('emergency_urgency_levels', 'emergency_urgency_levels.id', '=', 'emergency_cases.urgency_id')
            ->select(
                'emergency_cases.*',
                'emergency_trigger_types.code as trigger_code',
                'emergency_trigger_types.name as trigger_name',
                'emergency_urgency_levels.code as urgency_code',
                'emergency_urgency_levels.name as urgency_name',
            );
    }

    private function caseSummary(object $case): array
    {
        return [
            'id' => (int) $case->id,
            'patient_id' => (int) $case->patient_id,
            'trigger' => ['id' => (int) $case->trigger_type_id, 'code' => $case->trigger_code, 'name' => $case->trigger_name],
            'urgency' => $case->urgency_id === null ? null : [
                'id' => (int) $case->urgency_id,
                'code' => $case->urgency_code,
                'name' => $case->urgency_name,
            ],
            'recording_id' => $case->recording_id === null ? null : (int) $case->recording_id,
            'symptoms' => $case->symptoms,
            'status' => $case->status,
            'acknowledged_by' => $case->acknowledged_by === null ? null : (int) $case->acknowledged_by,
            'acknowledged_at' => $case->acknowledged_at,
            'resolved_at' => $case->resolved_at,
            'version' => (int) $case->version,
            'created_at' => $case->created_at,
        ];
    }

    private function emergencyData(int $caseId): array
    {
        $case = $this->caseQuery()->where('emergency_cases.id', $caseId)->first();
        $data = $this->caseSummary($case);
        $data['patient'] = DB::table('users')->where('id', $case->patient_id)->first(['id', 'name']);
        $data['patient_report'] = [
            'symptoms' => $case->symptoms,
            'onset_at' => $case->onset_at,
            'location' => $case->latitude === null ? null : [
                'latitude' => (float) $case->latitude,
                'longitude' => (float) $case->longitude,
                'accuracy_m' => $case->location_accuracy_m === null ? null : (float) $case->location_accuracy_m,
                'recorded_at' => $case->location_recorded_at,
            ],
        ];
        $data['latest_triage'] = DB::table('emergency_triages')
            ->join('clinical_dispositions', 'clinical_dispositions.id', '=', 'emergency_triages.disposition_id')
            ->join('users', 'users.id', '=', 'emergency_triages.clinician_id')
            ->where('emergency_triages.emergency_case_id', $caseId)
            ->orderByDesc('emergency_triages.id')
            ->first([
                'emergency_triages.clinician_id',
                'users.name as clinician_name',
                'clinical_dispositions.code as disposition_code',
                'clinical_dispositions.name as disposition_name',
                'emergency_triages.clinical_note',
                'emergency_triages.referral_recommended',
                'emergency_triages.reviewed_at',
            ]);
        $data['referrals'] = DB::table('referrals')
            ->where('emergency_case_id', $caseId)
            ->orderByDesc('id')
            ->get(['id', 'destination_facility_id', 'status', 'created_at'])
            ->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'facility_id' => (int) $item->destination_facility_id,
                'status' => $item->status,
                'created_at' => $item->created_at,
            ])->all();
        $data['events'] = DB::table('emergency_case_events')
            ->where('emergency_case_id', $caseId)
            ->orderBy('id')
            ->get(['event_type', 'actor_id', 'details', 'created_at'])
            ->map(fn (object $event): array => [
                'type' => $event->event_type,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'details' => $event->details ? json_decode($event->details, true) : null,
                'created_at' => $event->created_at,
            ])->all();

        return $data;
    }

    private function referralQuery(): Builder
    {
        return DB::table('referrals')
            ->join('facilities', 'facilities.id', '=', 'referrals.destination_facility_id')
            ->join('facility_types', 'facility_types.id', '=', 'facilities.type_id')
            ->leftJoin('referral_service_types', 'referral_service_types.id', '=', 'referrals.service_type_id')
            ->select(
                'referrals.*',
                'facilities.name as facility_name',
                'facility_types.name as facility_type_name',
                'referral_service_types.code as service_code',
                'referral_service_types.name as service_name',
            );
    }

    private function referralSummary(object $referral): array
    {
        return [
            'id' => (int) $referral->id,
            'patient_id' => (int) $referral->patient_id,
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

    private function referralData(int $referralId): array
    {
        $data = $this->referralSummary($this->referralQuery()->where('referrals.id', $referralId)->first());
        $data['events'] = DB::table('referral_events')
            ->where('referral_id', $referralId)
            ->orderBy('id')
            ->get(['event_type', 'actor_id', 'reason', 'created_at'])
            ->map(fn (object $event): array => [
                'type' => $event->event_type,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'reason' => $event->reason,
                'created_at' => $event->created_at,
            ])->all();

        return $data;
    }

    private function recordCaseEvent(int $caseId, string $eventType, int $actorId, array $details = []): void
    {
        DB::table('emergency_case_events')->insert([
            'emergency_case_id' => $caseId,
            'event_type' => $eventType,
            'actor_id' => $actorId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    private function requestMatchesExistingCase(object $case, array $request): bool
    {
        return (int) $case->trigger_type_id === (int) $request['trigger_type_id']
            && ($case->recording_id === null ? null : (int) $case->recording_id)
                === (isset($request['recording_id']) ? (int) $request['recording_id'] : null)
            && $case->symptoms === ($request['symptoms'] ?? null)
            && $case->onset_at === $this->databaseDate($request['onset_at'] ?? null)
            && $this->sameDecimal($case->latitude, $request['latitude'] ?? null, 7)
            && $this->sameDecimal($case->longitude, $request['longitude'] ?? null, 7)
            && $this->sameDecimal($case->location_accuracy_m, $request['location_accuracy_m'] ?? null, 2)
            && $case->location_recorded_at === $this->databaseDate($request['location_recorded_at'] ?? null);
    }

    private function databaseDate(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->utc()->toDateTimeString();
    }

    private function sameDecimal(mixed $stored, mixed $submitted, int $places): bool
    {
        if ($stored === null || $submitted === null) {
            return $stored === null && $submitted === null;
        }

        return round((float) $stored, $places) === round((float) $submitted, $places);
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

    private function isVerifiedClinician(int $userId): bool
    {
        return DB::table('users')->where('id', $userId)->where('status', 'active')->exists()
            && $this->hasActiveRole($userId, 4)
            && DB::table('clinician_profiles')->where('user_id', $userId)
                ->where('verification_status', 'verified')->exists();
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

    private function hasFacilityStaffAccess(int $userId, int $facilityId): bool
    {
        $roleId = DB::table('roles')->where('code', 'facility_admin')->where('is_active', true)->value('id');
        if ($roleId === null || ! DB::table('users')->where('id', $userId)->where('status', 'active')->exists()) {
            return false;
        }

        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where('scope_type', 'facility')
            ->where('scope_id', $facilityId)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }
}
