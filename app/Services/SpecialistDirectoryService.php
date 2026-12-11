<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SpecialistDirectoryService
{
    /** @return array<string, mixed> */
    public function present(object $profile): array
    {
        $clinicianId = (int) $profile->id;
        $regionId = isset($profile->region_id) ? (int) $profile->region_id : null;
        $tiers = DB::table('clinician_service_tiers')
            ->join('service_tiers', 'service_tiers.id', '=', 'clinician_service_tiers.service_tier_id')
            ->where('clinician_service_tiers.clinician_id', $clinicianId)
            ->where('clinician_service_tiers.is_active', true)
            ->where('service_tiers.is_enabled', true)
            ->where(fn ($q) => $q->whereNull('clinician_service_tiers.eligible_from')->orWhere('clinician_service_tiers.eligible_from', '<=', now()->toDateString()))
            ->where(fn ($q) => $q->whereNull('clinician_service_tiers.eligible_to')->orWhere('clinician_service_tiers.eligible_to', '>=', now()->toDateString()))
            ->orderBy('service_tiers.id')
            ->get(['service_tiers.id', 'service_tiers.code', 'service_tiers.name', 'service_tiers.sla_minutes', 'clinician_service_tiers.eligible_from', 'clinician_service_tiers.eligible_to']);

        $tiers = $tiers->map(function (object $tier) use ($regionId): array {
            $rate = DB::table('service_tier_rates')
                ->join('currencies', 'currencies.id', '=', 'service_tier_rates.currency_id')
                ->join('service_modes', 'service_modes.id', '=', 'service_tier_rates.service_mode_id')
                ->where('service_tier_rates.service_tier_id', $tier->id)
                ->where('service_modes.is_active', true)
                ->where(fn ($q) => $q->whereNull('service_tier_rates.region_id')->orWhere('service_tier_rates.region_id', $regionId))
                ->where('service_tier_rates.effective_from', '<=', now())
                ->where(fn ($q) => $q->whereNull('service_tier_rates.effective_to')->orWhere('service_tier_rates.effective_to', '>', now()))
                ->orderByRaw('CASE WHEN service_tier_rates.region_id IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('service_tier_rates.effective_from')
                ->orderBy('service_tier_rates.amount_minor')
                ->first(['service_tier_rates.amount_minor', 'currencies.code as currency_code']);
            $fee = $rate ? $rate->currency_code.' '.number_format((int) $rate->amount_minor) : null;

            return [
                'id' => (int) $tier->id,
                'code' => $tier->code,
                'name' => $tier->name,
                'sla_minutes' => $tier->sla_minutes === null ? null : (int) $tier->sla_minutes,
                'eligible_from' => $tier->eligible_from,
                'eligible_to' => $tier->eligible_to,
                'fee' => $fee,
            ];
        });

        $specialties = DB::table('clinician_specialties')->join('specialties', 'specialties.id', '=', 'clinician_specialties.specialty_id')
            ->where('clinician_specialties.clinician_id', $clinicianId)->orderBy('specialties.name')
            ->get(['specialties.id', 'specialties.code', 'specialties.name']);
        $languages = DB::table('clinician_languages')->join('languages', 'languages.id', '=', 'clinician_languages.language_id')
            ->where('clinician_languages.clinician_id', $clinicianId)->orderBy('languages.name')
            ->get(['languages.id', 'languages.code', 'languages.name']);
        $region = $regionId === null ? null : DB::table('regions')->where('id', $regionId)->first(['id', 'code', 'name']);
        $availability = DB::table('availability_windows')->where('clinician_id', $clinicianId)
            ->orderBy('day_of_week')->orderBy('starts_at')
            ->get(['day_of_week', 'starts_at', 'ends_at', 'timezone', 'accepts_immediate', 'max_concurrent_bookings', 'effective_from', 'effective_to']);

        return [
            'id' => $clinicianId,
            'name' => $profile->name ?? null,
            'public_name' => $profile->public_name ?? null,
            'email' => $profile->email ?? null,
            'phone' => $profile->phone ?? null,
            'professional_title' => $profile->professional_title ?? null,
            'biography' => $profile->biography ?? null,
            'verification_status' => $profile->verification_status ?? null,
            'account_status' => $profile->account_status ?? null,
            'region_id' => $regionId,
            'region' => $region ? ['id' => (int) $region->id, 'code' => $region->code, 'name' => $region->name] : null,
            'service_tiers' => $tiers->values()->all(),
            'service_level' => $tiers->pluck('name')->implode(', ') ?: null,
            'specialties' => $specialties->map(fn (object $item): array => ['id' => (int) $item->id, 'code' => $item->code, 'name' => $item->name])->all(),
            'languages' => $languages->map(fn (object $item): array => ['id' => (int) $item->id, 'code' => $item->code, 'name' => $item->name])->all(),
            'availability' => $availability->all(),
            'availability_status' => $this->availabilityStatus($clinicianId, $availability),
            'response_time' => $tiers->whereNotNull('sla_minutes')->isEmpty() ? null : $tiers->whereNotNull('sla_minutes')->min('sla_minutes').' min',
            'fee' => $tiers->pluck('fee')->filter()->first(),
        ];
    }

    private function availabilityStatus(int $clinicianId, $windows): string
    {
        foreach ($windows as $window) {
            $localNow = Carbon::now($window->timezone);
            if ((int) $window->day_of_week !== $localNow->dayOfWeek
                || (! empty($window->effective_from) && $window->effective_from > $localNow->toDateString())
                || (! empty($window->effective_to) && $window->effective_to < $localNow->toDateString())
                || $localNow->format('H:i:s') < $window->starts_at
                || $localNow->format('H:i:s') >= $window->ends_at) {
                continue;
            }
            $nowUtc = $localNow->copy()->utc()->toDateTimeString();
            if (DB::table('availability_exceptions')->where('clinician_id', $clinicianId)
                ->where('starts_at', '<=', $nowUtc)->where('ends_at', '>', $nowUtc)->exists()) {
                continue;
            }
            if ((bool) $window->accepts_immediate) return 'available';
        }

        return 'unavailable';
    }
}
