<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class EcgRecordingController extends Controller
{
    /** List own recordings or recordings the signed-in patient uploaded for a linked patient. */
    public function index(Request $request, ?int $patient = null): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        $patientId = $patient ?? $actorId;
        if (! $this->isPatient($actorId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }
        if ($patientId !== $actorId && ! $this->canUploadForFamily($actorId, $patientId)) {
            return response()->json(['message' => 'Linked patient not found.'], 404);
        }

        $recordings = $this->recordingQuery()
            ->where('ecg_recordings.patient_id', $patientId)
            ->when($patientId !== $actorId, fn ($query) => $query->where('ecg_recordings.uploaded_by', $actorId))
            ->orderByDesc('ecg_recordings.recorded_at')
            ->orderByDesc('ecg_recordings.id')
            ->paginate(20);

        return response()->json($recordings->through(
            fn (object $recording): array => $this->recordingData($recording),
        ));
    }

    /** Show one recording that belongs to the signed-in patient. */
    public function show(Request $request, int $recording): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate(['purpose' => ['nullable', 'string', 'max:255']]);
        $record = $this->recordingQuery()
            ->where('ecg_recordings.id', $recording)
            ->first();
        if (! $record) {
            return response()->json(['message' => 'ECG recording not found.'], 404);
        }

        $isOwner = (int) $record->patient_id === $userId && $this->isPatient($userId);
        $isAdmin = $this->isAdmin($userId);
        $isAssignedClinician = $this->isAssignedConsultationDoctor($recording, $userId);
        $shareGrant = $this->activeShareGrant($recording, $userId);
        if (! $isOwner && ! $isAdmin && ! $isAssignedClinician && ! $shareGrant) {
            return response()->json(['message' => 'ECG recording not found.'], 404);
        }
        if ($shareGrant && ! $isOwner) {
            if (empty($validated['purpose'])) {
                return response()->json(['message' => 'Add a purpose for viewing this shared ECG recording.'], 422);
            }
            if (! $this->matchesSharePurpose($shareGrant, $validated['purpose'])) {
                return response()->json(['message' => 'This ECG share is limited to the purpose recorded on the grant.'], 403);
            }
            $this->recordShareAccess((int) $shareGrant->id, $userId, 'view metadata: '.$validated['purpose']);
        }

        return response()->json(['data' => $this->recordingData($record, true)]);
    }

    /** List ECG recordings that another patient has shared with the signed-in clinician. */
    public function sharedWithMe(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($userId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $validated = $request->validate(['purpose' => ['required', 'string', 'max:255']]);
        $grants = DB::table('share_grants')
            ->join('share_data_categories', 'share_data_categories.id', '=', 'share_grants.category_id')
            ->join('ecg_recordings', 'ecg_recordings.id', '=', 'share_grants.resource_id')
            ->where('share_grants.recipient_id', $userId)
            ->whereColumn('share_grants.owner_id', 'ecg_recordings.patient_id')
            ->where('share_grants.resource_type', 'ecg_recording')
            ->where('share_data_categories.code', 'ecg_waveform')
            ->where('share_data_categories.is_active', true)
            ->where(fn ($query) => $query->whereNull('share_grants.purpose')->orWhere('share_grants.purpose', $validated['purpose']))
            ->where('ecg_recordings.state', 'available')
            ->whereNull('share_grants.revoked_at')
            ->where(fn ($query) => $query->whereNull('share_grants.expires_at')->orWhere('share_grants.expires_at', '>', now()))
            ->orderByDesc('share_grants.created_at')
            ->paginate(20, ['share_grants.id as share_grant_id', 'share_grants.resource_id']);

        return response()->json($grants->through(function (object $grant) use ($userId, $validated): array {
            $recording = $this->recordingQuery()->where('ecg_recordings.id', $grant->resource_id)->first();
            $this->recordShareAccess((int) $grant->share_grant_id, $userId, 'list shared recording: '.$validated['purpose']);

            return $this->recordingData($recording, true);
        }));
    }

    /** Create a recording manifest and an upload attempt before sending waveform bytes. */
    public function store(Request $request, PlatformConfigurationService $configuration, ?int $patient = null): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        $patientId = $patient ?? $actorId;
        $isFamilyUpload = $patientId !== $actorId;
        if (! $this->isPatient($actorId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }
        if ($isFamilyUpload && ! $this->canUploadForFamily($actorId, $patientId)) {
            return response()->json(['message' => 'Linked patient not found.'], 404);
        }
        if (! DB::table('patient_profiles')->where('user_id', $patientId)->exists()) {
            return response()->json(['message' => 'Complete your patient profile before uploading an ECG.'], 409);
        }
        if (! $this->hasUploadConsent($configuration, $actorId, $patientId, $isFamilyUpload)) {
            return $this->ecgConsentRequiredResponse();
        }

        $validated = $request->validate([
            'recording_uuid' => ['required', 'uuid'],
            'device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'device_profile_id' => ['nullable', 'integer', 'exists:ecg_device_profiles,id'],
            'recorded_at' => ['required', 'date', 'before_or_equal:now'],
            'device_offset_minutes' => ['nullable', 'integer', 'between:-840,840'],
            'lead_configuration' => ['required', 'string', 'max:80'],
            'sampling_rate' => ['required', 'integer', 'min:1', 'max:10000'],
            'speed_mm_s' => ['nullable', 'integer', Rule::in([25, 50])],
            'sample_count' => ['required', 'integer', 'min:1', 'max:100000000'],
            'duration_ms' => ['required', 'integer', 'min:1', 'max:86400000'],
            'units' => ['required', 'string', 'max:40'],
            'gain' => ['nullable', 'string', 'max:40'],
            'checksum' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
            'file_format' => ['required', Rule::in(['csv', 'txt', 'xml', 'json', 'bin', 'dat', 'edf'])],
            'capture_source' => ['required', Rule::in(['device', 'mobile', 'manual_import'])],
            'symptoms' => ['nullable', 'string', 'max:2000'],
            'heart_rate_bpm' => ['nullable', 'integer', 'between:20,300'],
            'battery_percent' => ['nullable', 'integer', 'between:0,100'],
            'quality_percent' => ['nullable', 'numeric', 'between:0,100'],
        ]);

        if ($isFamilyUpload && $validated['capture_source'] === 'device') {
            return response()->json(['message' => 'Import a file to add an ECG for a family member.'], 422);
        }

        $recordedAt = Carbon::parse($validated['recorded_at'])->utc();
        $manifestError = $this->validateDeviceManifest($validated, $patientId, $recordedAt);
        if ($manifestError instanceof JsonResponse) {
            return $manifestError;
        }

        $expectedDuration = (int) round(((int) $validated['sample_count'] * 1000) / (int) $validated['sampling_rate']);
        $allowedDifference = max(100, (int) round($expectedDuration * 0.05));
        if (abs($expectedDuration - (int) $validated['duration_ms']) > $allowedDifference) {
            return response()->json([
                'message' => 'The duration does not match the sample count and sampling rate.',
                'errors' => ['duration_ms' => ['Check the sample count, sampling rate, and duration.']],
            ], 422);
        }

        $recordingUuid = strtolower($validated['recording_uuid']);
        $existing = DB::table('ecg_recordings')->where('recording_uuid', $recordingUuid)->first();
        if ($existing) {
            if ((int) $existing->patient_id !== $patientId
                || ($isFamilyUpload && (int) $existing->uploaded_by !== $actorId)) {
                return response()->json(['message' => 'This recording ID is not available.'], 409);
            }
            if (! $this->manifestMatches($existing, $validated, $recordedAt, $patientId)) {
                return response()->json(['message' => 'This recording ID was already used for a different recording.'], 409);
            }

            return response()->json(['data' => $this->recordingData($this->recordingQuery()->where('ecg_recordings.id', $existing->id)->first(), ! $isFamilyUpload)]);
        }

        $recordingId = DB::transaction(function () use ($validated, $actorId, $patientId, $isFamilyUpload, $recordedAt, $recordingUuid): int {
            $now = now();
            $recordingId = DB::table('ecg_recordings')->insertGetId([
                'recording_uuid' => $recordingUuid,
                'patient_id' => $patientId,
                'uploaded_by' => $isFamilyUpload ? $actorId : null,
                'device_id' => $validated['device_id'] ?? null,
                'device_profile_id' => $validated['device_profile_id'] ?? null,
                'recorded_at' => $recordedAt,
                'device_offset_minutes' => $validated['device_offset_minutes'] ?? null,
                'lead_configuration' => $validated['lead_configuration'],
                'sampling_rate' => $validated['sampling_rate'],
                'speed_mm_s' => $validated['speed_mm_s'] ?? null,
                'sample_count' => $validated['sample_count'],
                'duration_ms' => $validated['duration_ms'],
                'units' => $validated['units'],
                'gain' => $validated['gain'] ?? null,
                'checksum' => strtolower($validated['checksum']),
                'file_format' => strtolower($validated['file_format']),
                'signal_quality' => 'pending',
                'state' => 'uploading',
                'capture_source' => $validated['capture_source'],
                'symptoms' => $validated['symptoms'] ?? null,
                'heart_rate_bpm' => $validated['heart_rate_bpm'] ?? null,
                'battery_percent' => $validated['battery_percent'] ?? null,
                'quality_percent' => $validated['quality_percent'] ?? null,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('ecg_upload_attempts')->insert([
                'recording_id' => $recordingId,
                'attempt_number' => 1,
                'state' => 'started',
                'error_code' => null,
                'started_at' => $now,
                'completed_at' => null,
                'created_at' => $now,
            ]);

            $this->recordAudit($actorId, 'ecg.recording.created', 'ecg_recording', $recordingId);

            return $recordingId;
        });

        $record = $this->recordingQuery()->where('ecg_recordings.id', $recordingId)->first();

        return response()->json(['data' => $this->recordingData($record)], 201);
    }

    /** Upload and validate waveform bytes, or retry a failed upload using the same recording ID. */
    public function complete(Request $request, int $recording, PlatformConfigurationService $configuration): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->isPatient($actorId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'waveform' => ['required', 'file', 'max:51200', 'extensions:csv,txt,xml,json,bin,dat,edf', 'mimetypes:text/plain,text/csv,application/json,application/xml,text/xml,application/octet-stream,application/edf'],
        ]);
        $file = $validated['waveform'];
        $actualChecksum = strtolower(hash_file('sha256', $file->getRealPath()));
        $storedPath = null;
        $authorizedPatientId = null;

        try {
            $result = DB::transaction(function () use ($recording, $actorId, $configuration, $file, $actualChecksum, &$storedPath, &$authorizedPatientId): array|JsonResponse {
                $record = DB::table('ecg_recordings')
                    ->where('id', $recording)
                    ->where(fn ($query) => $query->where('patient_id', $actorId)->orWhere('uploaded_by', $actorId))
                    ->lockForUpdate()
                    ->first();
                if (! $record) {
                    return response()->json(['message' => 'ECG recording not found.'], 404);
                }
                $patientId = (int) $record->patient_id;
                if ($patientId !== $actorId && ! $this->canUploadForFamily($actorId, $patientId)) {
                    return response()->json(['message' => 'ECG recording not found.'], 404);
                }
                if ($record->uploaded_by !== null
                    && ! $this->hasUploadConsent($configuration, $actorId, $patientId, true)) {
                    return $this->ecgConsentRequiredResponse();
                }

                if (! $this->fileExtensionMatchesFormat($file->getClientOriginalExtension(), $record->file_format)) {
                    return response()->json(['message' => 'The waveform file extension does not match its declared format.'], 422);
                }

                if ($record->state === 'available') {
                    $savedChecksum = DB::table('ecg_recording_artifacts')
                        ->join('uploads', 'uploads.id', '=', 'ecg_recording_artifacts.upload_id')
                        ->where('ecg_recording_artifacts.recording_id', $recording)
                        ->where('ecg_recording_artifacts.artifact_type', 'waveform')
                        ->value('uploads.sha256');

                    if ($savedChecksum !== null && hash_equals($savedChecksum, $actualChecksum)) {
                        return ['already_complete' => true];
                    }

                    return response()->json(['message' => 'This recording is already complete with different file bytes.'], 409);
                }

                if (! in_array($record->state, ['uploading', 'failed'], true)) {
                    return response()->json(['message' => 'This recording cannot accept an upload in its current state.'], 409);
                }
                $authorizedPatientId = $patientId;

                $attempt = DB::table('ecg_upload_attempts')
                    ->where('recording_id', $recording)
                    ->orderByDesc('attempt_number')
                    ->lockForUpdate()
                    ->first();

                if ($record->state === 'failed' || ! $attempt || $attempt->state !== 'started') {
                    $attemptNumber = $attempt ? ((int) $attempt->attempt_number + 1) : 1;
                    $attemptId = DB::table('ecg_upload_attempts')->insertGetId([
                        'recording_id' => $recording,
                        'attempt_number' => $attemptNumber,
                        'state' => 'started',
                        'error_code' => null,
                        'started_at' => now(),
                        'completed_at' => null,
                        'created_at' => now(),
                    ]);
                } else {
                    $attemptId = (int) $attempt->id;
                }

                DB::table('ecg_recordings')->where('id', $recording)->update([
                    'state' => 'uploading',
                    'updated_at' => now(),
                ]);

                if (! hash_equals(strtolower($record->checksum), $actualChecksum)) {
                    $this->failUpload($recording, $attemptId, 'checksum_mismatch');

                    return response()->json([
                        'message' => 'The uploaded file checksum does not match the recording manifest.',
                        'errors' => ['waveform' => ['Upload the original file whose SHA-256 checksum was included in the manifest.']],
                    ], 422);
                }

                $storedPath = $file->store('ecg-recordings/'.$patientId, 'local');
                if (! $storedPath) {
                    $this->failUpload($recording, $attemptId, 'storage_failed');

                    return response()->json(['message' => 'The waveform could not be stored. Retry the upload with the same recording ID.'], 500);
                }

                $now = now();
                $uploadId = DB::table('uploads')->insertGetId([
                    'owner_id' => $patientId,
                    'purpose' => 'ecg_waveform',
                    'disk' => 'local',
                    'path' => $storedPath,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size_bytes' => $file->getSize(),
                    'sha256' => $actualChecksum,
                    'scan_status' => 'pending',
                    'upload_status' => 'stored',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('ecg_recording_artifacts')->insert([
                    'recording_id' => $recording,
                    'upload_id' => $uploadId,
                    'artifact_type' => 'waveform',
                    'created_at' => $now,
                ]);
                DB::table('ecg_upload_attempts')->where('id', $attemptId)->update([
                    'state' => 'completed',
                    'error_code' => null,
                    'completed_at' => $now,
                ]);
                DB::table('ecg_recordings')->where('id', $recording)->update([
                    'state' => 'available',
                    'checksum' => $actualChecksum,
                    'version' => (int) $record->version + 1,
                    'updated_at' => $now,
                ]);

                $this->recordAudit($actorId, 'ecg.recording.uploaded', 'ecg_recording', $recording);

                return ['completed' => true];
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                Storage::disk('local')->delete($storedPath);
            }

            if ($authorizedPatientId !== null) {
                DB::table('ecg_recordings')->where('id', $recording)->where('patient_id', $authorizedPatientId)->whereIn('state', ['uploading', 'failed'])->update([
                    'state' => 'failed',
                    'updated_at' => now(),
                ]);
                DB::table('ecg_upload_attempts')->where('recording_id', $recording)->where('state', 'started')->update([
                    'state' => 'failed',
                    'error_code' => 'upload_processing_failed',
                    'completed_at' => now(),
                ]);
            }

            throw $exception;
        }

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $record = $this->recordingQuery()->where('ecg_recordings.id', $recording)->first();

        return response()->json(['data' => $this->recordingData($record, (int) $record->patient_id === $actorId)]);
    }

    private function canUploadForFamily(int $actorId, int $patientId): bool
    {
        return DB::table('patient_relationships')
            ->join('users', 'users.id', '=', 'patient_relationships.related_patient_id')
            ->join('relationship_types', 'relationship_types.id', '=', 'patient_relationships.relationship_type_id')
            ->where('patient_relationships.patient_id', $actorId)
            ->where('patient_relationships.related_patient_id', $patientId)
            ->where('patient_relationships.is_active', true)
            ->where('relationship_types.is_active', true)
            ->where('users.status', 'active')
            ->exists()
            && $this->isPatient($patientId);
    }

    private function hasUploadConsent(
        PlatformConfigurationService $configuration,
        int $actorId,
        int $patientId,
        bool $isFamilyUpload,
    ): bool {
        if (! $configuration->privacyEnabled('require_consent_before_ecg', true)) {
            return true;
        }

        if ($configuration->hasCurrentEcgConsent($patientId)) {
            return true;
        }

        // Family members added by a guardian may not have login credentials yet,
        // so the linked guardian's active consent satisfies family uploads.
        return $isFamilyUpload && $configuration->hasCurrentEcgConsent($actorId);
    }

    private function ecgConsentRequiredResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Accept the current ECG data processing policy before uploading an ECG.',
            'required_policy_type' => 'ecg_data_processing',
        ], 409);
    }

    /** List recordings for an administrator to monitor upload and quality states. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'state' => ['sometimes', Rule::in(['uploading', 'available', 'failed'])],
            'signal_quality' => ['sometimes', 'string', 'max:120'],
        ]);

        $query = $this->recordingQuery();
        if (isset($filters['state'])) {
            $query->where('ecg_recordings.state', $filters['state']);
        }
        if (isset($filters['signal_quality'])) {
            $qualities = array_values(array_unique(array_filter(array_map('trim', explode(',', $filters['signal_quality'])))));
            validator(['qualities' => $qualities], ['qualities' => ['required', 'array', 'min:1'], 'qualities.*' => [Rule::in(['pending', 'acceptable', 'poor', 'rejected', 'good'])]])->validate();
            $query->whereIn('ecg_recordings.signal_quality', $qualities);
        }

        $page = $query->orderByDesc('ecg_recordings.recorded_at')
            ->orderByDesc('ecg_recordings.id')
            ->paginate(20)
            ->through(fn (object $recording): array => $this->recordingData($recording, false, true));
        $pageData = $page->toArray();
        $pageData['global_counts'] = [
            'total' => DB::table('ecg_recordings')->count(),
            'needs_review_count' => DB::table('ecg_recordings')->whereIn('signal_quality', ['poor', 'rejected', 'pending'])->count(),
            'failed_count' => DB::table('ecg_recordings')->where('state', 'failed')->count(),
            'uploading_count' => DB::table('ecg_recordings')->where('state', 'uploading')->count(),
        ];

        return response()->json($pageData);
    }

    /** Admin detail including waveform manifest, upload attempts and linked consultations. */
    public function adminShow(Request $request, int $recording): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = $this->recordingQuery()->where('ecg_recordings.id', $recording)->first();
        if (! $record) {
            return response()->json(['message' => 'ECG recording not found.'], 404);
        }
        $data = $this->recordingData($record, true, true);
        $data['upload_attempts'] = DB::table('ecg_upload_attempts')->where('recording_id', $recording)->orderBy('attempt_number')->get()->map(fn (object $attempt): array => (array) $attempt)->all();
        $data['consultations'] = DB::table('consultation_ecg_recordings')
            ->join('consultations', 'consultations.id', '=', 'consultation_ecg_recordings.consultation_id')
            ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
            ->where('consultation_ecg_recordings.recording_id', $recording)
            ->get(['consultations.id', 'consultations.state', 'consultations.starts_at', 'consultations.ends_at', 'consultations.clinician_id', 'clinicians.name as clinician_name', 'consultation_ecg_recordings.created_at as linked_at'])
            ->map(fn (object $consultation): array => (array) $consultation)->all();

        return response()->json(['data' => $data]);
    }

    /** Device connection summary derived from the latest ECG activity and registered device inventory. */
    public function adminMonitoringSummary(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $all = (int) DB::table('devices')->count();
        $connected = (int) DB::table('devices')->whereExists(fn ($q) => $q->selectRaw('1')->from('ecg_recordings')->whereColumn('ecg_recordings.device_id', 'devices.id')->where('ecg_recordings.recorded_at', '>=', now()->subMinutes(15)))->count();
        $degraded = (int) DB::table('devices')->whereExists(fn ($q) => $q->selectRaw('1')->from('ecg_recordings')->whereColumn('ecg_recordings.device_id', 'devices.id')->whereBetween('ecg_recordings.recorded_at', [now()->subHours(24), now()->subMinutes(15)]))->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ecg_recordings')->whereColumn('ecg_recordings.device_id', 'devices.id')->where('ecg_recordings.recorded_at', '>=', now()->subMinutes(15)))->count();
        $offline = max(0, $all - $connected - $degraded);
        $peakDailyRecordings = (int) DB::table('ecg_recordings')
            ->where('recorded_at', '>=', now()->subDays(7))
            ->selectRaw('DATE(recorded_at) as recording_day, COUNT(*) as daily_total')
            ->groupBy('recording_day')
            ->orderByDesc('daily_total')
            ->value('daily_total');

        return response()->json(['data' => [
            'uptime_percent' => $all ? round((($connected + $degraded) / $all) * 100, 1) : 0,
            'connected_count' => $connected, 'degraded_count' => $degraded, 'offline_count' => $offline, 'total_devices' => $all,
            'expected_peak_recordings_per_day' => (int) ceil($peakDailyRecordings * 1.1),
            'telemetry_basis' => 'Derived from ECG recording activity: connected <=15m, degraded <=24h, offline >24h; expected peak is the highest daily count in the last 7 days plus a 10% capacity buffer. This is activity telemetry, not a gateway heartbeat.',
        ]]);
    }

    /** List ECG recordings attached to a consultation for its patient, doctor, or an admin. */
    public function consultationRecordings(Request $request, int $consultation): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $consultationRecord = DB::table('consultations')->where('id', $consultation)->first();
        if (! $consultationRecord) {
            return response()->json(['message' => 'Consultation not found.'], 404);
        }

        $isParticipant = (int) $consultationRecord->patient_id === $userId
            || (int) ($consultationRecord->created_by ?? 0) === $userId
            || ($consultationRecord->clinician_id !== null && (int) $consultationRecord->clinician_id === $userId && $this->isClinician($userId));
        if (! $isParticipant && ! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Consultation not found.'], 404);
        }

        $recordingIds = DB::table('consultation_ecg_recordings')
            ->where('consultation_id', $consultation)
            ->pluck('recording_id');

        $recordings = $this->recordingQuery()
            ->whereIn('ecg_recordings.id', $recordingIds)
            ->orderBy('ecg_recordings.recorded_at')
            ->get();

        return response()->json(['data' => $recordings->map(fn (object $recording): array => $this->recordingData($recording, true))]);
    }

    /** Download a waveform only to its patient, assigned consultation doctor, or an admin. */
    public function download(Request $request, int $recording): StreamedResponse|JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate(['purpose' => ['nullable', 'string', 'max:255']]);
        $record = DB::table('ecg_recordings')
            ->join('ecg_recording_artifacts', 'ecg_recording_artifacts.recording_id', '=', 'ecg_recordings.id')
            ->join('uploads', 'uploads.id', '=', 'ecg_recording_artifacts.upload_id')
            ->where('ecg_recordings.id', $recording)
            ->where('ecg_recording_artifacts.artifact_type', 'waveform')
            ->where('ecg_recordings.state', 'available')
            ->where('uploads.upload_status', 'stored')
            ->select('ecg_recordings.patient_id', 'uploads.disk', 'uploads.path', 'uploads.original_name')
            ->first();

        if (! $record) {
            return response()->json(['message' => 'ECG waveform not found.'], 404);
        }

        $isOwner = (int) $record->patient_id === $userId && $this->isPatient($userId);
        $isAdmin = $this->isAdmin($userId);
        $isAssignedClinician = $this->isAssignedConsultationDoctor($recording, $userId);
        $shareGrant = $this->activeShareGrant($recording, $userId);
        if (! $isOwner && ! $isAdmin && ! $isAssignedClinician && ! $shareGrant) {
            return response()->json(['message' => 'ECG waveform not found.'], 404);
        }
        if ($shareGrant && ! $isOwner) {
            if (empty($validated['purpose'])) {
                return response()->json(['message' => 'Add a purpose for downloading this shared ECG recording.'], 422);
            }
            if (! $this->matchesSharePurpose($shareGrant, $validated['purpose'])) {
                return response()->json(['message' => 'This ECG share is limited to the purpose recorded on the grant.'], 403);
            }
            $this->recordShareAccess((int) $shareGrant->id, $userId, 'download waveform: '.$validated['purpose']);
        }

        if (! Storage::disk($record->disk)->exists($record->path)) {
            return response()->json(['message' => 'ECG waveform file is missing.'], 404);
        }

        $this->recordAudit($userId, 'ecg.waveform.downloaded', 'ecg_recording', $recording);

        return Storage::disk($record->disk)->download(
            $record->path,
            $record->original_name,
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /** Download a WFDB format 212 recording as a readable CSV file. */
    public function downloadReadableCsv(Request $request, int $recording): StreamedResponse|JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate(['purpose' => ['nullable', 'string', 'max:255']]);
        $record = DB::table('ecg_recordings')
            ->join('ecg_recording_artifacts', 'ecg_recording_artifacts.recording_id', '=', 'ecg_recordings.id')
            ->join('uploads', 'uploads.id', '=', 'ecg_recording_artifacts.upload_id')
            ->where('ecg_recordings.id', $recording)
            ->where('ecg_recording_artifacts.artifact_type', 'waveform')
            ->where('ecg_recordings.state', 'available')
            ->where('uploads.upload_status', 'stored')
            ->select(
                'ecg_recordings.patient_id',
                'ecg_recordings.file_format',
                'ecg_recordings.sample_count',
                'ecg_recordings.sampling_rate',
                'uploads.disk',
                'uploads.path',
            )
            ->first();

        if (! $record) {
            return response()->json(['message' => 'ECG waveform not found.'], 404);
        }

        $isOwner = (int) $record->patient_id === $userId && $this->isPatient($userId);
        $isAdmin = $this->isAdmin($userId);
        $isAssignedClinician = $this->isAssignedConsultationDoctor($recording, $userId);
        $shareGrant = $this->activeShareGrant($recording, $userId);
        if (! $isOwner && ! $isAdmin && ! $isAssignedClinician && ! $shareGrant) {
            return response()->json(['message' => 'ECG waveform not found.'], 404);
        }
        if ($shareGrant && ! $isOwner) {
            if (empty($validated['purpose'])) {
                return response()->json(['message' => 'Add a purpose for downloading this shared ECG recording.'], 422);
            }
            if (! $this->matchesSharePurpose($shareGrant, $validated['purpose'])) {
                return response()->json(['message' => 'This ECG share is limited to the purpose recorded on the grant.'], 403);
            }
            $this->recordShareAccess((int) $shareGrant->id, $userId, 'download CSV: '.$validated['purpose']);
        }

        $storage = Storage::disk($record->disk);
        if ($record->file_format === 'csv') {
            if (! $storage->exists($record->path)) {
                return response()->json(['message' => 'ECG waveform file is missing.'], 404);
            }

            $stream = $storage->readStream($record->path);
            if (! is_resource($stream)) {
                return response()->json(['message' => 'ECG waveform file could not be opened.'], 404);
            }

            $this->recordAudit($userId, 'ecg.waveform.csv_downloaded', 'ecg_recording', $recording);

            return new StreamedResponse(function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            }, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="ecg-recording-'.$recording.'.csv"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if ($record->file_format !== 'dat') {
            return response()->json(['message' => 'CSV viewing is currently available for WFDB format 212 .dat and .csv files only.'], 422);
        }

        // Format 212 stores two 12-bit lead values in every group of three bytes.
        $expectedFileSize = (int) $record->sample_count * 3;
        if (! $storage->exists($record->path) || $storage->size($record->path) !== $expectedFileSize) {
            return response()->json(['message' => 'This file size does not match the WFDB format 212 recording details.'], 422);
        }

        $stream = $storage->readStream($record->path);
        if (! is_resource($stream)) {
            return response()->json(['message' => 'ECG waveform file could not be opened.'], 404);
        }

        $this->recordAudit($userId, 'ecg.waveform.csv_downloaded', 'ecg_recording', $recording);

        return new StreamedResponse(function () use ($stream, $record): void {
            $output = fopen('php://output', 'wb');
            fputcsv($output, ['sample_index', 'time_seconds', 'lead_1_adc', 'lead_2_adc']);

            $sampleIndex = 0;
            while (! feof($stream)) {
                $bytes = fread($stream, 3);
                if (strlen($bytes) !== 3) {
                    break;
                }

                $firstSample = (ord($bytes[1]) & 0x0F) << 8 | ord($bytes[0]);
                $secondSample = (ord($bytes[1]) & 0xF0) << 4 | ord($bytes[2]);

                if ($firstSample >= 2048) {
                    $firstSample -= 4096;
                }
                if ($secondSample >= 2048) {
                    $secondSample -= 4096;
                }

                fputcsv($output, [
                    $sampleIndex,
                    number_format($sampleIndex / (int) $record->sampling_rate, 6, '.', ''),
                    $firstSample,
                    $secondSample,
                ]);
                $sampleIndex++;
            }

            fclose($output);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ecg-recording-'.$recording.'.csv"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function validateDeviceManifest(array $manifest, int $patientId, Carbon $recordedAt): ?JsonResponse
    {
        $deviceId = $manifest['device_id'] ?? null;
        $profileId = $manifest['device_profile_id'] ?? null;

        if ($deviceId === null) {
            if ($profileId !== null || $manifest['capture_source'] === 'device') {
                return response()->json(['message' => 'A device recording must include an assigned device and its supported device profile.'], 422);
            }

            return null;
        }

        if ($profileId === null || $manifest['capture_source'] !== 'device') {
            return response()->json(['message' => 'Choose a device profile and use capture_source "device" for a device recording.'], 422);
        }

        $assignmentExists = DB::table('device_assignments')
            ->where('device_id', $deviceId)
            ->where('patient_id', $patientId)
            ->where('status', 'active')
            ->where('assigned_from', '<=', $recordedAt->toDateTimeString())
            ->where(fn ($query) => $query->whereNull('assigned_to')->orWhere('assigned_to', '>=', $recordedAt->toDateTimeString()))
            ->exists();
        if (! $assignmentExists) {
            return response()->json(['message' => 'This ECG device was not assigned to your account when the recording was made.'], 422);
        }

        $profile = DB::table('ecg_device_profiles')
            ->join('devices', 'devices.model_id', '=', 'ecg_device_profiles.model_id')
            ->where('devices.id', $deviceId)
            ->where('ecg_device_profiles.id', $profileId)
            ->where('ecg_device_profiles.is_active', true)
            ->where(fn ($query) => $query->whereNull('ecg_device_profiles.effective_from')->orWhere('ecg_device_profiles.effective_from', '<=', $recordedAt->toDateTimeString()))
            ->where(fn ($query) => $query->whereNull('ecg_device_profiles.effective_to')->orWhere('ecg_device_profiles.effective_to', '>=', $recordedAt->toDateTimeString()))
            ->first([
                'devices.id as device_id',
                'devices.firmware',
                'ecg_device_profiles.id as profile_id',
                'ecg_device_profiles.min_firmware',
                'ecg_device_profiles.max_firmware',
                'ecg_device_profiles.lead_configuration',
                'ecg_device_profiles.sampling_rate_min',
                'ecg_device_profiles.sampling_rate_max',
                'ecg_device_profiles.format_code',
            ]);

        if (! $profile) {
            return response()->json(['message' => 'This device profile is not active for the selected device and recording date.'], 422);
        }

        if ($profile->lead_configuration !== $manifest['lead_configuration']) {
            return response()->json(['message' => 'The lead configuration does not match the approved device profile.'], 422);
        }
        if ((int) $manifest['sampling_rate'] < (int) $profile->sampling_rate_min
            || (int) $manifest['sampling_rate'] > (int) $profile->sampling_rate_max) {
            return response()->json(['message' => 'The sampling rate is outside the approved device profile range.'], 422);
        }
        if (strcasecmp($profile->format_code, $manifest['file_format']) !== 0) {
            return response()->json(['message' => 'The file format does not match the approved device profile.'], 422);
        }
        if ($profile->min_firmware !== null
            && ($profile->firmware === null || version_compare($profile->firmware, $profile->min_firmware, '<'))) {
            return response()->json(['message' => 'The device firmware is older than the approved profile requires.'], 422);
        }
        if ($profile->max_firmware !== null
            && ($profile->firmware === null || version_compare($profile->firmware, $profile->max_firmware, '>'))) {
            return response()->json(['message' => 'The device firmware is newer than the approved profile supports.'], 422);
        }

        return null;
    }

    private function manifestMatches(object $record, array $manifest, Carbon $recordedAt, int $patientId): bool
    {
        return (int) $record->patient_id === $patientId
            && (int) $record->device_id === (isset($manifest['device_id']) ? (int) $manifest['device_id'] : 0)
            && (int) $record->device_profile_id === (isset($manifest['device_profile_id']) ? (int) $manifest['device_profile_id'] : 0)
            && Carbon::parse($record->recorded_at, 'UTC')->equalTo($recordedAt)
            && ($record->device_offset_minutes === null ? null : (int) $record->device_offset_minutes)
                === (isset($manifest['device_offset_minutes']) ? (int) $manifest['device_offset_minutes'] : null)
            && $record->lead_configuration === $manifest['lead_configuration']
            && (int) $record->sampling_rate === (int) $manifest['sampling_rate']
            && ($record->speed_mm_s === null ? null : (int) $record->speed_mm_s) === (isset($manifest['speed_mm_s']) ? (int) $manifest['speed_mm_s'] : null)
            && (int) $record->sample_count === (int) $manifest['sample_count']
            && (int) $record->duration_ms === (int) $manifest['duration_ms']
            && $record->units === $manifest['units']
            && $record->gain === ($manifest['gain'] ?? null)
            && hash_equals(strtolower($record->checksum), strtolower($manifest['checksum']))
            && $record->file_format === strtolower($manifest['file_format'])
            && $record->capture_source === $manifest['capture_source']
            && $record->symptoms === ($manifest['symptoms'] ?? null)
            && ($record->heart_rate_bpm === null ? null : (int) $record->heart_rate_bpm) === ($manifest['heart_rate_bpm'] ?? null)
            && ($record->battery_percent === null ? null : (int) $record->battery_percent) === ($manifest['battery_percent'] ?? null)
            && ($record->quality_percent === null ? null : (float) $record->quality_percent) === (isset($manifest['quality_percent']) ? (float) $manifest['quality_percent'] : null);
    }

    private function fileExtensionMatchesFormat(string $extension, string $format): bool
    {
        $allowedExtensions = [
            'csv' => ['csv'],
            'txt' => ['txt'],
            'xml' => ['xml'],
            'json' => ['json'],
            'bin' => ['bin', 'dat'],
            'dat' => ['dat'],
            'edf' => ['edf'],
        ];

        return in_array(strtolower($extension), $allowedExtensions[strtolower($format)] ?? [], true);
    }

    private function recordingQuery(): Builder
    {
        return DB::table('ecg_recordings')
            ->leftJoin('devices', 'devices.id', '=', 'ecg_recordings.device_id')
            ->leftJoin('device_models', 'device_models.id', '=', 'devices.model_id')
            ->leftJoin('device_vendors', 'device_vendors.id', '=', 'devices.vendor_id')
            ->leftJoin('ecg_device_profiles', 'ecg_device_profiles.id', '=', 'ecg_recordings.device_profile_id')
            ->leftJoin('users as patients', 'patients.id', '=', 'ecg_recordings.patient_id')
            ->leftJoin('patient_profiles', 'patient_profiles.user_id', '=', 'patients.id')
            ->leftJoin('regions', 'regions.id', '=', 'patient_profiles.region_id')
            ->select(
                'ecg_recordings.*',
                'patients.name as patient_name', 'patient_profiles.gender as patient_gender', 'patient_profiles.birth_date as patient_birth_date', 'regions.name as patient_region',
                'devices.id as linked_device_id',
                'devices.serial_number',
                'devices.vendor_device_id',
                'device_models.id as model_id',
                'device_models.code as model_code',
                'device_models.name as model_name',
                'device_vendors.id as vendor_id',
                'device_vendors.code as vendor_code',
                'device_vendors.name as vendor_name',
                'ecg_device_profiles.id as linked_profile_id',
                'ecg_device_profiles.profile_version',
                'ecg_device_profiles.format_code as profile_format_code',
            );
    }

    private function recordingData(object $recording, bool $includeWaveform = false, bool $includePatientDetails = false): array
    {
        $data = [
            'id' => (int) $recording->id,
            'recording_uuid' => $recording->recording_uuid,
            'patient_id' => (int) $recording->patient_id,
            'uploaded_by_family' => $recording->uploaded_by !== null,
            'heart_rate_bpm' => $recording->heart_rate_bpm === null ? null : (int) $recording->heart_rate_bpm,
            'battery_percent' => $recording->battery_percent === null ? null : (int) $recording->battery_percent,
            'quality_percent' => $recording->quality_percent === null ? null : (float) $recording->quality_percent,
            'device' => $recording->linked_device_id === null ? null : [
                'id' => (int) $recording->linked_device_id,
                'serial_number' => $recording->serial_number,
                'vendor_device_id' => $recording->vendor_device_id,
                'vendor' => [
                    'id' => (int) $recording->vendor_id,
                    'code' => $recording->vendor_code,
                    'name' => $recording->vendor_name,
                ],
                'model' => [
                    'id' => (int) $recording->model_id,
                    'code' => $recording->model_code,
                    'name' => $recording->model_name,
                ],
            ],
            'device_profile' => $recording->linked_profile_id === null ? null : [
                'id' => (int) $recording->linked_profile_id,
                'version' => $recording->profile_version,
                'format_code' => $recording->profile_format_code,
            ],
            'recorded_at' => $recording->recorded_at,
            'device_offset_minutes' => $recording->device_offset_minutes,
            'lead_configuration' => $recording->lead_configuration,
            'sampling_rate' => (int) $recording->sampling_rate,
            'speed_mm_s' => $recording->speed_mm_s === null ? null : (int) $recording->speed_mm_s,
            'sample_count' => (int) $recording->sample_count,
            'duration_ms' => (int) $recording->duration_ms,
            'units' => $recording->units,
            'gain' => $recording->gain,
            'checksum' => $recording->checksum,
            'file_format' => $recording->file_format,
            'signal_quality' => $recording->signal_quality,
            'state' => $recording->state,
            'capture_source' => $recording->capture_source,
            'symptoms' => $recording->symptoms,
            'version' => (int) $recording->version,
            'created_at' => $recording->created_at,
            'updated_at' => $recording->updated_at,
        ];

        if ($includePatientDetails) {
            $data['patient'] = [
                'id' => (int) $recording->patient_id,
                'name' => $recording->patient_name,
                'gender' => $recording->patient_gender,
                'birth_date' => $recording->patient_birth_date,
                'region' => $recording->patient_region,
            ];
        }

        if ($includeWaveform) {
            $waveform = DB::table('ecg_recording_artifacts')
                ->join('uploads', 'uploads.id', '=', 'ecg_recording_artifacts.upload_id')
                ->where('ecg_recording_artifacts.recording_id', $recording->id)
                ->where('ecg_recording_artifacts.artifact_type', 'waveform')
                ->first([
                    'uploads.id',
                    'uploads.original_name',
                    'uploads.mime_type',
                    'uploads.size_bytes',
                    'uploads.scan_status',
                    'uploads.upload_status',
                ]);
            $data['waveform'] = $waveform ? [
                'upload_id' => (int) $waveform->id,
                'original_name' => $waveform->original_name,
                'mime_type' => $waveform->mime_type,
                'size_bytes' => (int) $waveform->size_bytes,
                'scan_status' => $waveform->scan_status,
                'upload_status' => $waveform->upload_status,
                'download_url' => '/api/v1/me/ecg-recordings/'.$recording->id.'/waveform',
            ] : null;
        }

        return $data;
    }

    private function failUpload(int $recordingId, int $attemptId, string $errorCode): void
    {
        $now = now();
        DB::table('ecg_upload_attempts')->where('id', $attemptId)->update([
            'state' => 'failed',
            'error_code' => $errorCode,
            'completed_at' => $now,
        ]);
        DB::table('ecg_recordings')->where('id', $recordingId)->update([
            'state' => 'failed',
            'version' => DB::raw('version + 1'),
            'updated_at' => $now,
        ]);
    }

    private function isAssignedConsultationDoctor(int $recordingId, int $clinicianId): bool
    {
        return $this->isClinician($clinicianId)
            && DB::table('consultation_ecg_recordings')
                ->join('consultations', 'consultations.id', '=', 'consultation_ecg_recordings.consultation_id')
                ->where('consultation_ecg_recordings.recording_id', $recordingId)
                ->where('consultations.clinician_id', $clinicianId)
                ->exists();
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 3)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function isClinician(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 4)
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

    private function isVerifiedClinician(int $userId): bool
    {
        return DB::table('users')->where('id', $userId)->where('status', 'active')->exists()
            && $this->isClinician($userId)
            && DB::table('clinician_profiles')->where('user_id', $userId)
                ->where('verification_status', 'verified')->exists();
    }

    private function activeShareGrant(int $recordingId, int $recipientId): ?object
    {
        if (! $this->isVerifiedClinician($recipientId)) {
            return null;
        }

        return DB::table('share_grants')
            ->join('share_data_categories', 'share_data_categories.id', '=', 'share_grants.category_id')
            ->join('ecg_recordings', 'ecg_recordings.id', '=', 'share_grants.resource_id')
            ->where('share_grants.recipient_id', $recipientId)
            ->where('share_grants.resource_type', 'ecg_recording')
            ->where('share_grants.resource_id', $recordingId)
            ->whereColumn('share_grants.owner_id', 'ecg_recordings.patient_id')
            ->where('ecg_recordings.state', 'available')
            ->where('share_data_categories.code', 'ecg_waveform')
            ->where('share_data_categories.is_active', true)
            ->whereNull('share_grants.revoked_at')
            ->where(fn ($query) => $query->whereNull('share_grants.expires_at')->orWhere('share_grants.expires_at', '>', now()))
            ->first(['share_grants.id', 'share_grants.purpose']);
    }

    private function matchesSharePurpose(object $grant, string $purpose): bool
    {
        return $grant->purpose === null || hash_equals((string) $grant->purpose, trim($purpose));
    }

    private function recordShareAccess(int $grantId, int $userId, string $purpose): void
    {
        DB::table('share_access_events')->insert([
            'share_grant_id' => $grantId,
            'accessed_by' => $userId,
            'accessed_at' => now(),
            'purpose' => Str::limit($purpose, 255, ''),
            'created_at' => now(),
        ]);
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
