<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ModulePermissionService;
use App\Services\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /** Allow administrators and clinical coordinators to log a case for a patient. */
    public function adminStore(Request $request): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->canOperateEmergencies($actorId)) {
            return response()->json(['message' => 'Emergency operations access is required.'], 403);
        }

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patient_profiles,user_id'],
            'trigger_type_id' => ['required', 'integer', 'exists:emergency_trigger_types,id'],
            'recording_id' => ['nullable', 'integer', 'exists:ecg_recordings,id'],
            'dedupe_key' => ['nullable', 'string', 'max:160'],
            'symptoms' => ['nullable', 'string', 'max:2000'],
            'onset_at' => ['nullable', 'date', 'before_or_equal:now'],
            'urgency_id' => ['nullable', 'integer', 'exists:emergency_urgency_levels,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'location_accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'location_recorded_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        if (isset($validated['latitude']) !== isset($validated['longitude'])) {
            return response()->json(['message' => 'Send both latitude and longitude, or leave both empty.'], 422);
        }
        if (! DB::table('users')->where('id', $validated['patient_id'])->where('status', 'active')->exists()
            || ! $this->hasActiveRole((int) $validated['patient_id'], 3)) {
            return response()->json(['message' => 'Choose an active patient account.'], 422);
        }
        if (! DB::table('emergency_trigger_types')->where('id', $validated['trigger_type_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active emergency trigger type.'], 422);
        }
        if (isset($validated['urgency_id']) && ! DB::table('emergency_urgency_levels')->where('id', $validated['urgency_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active urgency level.'], 422);
        }
        if (isset($validated['recording_id']) && ! DB::table('ecg_recordings')->where('id', $validated['recording_id'])->where('patient_id', $validated['patient_id'])->where('state', 'available')->exists()) {
            return response()->json(['message' => 'Choose an available ECG recording belonging to this patient.'], 422);
        }

        $validated['dedupe_key'] = $validated['dedupe_key'] ?? (string) Str::uuid();
        $existing = DB::table('emergency_cases')->where('dedupe_key', $validated['dedupe_key'])->first();
        if ($existing) {
            if ((int) $existing->patient_id !== (int) $validated['patient_id'] || ! $this->requestMatchesExistingCase($existing, $validated)) {
                return response()->json(['message' => 'This request key was already used for different emergency details.'], 409);
            }

            return response()->json(['data' => $this->emergencyData((int) $existing->id)]);
        }

        $caseId = DB::transaction(function () use ($validated, $actorId): int {
            $now = now();
            $id = DB::table('emergency_cases')->insertGetId([
                'patient_id' => $validated['patient_id'], 'trigger_type_id' => $validated['trigger_type_id'],
                'urgency_id' => $validated['urgency_id'] ?? null, 'recording_id' => $validated['recording_id'] ?? null,
                'status' => 'open', 'dedupe_key' => $validated['dedupe_key'], 'symptoms' => $validated['symptoms'] ?? null,
                'onset_at' => $this->databaseDate($validated['onset_at'] ?? null),
                'latitude' => $validated['latitude'] ?? null, 'longitude' => $validated['longitude'] ?? null,
                'location_accuracy_m' => $validated['location_accuracy_m'] ?? null,
                'location_recorded_at' => $this->databaseDate($validated['location_recorded_at'] ?? null),
                'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->recordCaseEvent($id, 'opened_by_operations', $actorId, ['patient_id' => (int) $validated['patient_id']]);
            $this->recordAudit($actorId, 'emergency.opened_by_operations', 'emergency_case', $id);

            return $id;
        });

        $eventKey = 'emergency:'.$caseId.':opened';
        app(NotificationService::class)->notifyAdmins('emergency.created', $eventKey, ['emergency_id' => $caseId]);
        app(NotificationService::class)->notifyVerifiedClinicians('emergency.created', $eventKey, ['emergency_id' => $caseId]);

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
            && ! $this->canOperateEmergencies($userId)) {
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
        if (! $this->canOperateEmergencies((int) $request->user()->id)) {
            return response()->json(['message' => 'Emergency operations access is required.'], 403);
        }
        $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['open', 'acknowledged', 'triaged', 'monitoring', 'referred', 'resolved'])],
            'urgency' => ['sometimes', 'string', 'max:30'],
        ]);
        $cases = $this->adminCasesQuery($request)
            ->orderByRaw("CASE WHEN emergency_cases.status IN ('open', 'acknowledged', 'referred') THEN 0 ELSE 1 END")
            ->orderByDesc('emergency_cases.created_at')->paginate(20);
        $result = $cases->through(fn (object $case): array => $this->adminCaseSummary($case));
        $payload = $result->toArray();
        $payload['summary'] = $this->adminEmergencyMetrics();

        return response()->json($payload);
    }

    /** Rapid assignment may claim open cases and administrators may reassign acknowledged cases. */
    public function adminAssign(Request $request, int $emergency): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->canOperateEmergencies($actorId)) {
            return response()->json(['message' => 'Emergency operations access is required.'], 403);
        }
        $validated = $request->validate([
            'clinician_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $clinicianId = (int) $validated['clinician_id'];
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Choose an active, verified clinician.'], 422);
        }

        $result = DB::transaction(function () use ($emergency, $actorId, $clinicianId, $validated): JsonResponse|int {
            $case = DB::table('emergency_cases')->where('id', $emergency)->lockForUpdate()->first();
            if (! $case) return response()->json(['message' => 'Emergency case not found.'], 404);
            if ($case->status !== 'open' && ! ($case->status === 'acknowledged' && $this->hasActiveRole($actorId, 2))) {
                return response()->json(['message' => 'Only open cases can be assigned; administrators may reassign an acknowledged case.'], 409);
            }
            $previousClinician = $case->acknowledged_by === null ? null : (int) $case->acknowledged_by;
            $now = now();
            DB::table('emergency_cases')->where('id', $emergency)->update([
                'status' => 'acknowledged', 'acknowledged_by' => $clinicianId,
                'acknowledged_at' => $case->acknowledged_at ?? $now,
                'version' => (int) $case->version + 1, 'updated_at' => $now,
            ]);
            $this->recordCaseEvent($emergency, 'specialist_assigned', $actorId, [
                'previous_clinician_id' => $previousClinician, 'clinician_id' => $clinicianId,
                'reason' => $validated['reason'] ?? null,
            ]);
            $this->recordAudit($actorId, 'emergency.specialist_assigned', 'emergency_case', $emergency);

            return (int) $case->patient_id;
        });
        if ($result instanceof JsonResponse) return $result;

        app(NotificationService::class)->notify('emergency.assigned', array_values(array_unique([$result, $clinicianId])), 'emergency:'.$emergency.':assigned:v'.DB::table('emergency_cases')->where('id', $emergency)->value('version'), ['emergency_id' => $emergency]);

        return response()->json(['data' => $this->emergencyData($emergency)]);
    }

    /** Issue an expiring, clinician-bound ECG waveform grant during emergency triage. */
    public function adminShareEcg(Request $request, int $emergency): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->canOperateEmergencies($actorId)) {
            return response()->json(['message' => 'Emergency operations access is required.'], 403);
        }
        $validated = $request->validate([
            'recording_id' => ['required', 'integer', 'exists:ecg_recordings,id'],
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'purpose' => ['required', 'string', 'min:8', 'max:255'],
            'expires_at' => ['required', 'date', 'after:now', 'before:'.now()->addDay()->toIso8601String()],
        ]);
        $recipientId = (int) $validated['recipient_id'];
        if (! $this->isVerifiedClinician($recipientId)) {
            return response()->json(['message' => 'Choose an active, verified clinician.'], 422);
        }

        $result = DB::transaction(function () use ($emergency, $actorId, $recipientId, $validated): array|JsonResponse {
            $case = DB::table('emergency_cases')->where('id', $emergency)->lockForUpdate()->first();
            $record = DB::table('ecg_recordings')->where('id', $validated['recording_id'])->lockForUpdate()->first();
            if (! $case || ! $record || (int) $record->patient_id !== (int) $case->patient_id || $record->state !== 'available') {
                return response()->json(['message' => 'Choose an available ECG recording belonging to this emergency patient.'], 422);
            }
            if (! in_array($case->status, ['open', 'acknowledged', 'triaged', 'monitoring', 'referred'], true)) {
                return response()->json(['message' => 'ECG sharing is not available for a closed case.'], 409);
            }
            $category = DB::table('share_data_categories')->where('code', 'ecg_waveform')->where('is_active', true)->first();
            if (! $category) return response()->json(['message' => 'ECG waveform sharing is not configured.'], 409);
            $active = DB::table('share_grants')->where('owner_id', $case->patient_id)->where('recipient_id', $recipientId)
                ->where('category_id', $category->id)->where('resource_type', 'ecg_recording')->where('resource_id', $record->id)
                ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
            if ($active) return response()->json(['message' => 'This clinician already has active access to the ECG recording.'], 409);

            $grantId = DB::table('share_grants')->insertGetId([
                'owner_id' => $case->patient_id, 'recipient_id' => $recipientId, 'category_id' => $category->id,
                'resource_type' => 'ecg_recording', 'resource_id' => $record->id,
                'emergency_case_id' => $emergency, 'purpose' => trim($validated['purpose']),
                'expires_at' => Carbon::parse($validated['expires_at'])->utc()->toDateTimeString(),
                'revoked_at' => null, 'created_at' => now(),
            ]);
            $this->recordCaseEvent($emergency, 'ecg_shared', $actorId, [
                'grant_id' => $grantId, 'recording_id' => (int) $record->id, 'recipient_id' => $recipientId,
                'purpose' => trim($validated['purpose']), 'expires_at' => Carbon::parse($validated['expires_at'])->utc()->toDateTimeString(),
            ]);
            $this->recordAudit($actorId, 'emergency.ecg_shared', 'emergency_case', $emergency);
            DB::table('audit_events')->insert(['actor_id' => $actorId, 'action' => 'ecg.share.created_for_emergency', 'resource_type' => 'ecg_recording', 'resource_id' => (string) $record->id, 'created_at' => now()]);

            return ['grant_id' => $grantId, 'patient_id' => (int) $case->patient_id, 'recording_id' => (int) $record->id];
        });
        if ($result instanceof JsonResponse) return $result;
        app(NotificationService::class)->notify('emergency.ecg_shared', [$recipientId], 'emergency:'.$emergency.':ecg-share:'.$result['grant_id'], ['emergency_id' => $emergency, 'recording_id' => $result['recording_id']]);

        return response()->json(['data' => [
            'grant_id' => $result['grant_id'], 'emergency_id' => $emergency, 'recording_id' => $result['recording_id'],
            'recipient_id' => $recipientId, 'purpose' => trim($validated['purpose']),
            'expires_at' => Carbon::parse($validated['expires_at'])->utc()->toIso8601String(),
            'access_endpoint' => '/api/v1/me/shared-ecg-recordings',
        ]], 201);
    }

    /** Global emergency SLA and secure-share timing metrics for the operations dashboard. */
    public function adminSummary(Request $request): JsonResponse
    {
        if (! $this->canOperateEmergencies((int) $request->user()->id)) return response()->json(['message' => 'Emergency operations access is required.'], 403);

        return response()->json(['data' => $this->adminEmergencyMetrics()]);
    }

    /** Clinician choices for emergency operations users, independent of clinician-admin permissions. */
    public function adminAvailableClinicians(Request $request): JsonResponse
    {
        if (! $this->canOperateEmergencies((int) $request->user()->id)) {
            return response()->json(['message' => 'Emergency operations access is required.'], 403);
        }
        $clinicians = DB::table('clinician_profiles')->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('users.status', 'active')->where('clinician_profiles.verification_status', 'verified')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('role_assignments')
                ->whereColumn('role_assignments.user_id', 'users.id')->where('role_assignments.role_id', 4)
                ->where(fn (Builder $r) => $r->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn (Builder $r) => $r->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now())))
            ->orderBy('users.name')->limit(100)
            ->get(['users.id', 'users.name', 'clinician_profiles.public_name', 'clinician_profiles.professional_title']);

        return response()->json(['data' => $clinicians]);
    }

    /** Stream all matching emergency cases as a CSV register. */
    public function adminExport(Request $request): StreamedResponse|JsonResponse
    {
        if (! $this->canOperateEmergencies((int) $request->user()->id)) return response()->json(['message' => 'Emergency operations access is required.'], 403);
        $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['open', 'acknowledged', 'triaged', 'monitoring', 'referred', 'resolved'])],
            'urgency' => ['sometimes', 'string', 'max:30'],
        ]);
        $query = $this->adminCasesQuery($request)->orderByDesc('emergency_cases.created_at');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Emergency ID', 'Patient ID', 'Patient name', 'Phone', 'Region', 'Trigger', 'Urgency', 'Status', 'Clinician', 'Referral facility', 'Referral status', 'Created at', 'Acknowledged at']);
            foreach ($query->cursor() as $case) {
                $row = [$case->id, $case->patient_id, $case->patient_name, $case->patient_phone, $case->region_name, $case->trigger_name, $case->urgency_name, $case->status, $case->clinician_name, $case->facility_name, $case->referral_status, $case->created_at, $case->acknowledged_at];
                fputcsv($out, array_map(fn ($value): mixed => is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value, $row));
            }
            fclose($out);
        }, 'emergency-register.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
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
            ->leftJoin('users as acknowledging_clinician', 'acknowledging_clinician.id', '=', 'emergency_cases.acknowledged_by')
            ->select(
                'emergency_cases.*',
                'emergency_trigger_types.code as trigger_code',
                'emergency_trigger_types.name as trigger_name',
                'emergency_urgency_levels.code as urgency_code',
                'emergency_urgency_levels.name as urgency_name',
                'acknowledging_clinician.name as acknowledged_by_name',
            );
    }

    private function adminCasesQuery(Request $request): Builder
    {
        return $this->caseQuery()
            ->leftJoin('users as emergency_patients', 'emergency_patients.id', '=', 'emergency_cases.patient_id')
            ->leftJoin('patient_profiles as emergency_patient_profiles', 'emergency_patient_profiles.user_id', '=', 'emergency_cases.patient_id')
            ->leftJoin('regions as emergency_regions', 'emergency_regions.id', '=', 'emergency_patient_profiles.region_id')
            ->leftJoin('referrals as emergency_latest_referrals', function ($join): void {
                $join->on('emergency_latest_referrals.emergency_case_id', '=', 'emergency_cases.id')
                    ->whereRaw('emergency_latest_referrals.id = (SELECT MAX(r2.id) FROM referrals r2 WHERE r2.emergency_case_id = emergency_cases.id)');
            })
            ->leftJoin('facilities as emergency_referral_facilities', 'emergency_referral_facilities.id', '=', 'emergency_latest_referrals.destination_facility_id')
            ->when($request->filled('status'), fn (Builder $q) => $q->where('emergency_cases.status', $request->input('status')))
            ->when($request->filled('urgency'), fn (Builder $q) => $q->where('emergency_urgency_levels.code', strtolower($request->input('urgency'))))
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = '%'.$request->input('search').'%';
                $q->where(function (Builder $s) use ($term): void {
                    $s->where('emergency_patients.name', 'like', $term)
                        ->orWhere('emergency_patients.phone', 'like', $term)
                        ->orWhere('acknowledging_clinician.name', 'like', $term)
                        ->orWhere('emergency_regions.name', 'like', $term)
                        ->orWhere('emergency_trigger_types.name', 'like', $term)
                        ->orWhere('emergency_latest_referrals.status', 'like', $term)
                        ->orWhere('emergency_referral_facilities.name', 'like', $term)
                        ->orWhere('emergency_cases.symptoms', 'like', $term)
                        ->orWhere('emergency_cases.status', 'like', $term)
                        ->orWhereRaw('CAST(emergency_cases.id AS CHAR) LIKE ?', [$term]);
                });
            })
            ->addSelect([
                'emergency_patients.name as patient_name', 'emergency_patients.phone as patient_phone',
                'emergency_regions.name as region_name', 'emergency_latest_referrals.id as referral_id',
                'emergency_latest_referrals.status as referral_status', 'emergency_referral_facilities.name as facility_name',
            ]);
    }

    private function adminCaseSummary(object $case): array
    {
        $data = $this->caseSummary($case);
        $data['patient_name'] = $case->patient_name;
        $data['patient_phone'] = $case->patient_phone;
        $data['region_name'] = $case->region_name;
        $data['clinician_name'] = $case->acknowledged_by_name;
        $data['referral'] = $case->referral_id === null ? null : [
            'id' => (int) $case->referral_id, 'facility_name' => $case->facility_name, 'status' => $case->referral_status,
        ];

        return $data;
    }

    private function adminEmergencyMetrics(): array
    {
        $activeCount = DB::table('emergency_cases')->whereIn('status', ['open', 'acknowledged', 'triaged', 'monitoring', 'referred'])->count();
        $ackTimes = DB::table('emergency_cases')->whereNotNull('acknowledged_at')->get(['created_at', 'acknowledged_at'])
            ->map(fn (object $row): int => max(0, Carbon::parse($row->created_at)->diffInSeconds(Carbon::parse($row->acknowledged_at), false)))->all();
        $shareTimes = DB::table('share_grants')->join('emergency_cases', 'emergency_cases.id', '=', 'share_grants.emergency_case_id')
            ->whereNotNull('share_grants.emergency_case_id')->get([
                'emergency_cases.created_at as case_created_at', 'share_grants.created_at as shared_at',
            ])->map(fn (object $row): int => max(0, Carbon::parse($row->case_created_at)->diffInSeconds(Carbon::parse($row->shared_at), false)))->all();

        return [
            'active_count' => (int) $activeCount,
            'median_ack_seconds' => $this->median($ackTimes),
            'median_secure_share_seconds' => $this->median($shareTimes),
        ];
    }

    private function median(array $values): ?int
    {
        if ($values === []) return null;
        sort($values, SORT_NUMERIC);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? (int) $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    private function canOperateEmergencies(int $userId): bool
    {
        return app(ModulePermissionService::class)->isAdministrator($userId)
            || $this->hasActiveRole($userId, 7);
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
            'acknowledged_by_name' => $case->acknowledged_by_name ?? null,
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
        $data['patient'] = DB::table('users')->where('id', $case->patient_id)->first(['id', 'name', 'phone']);
        $data['region_name'] = DB::table('patient_profiles')->leftJoin('regions', 'regions.id', '=', 'patient_profiles.region_id')
            ->where('patient_profiles.user_id', $case->patient_id)->value('regions.name');
        $data['emergency_contacts'] = DB::table('emergency_contacts')->where('patient_id', $case->patient_id)
            ->whereNotNull('authorized_at')->orderBy('id')
            ->get(['id', 'name', 'relationship', 'phone', 'authorized_at']);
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
            ->leftJoin('facilities', 'facilities.id', '=', 'referrals.destination_facility_id')
            ->where('referrals.emergency_case_id', $caseId)
            ->orderByDesc('referrals.id')
            ->get(['referrals.id', 'referrals.destination_facility_id', 'facilities.name as facility_name', 'referrals.status', 'referrals.created_at'])
            ->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'facility_id' => (int) $item->destination_facility_id,
                'facility_name' => $item->facility_name,
                'status' => $item->status,
                'created_at' => $item->created_at,
            ])->all();
        $data['events'] = DB::table('emergency_case_events')
            ->leftJoin('users as event_actors', 'event_actors.id', '=', 'emergency_case_events.actor_id')
            ->where('emergency_case_events.emergency_case_id', $caseId)
            ->orderBy('emergency_case_events.id')
            ->get(['emergency_case_events.event_type', 'emergency_case_events.actor_id', 'event_actors.name as actor_name', 'emergency_case_events.details', 'emergency_case_events.created_at'])
            ->map(fn (object $event): array => [
                'type' => $event->event_type,
                'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                'actor_name' => $event->actor_name,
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
