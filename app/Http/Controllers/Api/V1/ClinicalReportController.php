<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use App\Services\PlatformConfigurationService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        $structured = $this->structuredContent((string) $version->content, $version);

        $this->recordAccessEvent($request, (int) $report->id, 'clinical_report.viewed', [
            'consultation_id' => (int) $record->id,
            'version' => (int) $version->version_number,
            'access_type' => (int) $record->patient_id === (int) $userId ? 'patient_disclosure' : 'assigned_clinician_view',
        ]);

        return response()->json([
            'data' => [
                'id' => (int) $report->id,
                'consultation_id' => $record->id,
                'state' => $report->state,
                'version' => (int) $version->version_number,
                'content' => $version->content,
                'structured_content' => $structured,
                'clinical_finding' => $structured['clinical_finding'],
                'interpretation' => $structured['interpretation'],
                'recommendation' => $structured['recommendation'],
                'follow_up' => $structured['follow_up'],
                'signed_at' => $this->verificationTimestamp($version->signed_at),
                'released_at' => $this->verificationTimestamp($version->released_at),
                'created_at' => $version->created_at,
                'ecg_recording' => $this->ecgForConsultation((int) $record->id),
                'delivery' => $this->latestReportDelivery((int) $report->id),
                'deliveries' => $this->reportDeliveries((int) $report->id),
                'integrity' => $this->integrityStatus($version),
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
            'content' => ['nullable', 'string', 'min:1', 'max:100000', 'required_without_all:clinical_finding,interpretation,recommendation,follow_up'],
            'clinical_finding' => ['nullable', 'string', 'max:30000'],
            'interpretation' => ['nullable', 'string', 'max:30000'],
            'recommendation' => ['nullable', 'string', 'max:30000'],
            'follow_up' => ['nullable', 'string', 'max:30000'],
            'correction_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $stored = $this->storedContent($validated);
        if ($stored === null) {
            return response()->json(['message' => 'Provide report content or at least one structured report field.'], 422);
        }
        $content = $stored['content'];

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated, $stored, $content, $request): array|JsonResponse {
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
                'content' => $content,
                'content_sha256' => hash('sha256', $this->hashableContent($stored)),
                'clinical_finding' => $stored['clinical_finding'],
                'interpretation' => $stored['interpretation'],
                'recommendation' => $stored['recommendation'],
                'follow_up' => $stored['follow_up'],
                'correction_reason' => $validated['correction_reason'] ?? null,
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
                $validated['correction_reason'] ?? null,
                $nextVersion,
                $request,
            );

            return [
                'report' => DB::table('clinical_reports')->where('id', $report->id)->first(),
                'version' => DB::table('clinical_report_versions')
                    ->where('report_id', $report->id)
                    ->where('version_number', $reportVersion)
                    ->first(),
                'consultation_version' => $nextVersion,
                'content_sha256' => hash('sha256', $this->hashableContent($stored)),
                'structured_content' => [
                    'schema_version' => 1,
                    'clinical_finding' => $stored['clinical_finding'],
                    'interpretation' => $stored['interpretation'],
                    'recommendation' => $stored['recommendation'],
                    'follow_up' => $stored['follow_up'],
                ],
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
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated, $request): array|JsonResponse {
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

            $currentVersion = DB::table('clinical_report_versions')->where('report_id', $report->id)
                ->where('version_number', $report->current_version)->first();
            if (! $currentVersion || ! $this->integrityStatus($currentVersion)['verified']) {
                return response()->json(['message' => 'Report integrity verification failed. The report cannot be signed.'], 409);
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
                $validated['reason'] ?? null,
                $nextVersion,
                $request,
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
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($consultation, $clinicianId, $validated, $request): array|JsonResponse {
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

            $currentVersion = DB::table('clinical_report_versions')->where('report_id', $report->id)
                ->where('version_number', $report->current_version)->first();
            if (! $currentVersion || ! $this->integrityStatus($currentVersion)['verified']) {
                return response()->json(['message' => 'Report integrity verification failed. The report cannot be released.'], 409);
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
                $validated['reason'] ?? null,
                $nextVersion,
                $request,
                ['recipient_id' => (int) $record->patient_id, 'disclosure' => 'released_to_patient'],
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

    /** List current report versions for the administrator's clinical reports table. */
    public function adminIndex(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $filters = $request->validate([
            'patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'],
            'status' => ['sometimes', 'string', 'max:30'],
            'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('clinical_reports')
            ->join('consultations', 'consultations.id', '=', 'clinical_reports.consultation_id')
            ->join('users as patients', 'patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
            ->when(isset($filters['patient_id']), fn ($q) => $q->where('consultations.patient_id', $filters['patient_id']))
            ->when(isset($filters['status']), fn ($q) => $q->where('clinical_reports.state', $filters['status']))
            ->when(isset($filters['search']), fn ($q) => $q->where(fn ($search) => $search
                ->where('clinical_reports.id', 'like', '%'.$filters['search'].'%')
                ->orWhere('patients.name', 'like', '%'.$filters['search'].'%')
                ->orWhere('clinicians.name', 'like', '%'.$filters['search'].'%')))
            ->select('clinical_reports.id')
            ->orderByDesc('clinical_reports.updated_at');
        $page = $query->paginate($filters['per_page'] ?? 20);
        $page->getCollection()->transform(fn ($row) => $this->adminReportData((int) $row->id));

        return response()->json($page);
    }

    /** Return a complete current report detail, including linked ECG and delivery metadata. */
    public function adminShow(Request $request, int $report): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $this->adminReportData($report);
        $this->recordAccessEvent($request, $report, 'clinical_report.viewed', [
            'consultation_id' => $data['consultation_id'], 'version' => $data['version'], 'access_type' => 'admin_report_detail',
        ]);

        return response()->json(['data' => $data]);
    }

    /** Return report versions, field changes, lifecycle transitions, and access/disclosure history. */
    public function adminHistory(Request $request, int $report): JsonResponse
    {
        $this->requireAdmin($request);
        $record = $this->reportRecord($report);
        $this->recordAccessEvent($request, $report, 'clinical_report.history_viewed', [
            'consultation_id' => (int) $record->consultation_id, 'access_type' => 'admin_report_history',
        ]);
        $versions = DB::table('clinical_report_versions')->where('report_id', $report)
            ->orderBy('version_number')->get();
        $previous = null;
        $versionData = [];
        foreach ($versions as $version) {
            $structured = $this->structuredContent((string) $version->content, $version);
            $versionData[] = [
                'version' => (int) $version->version_number,
                'author_id' => (int) $version->author_id,
                'author_name' => DB::table('users')->where('id', $version->author_id)->value('name'),
                'author_role' => $this->actorRole((int) $version->author_id),
                'content' => (string) $version->content,
                'structured_content' => $structured,
                'created_at' => $version->created_at,
                'signed_at' => $this->verificationTimestamp($version->signed_at),
                'released_at' => $this->verificationTimestamp($version->released_at),
                'correction_reason' => $version->correction_reason,
                'integrity' => $this->integrityStatus($version),
                'field_changes' => $previous === null ? [] : $this->fieldChanges($previous, $structured),
            ];
            $previous = $structured;
        }

        return response()->json(['data' => [
            'report_id' => $report,
            'consultation_id' => (int) $record->consultation_id,
            'current_version' => $record->current_version === null ? null : (int) $record->current_version,
            'state' => $record->state,
            'versions' => $versionData,
            'events' => $this->reportHistoryEvents($report, (int) $record->consultation_id),
        ]]);
    }

    /** Generate a PDF of the stored clinical report and log its download. */
    public function downloadPdf(Request $request, int $report): StreamedResponse|JsonResponse
    {
        $this->requireAdmin($request);
        $data = $this->adminReportData($report);
        $this->recordAccessEvent($request, $report, 'clinical_report.pdf_downloaded', [
            'consultation_id' => $data['consultation_id'], 'version' => $data['version'], 'purpose' => 'clinical report PDF download',
        ]);
        $pdf = $this->pdfDocument($data);

        return response()->streamDownload(
            static function () use ($pdf): void { echo $pdf; },
            'clinical-report-'.$report.'-v'.$data['version'].'.pdf',
            ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /** Assemble all report fields used by both the detail endpoint and report register. */
    private function adminReportData(int $reportId): array
    {
        $row = DB::table('clinical_reports')->join('consultations', 'consultations.id', '=', 'clinical_reports.consultation_id')
            ->join('users as patients', 'patients.id', '=', 'consultations.patient_id')
            ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
            ->leftJoin('clinical_report_versions', function ($join): void {
                $join->on('clinical_report_versions.report_id', '=', 'clinical_reports.id')
                    ->on('clinical_report_versions.version_number', '=', 'clinical_reports.current_version');
            })->where('clinical_reports.id', $reportId)
            ->first([
                'clinical_reports.id', 'clinical_reports.consultation_id', 'clinical_reports.current_version', 'clinical_reports.state',
                'clinical_reports.created_at', 'clinical_reports.updated_at', 'consultations.patient_id', 'patients.name as patient_name',
                'consultations.clinician_id', 'clinicians.name as clinician_name', 'consultations.state as consultation_state',
                'consultations.starts_at', 'consultations.ends_at', 'consultations.requested_at',
                'clinical_report_versions.content', 'clinical_report_versions.author_id',
                'clinical_report_versions.signed_at', 'clinical_report_versions.released_at',
                'clinical_report_versions.created_at as version_created_at', 'clinical_report_versions.correction_reason',
                'clinical_report_versions.content_sha256',
                'clinical_report_versions.clinical_finding', 'clinical_report_versions.interpretation',
                'clinical_report_versions.recommendation', 'clinical_report_versions.follow_up',
            ]);
        abort_unless($row, 404, 'Clinical report not found.');
        $content = $row->content === null ? '' : (string) $row->content;
        $structured = $this->structuredContent($content, $row);
        $reportTargetMinutes = app(PlatformConfigurationService::class)->ruleMinutes('report_target', 30);
        $scheduledAt = $row->ends_at ?: $row->starts_at;
        $reportStart = $scheduledAt ?? $row->requested_at;
        $reportDueAt = $reportStart
            ? \Illuminate\Support\Carbon::parse($reportStart, $scheduledAt ? 'UTC' : config('app.timezone'))->addMinutes($reportTargetMinutes)
            : null;
        $version = (object) [
            'content' => $content, 'content_sha256' => $row->content_sha256,
            'clinical_finding' => $row->clinical_finding, 'interpretation' => $row->interpretation,
            'recommendation' => $row->recommendation, 'follow_up' => $row->follow_up,
        ];
        $ecg = $this->ecgForConsultation((int) $row->consultation_id);

        return [
            'id' => (int) $row->id,
            'consultation_id' => (int) $row->consultation_id,
            'current_version' => $row->current_version === null ? null : (int) $row->current_version,
            'version' => $row->current_version === null ? null : (int) $row->current_version,
            'state' => $row->state,
            'consultation_state' => $row->consultation_state,
            'consultation_ended_at' => $row->ends_at === null
                ? null
                : \Illuminate\Support\Carbon::parse($row->ends_at, 'UTC')->toIso8601String(),
            'report_target_minutes' => $reportTargetMinutes,
            'report_due_at' => $reportDueAt?->toIso8601String(),
            'report_overdue' => $reportDueAt !== null && now()->greaterThan($reportDueAt) && ! in_array($row->state, ['released', 'signed'], true),
            'patient_id' => (int) $row->patient_id,
            'patient_name' => $row->patient_name,
            'clinician_id' => $row->clinician_id === null ? null : (int) $row->clinician_id,
            'clinician_name' => $row->clinician_name,
            'author_id' => $row->author_id === null ? null : (int) $row->author_id,
            'author_name' => $row->author_id === null ? null : DB::table('users')->where('id', $row->author_id)->value('name'),
            'author_role' => $row->author_id === null ? null : $this->actorRole((int) $row->author_id),
            'content' => $content,
            'structured_content' => $structured,
            'clinical_finding' => $structured['clinical_finding'],
            'interpretation' => $structured['interpretation'],
            'recommendation' => $structured['recommendation'],
            'follow_up' => $structured['follow_up'],
            'correction_reason' => $row->correction_reason,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
            'version_created_at' => $row->version_created_at,
            'signed_at' => $this->verificationTimestamp($row->signed_at),
            'released_at' => $this->verificationTimestamp($row->released_at),
            'ecg_recording' => $ecg,
            'delivery' => $this->latestReportDelivery($reportId),
            'deliveries' => $this->reportDeliveries($reportId),
            'integrity' => $row->current_version === null ? ['algorithm' => 'sha256', 'status' => 'not_available', 'verified' => false] : $this->integrityStatus($version),
        ];
    }

    private function verificationTimestamp(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        // The sign and release actions write now() into offsetless DATETIME columns.
        return (new DateTimeImmutable($value, new DateTimeZone(config('app.timezone'))))
            ->format(DATE_ATOM);
    }

    private function reportRecord(int $reportId): object
    {
        $report = DB::table('clinical_reports')->where('id', $reportId)->first();
        abort_unless($report, 404, 'Clinical report not found.');

        return $report;
    }

    private function ecgForConsultation(int $consultationId): ?array
    {
        $recording = DB::table('consultation_ecg_recordings')
            ->join('ecg_recordings', 'ecg_recordings.id', '=', 'consultation_ecg_recordings.recording_id')
            ->where('consultation_ecg_recordings.consultation_id', $consultationId)
            ->orderByDesc('consultation_ecg_recordings.created_at')->orderByDesc('ecg_recordings.id')
            ->first([
                'ecg_recordings.id', 'ecg_recordings.recording_uuid', 'ecg_recordings.recorded_at', 'ecg_recordings.speed_mm_s',
                'ecg_recordings.sampling_rate', 'ecg_recordings.gain', 'ecg_recordings.heart_rate_bpm',
                'ecg_recordings.signal_quality', 'ecg_recordings.quality_percent', 'ecg_recordings.state',
            ]);
        if (! $recording) {
            return null;
        }

        return [
            'id' => (int) $recording->id,
            'recording_uuid' => $recording->recording_uuid,
            'recorded_at' => $recording->recorded_at,
            'speed_mm_s' => $recording->speed_mm_s === null ? null : (int) $recording->speed_mm_s,
            'sampling_rate' => (int) $recording->sampling_rate,
            'gain' => $recording->gain,
            'heart_rate_bpm' => $recording->heart_rate_bpm === null ? null : (int) $recording->heart_rate_bpm,
            'signal_quality' => $recording->signal_quality,
            'quality_percent' => $recording->quality_percent === null ? null : (float) $recording->quality_percent,
            'state' => $recording->state,
            'waveform_url' => url('/api/v1/me/ecg-recordings/'.$recording->id.'/waveform'),
            'readable_waveform_url' => url('/api/v1/me/ecg-recordings/'.$recording->id.'/readable'),
        ];
    }

    private function latestReportDelivery(int $reportId): ?array
    {
        return $this->reportDeliveries($reportId)[0] ?? null;
    }

    private function reportDeliveries(int $reportId): array
    {
        $report = DB::table('clinical_reports')->join('consultations', 'consultations.id', '=', 'clinical_reports.consultation_id')
            ->where('clinical_reports.id', $reportId)->first(['consultations.id as consultation_id', 'consultations.patient_id']);
        if (! $report) {
            return [];
        }
        return DB::table('notification_deliveries')->leftJoin('users', 'users.id', '=', 'notification_deliveries.user_id')
            ->leftJoin('notification_templates', 'notification_templates.id', '=', 'notification_deliveries.template_id')
            ->where('notification_deliveries.user_id', $report->patient_id)
            ->where('notification_deliveries.event_key', 'like', 'consultation:'.$report->consultation_id.':report-released:%')
            ->orderByDesc('notification_deliveries.id')->get([
                'notification_deliveries.id', 'notification_deliveries.event_key', 'notification_deliveries.channel',
                'notification_deliveries.state as delivery_state', 'notification_deliveries.created_at',
                'notification_deliveries.delivered_at', 'notification_deliveries.error_code',
                'notification_deliveries.user_id as recipient_id', 'users.name as recipient_name',
                'users.email as recipient_email', 'notification_templates.code as template_code',
            ])->map(fn ($delivery): array => (array) $delivery)->all();
    }

    /** Parse legacy plain text and the versioned structured JSON report contract. */
    private function structuredContent(string $content, ?object $version = null): array
    {
        $keys = ['clinical_finding', 'interpretation', 'recommendation', 'follow_up'];
        if ($version && collect($keys)->contains(fn (string $key) => $version->{$key} !== null)) {
            return ['schema_version' => 1] + array_combine($keys, array_map(fn (string $key) => $version->{$key}, $keys));
        }
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            $fields = $decoded['clinical_report'] ?? $decoded;

            return [
                'schema_version' => (int) ($decoded['schema_version'] ?? 1),
                'clinical_finding' => $fields['clinical_finding'] ?? $fields['finding'] ?? null,
                'interpretation' => $fields['interpretation'] ?? null,
                'recommendation' => $fields['recommendation'] ?? null,
                'follow_up' => $fields['follow_up'] ?? $fields['followup'] ?? null,
            ];
        }

        return [
            'schema_version' => 1,
            'clinical_finding' => $content !== '' ? $content : null,
            'interpretation' => null,
            'recommendation' => null,
            'follow_up' => null,
        ];
    }

    private function storedContent(array $validated): ?array
    {
        $keys = ['clinical_finding', 'interpretation', 'recommendation', 'follow_up'];
        $hasStructuredFields = collect($keys)->contains(fn (string $key) => array_key_exists($key, $validated));
        $fields = [];
        foreach ($keys as $key) {
            $fields[$key] = $hasStructuredFields ? ($validated[$key] ?? null) : null;
        }
        $legacyContent = trim((string) ($validated['content'] ?? ''));
        if ($hasStructuredFields) {
            if (collect($keys)->every(fn (string $key) => trim((string) ($fields[$key] ?? '')) === '') && $legacyContent === '') {
                return null;
            }
        }
        if ($legacyContent === '') {
            $legacyContent = implode("\n\n", array_filter([
                $fields['clinical_finding'] === null ? null : 'Clinical finding: '.$fields['clinical_finding'],
                $fields['interpretation'] === null ? null : 'Interpretation: '.$fields['interpretation'],
                $fields['recommendation'] === null ? null : 'Recommendation: '.$fields['recommendation'],
                $fields['follow_up'] === null ? null : 'Follow-up: '.$fields['follow_up'],
            ]));
        }

        return ['content' => $legacyContent] + $fields;
    }

    private function hashableContent(object|array $version): string
    {
        $get = fn (string $key) => is_array($version) ? ($version[$key] ?? null) : ($version->{$key} ?? null);

        return json_encode([
            'content' => (string) ($get('content') ?? ''),
            'clinical_finding' => $get('clinical_finding'),
            'interpretation' => $get('interpretation'),
            'recommendation' => $get('recommendation'),
            'follow_up' => $get('follow_up'),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function integrityStatus(object $version): array
    {
        $computed = hash('sha256', $this->hashableContent($version));
        $stored = $version->content_sha256 ?? null;
        $status = $stored === null ? 'legacy_unverified' : (hash_equals((string) $stored, $computed) ? 'verified' : 'mismatch');

        return ['algorithm' => 'sha256', 'status' => $status, 'verified' => $status === 'verified', 'stored_hash' => $stored, 'computed_hash' => $computed];
    }

    private function fieldChanges(array $before, array $after): array
    {
        $changes = [];
        foreach (['clinical_finding', 'interpretation', 'recommendation', 'follow_up'] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[] = ['field' => $field, 'before' => $before[$field] ?? null, 'after' => $after[$field] ?? null];
            }
        }

        return $changes;
    }

    private function reportHistoryEvents(int $reportId, int $consultationId): array
    {
        $lifecycle = DB::table('consultation_events')->leftJoin('users', 'users.id', '=', 'consultation_events.actor_id')
            ->where('consultation_events.consultation_id', $consultationId)
            ->where(fn ($q) => $q->where('consultation_events.event_type', 'consultation.report_due')
                ->orWhere('consultation_events.event_type', 'like', 'clinical_report.%'))
            ->orderBy('consultation_events.created_at')->get([
                'consultation_events.event_type', 'consultation_events.from_state', 'consultation_events.to_state',
                'consultation_events.actor_id', 'consultation_events.reason', 'consultation_events.version',
                'consultation_events.created_at', 'users.name as actor_name',
            ])->map(function ($event) use ($consultationId, $reportId): array {
                $action = $event->event_type === 'consultation.report_due' ? 'clinical_report.draft_saved' : $event->event_type;
                $auditEvent = DB::table('audit_events')->where('resource_type', 'clinical_report')
                    ->where('resource_id', (string) $reportId)->where('action', $action)
                    ->where('actor_id', $event->actor_id)
                    ->whereBetween('created_at', [
                        \Illuminate\Support\Carbon::parse($event->created_at)->subSeconds(5),
                        \Illuminate\Support\Carbon::parse($event->created_at)->addSeconds(5),
                    ])->orderByRaw('ABS(TIMESTAMPDIFF(SECOND, created_at, ?))', [$event->created_at])->first();
                $details = $auditEvent ? (json_decode((string) ($auditEvent->details ?? ''), true) ?: []) : [];

                return [
                    'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                    'actor_name' => $details['actor_name'] ?? $event->actor_name ?? 'System',
                    'actor_role' => $details['actor_role'] ?? ($event->actor_id === null ? 'System' : $this->actorRole((int) $event->actor_id)),
                    'action' => $action,
                    'operation' => $details['operation'] ?? str($action)->afterLast('.')->toString(),
                    'timestamp' => $event->created_at,
                    'reason' => $event->reason ?? $details['reason'] ?? null,
                    'details' => ['consultation_id' => $consultationId, 'from_state' => $event->from_state, 'to_state' => $event->to_state, 'version' => (int) $event->version],
                    'purpose' => $auditEvent->purpose ?? 'Clinical report workflow',
                    'source' => $details['source'] ?? 'consultation workflow', 'ip_address' => $auditEvent->ip_address ?? null,
                    'trace_id' => $auditEvent->trace_id ?? null, 'outcome' => $details['outcome'] ?? 'success',
                ];
            })->all();
        $access = DB::table('audit_events')->leftJoin('users', 'users.id', '=', 'audit_events.actor_id')
            ->where('audit_events.resource_type', 'clinical_report')->where('audit_events.resource_id', (string) $reportId)
            ->whereNotIn('audit_events.action', ['clinical_report.draft_saved', 'clinical_report.signed', 'clinical_report.released'])
            ->orderBy('audit_events.created_at')->get(['audit_events.*', 'users.name as actor_name'])
            ->map(function ($event): array {
                $details = json_decode((string) ($event->details ?? ''), true) ?: [];

                return [
                    'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                    'actor_name' => $event->actor_name ?? 'System',
                    'actor_role' => $details['actor_role'] ?? ($event->actor_id === null ? 'System' : $this->actorRole((int) $event->actor_id)),
                    'action' => $event->action,
                    'operation' => $details['operation'] ?? str($event->action)->afterLast('.')->toString(),
                    'timestamp' => $event->created_at,
                    'reason' => $details['reason'] ?? null,
                    'details' => $details,
                    'purpose' => $event->purpose,
                    'source' => $details['source'] ?? null,
                    'ip_address' => $event->ip_address,
                    'trace_id' => $event->trace_id,
                    'outcome' => $details['outcome'] ?? 'success',
                ];
            })->all();

        $ecgId = DB::table('consultation_ecg_recordings')->where('consultation_id', $consultationId)->value('recording_id');
        $ecgAccess = $ecgId === null ? [] : DB::table('audit_events')->leftJoin('users', 'users.id', '=', 'audit_events.actor_id')
            ->where('audit_events.resource_type', 'ecg_recording')->where('audit_events.resource_id', (string) $ecgId)
            ->orderBy('audit_events.created_at')->get(['audit_events.*', 'users.name as actor_name'])
            ->map(function ($event): array {
                $details = json_decode((string) ($event->details ?? ''), true) ?: [];

                return [
                    'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                    'actor_name' => $event->actor_name ?? 'System',
                    'actor_role' => $details['actor_role'] ?? ($event->actor_id === null ? 'System' : $this->actorRole((int) $event->actor_id)),
                    'action' => $event->action, 'operation' => $details['operation'] ?? str($event->action)->afterLast('.')->toString(),
                    'timestamp' => $event->created_at, 'reason' => $details['reason'] ?? null, 'details' => $details,
                    'purpose' => $event->purpose, 'source' => $details['source'] ?? null, 'ip_address' => $event->ip_address,
                    'trace_id' => $event->trace_id, 'outcome' => $details['outcome'] ?? 'success',
                    'related_resource_type' => 'ecg_recording', 'related_resource_id' => (string) $event->resource_id,
                ];
            })->all();
        $events = [...$lifecycle, ...$access, ...$ecgAccess];
        usort($events, fn (array $a, array $b) => strcmp((string) $a['timestamp'], (string) $b['timestamp']));

        return $events;
    }

    private function actorRole(int $userId): string
    {
        return DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)->where('roles.is_active', true)
            ->where(fn ($q) => $q->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->orderBy('roles.name')->value('roles.name') ?? 'Unknown';
    }

    private function recordAccessEvent(Request $request, int $reportId, string $action, array $details = []): void
    {
        $actorId = (int) $request->user()->id;
        $traceId = substr((string) ($request->header('X-Trace-Id') ?: \Illuminate\Support\Str::uuid()), 0, 100);
        $source = substr((string) ($request->header('X-Source') ?: ($request->userAgent() ?: 'api')), 0, 255);
        $details += [
            'actor_name' => $request->user()->name,
            'actor_role' => $this->actorRole($actorId),
            'operation' => str($action)->afterLast('.')->toString(),
            'source' => $source,
            'outcome' => 'success',
        ];
        DB::table('audit_events')->insert([
            'actor_id' => $actorId, 'action' => $action, 'resource_type' => 'clinical_report',
            'resource_id' => (string) $reportId, 'purpose' => $details['purpose'] ?? 'Clinical report access',
            'ip_address' => $request->ip(), 'trace_id' => $traceId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    private function requireAdmin(Request $request): void
    {
        if ($request->attributes->get('module_permission_authorized')) {
            return;
        }

        abort_unless($this->hasActiveRole((int) $request->user()->id, 2), 403, 'Admin access is required.');
    }

    /** Create a minimal, valid PDF containing the persisted report data. */
    private function pdfDocument(array $report): string
    {
        $ecg = $report['ecg_recording'] ?? [];
        $structured = $report['structured_content'];
        $formatVerificationTime = fn (?string $value): ?string => $value === null
            ? null
            : (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d/M/Y h:i A').' IST';
        $lines = [
            'ENERSCI - ECG CLINICAL REPORT',
            'Report: '.$report['id'].'  Version: '.($report['version'] ?? 'N/A').'  State: '.$report['state'],
            'Patient: '.$report['patient_name'].' ('.$report['patient_id'].')',
            'Cardiologist: '.($report['clinician_name'] ?? 'Not assigned'),
            'Consultation: '.$report['consultation_id'],
            'Created: '.($report['version_created_at'] ?? $report['created_at'] ?? 'N/A'),
            'Signed: '.($formatVerificationTime($report['signed_at']) ?? 'Not signed')
                .'  Released: '.($formatVerificationTime($report['released_at']) ?? 'Not released'),
            '', 'ECG RECORDING',
            'Recording ID: '.($ecg['id'] ?? 'Not linked'),
            'Recorded at: '.($ecg['recorded_at'] ?? 'N/A').'  Speed: '.(($ecg['speed_mm_s'] ?? null) ? $ecg['speed_mm_s'].' mm/s' : 'Not recorded'),
            'Gain: '.($ecg['gain'] ?? 'N/A').'  Heart rate: '.(($ecg['heart_rate_bpm'] ?? null) ? $ecg['heart_rate_bpm'].' BPM' : 'N/A'),
            'Signal quality: '.($ecg['signal_quality'] ?? 'N/A').' '.(($ecg['quality_percent'] ?? null) !== null ? '('.$ecg['quality_percent'].'%)' : ''),
            '', 'CLINICAL FINDING', (string) ($structured['clinical_finding'] ?? 'Not provided'),
            '', 'INTERPRETATION', (string) ($structured['interpretation'] ?? 'Not provided'),
            '', 'RECOMMENDATION', (string) ($structured['recommendation'] ?? 'Not provided'),
            '', 'FOLLOW-UP', (string) ($structured['follow_up'] ?? 'Not provided'),
            '', 'Integrity SHA-256: '.($report['integrity']['computed_hash'] ?? 'Not available'),
        ];
        $wrapped = [];
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap((string) $line, 92, "\n", true)) as $part) {
                $wrapped[] = $part;
            }
        }
        $pageLines = array_chunk($wrapped, 50);
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        foreach ($pageLines as $index => $contentLines) {
            $pageObject = 4 + ($index * 2);
            $streamObject = $pageObject + 1;
            $kids[] = $pageObject.' 0 R';
            $stream = "BT\n/F1 10 Tf\n50 790 Td\n14 TL\n";
            foreach ($contentLines as $line) {
                $text = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $line) ?: $line;
                $text = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
                $stream .= '('.$text.") Tj\nT*\n";
            }
            $stream .= "ET\n";
            $objects[$pageObject] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.$streamObject.' 0 R >>';
            $objects[$streamObject] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 ".$size."\n0000000000 65535 f \n";
        for ($number = 1; $number < $size; $number++) {
            $pdf .= sprintf('%010d 00000 n ', $offsets[$number] ?? 0)."\n";
        }
        $pdf .= 'trailer << /Size '.$size." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";

        return $pdf;
    }

    private function recordTransition(
        int $consultationId,
        string $eventType,
        ?string $fromState,
        string $toState,
        int $actorId,
        ?string $reason,
        int $version,
        Request $request,
        array $details = [],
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

        $reportId = DB::table('clinical_reports')->where('consultation_id', $consultationId)->value('id');
        if ($reportId !== null) {
            $action = $eventType === 'consultation.report_due' ? 'clinical_report.draft_saved' : $eventType;
            $this->recordAccessEvent($request, (int) $reportId, $action, [
                'consultation_id' => $consultationId, 'from_state' => $fromState, 'to_state' => $toState,
                'version' => $version, 'reason' => $reason, 'purpose' => 'Clinical report workflow',
                ...$details,
            ]);
        }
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
