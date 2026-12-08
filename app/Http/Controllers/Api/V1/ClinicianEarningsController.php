<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicianEarningsController extends Controller
{
    /** Show the signed-in clinician's posted earnings. */
    public function earnings(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $filters = $request->validate([
            'currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $entriesQuery = $this->earningsQuery($clinicianId, $filters);
        $summary = (clone $entriesQuery)
            ->reorder()
            ->select('currencies.id as currency_id', 'currencies.code as currency', 'currencies.minor_unit')
            ->selectRaw('COUNT(earning_entries.id) as entry_count, SUM(payment_attempts.amount_minor) as gross_minor, SUM(COALESCE(commission_totals.commission_minor, 0)) as commission_minor, SUM(earning_entries.amount_minor) as net_minor')
            ->groupBy('currencies.id', 'currencies.code', 'currencies.minor_unit')
            ->get();
        $entries = $entriesQuery
            ->orderByDesc('earning_entries.occurred_at')
            ->orderByDesc('earning_entries.id')
            ->paginate($filters['per_page'] ?? 20)
            ->through(fn (object $entry): array => [
                'id' => (int) $entry->id,
                'consultation_id' => (int) $entry->consultation_id,
                'payment_id' => (int) $entry->payment_attempt_id,
                'gross_minor' => (int) $entry->gross_minor,
                'commission_minor' => (int) $entry->commission_minor,
                'net_minor' => (int) $entry->net_minor,
                'currency' => ['id' => (int) $entry->currency_id, 'code' => $entry->currency_code, 'minor_unit' => (int) $entry->minor_unit],
                'earned_at' => $entry->occurred_at,
            ]);

        return response()->json(['summary' => $summary, 'data' => $entries]);
    }

    /** List settlement requests and their current status for the signed-in clinician. */
    public function settlements(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isClinician($clinicianId)) {
            return response()->json(['message' => 'Clinician access is required.'], 403);
        }

        $settlements = $this->settlementQuery()
            ->where('settlement_batches.clinician_id', $clinicianId)
            ->orderByDesc('settlement_batches.created_at')
            ->paginate(20)
            ->through(fn (object $settlement): array => $this->settlementData($settlement));

        return response()->json($settlements);
    }

    /** Ask finance to settle eligible earnings from a date range. */
    public function requestSettlement(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isVerifiedClinician($clinicianId)) {
            return response()->json(['message' => 'Verified clinician access is required.'], 403);
        }

        $validated = $request->validate([
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
        ]);

        $result = $this->buildSettlementBatch($clinicianId, $validated, 'requested', $clinicianId);
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Settlement request submitted for finance review.',
            'data' => $this->settlementData($this->settlementQuery()->where('settlement_batches.id', $result)->first()),
        ], 201);
    }

    /** List settlement batches for finance administrators. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isFinanceAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Finance or admin access is required.'], 403);
        }
        $filters = $request->validate([
            'state' => ['sometimes', 'in:requested,prepared,approved,submitted,paid,failed'],
            'clinician_id' => ['sometimes', 'integer', 'exists:clinician_profiles,user_id'],
        ]);

        $batches = $this->settlementQuery()
            ->when(isset($filters['state']), fn (Builder $query) => $query->where('settlement_batches.state', $filters['state']))
            ->when(isset($filters['clinician_id']), fn (Builder $query) => $query->where('settlement_batches.clinician_id', $filters['clinician_id']))
            ->orderByDesc('settlement_batches.created_at')
            ->paginate(20)
            ->through(fn (object $settlement): array => $this->settlementData($settlement));

        return response()->json($batches);
    }

    /** Prepare a settlement batch from available clinician earnings. */
    public function createBatch(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isFinanceAdmin($adminId)) {
            return response()->json(['message' => 'Finance or admin access is required.'], 403);
        }
        $validated = $request->validate([
            'clinician_id' => ['required', 'integer', 'exists:clinician_profiles,user_id'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
        ]);
        if (! $this->isVerifiedClinician((int) $validated['clinician_id'])) {
            return response()->json(['message' => 'Choose an active, verified clinician.'], 422);
        }

        $result = $this->buildSettlementBatch((int) $validated['clinician_id'], $validated, 'prepared', $adminId);
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Settlement batch prepared for approval.',
            'data' => $this->settlementData($this->settlementQuery()->where('settlement_batches.id', $result)->first()),
        ], 201);
    }

    /** Approve a prepared settlement without claiming that money has been paid. */
    public function approve(Request $request, int $batch): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isFinanceAdmin($adminId)) {
            return response()->json(['message' => 'Finance or admin access is required.'], 403);
        }

        $result = DB::transaction(function () use ($adminId, $batch): JsonResponse|bool {
            $record = DB::table('settlement_batches')->where('id', $batch)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Settlement batch not found.'], 404);
            }
            if (! in_array($record->state, ['requested', 'prepared'], true)) {
                return response()->json(['message' => 'Only a requested or prepared batch can be approved.'], 409);
            }
            if ((int) $record->clinician_id === $adminId) {
                return response()->json(['message' => 'A clinician cannot approve their own settlement.'], 403);
            }

            $creator = DB::table('audit_events')
                ->where('resource_type', 'settlement_batch')
                ->where('resource_id', (string) $batch)
                ->whereIn('action', ['settlement.requested', 'settlement.prepared'])
                ->orderBy('id')
                ->value('actor_id');
            if ($creator !== null && (int) $creator === $adminId) {
                return response()->json(['message' => 'The person who prepared a batch cannot approve the same batch.'], 409);
            }

            DB::table('settlement_batches')->where('id', $batch)->update([
                'state' => 'approved',
                'approved_by' => $adminId,
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'settlement.approved', $batch);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Settlement batch approved. It still needs an actual payout and reconciliation step.',
            'data' => $this->settlementData($this->settlementQuery()->where('settlement_batches.id', $batch)->first()),
        ]);
    }

    /**
     * Create a batch and reserve its eligible earning entries in one transaction.
     *
     * @param  array{currency_id: int|string, period_start: string, period_end: string}  $values
     */
    private function buildSettlementBatch(int $clinicianId, array $values, string $state, int $actorId): int|JsonResponse
    {
        return DB::transaction(function () use ($clinicianId, $values, $state, $actorId): int|JsonResponse {
            $earningEntries = DB::table('ledger_entries as earnings')
                ->join('consultations', 'consultations.id', '=', 'earnings.consultation_id')
                ->where('consultations.clinician_id', $clinicianId)
                ->where('earnings.entry_type', 'clinician_earning')
                ->where('earnings.currency_id', $values['currency_id'])
                ->whereBetween(DB::raw('DATE(earnings.occurred_at)'), [$values['period_start'], $values['period_end']])
                ->where('earnings.amount_minor', '>', 0)
                ->whereNotExists(function (Builder $query): void {
                    $query->selectRaw('1')->from('settlement_entries')
                        ->whereColumn('settlement_entries.ledger_entry_id', 'earnings.id');
                })
                ->orderBy('earnings.id')
                ->lockForUpdate()
                ->get(['earnings.id', 'earnings.amount_minor']);

            if ($earningEntries->isEmpty()) {
                return response()->json(['message' => 'There are no unpaid earnings for that clinician, currency, and date range.'], 409);
            }

            $now = now();
            $batchId = DB::table('settlement_batches')->insertGetId([
                'clinician_id' => $clinicianId,
                'currency_id' => $values['currency_id'],
                'state' => $state,
                'period_start' => $values['period_start'],
                'period_end' => $values['period_end'],
                'total_minor' => $earningEntries->sum(fn (object $entry): int => (int) $entry->amount_minor),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($earningEntries as $entry) {
                DB::table('settlement_entries')->insert([
                    'settlement_batch_id' => $batchId,
                    'ledger_entry_id' => $entry->id,
                ]);
            }

            $this->recordAudit($actorId, $state === 'requested' ? 'settlement.requested' : 'settlement.prepared', $batchId);

            return $batchId;
        });
    }

    /**
     * Build the shared query for clinician earnings and their commission entries.
     *
     * @param  array<string, int|string>  $filters
     */
    private function earningsQuery(int $clinicianId, array $filters): Builder
    {
        $commissionTotals = DB::table('ledger_entries')
            ->select('payment_attempt_id')
            ->selectRaw('SUM(amount_minor) as commission_minor')
            ->where('entry_type', 'platform_commission')
            ->groupBy('payment_attempt_id');

        return DB::table('ledger_entries as earning_entries')
            ->join('consultations', 'consultations.id', '=', 'earning_entries.consultation_id')
            ->join('currencies', 'currencies.id', '=', 'earning_entries.currency_id')
            ->leftJoin('payment_attempts', 'payment_attempts.id', '=', 'earning_entries.payment_attempt_id')
            ->leftJoinSub($commissionTotals, 'commission_totals', 'commission_totals.payment_attempt_id', '=', 'earning_entries.payment_attempt_id')
            ->where('consultations.clinician_id', $clinicianId)
            ->where('earning_entries.entry_type', 'clinician_earning')
            ->when(isset($filters['currency_id']), fn (Builder $query) => $query->where('earning_entries.currency_id', $filters['currency_id']))
            ->when(isset($filters['from']), fn (Builder $query) => $query->whereDate('earning_entries.occurred_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn (Builder $query) => $query->whereDate('earning_entries.occurred_at', '<=', $filters['to']))
            ->select(
                'earning_entries.id', 'earning_entries.consultation_id', 'earning_entries.payment_attempt_id',
                'earning_entries.amount_minor as net_minor', 'earning_entries.occurred_at',
                'currencies.id as currency_id', 'currencies.code as currency_code', 'currencies.minor_unit',
                'payment_attempts.amount_minor as gross_minor',
            )
            ->selectRaw('COALESCE(commission_totals.commission_minor, 0) as commission_minor');
    }

    private function settlementQuery(): Builder
    {
        return DB::table('settlement_batches')
            ->join('currencies', 'currencies.id', '=', 'settlement_batches.currency_id')
            ->join('users as clinicians', 'clinicians.id', '=', 'settlement_batches.clinician_id')
            ->leftJoin('users as approvers', 'approvers.id', '=', 'settlement_batches.approved_by')
            ->select(
                'settlement_batches.*', 'currencies.code as currency_code', 'currencies.minor_unit',
                'clinicians.name as clinician_name', 'approvers.name as approver_name',
            )
            ->selectSub(function ($query): void {
                $query->from('settlement_entries')->whereColumn('settlement_entries.settlement_batch_id', 'settlement_batches.id')->selectRaw('COUNT(*)');
            }, 'entry_count');
    }

    private function settlementData(?object $settlement): array
    {
        if ($settlement === null) {
            return [];
        }

        return [
            'id' => (int) $settlement->id,
            'clinician' => ['id' => (int) $settlement->clinician_id, 'name' => $settlement->clinician_name],
            'state' => $settlement->state,
            'period_start' => $settlement->period_start,
            'period_end' => $settlement->period_end,
            'total_minor' => (int) $settlement->total_minor,
            'currency' => ['id' => (int) $settlement->currency_id, 'code' => $settlement->currency_code, 'minor_unit' => (int) $settlement->minor_unit],
            'entry_count' => (int) $settlement->entry_count,
            'approved_by' => $settlement->approved_by === null ? null : ['id' => (int) $settlement->approved_by, 'name' => $settlement->approver_name],
            'submitted_at' => $settlement->submitted_at,
            'paid_at' => $settlement->paid_at,
            'created_at' => $settlement->created_at,
        ];
    }

    private function isClinician(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 4)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function isVerifiedClinician(int $userId): bool
    {
        return $this->isClinician($userId)
            && DB::table('users')->where('id', $userId)->where('status', 'active')->exists()
            && DB::table('clinician_profiles')->where('user_id', $userId)->where('verification_status', 'verified')->exists();
    }

    private function isFinanceAdmin(int $userId): bool
    {
        return $this->hasActiveRole($userId, 2) || $this->hasActiveRole($userId, 8);
    }

    private function hasActiveRole(int $userId, int $roleId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', $roleId)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, int $batchId): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => 'settlement_batch',
            'resource_id' => (string) $batchId,
            'created_at' => now(),
        ]);
    }
}
