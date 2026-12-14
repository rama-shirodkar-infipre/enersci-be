<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminExportController extends Controller
{
    /** Generate and download a CSV export for an administrator. */
    public function store(Request $request, PlatformConfigurationService $configuration): JsonResponse|StreamedResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'resource_type' => ['required', Rule::in(['consultations', 'clinicians', 'emergencies', 'facilities', 'patients'])],
            'format_code' => ['required', 'string', 'exists:export_formats,code'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'filters' => ['sometimes', 'array'],
            'filters.date_from' => ['nullable', 'date_format:Y-m-d'],
            'filters.date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filters.date_from'],
            'filters.state' => ['nullable', 'string', 'max:40'],
        ]);

        $format = DB::table('export_formats')
            ->where('code', $validated['format_code'])
            ->where('is_active', true)
            ->first();
        if (! $format || $format->code !== 'csv') {
            return response()->json(['message' => 'Choose an active CSV export format.'], 422);
        }

        $filters = $validated['filters'] ?? [];
        $export = $this->buildExportQuery($validated['resource_type'], $filters);
        $maskSensitiveData = $configuration->maskExportData();
        $exportId = DB::transaction(function () use ($request, $validated, $filters, $format): int {
            $now = now();
            $exportId = DB::table('export_requests')->insertGetId([
                'requester_id' => $request->user()->id,
                'resource_type' => $validated['resource_type'],
                'filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                'format_id' => $format->id,
                'reason' => $validated['reason'],
                'state' => 'completed',
                'upload_id' => null,
                'expires_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('audit_events')->insert([
                'actor_id' => $request->user()->id,
                'action' => 'admin.export.generated',
                'resource_type' => 'export_request',
                'resource_id' => (string) $exportId,
                'purpose' => $validated['reason'],
                'ip_address' => $request->ip(),
                'details' => json_encode([
                    'resource_type' => $validated['resource_type'],
                    'filters' => $filters,
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            return $exportId;
        });

        return response()->streamDownload(function () use ($export, $maskSensitiveData): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $export['headers'], ',', '"', '');

            foreach ($export['query']->cursor() as $row) {
                $values = [];
                foreach ($export['headers'] as $header) {
                    $value = $row->{$header} ?? null;
                    if ($maskSensitiveData) {
                        $value = $this->maskSensitiveValue($header, $value);
                    }
                    $values[] = $this->safeCsvValue($value);
                }
                fputcsv($output, $values, ',', '"', '');
            }

            fclose($output);
        }, $validated['resource_type'].'-'.$exportId.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** Show an administrator the history of their export requests. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $exports = DB::table('export_requests')
            ->join('export_formats', 'export_formats.id', '=', 'export_requests.format_id')
            ->where('export_requests.requester_id', $request->user()->id)
            ->select(
                'export_requests.id',
                'export_requests.resource_type',
                'export_requests.filters',
                'export_requests.reason',
                'export_requests.state',
                'export_requests.created_at',
                'export_formats.code as format_code',
            )
            ->orderByDesc('export_requests.id')
            ->paginate(20);

        return response()->json($exports);
    }

    /** @param array{date_from?: string|null, date_to?: string|null, state?: string|null} $filters
     * @return array{query: Builder, headers: list<string>}
     */
    private function buildExportQuery(string $resourceType, array $filters): array
    {
        $headers = match ($resourceType) {
            'consultations' => ['consultation_id', 'patient_id', 'patient_name', 'clinician_id', 'clinician_name', 'service_tier', 'status', 'requested_at', 'starts_at', 'ends_at'],
            'clinicians' => ['clinician_id', 'public_name', 'professional_title', 'status', 'account_status', 'created_at'],
            'emergencies' => ['emergency_id', 'patient_id', 'status', 'trigger_type', 'urgency', 'opened_at', 'acknowledged_at', 'resolved_at'],
            'facilities' => ['facility_id', 'facility_name', 'facility_type', 'region', 'district', 'active', 'verified_at', 'accepting_patients', 'created_at'],
            'patients' => ['patient_id', 'name', 'email', 'phone', 'account_status', 'identity_status', 'created_at'],
        };

        $query = match ($resourceType) {
            'consultations' => DB::table('consultations')
                ->join('service_tiers', 'service_tiers.id', '=', 'consultations.service_tier_id')
                ->join('users as patients', 'patients.id', '=', 'consultations.patient_id')
                ->leftJoin('users as clinicians', 'clinicians.id', '=', 'consultations.clinician_id')
                ->select(
                    'consultations.id as consultation_id',
                    'consultations.patient_id',
                    'patients.name as patient_name',
                    'consultations.clinician_id',
                    'clinicians.name as clinician_name',
                    'service_tiers.name as service_tier',
                    'consultations.state as status',
                    'consultations.requested_at',
                    'consultations.starts_at',
                    'consultations.ends_at',
                ),
            'clinicians' => DB::table('clinician_profiles')
                ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
                ->select(
                    'clinician_profiles.user_id as clinician_id',
                    'clinician_profiles.public_name',
                    'clinician_profiles.professional_title',
                    'clinician_profiles.verification_status as status',
                    'users.status as account_status',
                    'clinician_profiles.created_at',
                ),
            'emergencies' => DB::table('emergency_cases')
                ->join('emergency_trigger_types', 'emergency_trigger_types.id', '=', 'emergency_cases.trigger_type_id')
                ->leftJoin('emergency_urgency_levels', 'emergency_urgency_levels.id', '=', 'emergency_cases.urgency_id')
                ->select(
                    'emergency_cases.id as emergency_id',
                    'emergency_cases.patient_id',
                    'emergency_cases.status',
                    'emergency_trigger_types.name as trigger_type',
                    'emergency_urgency_levels.name as urgency',
                    'emergency_cases.created_at as opened_at',
                    'emergency_cases.acknowledged_at',
                    'emergency_cases.resolved_at',
                ),
            'facilities' => DB::table('facilities')
                ->join('facility_types', 'facility_types.id', '=', 'facilities.type_id')
                ->join('regions', 'regions.id', '=', 'facilities.region_id')
                ->leftJoin('districts', 'districts.id', '=', 'facilities.district_id')
                ->select(
                    'facilities.id as facility_id',
                    'facilities.name as facility_name',
                    'facility_types.name as facility_type',
                    'regions.name as region',
                    'districts.name as district',
                    'facilities.is_active as active',
                    'facilities.verified_at',
                    'facilities.accepting_patients',
                    'facilities.created_at',
                ),
            'patients' => DB::table('patient_profiles')
                ->join('users', 'users.id', '=', 'patient_profiles.user_id')
                ->select(
                    'patient_profiles.user_id as patient_id',
                    'users.name',
                    'users.email',
                    'users.phone',
                    'users.status as account_status',
                    'patient_profiles.identity_status',
                    'patient_profiles.created_at',
                ),
        };

        if (isset($filters['date_from'])) {
            $dateColumn = match ($resourceType) {
                'consultations' => 'consultations.requested_at',
                'clinicians' => 'clinician_profiles.created_at',
                'emergencies' => 'emergency_cases.created_at',
                'facilities' => 'facilities.created_at',
                'patients' => 'patient_profiles.created_at',
            };
            $query->whereDate($dateColumn, '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $dateColumn = match ($resourceType) {
                'consultations' => 'consultations.requested_at',
                'clinicians' => 'clinician_profiles.created_at',
                'emergencies' => 'emergency_cases.created_at',
                'facilities' => 'facilities.created_at',
                'patients' => 'patient_profiles.created_at',
            };
            $query->whereDate($dateColumn, '<=', $filters['date_to']);
        }

        if (isset($filters['state'])) {
            $stateColumn = match ($resourceType) {
                'consultations' => 'consultations.state',
                'clinicians' => 'clinician_profiles.verification_status',
                'emergencies' => 'emergency_cases.status',
                'facilities' => 'facilities.is_active',
                'patients' => 'patient_profiles.identity_status',
            };
            $stateValue = $resourceType === 'facilities'
                ? $filters['state'] === 'active'
                : $filters['state'];
            if ($resourceType === 'facilities' && ! in_array($filters['state'], ['active', 'inactive'], true)) {
                abort(422, 'For facilities, state must be active or inactive.');
            }
            $query->where($stateColumn, $stateValue);
        }

        return ['query' => $query, 'headers' => $headers];
    }

    private function safeCsvValue(mixed $value): string
    {
        $text = (string) ($value ?? '');
        if (preg_match('/^[\t\r ]*[=+\-@]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    private function maskSensitiveValue(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (in_array($field, ['patient_id'], true)) {
            return '***'.substr((string) $value, -4);
        }
        if (in_array($field, ['name', 'patient_name'], true)) {
            return '[MASKED]';
        }
        if (in_array($field, ['email', 'patient_email'], true)) {
            $parts = explode('@', (string) $value, 2);

            return count($parts) === 2 ? '***@'.$parts[1] : '[MASKED]';
        }
        if (in_array($field, ['phone', 'patient_phone'], true)) {
            return '***'.substr((string) $value, -4);
        }

        return $value;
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
}
