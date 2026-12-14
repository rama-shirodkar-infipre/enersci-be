<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'gender' => ['nullable', 'string', 'max:30'],
            'blood_group' => ['nullable', 'string', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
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
                'gender' => $validated['gender'] ?? null,
                'blood_group' => $validated['blood_group'] ?? null,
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

    /** Return the complete patient profile view to an administrator. */
    public function profile(Request $request, int $patient): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        if (! $this->isPatient($patient)) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }

        $consultationIds = DB::table('consultations')
            ->where('patient_id', $patient)
            ->pluck('id');

        $paymentSummary = DB::table('ledger_entries')
            ->join('currencies', 'currencies.id', '=', 'ledger_entries.currency_id')
            ->whereIn('ledger_entries.consultation_id', $consultationIds)
            ->where('ledger_entries.entry_type', 'payment_captured')
            ->groupBy('currencies.id', 'currencies.code', 'currencies.minor_unit')
            ->select([
                'currencies.id as currency_id',
                'currencies.code as currency_code',
                'currencies.minor_unit',
                DB::raw('COUNT(ledger_entries.id) as payment_count'),
                DB::raw('SUM(ledger_entries.amount_minor) as total_minor'),
            ])
            ->get()
            ->map(fn (object $payment): array => [
                'currency' => [
                    'id' => (int) $payment->currency_id,
                    'code' => $payment->currency_code,
                    'minor_unit' => (int) $payment->minor_unit,
                ],
                'count' => (int) $payment->payment_count,
                'total_minor' => (int) $payment->total_minor,
            ])
            ->values();

        $recordings = DB::table('ecg_recordings')
            ->leftJoin('devices', 'devices.id', '=', 'ecg_recordings.device_id')
            ->leftJoin('device_models', 'device_models.id', '=', 'devices.model_id')
            ->leftJoin('device_vendors', 'device_vendors.id', '=', 'devices.vendor_id')
            ->where('ecg_recordings.patient_id', $patient)
            ->orderByDesc('ecg_recordings.recorded_at')
            ->orderByDesc('ecg_recordings.id')
            ->select([
                'ecg_recordings.id',
                'ecg_recordings.recording_uuid',
                'ecg_recordings.recorded_at',
                'ecg_recordings.lead_configuration',
                'ecg_recordings.sampling_rate',
                'ecg_recordings.sample_count',
                'ecg_recordings.duration_ms',
                'ecg_recordings.units',
                'ecg_recordings.gain',
                'ecg_recordings.file_format',
                'ecg_recordings.signal_quality',
                'ecg_recordings.state',
                'ecg_recordings.capture_source',
                'ecg_recordings.symptoms',
                'devices.id as device_id',
                'devices.serial_number as device_serial_number',
                'device_models.name as device_model',
                'device_vendors.name as device_vendor',
            ])
            ->selectSub(function ($query): void {
                $query->selectRaw('1')
                    ->from('ecg_recording_artifacts')
                    ->join('uploads', 'uploads.id', '=', 'ecg_recording_artifacts.upload_id')
                    ->whereColumn('ecg_recording_artifacts.recording_id', 'ecg_recordings.id')
                    ->where('ecg_recording_artifacts.artifact_type', 'waveform')
                    ->where('uploads.upload_status', 'stored')
                    ->limit(1);
            }, 'waveform_available')
            ->get()
            ->map(function (object $recording): array {
                return [
                    'id' => (int) $recording->id,
                    'recording_uuid' => $recording->recording_uuid,
                    'recorded_at' => $recording->recorded_at,
                    'lead_configuration' => $recording->lead_configuration,
                    'sampling_rate' => (int) $recording->sampling_rate,
                    'sample_count' => (int) $recording->sample_count,
                    'duration_ms' => (int) $recording->duration_ms,
                    'units' => $recording->units,
                    'gain' => $recording->gain,
                    'file_format' => $recording->file_format,
                    'signal_quality' => $recording->signal_quality,
                    'state' => $recording->state,
                    'capture_source' => $recording->capture_source,
                    'symptoms' => $recording->symptoms,
                    'device' => $recording->device_id === null ? null : [
                        'id' => (int) $recording->device_id,
                        'serial_number' => $recording->device_serial_number,
                        'model' => $recording->device_model,
                        'vendor' => $recording->device_vendor,
                    ],
                    'waveform' => $recording->waveform_available !== null && $recording->state === 'available' ? [
                        'available' => true,
                        'download_url' => '/api/v1/me/ecg-recordings/'.$recording->id.'/waveform',
                    ] : [
                        'available' => false,
                        'download_url' => null,
                    ],
                ];
            })
            ->values();

        $consultations = DB::table('consultations')
            ->leftJoin('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
            ->leftJoin('service_modes', 'service_modes.id', '=', 'consultations.service_mode_id')
            ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
            ->leftJoin('clinical_reports', 'clinical_reports.consultation_id', '=', 'consultations.id')
            ->leftJoin('clinical_report_versions', function ($join): void {
                $join->on('clinical_report_versions.report_id', '=', 'clinical_reports.id')
                    ->on('clinical_report_versions.version_number', '=', 'clinical_reports.current_version');
            })
            ->where('consultations.patient_id', $patient)
            ->orderByDesc('consultations.requested_at')
            ->orderByDesc('consultations.id')
            ->get([
                'consultations.id',
                'consultations.state',
                'consultations.version',
                'consultations.reason',
                'consultations.requested_at',
                'consultations.starts_at',
                'consultations.ends_at',
                'consultations.timezone',
                'service_tiers.code as service_tier_code',
                'service_tiers.name as service_tier_name',
                'service_modes.code as service_mode_code',
                'service_modes.name as service_mode_name',
                'clinicians.id as clinician_id',
                'clinicians.name as clinician_name',
                'clinical_reports.state as report_state',
                'clinical_reports.current_version as report_version',
                'clinical_report_versions.content as report_content',
                'clinical_report_versions.signed_at as report_signed_at',
                'clinical_report_versions.released_at as report_released_at',
                'clinical_report_versions.created_at as report_created_at',
            ])
            ->map(fn (object $consultation): array => [
                'id' => (int) $consultation->id,
                'state' => $consultation->state,
                'version' => (int) $consultation->version,
                'reason' => $consultation->reason,
                'requested_at' => $consultation->requested_at,
                'starts_at' => $consultation->starts_at,
                'ends_at' => $consultation->ends_at,
                'timezone' => $consultation->timezone,
                'service_tier' => $consultation->service_tier_code === null ? null : [
                    'code' => $consultation->service_tier_code,
                    'name' => $consultation->service_tier_name,
                ],
                'service_mode' => $consultation->service_mode_code === null ? null : [
                    'code' => $consultation->service_mode_code,
                    'name' => $consultation->service_mode_name,
                ],
                'clinician' => $consultation->clinician_id === null ? null : [
                    'id' => (int) $consultation->clinician_id,
                    'name' => $consultation->clinician_name,
                ],
                'report' => $consultation->report_state === null ? null : [
                    'state' => $consultation->report_state,
                    'version' => $consultation->report_version === null ? null : (int) $consultation->report_version,
                    'content' => $consultation->report_content,
                    'signed_at' => $consultation->report_signed_at,
                    'released_at' => $consultation->report_released_at,
                    'created_at' => $consultation->report_created_at,
                ],
            ])
            ->values();

        $medicalItems = DB::table('medical_items')
            ->join('medical_item_types', 'medical_item_types.id', '=', 'medical_items.type_id')
            ->leftJoin('measurement_units', 'measurement_units.id', '=', 'medical_items.unit_id')
            ->where('medical_items.patient_id', $patient)
            ->whereNull('medical_items.archived_at')
            ->orderByDesc('medical_items.created_at')
            ->orderByDesc('medical_items.id')
            ->get([
                'medical_items.id',
                'medical_items.label',
                'medical_items.onset_date',
                'medical_items.dose',
                'medical_items.frequency',
                'medical_items.severity',
                'medical_items.reaction',
                'medical_items.status',
                'medical_items.source',
                'medical_items.note',
                'medical_items.version',
                'medical_items.created_at',
                'medical_item_types.id as type_id',
                'medical_item_types.code as type_code',
                'medical_item_types.name as type_name',
                'measurement_units.code as unit_code',
                'measurement_units.name as unit_name',
                'measurement_units.symbol as unit_symbol',
            ])
            ->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'type' => [
                    'id' => (int) $item->type_id,
                    'code' => $item->type_code,
                    'name' => $item->type_name,
                ],
                'label' => $item->label,
                'onset_date' => $item->onset_date,
                'dose' => $item->dose,
                'frequency' => $item->frequency,
                'severity' => $item->severity,
                'reaction' => $item->reaction,
                'status' => $item->status,
                'source' => $item->source,
                'note' => $item->note,
                'unit' => $item->unit_code === null ? null : [
                    'code' => $item->unit_code,
                    'name' => $item->unit_name,
                    'symbol' => $item->unit_symbol,
                ],
                'version' => (int) $item->version,
                'created_at' => $item->created_at,
            ])
            ->values();

        $devices = DB::table('device_assignments')
            ->join('devices', 'devices.id', '=', 'device_assignments.device_id')
            ->join('device_models', 'device_models.id', '=', 'devices.model_id')
            ->join('device_vendors', 'device_vendors.id', '=', 'devices.vendor_id')
            ->leftJoin('facilities', 'facilities.id', '=', 'device_assignments.facility_id')
            ->where('device_assignments.patient_id', $patient)
            ->orderByDesc('device_assignments.assigned_from')
            ->get([
                'device_assignments.id as assignment_id',
                'device_assignments.assigned_from',
                'device_assignments.assigned_to',
                'device_assignments.status as assignment_status',
                'devices.id as device_id',
                'devices.serial_number',
                'devices.vendor_device_id',
                'devices.firmware',
                'devices.stock_status',
                'device_models.code as model_code',
                'device_models.name as model_name',
                'device_vendors.code as vendor_code',
                'device_vendors.name as vendor_name',
                'facilities.id as facility_id',
                'facilities.name as facility_name',
            ])
            ->map(fn (object $device): array => [
                'assignment' => [
                    'id' => (int) $device->assignment_id,
                    'assigned_from' => $device->assigned_from,
                    'assigned_to' => $device->assigned_to,
                    'status' => $device->assignment_status,
                ],
                'device' => [
                    'id' => (int) $device->device_id,
                    'serial_number' => $device->serial_number,
                    'vendor_device_id' => $device->vendor_device_id,
                    'firmware' => $device->firmware,
                    'stock_status' => $device->stock_status,
                    'model' => ['code' => $device->model_code, 'name' => $device->model_name],
                    'vendor' => ['code' => $device->vendor_code, 'name' => $device->vendor_name],
                ],
                'facility' => $device->facility_id === null ? null : [
                    'id' => (int) $device->facility_id,
                    'name' => $device->facility_name,
                ],
            ])
            ->values();

        $dataRightsRequests = DB::table('data_rights_requests')
            ->join('data_rights_request_types', 'data_rights_request_types.id', '=', 'data_rights_requests.request_type_id')
            ->leftJoin('users as handlers', 'handlers.id', '=', 'data_rights_requests.handler_id')
            ->where('data_rights_requests.user_id', $patient)
            ->orderByDesc('data_rights_requests.created_at')
            ->get([
                'data_rights_requests.id',
                'data_rights_requests.description',
                'data_rights_requests.identity_verified_at',
                'data_rights_requests.state',
                'data_rights_requests.decision',
                'data_rights_requests.retention_basis',
                'data_rights_requests.closed_at',
                'data_rights_requests.created_at',
                'data_rights_request_types.code as request_type_code',
                'data_rights_request_types.name as request_type_name',
                'handlers.id as handler_id',
                'handlers.name as handler_name',
            ])
            ->map(fn (object $item): array => [
                'id' => (int) $item->id,
                'request_type' => ['code' => $item->request_type_code, 'name' => $item->request_type_name],
                'description' => $item->description,
                'state' => $item->state,
                'decision' => $item->decision,
                'retention_basis' => $item->retention_basis,
                'identity_verified_at' => $item->identity_verified_at,
                'handler' => $item->handler_id === null ? null : [
                    'id' => (int) $item->handler_id,
                    'name' => $item->handler_name,
                ],
                'closed_at' => $item->closed_at,
                'created_at' => $item->created_at,
            ])
            ->values();

        return response()->json([
            'data' => [
                'patient' => $this->patientDetails($patient),
                'summary' => [
                    'ecg_recordings_count' => $recordings->count(),
                    'consultations_count' => $consultations->count(),
                    'upcoming_consultations_count' => $consultations->where('starts_at', '>', now()->toDateTimeString())
                        ->whereNotIn('state', ['completed', 'report_released', 'cancelled', 'declined', 'timed_out', 'no_show', 'expired'])
                        ->count(),
                    'payments' => $paymentSummary,
                ],
                'clinical_context' => ['medical_items' => $medicalItems],
                'ecg_recordings' => $recordings,
                'consultations' => $consultations,
                'devices' => $devices,
                'data_rights_requests' => $dataRightsRequests,
            ],
        ]);
    }

    /** Return a patient's recorded audit and domain events to an administrator. */
    public function history(Request $request, int $patient): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        if (! $this->isPatient($patient)) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }

        $perPage = $request->validate([
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])['per_page'] ?? 20;

        $consultationIds = DB::table('consultations')->where('patient_id', $patient)->pluck('id');
        $medicalItemIds = DB::table('medical_items')->where('patient_id', $patient)->pluck('id');
        $dataRightsRequestIds = DB::table('data_rights_requests')->where('user_id', $patient)->pluck('id');

        $relatedResourceIds = [
            'emergency_contact' => DB::table('emergency_contacts')->where('patient_id', $patient)->pluck('id'),
            'consent' => DB::table('consents')->where('user_id', $patient)->pluck('id'),
            'ecg_recording' => DB::table('ecg_recordings')->where('patient_id', $patient)->pluck('id'),
            'consultation' => $consultationIds,
            'device_assignment' => DB::table('device_assignments')->where('patient_id', $patient)->pluck('id'),
            'medical_item' => $medicalItemIds,
            'data_rights_request' => $dataRightsRequestIds,
            'emergency_case' => DB::table('emergency_cases')->where('patient_id', $patient)->pluck('id'),
            'referral' => DB::table('referrals')->where('patient_id', $patient)->pluck('id'),
        ];

        $auditEvents = DB::table('audit_events')
            ->leftJoin('users as actors', 'actors.id', '=', 'audit_events.actor_id')
            ->where(function (Builder $query) use ($patient, $relatedResourceIds): void {
                $query->where(function (Builder $query) use ($patient): void {
                    $query->where('audit_events.resource_type', 'patient')
                        ->where('audit_events.resource_id', (string) $patient);
                });

                foreach ($relatedResourceIds as $resourceType => $resourceIds) {
                    if ($resourceIds->isEmpty()) {
                        continue;
                    }

                    $query->orWhere(function (Builder $query) use ($resourceType, $resourceIds): void {
                        $query->where('audit_events.resource_type', $resourceType)
                            ->whereIn('audit_events.resource_id', $resourceIds);
                    });
                }
            })
            ->selectRaw(
                "CONCAT('audit:', audit_events.id) as event_key, 'audit' as source, audit_events.action as action, audit_events.resource_type as resource_type, audit_events.resource_id as resource_id, audit_events.actor_id as actor_id, actors.name as actor_name, audit_events.purpose as purpose, audit_events.details as details, audit_events.ip_address as ip_address, audit_events.trace_id as trace_id, audit_events.created_at as created_at",
            );

        $consultationEvents = DB::table('consultation_events')
            ->leftJoin('users as actors', 'actors.id', '=', 'consultation_events.actor_id')
            ->whereIn('consultation_events.consultation_id', $consultationIds)
            ->selectRaw(
                "CONCAT('consultation:', consultation_events.id) as event_key, 'consultation' as source, consultation_events.event_type as action, 'consultation' as resource_type, CAST(consultation_events.consultation_id AS CHAR) as resource_id, consultation_events.actor_id as actor_id, actors.name as actor_name, NULL as purpose, JSON_OBJECT('from_state', consultation_events.from_state, 'to_state', consultation_events.to_state, 'reason', consultation_events.reason, 'version', consultation_events.version) as details, NULL as ip_address, NULL as trace_id, consultation_events.created_at as created_at",
            );

        $dataRightsEvents = DB::table('data_rights_events')
            ->leftJoin('users as actors', 'actors.id', '=', 'data_rights_events.actor_id')
            ->whereIn('data_rights_events.request_id', $dataRightsRequestIds)
            ->selectRaw(
                "CONCAT('data-rights:', data_rights_events.id) as event_key, 'data_rights' as source, data_rights_events.event_type as action, 'data_rights_request' as resource_type, CAST(data_rights_events.request_id AS CHAR) as resource_id, data_rights_events.actor_id as actor_id, actors.name as actor_name, NULL as purpose, data_rights_events.details as details, NULL as ip_address, NULL as trace_id, data_rights_events.created_at as created_at",
            );

        $medicalItemEvents = DB::table('medical_item_revisions')
            ->leftJoin('users as actors', 'actors.id', '=', 'medical_item_revisions.changed_by')
            ->whereIn('medical_item_revisions.medical_item_id', $medicalItemIds)
            ->selectRaw(
                "CONCAT('medical-item:', medical_item_revisions.id) as event_key, 'medical_item' as source, medical_item_revisions.change_type as action, 'medical_item' as resource_type, CAST(medical_item_revisions.medical_item_id AS CHAR) as resource_id, medical_item_revisions.changed_by as actor_id, actors.name as actor_name, NULL as purpose, medical_item_revisions.item_snapshot as details, NULL as ip_address, NULL as trace_id, medical_item_revisions.created_at as created_at",
            );

        $waveformAccessEvents = DB::table('share_access_events')
            ->join('share_grants', 'share_grants.id', '=', 'share_access_events.share_grant_id')
            ->leftJoin('users as actors', 'actors.id', '=', 'share_access_events.accessed_by')
            ->where('share_grants.owner_id', $patient)
            ->where('share_grants.resource_type', 'ecg_recording')
            ->selectRaw(
                "CONCAT('ecg-access:', share_access_events.id) as event_key, 'ecg_access' as source, 'recording_accessed' as action, 'ecg_recording' as resource_type, CAST(share_grants.resource_id AS CHAR) as resource_id, share_access_events.accessed_by as actor_id, actors.name as actor_name, share_access_events.purpose as purpose, NULL as details, NULL as ip_address, NULL as trace_id, share_access_events.accessed_at as created_at",
            );

        $events = $auditEvents
            ->unionAll($consultationEvents)
            ->unionAll($dataRightsEvents)
            ->unionAll($medicalItemEvents)
            ->unionAll($waveformAccessEvents);

        $history = DB::query()
            ->fromSub($events, 'patient_history')
            ->orderByDesc('created_at')
            ->orderByDesc('event_key')
            ->paginate($perPage)
            ->through(fn (object $event): array => [
                'id' => $event->event_key,
                'source' => $event->source,
                'action' => $event->action,
                'resource' => [
                    'type' => $event->resource_type,
                    'id' => $event->resource_id,
                ],
                'actor' => $event->actor_id === null ? null : [
                    'id' => (int) $event->actor_id,
                    'name' => $event->actor_name,
                ],
                'purpose' => $event->purpose,
                'details' => $event->details === null ? null : json_decode($event->details, true),
                'ip_address' => $event->ip_address,
                'trace_id' => $event->trace_id,
                'occurred_at' => $event->created_at,
            ]);

        return response()->json($history);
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
            ->leftJoin('locales as preferred_locales', 'preferred_locales.id', '=', 'users.preferred_locale_id')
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
                'patient_profiles.gender', 'patient_profiles.blood_group',
                'patient_profiles.district_id', 'patient_profiles.address', 'patient_profiles.profile_version',
                'regions.code as region_code', 'regions.name as region_name',
                'preferred_locales.id as preferred_locale_id', 'preferred_locales.code as preferred_locale_code',
                'preferred_locales.name as preferred_locale_name',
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
            'gender' => $patient->gender,
            'blood_group' => $patient->blood_group,
            'region' => $patient->region_id === null ? null : [
                'id' => (int) $patient->region_id,
                'code' => $patient->region_code,
                'name' => $patient->region_name,
            ],
            'district_id' => $patient->district_id === null ? null : (int) $patient->district_id,
            'address' => $patient->address,
            'preferred_locale' => $patient->preferred_locale_id === null ? null : [
                'id' => (int) $patient->preferred_locale_id,
                'code' => $patient->preferred_locale_code,
                'name' => $patient->preferred_locale_name,
            ],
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
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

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
