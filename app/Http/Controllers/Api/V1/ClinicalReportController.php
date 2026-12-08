<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicalReportController extends Controller
{
    /** Return a report to its assigned clinician or to the patient after release. */
    public function show(Request $request, int $consultation): JsonResponse
    {
        $userId = $request->user()->id;
        $record = DB::table('consultations')->where('id', $consultation)->first();

        if (! $record || ! $this->isConsultationParticipant($record, $userId)) {
            return response()->json(['message' => 'Consultation not found.'], 404);
        }

        $isPatient = ((int) $record->patient_id === $userId || (int) ($record->created_by ?? 0) === $userId)
            && $this->hasActiveRole($userId, 3);
        if ($isPatient && $record->state !== 'report_released') {
            return response()->json(['message' => 'The report has not been released yet.'], 409);
        }

        $report = DB::table('clinical_reports')
            ->where('consultation_id', $record->id)
            ->first();

        if (! $report || $report->current_version === null) {
            return response()->json(['message' => 'The report has not been written yet.'], 404);
        }

        $version = DB::table('clinical_report_versions')
            ->where('report_id', $report->id)
            ->where('version_number', $report->current_version)
            ->first();

        if (! $version) {
            return response()->json(['message' => 'The current report version was not found.'], 404);
        }

        return response()->json([
            'data' => [
                'consultation_id' => $record->id,
                'state' => $report->state,
                'version' => (int) $version->version_number,
                'content' => $version->content,
                'signed_at' => $version->signed_at,
                'released_at' => $version->released_at,
                'created_at' => $version->created_at,
            ],
        ]);
    }

    /** Save a draft report for the completed consultation. */
    public function store(Request $request, int $consultation): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist account is required.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'content' => ['required', 'string', 'min:1', 'max:100000'],
        ]);

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if (! in_array($record->state, ['completed', 'report_due'], true)) {
                return response()->json(['message' => 'A completed consultation is required before writing a report.'], 409);
            }

            $report = DB::table('clinical_reports')
                ->where('consultation_id', $record->id)
                ->lockForUpdate()
                ->first();

            if (! $report || $report->state !== 'draft') {
                return response()->json(['message' => 'This report cannot be edited in its current state.'], 409);
            }

            $now = now();
            $reportVersion = (int) ($report->current_version ?? 0) + 1;

            DB::table('clinical_report_versions')->insert([
                'report_id' => $report->id,
                'version_number' => $reportVersion,
                'author_id' => $clinicianId,
                'content' => $validated['content'],
                'created_at' => $now,
            ]);

            DB::table('clinical_reports')->where('id', $report->id)->update([
                'current_version' => $reportVersion,
                'updated_at' => $now,
            ]);

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'report_due',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $eventType = $record->state === 'completed'
                ? 'consultation.report_due'
                : 'clinical_report.draft_saved';

            $this->recordTransition(
                (int) $record->id,
                $eventType,
                $record->state,
                'report_due',
                $clinicianId,
                null,
                $nextVersion,
            );

            return [
                'report' => DB::table('clinical_reports')->where('id', $report->id)->first(),
                'version' => DB::table('clinical_report_versions')
                    ->where('report_id', $report->id)
                    ->where('version_number', $reportVersion)
                    ->first(),
                'consultation_version' => $nextVersion,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result], 201);
    }

    /** Sign the current draft report. */
    public function sign(Request $request, int $consultation): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist account is required.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'report_version' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            $report = DB::table('clinical_reports')
                ->where('consultation_id', $record->id)
                ->lockForUpdate()
                ->first();

            if (! $report || $report->state !== 'draft'
                || (int) $report->current_version !== (int) $validated['report_version']) {
                return response()->json(['message' => 'The report has changed or is not a draft. Reload it and try again.'], 409);
            }

            $now = now();
            $updatedRows = DB::table('clinical_report_versions')
                ->where('report_id', $report->id)
                ->where('version_number', $report->current_version)
                ->whereNull('signed_at')
                ->whereNull('released_at')
                ->update(['signed_at' => $now]);

            if ($updatedRows !== 1) {
                return response()->json(['message' => 'This report version has already been signed.'], 409);
            }

            DB::table('clinical_reports')->where('id', $report->id)->update([
                'state' => 'signed',
                'updated_at' => $now,
            ]);

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $this->recordTransition(
                (int) $record->id,
                'clinical_report.signed',
                $record->state,
                $record->state,
                $clinicianId,
                null,
                $nextVersion,
            );

            return [
                'report' => DB::table('clinical_reports')->where('id', $report->id)->first(),
                'consultation_version' => $nextVersion,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result]);
    }

    /** Release the signed report to the patient. */
    public function release(Request $request, int $consultation): JsonResponse
    {
        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist account is required.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'report_version' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'report_due') {
                return response()->json(['message' => 'The consultation is not ready for report release.'], 409);
            }

            $report = DB::table('clinical_reports')
                ->where('consultation_id', $record->id)
                ->lockForUpdate()
                ->first();

            if (! $report || $report->state !== 'signed'
                || (int) $report->current_version !== (int) $validated['report_version']) {
                return response()->json(['message' => 'Sign the current report version before releasing it.'], 409);
            }

            $now = now();
            $updatedRows = DB::table('clinical_report_versions')
                ->where('report_id', $report->id)
                ->where('version_number', $report->current_version)
                ->whereNotNull('signed_at')
                ->whereNull('released_at')
                ->update(['released_at' => $now]);

            if ($updatedRows !== 1) {
                return response()->json(['message' => 'This report version has already been released.'], 409);
            }

            DB::table('clinical_reports')->where('id', $report->id)->update([
                'state' => 'released',
                'updated_at' => $now,
            ]);

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'report_released',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $this->recordTransition(
                (int) $record->id,
                'clinical_report.released',
                $record->state,
                'report_released',
                $clinicianId,
                null,
                $nextVersion,
            );

            return [
                'report' => DB::table('clinical_reports')->where('id', $report->id)->first(),
                'consultation_version' => $nextVersion,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $patientId = (int) DB::table('consultations')->where('id', $consultation)->value('patient_id');
        app(NotificationService::class)->notify(
            'clinical_report.released', [$patientId],
            'consultation:'.$consultation.':report-released:v'.$result['consultation_version'],
            ['consultation_id' => $consultation],
        );

        return response()->json(['data' => $result]);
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

    private function isConsultationParticipant(object $consultation, int $userId): bool
    {
        $isPatient = ((int) $consultation->patient_id === $userId || (int) ($consultation->created_by ?? 0) === $userId)
            && $this->hasActiveRole($userId, 3);
        $isClinician = (int) $consultation->clinician_id === $userId
            && $this->hasActiveRole($userId, 4)
            && $this->hasVerifiedClinicianProfile($userId);

        return $isPatient || $isClinician;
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

    private function isClinician(int $userId): bool
    {
        return $this->hasActiveRole($userId, 4);
    }

    private function hasVerifiedClinicianProfile(int $userId): bool
    {
        return DB::table('clinician_profiles')
            ->where('user_id', $userId)
            ->where('verification_status', 'verified')
            ->exists();
    }

    private function versionConflict(int $currentVersion): JsonResponse
    {
        return response()->json([
            'message' => 'This consultation has changed. Reload it and try again.',
            'current_version' => $currentVersion,
        ], 409);
    }
}
