<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use App\Services\SpecialistDirectoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConsultationSchedulingController extends Controller
{
    /** List verified specialists across all service tiers or a selected tier. */
    public function specialists(Request $request, PlatformConfigurationService $configuration): JsonResponse
    {
        $filters = $request->validate([
            'service_tier_id' => ['sometimes', 'integer', 'exists:service_tiers,id'],
            'specialty_id' => ['sometimes', 'integer', 'exists:specialties,id'],
            'search' => ['sometimes', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $availability = $configuration->current()['data']['service_availability'] ?? [];
        $disabledRegions = array_keys(array_filter($availability, fn (mixed $enabled): bool => ! (bool) $enabled));
        $query = DB::table('clinician_profiles')->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('clinician_profiles.verification_status', 'verified')->where('users.status', 'active')
            ->when($disabledRegions !== [], fn ($builder) => $builder->where(fn ($regionQuery) => $regionQuery->whereNull('clinician_profiles.region_id')->orWhereNotIn('clinician_profiles.region_id', fn ($regions) => $regions->select('id')->from('regions')->whereIn('name', $disabledRegions))))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('role_assignments')->whereColumn('role_assignments.user_id', 'users.id')->where('role_assignments.role_id', 4)
                ->where(fn ($active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn ($active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now())))
            ->when(isset($filters['service_tier_id']), function ($q) use ($filters): void {
                $q->whereExists(fn ($tier) => $tier->selectRaw('1')->from('clinician_service_tiers')->join('service_tiers', 'service_tiers.id', '=', 'clinician_service_tiers.service_tier_id')
                    ->whereColumn('clinician_service_tiers.clinician_id', 'users.id')->where('clinician_service_tiers.service_tier_id', $filters['service_tier_id'])
                    ->where('clinician_service_tiers.is_active', true)->where('service_tiers.is_enabled', true)
                    ->where(fn ($dates) => $dates->whereNull('clinician_service_tiers.eligible_from')->orWhere('clinician_service_tiers.eligible_from', '<=', now()->toDateString()))
                    ->where(fn ($dates) => $dates->whereNull('clinician_service_tiers.eligible_to')->orWhere('clinician_service_tiers.eligible_to', '>=', now()->toDateString())));
                $q->whereExists(fn ($match) => $match->selectRaw('1')->from('service_tier_specialties')->join('clinician_specialties', 'clinician_specialties.specialty_id', '=', 'service_tier_specialties.specialty_id')
                    ->whereColumn('clinician_specialties.clinician_id', 'users.id')->where('service_tier_specialties.service_tier_id', $filters['service_tier_id'])
                    ->when(isset($filters['specialty_id']), fn ($specialty) => $specialty->where('service_tier_specialties.specialty_id', $filters['specialty_id'])));
            })
            ->when(! isset($filters['service_tier_id']) && isset($filters['specialty_id']), fn ($q) => $q->whereExists(fn ($specialty) => $specialty->selectRaw('1')->from('clinician_specialties')->whereColumn('clinician_specialties.clinician_id', 'users.id')->where('clinician_specialties.specialty_id', $filters['specialty_id'])))
            ->when(isset($filters['search']), fn ($q) => $q->where(fn ($s) => $s->where('users.name', 'like', '%'.$filters['search'].'%')->orWhere('clinician_profiles.public_name', 'like', '%'.$filters['search'].'%')->orWhere('clinician_profiles.professional_title', 'like', '%'.$filters['search'].'%')))
            ->select('users.id', 'users.name', 'users.email', 'users.phone', 'users.status as account_status', 'clinician_profiles.public_name', 'clinician_profiles.professional_title', 'clinician_profiles.biography', 'clinician_profiles.region_id', 'clinician_profiles.verification_status');
        $directory = app(SpecialistDirectoryService::class);

        return response()->json($query->orderBy('clinician_profiles.public_name')->paginate(20)->through(fn (object $profile): array => $directory->present($profile)));
    }

    /** Show available appointment starts for one verified doctor on one date. */
    public function slots(Request $request, int $clinician, PlatformConfigurationService $configuration): JsonResponse
    {
        $filters = $request->validate([
            'service_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'date_in_ist' => ['sometimes', 'boolean'],
        ]);

        $specialties = DB::table('service_tier_specialties')
            ->join('clinician_specialties', 'clinician_specialties.specialty_id', '=', 'service_tier_specialties.specialty_id')
            ->where('service_tier_specialties.service_tier_id', $filters['service_tier_id'])
            ->where('clinician_specialties.clinician_id', $clinician)
            ->exists();

        if (! $this->doctorCanTakeTier($clinician, (int) $filters['service_tier_id']) || ! $specialties) {
            return response()->json(['message' => 'This doctor is not eligible for this service tier and its specialties.'], 422);
        }

        $tier = DB::table('service_tiers')->where('id', $filters['service_tier_id'])->first();
        if (! $tier || ! $tier->consultation_duration_minutes) {
            return response()->json(['message' => 'Set a consultation duration for this service tier first.'], 409);
        }
        $regionId = DB::table('clinician_profiles')->where('user_id', $clinician)->value('region_id');
        if (! $configuration->enabledForRegion($regionId === null ? null : (int) $regionId)) {
            return response()->json(['message' => 'Consultation service is unavailable in this region.'], 409);
        }

        $tierId = (int) $filters['service_tier_id'];
        $date = $filters['date'];
        if ($request->boolean('date_in_ist')) {
            $dayStart = Carbon::parse($date, 'Asia/Kolkata')->startOfDay();
            $dayEnd = $dayStart->copy()->addDay();
            $slots = [];
            // A clinician-local day can overlap either side of the requested IST date.
            for ($offset = -1; $offset <= 1; $offset++) {
                $localDate = $dayStart->copy()->addDays($offset)->toDateString();
                $slots = array_merge($slots, $this->availableSlots($clinician, $tierId, $localDate, $dayStart, $dayEnd));
            }
            usort($slots, fn (array $a, array $b): int => $a['starts_at'] <=> $b['starts_at']);
        } else {
            $slots = $this->availableSlots($clinician, $tierId, $date);
        }

        return response()->json([
            'data' => $slots,
            'consultation_duration_minutes' => (int) $tier->consultation_duration_minutes,
        ]);
    }

    /** Let a cardiologist save their repeating weekly availability. */
    public function updateAvailability(Request $request): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;
        if (! $this->isClinician($clinicianId)) {
            return response()->json(['message' => 'This account does not have the Cardiologist role.'], 403);
        }
        if (! $this->doctorCanManageAvailability($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist profile is required.'], 403);
        }

        $validated = $request->validate([
            'windows' => ['required', 'array', 'max:50'],
            'windows.*.day_of_week' => ['required', 'integer', 'between:0,6'],
            'windows.*.starts_at' => ['required', 'date_format:H:i'],
            'windows.*.ends_at' => ['required', 'date_format:H:i', 'after:windows.*.starts_at'],
            'windows.*.timezone' => ['required', 'timezone'],
            'windows.*.accepts_immediate' => ['sometimes', 'boolean'],
            'windows.*.max_concurrent_bookings' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'windows.*.effective_from' => ['nullable', 'date_format:Y-m-d'],
            'windows.*.effective_to' => ['nullable', 'date_format:Y-m-d', 'after:windows.*.effective_from'],
        ]);

        foreach ($validated['windows'] as $index => $window) {
            foreach (array_slice($validated['windows'], $index + 1) as $otherWindow) {
                if ((int) $window['day_of_week'] === (int) $otherWindow['day_of_week']
                    && $window['starts_at'] < $otherWindow['ends_at']
                    && $window['ends_at'] > $otherWindow['starts_at']) {
                    throw ValidationException::withMessages(['windows' => ['Availability windows on the same weekday cannot overlap.']]);
                }
            }
        }

        DB::transaction(function () use ($clinicianId, $validated): void {
            DB::table('clinician_profiles')->where('user_id', $clinicianId)->lockForUpdate()->first();
            $hasFutureBooking = DB::table('consultations')
                ->where('clinician_id', $clinicianId)
                ->whereNotNull('starts_at')
                ->where('starts_at', '>', now()->utc()->toDateTimeString())
                ->whereNotIn('state', ['cancelled', 'declined', 'timed_out', 'no_show', 'expired'])
                ->exists();
            $hasActiveHold = DB::table('slot_holds')
                ->where('clinician_id', $clinicianId)
                ->where('state', 'held')
                ->where('expires_at', '>', now())
                ->exists();

            if ($hasFutureBooking || $hasActiveHold) {
                throw ValidationException::withMessages(['windows' => ['Availability cannot be replaced while future consultations or active slot holds exist.']]);
            }

            DB::table('availability_windows')->where('clinician_id', $clinicianId)->delete();
            foreach ($validated['windows'] as $window) {
                DB::table('availability_windows')->insert([
                    'clinician_id' => $clinicianId,
                    'day_of_week' => $window['day_of_week'],
                    'starts_at' => $window['starts_at'].':00',
                    'ends_at' => $window['ends_at'].':00',
                    'timezone' => $window['timezone'],
                    'accepts_immediate' => $window['accepts_immediate'] ?? false,
                    'max_concurrent_bookings' => $window['max_concurrent_bookings'] ?? 1,
                    'effective_from' => $window['effective_from'] ?? null,
                    'effective_to' => $window['effective_to'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json(['message' => 'Weekly availability saved.', 'data' => $validated['windows']]);
    }

    /** Hold a currently open slot for ten minutes while the patient submits their request. */
    public function holdSlot(Request $request, PlatformConfigurationService $configuration): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'clinician_id' => ['required', 'integer', 'exists:clinician_profiles,user_id'],
            'service_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
            'patient_id' => ['sometimes', 'integer', 'exists:patient_profiles,user_id'],
            'starts_at' => ['required', 'date'],
            'timezone' => ['required', 'timezone'],
        ]);

        $subjectPatientId = (int) ($validated['patient_id'] ?? $patientId);
        if ($subjectPatientId !== $patientId && ! DB::table('patient_relationships')
            ->where('patient_id', $patientId)
            ->where('related_patient_id', $subjectPatientId)
            ->where('is_active', true)
            ->exists()) {
            return response()->json(['message' => 'You can only book for yourself or an active linked family member.'], 403);
        }

        $localStart = Carbon::parse($validated['starts_at'])->setTimezone($validated['timezone']);
        $startsAt = $localStart->copy()->utc()->toDateTimeString();

        $hold = DB::transaction(function () use ($validated, $patientId, $subjectPatientId, $localStart, $startsAt, $configuration): array|JsonResponse {
            $clinicianId = (int) $validated['clinician_id'];
            DB::table('clinician_profiles')->where('user_id', $clinicianId)->lockForUpdate()->first();

            $regionId = DB::table('clinician_profiles')->where('user_id', $clinicianId)->value('region_id');
            if (! $configuration->enabledForRegion($regionId === null ? null : (int) $regionId)) {
                return response()->json(['message' => 'Consultation service is unavailable in this region.'], 409);
            }

            if (! $this->doctorCanTakeTier($clinicianId, (int) $validated['service_tier_id'])) {
                return response()->json(['message' => 'This doctor is not eligible for the selected service tier.'], 422);
            }

            $offeredSlots = $this->availableSlots($clinicianId, (int) $validated['service_tier_id'], $localStart->toDateString());
            $offeredSlot = collect($offeredSlots)->first(fn (array $slot): bool => $slot['starts_at'] === $localStart->copy()->utc()->toIso8601String()
                && $slot['timezone'] === $validated['timezone'],
            );
            if (! $offeredSlot || ! $this->slotIsAvailable($clinicianId, (int) $validated['service_tier_id'], $localStart, $validated['timezone'])) {
                return response()->json(['message' => 'That appointment time is no longer available. Refresh the slot list and choose another time.'], 409);
            }

            $duration = (int) DB::table('service_tiers')->where('id', $validated['service_tier_id'])->value('consultation_duration_minutes');
            $end = $localStart->copy()->addMinutes($duration);
            $endsAt = $end->copy()->utc()->toDateTimeString();
            $id = DB::table('slot_holds')->insertGetId([
                'clinician_id' => $clinicianId,
                'patient_id' => $subjectPatientId,
                'created_by' => $patientId,
                'service_tier_id' => $validated['service_tier_id'],
                'booking_type' => $offeredSlot['booking_type'] ?? 'scheduled',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'timezone' => $validated['timezone'],
                'expires_at' => now()->addMinutes(10),
                'state' => 'held',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['hold' => DB::table('slot_holds')->where('id', $id)->first()];
        });

        if ($hold instanceof JsonResponse) {
            return $hold;
        }

        return response()->json(['data' => $hold['hold']], 201);
    }

    /** Release a slot hold owned by the signed-in patient. */
    public function releaseSlot(Request $request, int $slotHold): JsonResponse
    {
        $updated = DB::table('slot_holds')
            ->where('id', $slotHold)
            ->where(fn ($query) => $query->where('created_by', $request->user()->id)
                ->orWhere(function ($selfQuery) use ($request): void {
                    $selfQuery->whereNull('created_by')->where('patient_id', $request->user()->id);
                }))
            ->where('state', 'held')
            ->update(['state' => 'released', 'updated_at' => now()]);

        if ($updated === 0) {
            return response()->json(['message' => 'Active slot hold not found.'], 404);
        }

        return response()->json(['message' => 'Slot hold released.']);
    }

    /** @return list<array{starts_at: string, ends_at: string, timezone: string, booking_type: string}> */
    private function availableSlots(
        int $clinicianId,
        int $tierId,
        string $date,
        ?Carbon $dayStart = null,
        ?Carbon $dayEnd = null,
    ): array {
        $slots = [];
        $duration = (int) DB::table('service_tiers')->where('id', $tierId)->value('consultation_duration_minutes');
        if ($duration < 1) {
            return [];
        }

        $windows = DB::table('availability_windows')
            ->where('clinician_id', $clinicianId)
            ->where('day_of_week', Carbon::parse($date)->dayOfWeek)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $date))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->get();

        foreach ($windows as $window) {
            $start = Carbon::parse($date.' '.$window->starts_at, $window->timezone);
            $windowEnd = Carbon::parse($date.' '.$window->ends_at, $window->timezone);
            while ($start->copy()->addMinutes($duration)->lessThanOrEqualTo($windowEnd)) {
                if (($dayStart === null || $start->greaterThanOrEqualTo($dayStart))
                    && ($dayEnd === null || $start->lessThan($dayEnd))
                    && $start->greaterThan(now())
                    && $this->slotIsAvailable($clinicianId, $tierId, $start, $window->timezone, (int) $window->max_concurrent_bookings)) {
                    $slots[] = [
                        'starts_at' => $start->copy()->utc()->toIso8601String(),
                        'ends_at' => $start->copy()->addMinutes($duration)->utc()->toIso8601String(),
                        'timezone' => $window->timezone,
                        'booking_type' => $window->accepts_immediate ? 'immediate' : 'scheduled',
                    ];
                }
                $start->addMinutes($duration);
            }
        }

        return $slots;
    }

    private function slotIsAvailable(int $clinicianId, int $tierId, Carbon $localStart, string $timezone, ?int $capacity = null): bool
    {
        $window = DB::table('availability_windows')
            ->where('clinician_id', $clinicianId)
            ->where('day_of_week', $localStart->dayOfWeek)
            ->where('timezone', $timezone)
            ->where('starts_at', '<=', $localStart->format('H:i:s'))
            ->where('ends_at', '>', $localStart->format('H:i:s'))
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', $localStart->toDateString()))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $localStart->toDateString()))
            ->first();

        if (! $window) {
            return false;
        }

        $duration = (int) DB::table('service_tiers')->where('id', $tierId)->value('consultation_duration_minutes');
        if ($duration < 1) {
            return false;
        }

        $startUtc = $localStart->copy()->utc();
        $endUtc = $localStart->copy()->addMinutes($duration)->utc();
        $windowEnd = Carbon::parse($localStart->toDateString().' '.$window->ends_at, $timezone)->utc();
        if ($endUtc->greaterThan($windowEnd)) {
            return false;
        }

        $exception = DB::table('availability_exceptions')
            ->where('clinician_id', $clinicianId)
            ->where('starts_at', '<', $endUtc->toDateTimeString())
            ->where('ends_at', '>', $startUtc->toDateTimeString())
            ->exists();
        if ($exception) {
            return false;
        }

        $capacity ??= (int) $window->max_concurrent_bookings;
        $bookedCount = DB::table('consultations')
            ->where('clinician_id', $clinicianId)
            ->whereNotNull('starts_at')
            ->where('starts_at', '<', $endUtc->toDateTimeString())
            ->where('ends_at', '>', $startUtc->toDateTimeString())
            ->whereNotIn('state', ['cancelled', 'declined', 'timed_out', 'no_show', 'expired'])
            ->count();
        $heldCount = DB::table('slot_holds')
            ->where('clinician_id', $clinicianId)
            ->where('state', 'held')
            ->where('expires_at', '>', now())
            ->where('starts_at', '<', $endUtc->toDateTimeString())
            ->where('ends_at', '>', $startUtc->toDateTimeString())
            ->count();

        return ($bookedCount + $heldCount) < $capacity;
    }

    private function doctorCanTakeTier(int $clinicianId, int $tierId): bool
    {
        return $this->doctorCanManageAvailability($clinicianId)
            && DB::table('service_tiers')->where('id', $tierId)->where('is_enabled', true)->exists()
            && DB::table('clinician_service_tiers')
                ->where('clinician_id', $clinicianId)
                ->where('service_tier_id', $tierId)
                ->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('eligible_from')->orWhere('eligible_from', '<=', now()->toDateString()))
                ->where(fn ($query) => $query->whereNull('eligible_to')->orWhere('eligible_to', '>=', now()->toDateString()))
                ->exists()
            && DB::table('service_tier_specialties')
                ->join('clinician_specialties', 'clinician_specialties.specialty_id', '=', 'service_tier_specialties.specialty_id')
                ->where('service_tier_specialties.service_tier_id', $tierId)
                ->where('clinician_specialties.clinician_id', $clinicianId)
                ->exists();
    }

    private function doctorCanManageAvailability(int $clinicianId): bool
    {
        return DB::table('clinician_profiles')->where('user_id', $clinicianId)->where('verification_status', 'verified')->exists()
            && DB::table('users')->where('id', $clinicianId)->where('status', 'active')->exists()
            && $this->isClinician($clinicianId);
    }

    private function isClinician(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 4)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 3)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
    }
}
