<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    /** Show operational counts and filtered activity for an administrator. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $this->dashboardFilters($request);

        $clinicianCounts = DB::table('clinician_profiles')
            ->select('verification_status', DB::raw('COUNT(*) as total'))
            ->groupBy('verification_status')
            ->pluck('total', 'verification_status');
        $consultationCounts = $this->consultationQuery($filters)
            ->select('state', DB::raw('COUNT(*) as total'))
            ->groupBy('state')
            ->pluck('total', 'state');
        $emergencyCounts = DB::table('emergency_cases')
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $analytics = $this->dashboardAnalytics($filters);
        $todayFilters = $filters;
        $todayFilters['date_from'] = now()->toDateString();
        $todayFilters['date_to'] = now()->toDateString();
        $todayConsultationCounts = $this->consultationQuery($todayFilters)
            ->select('consultations.state', DB::raw('COUNT(*) as total'))
            ->groupBy('consultations.state')->pluck('total', 'state');
        $todayRecordings = $this->recordingQuery($todayFilters);
        $latestRecording = (clone $todayRecordings)
            ->leftJoin('users as dashboard_patients', 'dashboard_patients.id', '=', 'ecg_recordings.patient_id')
            ->orderByDesc('ecg_recordings.recorded_at')->select(
                'ecg_recordings.id', 'ecg_recordings.recorded_at', 'ecg_recordings.state',
                'ecg_recordings.signal_quality', 'ecg_recordings.heart_rate_bpm',
                'dashboard_patients.name as patient_name'
            )->first();
        $regionalActivity = $this->consultationQuery($filters)
            ->join('patient_profiles', 'patient_profiles.user_id', '=', 'consultations.patient_id')
            ->join('regions', 'regions.id', '=', 'patient_profiles.region_id')
            ->select('regions.name', DB::raw('COUNT(*) as consultations'))
            ->groupBy('regions.id', 'regions.name')->orderByDesc('consultations')->limit(5)->get();

        return response()->json([
            'data' => [
                'generated_at' => now()->toISOString(),
                'filters' => $filters,
                'accounts' => [
                    'total' => DB::table('users')->count(),
                    'active' => DB::table('users')->where('status', 'active')->count(),
                ],
                'patients' => [
                    'total' => DB::table('role_assignments')->where('role_id', 3)->distinct()->count('user_id'),
                    'verified' => DB::table('patient_profiles')->where('identity_status', 'verified')->count(),
                ],
                'clinicians' => [
                    'total' => DB::table('clinician_profiles')->count(),
                    'by_verification_status' => $clinicianCounts,
                    'pending_review' => (int) ($clinicianCounts['pending'] ?? 0),
                ],
                'consultations' => [
                    'total' => $consultationCounts->sum(),
                    'by_status' => $consultationCounts,
                    'today_total' => (int) $todayConsultationCounts->sum(),
                    'live_count' => (int) ($todayConsultationCounts['in_progress'] ?? 0),
                    'waiting_count' => (int) ($todayConsultationCounts['requested'] ?? 0),
                ],
                'today' => [
                    'ecg_recordings' => (int) (clone $todayRecordings)->count(),
                    'latest_recording' => $latestRecording ? (array) $latestRecording : null,
                ],
                'regional_activity' => $regionalActivity->map(fn (object $row): array => (array) $row)->all(),
                'emergencies' => [
                    'total' => DB::table('emergency_cases')->count(),
                    'open' => (int) ($emergencyCounts['open'] ?? 0),
                    'by_status' => $emergencyCounts,
                ],
                'facilities' => [
                    'total' => DB::table('facilities')->count(),
                    'active' => DB::table('facilities')->where('is_active', true)->count(),
                    'verified' => DB::table('facilities')->whereNotNull('verified_at')->count(),
                ],
                'referrals' => [
                    'total' => DB::table('referrals')->count(),
                    'waiting_for_facility' => DB::table('referrals')->where('status', 'submitted')->count(),
                ],
                'exports' => [
                    'total' => DB::table('export_requests')->count(),
                    'failed' => DB::table('export_requests')->where('state', 'failed')->count(),
                ],
                'analytics' => $analytics,
            ],
        ]);
    }

    /** Validate dashboard filters and turn the selected period into dates. */
    private function dashboardFilters(Request $request): array
    {
        $validated = $request->validate([
            'period' => ['sometimes', 'in:7d,30d,last_quarter,custom'],
            'date_from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'service_tier_id' => ['sometimes', 'integer', 'exists:service_tiers,id'],
            'facility_id' => ['sometimes', 'integer', 'exists:facilities,id'],
        ]);

        $period = $validated['period'] ?? '30d';
        if ($period === 'custom') {
            $dateFrom = $validated['date_from'];
            $dateTo = $validated['date_to'];
            if (Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) > 366) {
                abort(422, 'Custom dashboard date ranges cannot be longer than 366 days.');
            }
        } elseif ($period === '7d') {
            $dateFrom = now()->subDays(6)->toDateString();
            $dateTo = now()->toDateString();
        } elseif ($period === 'last_quarter') {
            $dateFrom = now()->startOfQuarter()->subQuarter()->toDateString();
            $dateTo = now()->startOfQuarter()->subDay()->toDateString();
        } else {
            $dateFrom = now()->subDays(29)->toDateString();
            $dateTo = now()->toDateString();
        }

        return [
            'period' => $period,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'region_id' => isset($validated['region_id']) ? (int) $validated['region_id'] : null,
            'service_tier_id' => isset($validated['service_tier_id']) ? (int) $validated['service_tier_id'] : null,
            'facility_id' => isset($validated['facility_id']) ? (int) $validated['facility_id'] : null,
        ];
    }

    /** Build dashboard metrics using the selected dates and available record links. */
    private function dashboardAnalytics(array $filters): array
    {
        $consultationQuery = $this->consultationQuery($filters);
        $consultationCounts = (clone $consultationQuery)
            ->select('consultations.state', DB::raw('COUNT(*) as total'))
            ->groupBy('consultations.state')
            ->pluck('total', 'state');

        $recordingQuery = $this->recordingQuery($filters);
        $recordingCounts = (clone $recordingQuery)
            ->select('ecg_recordings.signal_quality', DB::raw('COUNT(*) as total'))
            ->groupBy('ecg_recordings.signal_quality')
            ->pluck('total', 'signal_quality');

        $reportQuery = DB::table('clinical_reports')
            ->whereBetween(DB::raw('DATE(clinical_reports.created_at)'), [$filters['date_from'], $filters['date_to']])
            ->whereIn('clinical_reports.consultation_id', $this->consultationIdsQuery($filters));
        $reportCounts = (clone $reportQuery)
            ->select('clinical_reports.state', DB::raw('COUNT(*) as total'))
            ->groupBy('clinical_reports.state')
            ->pluck('total', 'state');
        $reportTurnaround = (clone $reportQuery)
            ->join('clinical_report_versions', function ($join): void {
                $join->on('clinical_report_versions.report_id', '=', 'clinical_reports.id')
                    ->on('clinical_report_versions.version_number', '=', 'clinical_reports.current_version');
            })
            ->join('consultations as report_consultations', 'report_consultations.id', '=', 'clinical_reports.consultation_id')
            ->whereNotNull('clinical_report_versions.released_at')
            ->selectRaw('TIMESTAMPDIFF(MINUTE, report_consultations.requested_at, clinical_report_versions.released_at) as turnaround_minutes')
            ->pluck('turnaround_minutes')->map(fn ($minutes): int => max(0, (int) $minutes))->sort()->values();
        $turnaroundCount = $reportTurnaround->count();
        $medianTurnaround = $turnaroundCount === 0 ? null : (
            $turnaroundCount % 2 === 1
                ? $reportTurnaround[(int) floor($turnaroundCount / 2)]
                : round(($reportTurnaround[(int) ($turnaroundCount / 2) - 1] + $reportTurnaround[(int) ($turnaroundCount / 2)]) / 2, 1)
        );

        $referralQuery = DB::table('referrals')
            ->whereBetween(DB::raw('DATE(referrals.created_at)'), [$filters['date_from'], $filters['date_to']]);
        if ($filters['region_id'] !== null) {
            $referralQuery->whereExists(function (Builder $query) use ($filters): void {
                $query->selectRaw('1')
                    ->from('patient_profiles')
                    ->whereColumn('patient_profiles.user_id', 'referrals.patient_id')
                    ->where('patient_profiles.region_id', $filters['region_id']);
            });
        }
        if ($filters['service_tier_id'] !== null) {
            $referralQuery->whereExists(function (Builder $query) use ($filters): void {
                $query->selectRaw('1')
                    ->from('consultations as referral_consultations')
                    ->whereColumn('referral_consultations.id', 'referrals.consultation_id')
                    ->where('referral_consultations.service_tier_id', $filters['service_tier_id']);
            });
        }
        if ($filters['facility_id'] !== null) {
            $referralQuery->where('referrals.destination_facility_id', $filters['facility_id']);
        }
        $referralCounts = (clone $referralQuery)
            ->select('referrals.status', DB::raw('COUNT(*) as total'))
            ->groupBy('referrals.status')
            ->pluck('total', 'status');

        $ledgerQuery = DB::table('ledger_entries')
            ->join('currencies', 'currencies.id', '=', 'ledger_entries.currency_id')
            ->whereBetween(DB::raw('DATE(ledger_entries.occurred_at)'), [$filters['date_from'], $filters['date_to']]);
        if ($filters['region_id'] !== null || $filters['service_tier_id'] !== null || $filters['facility_id'] !== null) {
            $ledgerQuery->whereIn('ledger_entries.consultation_id', $this->consultationIdsQuery($filters));
        }
        $financialOutcomes = $ledgerQuery
            ->select(
                'currencies.code as currency',
                'ledger_entries.entry_type',
                DB::raw('COUNT(*) as entries'),
                DB::raw('SUM(ledger_entries.amount_minor) as total_amount_minor'),
            )
            ->groupBy('currencies.code', 'ledger_entries.entry_type')
            ->orderBy('currencies.code')
            ->orderBy('ledger_entries.entry_type')
            ->get();

        $dailyActivity = $this->dailyActivity($filters);
        $assessedRecordings = (int) $recordingCounts->except('pending')->sum();
        $acceptableRecordings = (int) ($recordingCounts['acceptable'] ?? 0);

        return [
            'bookings' => [
                'total' => (int) $consultationCounts->sum(),
                'completed' => (int) $consultationCounts->only(['completed', 'report_due', 'report_released'])->sum(),
                'by_status' => $consultationCounts,
            ],
            'ecg_activity' => [
                'total' => (int) $recordingCounts->sum(),
                'quality_assessed' => $assessedRecordings,
                'acceptable_quality' => $acceptableRecordings,
                'acceptable_quality_percent' => $assessedRecordings === 0
                    ? 0
                    : round(($acceptableRecordings / $assessedRecordings) * 100, 1),
                'by_quality' => $recordingCounts,
            ],
            'referrals' => [
                'total' => (int) $referralCounts->sum(),
                'waiting_for_facility' => (int) ($referralCounts['submitted'] ?? 0),
                'by_status' => $referralCounts,
            ],
            'reports' => [
                'total' => (int) $reportCounts->sum(),
                'released' => (int) ($reportCounts['released'] ?? 0),
                'by_status' => $reportCounts,
                'turnaround_median_minutes' => $medianTurnaround,
                'turnaround_sample_count' => $turnaroundCount,
            ],
            'financial_outcomes' => [
                'by_currency_and_entry_type' => $financialOutcomes,
            ],
            'daily_activity' => $dailyActivity,
        ];
    }

    /** Return consultations in the selected date and operational scope. */
    private function consultationQuery(array $filters, bool $includeDates = true): Builder
    {
        $query = DB::table('consultations');
        if ($includeDates) {
            $query->whereBetween(DB::raw('DATE(consultations.requested_at)'), [$filters['date_from'], $filters['date_to']]);
        }
        if ($filters['region_id'] !== null) {
            $query->whereExists(function (Builder $patientQuery) use ($filters): void {
                $patientQuery->selectRaw('1')
                    ->from('patient_profiles')
                    ->whereColumn('patient_profiles.user_id', 'consultations.patient_id')
                    ->where('patient_profiles.region_id', $filters['region_id']);
            });
        }
        if ($filters['service_tier_id'] !== null) {
            $query->where('consultations.service_tier_id', $filters['service_tier_id']);
        }
        if ($filters['facility_id'] !== null) {
            $query->whereExists(function (Builder $recordingQuery) use ($filters): void {
                $recordingQuery->selectRaw('1')
                    ->from('consultation_ecg_recordings')
                    ->join('ecg_recordings as linked_recordings', 'linked_recordings.id', '=', 'consultation_ecg_recordings.recording_id')
                    ->whereColumn('consultation_ecg_recordings.consultation_id', 'consultations.id')
                    ->where(function (Builder $facilityQuery) use ($filters): void {
                        $this->addAssignedFacilityConditions($facilityQuery, 'linked_recordings', $filters['facility_id']);
                    });
            });
        }

        return $query;
    }

    /** Return a reusable subquery of consultations in the selected scope, without a date filter. */
    private function consultationIdsQuery(array $filters): Builder
    {
        return $this->consultationQuery($filters, false)->select('consultations.id');
    }

    /** Return ECG recordings in the selected date and operational scope. */
    private function recordingQuery(array $filters): Builder
    {
        $query = DB::table('ecg_recordings')
            ->whereBetween(DB::raw('DATE(ecg_recordings.recorded_at)'), [$filters['date_from'], $filters['date_to']]);
        if ($filters['region_id'] !== null) {
            $query->whereExists(function (Builder $patientQuery) use ($filters): void {
                $patientQuery->selectRaw('1')
                    ->from('patient_profiles')
                    ->whereColumn('patient_profiles.user_id', 'ecg_recordings.patient_id')
                    ->where('patient_profiles.region_id', $filters['region_id']);
            });
        }
        if ($filters['service_tier_id'] !== null) {
            $query->whereExists(function (Builder $consultationRecordingQuery) use ($filters): void {
                $consultationRecordingQuery->selectRaw('1')
                    ->from('consultation_ecg_recordings')
                    ->join('consultations', 'consultations.id', '=', 'consultation_ecg_recordings.consultation_id')
                    ->whereColumn('consultation_ecg_recordings.recording_id', 'ecg_recordings.id')
                    ->where('consultations.service_tier_id', $filters['service_tier_id']);
            });
        }
        if ($filters['facility_id'] !== null) {
            $query->where(function (Builder $facilityQuery) use ($filters): void {
                $this->addAssignedFacilityConditions($facilityQuery, 'ecg_recordings', $filters['facility_id']);
            });
        }

        return $query;
    }

    /** Add device assignment checks for either patient-loaned or facility-owned devices. */
    private function addAssignedFacilityConditions(Builder $query, string $recordingTable, int $facilityId): void
    {
        $query->whereExists(function (Builder $assignmentQuery) use ($recordingTable, $facilityId): void {
            $assignmentQuery->selectRaw('1')
                ->from('device_assignments')
                ->whereColumn('device_assignments.device_id', $recordingTable.'.device_id')
                ->where('device_assignments.facility_id', $facilityId)
                ->whereColumn('device_assignments.assigned_from', '<=', $recordingTable.'.recorded_at')
                ->where(function (Builder $endQuery) use ($recordingTable): void {
                    $endQuery->whereNull('device_assignments.assigned_to')
                        ->orWhereColumn('device_assignments.assigned_to', '>=', $recordingTable.'.recorded_at');
                });
        })->orWhereExists(function (Builder $facilityAssignmentQuery) use ($recordingTable, $facilityId): void {
            $facilityAssignmentQuery->selectRaw('1')
                ->from('facility_device_assignments')
                ->whereColumn('facility_device_assignments.device_id', $recordingTable.'.device_id')
                ->where('facility_device_assignments.facility_id', $facilityId)
                ->whereColumn('facility_device_assignments.assigned_at', '<=', $recordingTable.'.recorded_at')
                ->where(function (Builder $endQuery) use ($recordingTable): void {
                    $endQuery->whereNull('facility_device_assignments.decommissioned_at')
                        ->orWhereColumn('facility_device_assignments.decommissioned_at', '>=', $recordingTable.'.recorded_at');
                });
        });
    }

    /** Create one daily series for consultations and ECG recordings. */
    private function dailyActivity(array $filters): array
    {
        $consultationDaily = $this->consultationQuery($filters)
            ->selectRaw('DATE(consultations.requested_at) as activity_date, COUNT(*) as total')
            ->groupBy('activity_date')
            ->pluck('total', 'activity_date');
        $completedByDay = $this->consultationQuery($filters)
            ->whereIn('consultations.state', ['completed', 'report_due', 'report_released'])
            ->selectRaw('DATE(consultations.requested_at) as activity_date, COUNT(*) as total')
            ->groupBy('activity_date')->pluck('total', 'activity_date');
        $recordingsByDay = $this->recordingQuery($filters)
            ->selectRaw('DATE(ecg_recordings.recorded_at) as activity_date, COUNT(*) as total')
            ->groupBy('activity_date')
            ->pluck('total', 'activity_date');

        $daily = [];
        $date = Carbon::parse($filters['date_from'])->startOfDay();
        $endDate = Carbon::parse($filters['date_to'])->startOfDay();
        while ($date->lte($endDate)) {
            $day = $date->toDateString();
            $daily[] = [
                'date' => $day,
                'consultations' => (int) ($consultationDaily[$day] ?? 0),
                'completed_consultations' => (int) ($completedByDay[$day] ?? 0),
                'ecg_recordings' => (int) ($recordingsByDay[$day] ?? 0),
            ];
            $date->addDay();
        }

        return $daily;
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
