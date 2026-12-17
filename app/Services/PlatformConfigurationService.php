<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PlatformConfigurationService
{
    public function current(): array
    {
        $record = DB::table('business_settings')
            ->where('scope_type', 'platform')
            ->whereNull('scope_id')
            ->where('setting_key', 'platform_configuration')
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now()))
            ->orderByDesc('version')
            ->first();

        $storedConfiguration = $record ? json_decode($record->setting_value, true) : null;
        $configuration = array_replace_recursive($this->defaults(), is_array($storedConfiguration) ? $storedConfiguration : []);
        if (! is_array($storedConfiguration) || ! array_key_exists('default_locale_code', $storedConfiguration)) {
            $legacyDefault = DB::table('business_settings')
                ->where('scope_type', 'platform')
                ->whereNull('scope_id')
                ->where('setting_key', 'default_locale')
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now()))
                ->orderByDesc('version')
                ->value('setting_value');
            $legacyDefault = $legacyDefault === null ? null : json_decode($legacyDefault, true);
            $configuration['default_locale_code'] = is_array($legacyDefault)
                ? ($legacyDefault['code'] ?? $configuration['default_locale_code'])
                : ($configuration['default_locale_code'] ?? $legacyDefault);
        }

        if (! $configuration['default_locale_code'] || ! DB::table('locales')->where('code', $configuration['default_locale_code'])->where('is_active', true)->exists()) {
            $configuration['default_locale_code'] = DB::table('locales')->where('code', 'en')->where('is_active', true)->value('code')
                ?: DB::table('locales')->where('is_active', true)->orderBy('id')->value('code');
        }

        return [
            'data' => $configuration,
            'version' => $record ? (int) $record->version : 0,
            'effective_from' => $record?->effective_from,
            'updated_at' => $record?->updated_at,
        ];
    }

    public function defaults(): array
    {
        return [
            'consultation_rules' => [
                'immediate_fee' => 'TZS 75,000',
                'scheduled_fee' => 'TZS 50,000',
                'assignment_timeout' => '1440 minutes',
                'report_target' => '30 minutes',
            ],
            'service_availability' => [],
            'privacy_controls' => [
                'require_consent_before_ecg' => true,
                'mask_data_in_exports' => true,
                'session_timeout_enabled' => true,
            ],
            'default_locale_code' => DB::table('locales')->where('code', 'en')->where('is_active', true)->value('code'),
        ];
    }

    public function enabledForRegion(?int $regionId): bool
    {
        if ($regionId === null) {
            return true;
        }

        $regionName = DB::table('regions')->where('id', $regionId)->value('name');
        if (! $regionName) {
            return false;
        }

        $availability = $this->current()['data']['service_availability'] ?? [];

        return ! array_key_exists($regionName, $availability) || (bool) $availability[$regionName];
    }

    public function privacyEnabled(string $key, bool $default = false): bool
    {
        $privacy = $this->current()['data']['privacy_controls'] ?? [];

        return array_key_exists($key, $privacy) ? (bool) $privacy[$key] : $default;
    }

    public function consultationRule(string $key, mixed $default = null): mixed
    {
        return $this->current()['data']['consultation_rules'][$key] ?? $default;
    }

    /** @return array{amount_minor:int,currency_id:int,currency_code:string,version:int}|null */
    public function feeOverride(string $bookingType): ?array
    {
        if (! in_array($bookingType, ['immediate', 'scheduled'], true)) {
            return null;
        }
        $current = $this->current();
        if ($current['version'] === 0) {
            return null;
        }

        $value = $current['data']['consultation_rules'][$bookingType.'_fee'] ?? null;
        if (! is_string($value) || preg_match('/^([A-Z]{3})\\s+([0-9,]+(?:\\.[0-9]{1,2})?)$/', $value, $parts) !== 1) {
            return null;
        }

        $currency = DB::table('currencies')->where('code', $parts[1])->where('is_active', true)->first(['id', 'code', 'minor_unit']);
        if (! $currency) {
            return null;
        }

        $amountMinor = (int) round((float) str_replace(',', '', $parts[2]) * (10 ** (int) $currency->minor_unit));

        return [
            'amount_minor' => $amountMinor,
            'currency_id' => (int) $currency->id,
            'currency_code' => $currency->code,
            'version' => (int) $current['version'],
        ];
    }

    public function ruleMinutes(string $key, int $default): int
    {
        $value = $this->consultationRule($key);
        if (! is_string($value) || preg_match('/^([1-9][0-9]*) minutes?$/', $value, $matches) !== 1) {
            return $default;
        }

        return min(1440, (int) $matches[1]);
    }

    public function hasCurrentEcgConsent(int $userId): bool
    {
        return DB::table('consents')
            ->join('policies', 'policies.id', '=', 'consents.policy_id')
            ->join('policy_types', 'policy_types.id', '=', 'policies.policy_type_id')
            ->where('consents.user_id', $userId)
            ->whereNull('consents.withdrawn_at')
            ->where('policy_types.code', 'ecg_data_processing')
            ->where('policies.state', 'published')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('policies as newer_policies')
                    ->whereColumn('newer_policies.policy_type_id', 'policies.policy_type_id')
                    ->whereColumn('newer_policies.locale_id', 'policies.locale_id')
                    ->where('newer_policies.state', 'published')
                    ->where(function ($version): void {
                        $version->whereColumn('newer_policies.published_at', '>', 'policies.published_at')
                            ->orWhere(function ($sameTime): void {
                                $sameTime->whereColumn('newer_policies.published_at', '=', 'policies.published_at')
                                    ->whereColumn('newer_policies.id', '>', 'policies.id');
                            });
                    });
            })
            ->whereColumn('consents.policy_id', 'policies.id')
            ->exists();
    }

    public function hasEcgUploadConsent(int $actorId, int $subjectPatientId): bool
    {
        if (! $this->privacyEnabled('require_consent_before_ecg', true)) {
            return true;
        }

        // When a guardian uploads or attaches ECGs for a family member, check the guardian's active consent.
        $consenterId = $actorId !== $subjectPatientId ? $actorId : $subjectPatientId;

        return $this->hasCurrentEcgConsent($consenterId);
    }

    public function maskExportData(): bool
    {
        return $this->privacyEnabled('mask_data_in_exports', true);
    }

    public function enforcementStatus(): array
    {
        $current = $this->current();
        $rules = $current['data']['consultation_rules'] ?? [];
        $feeCurrencies = [];
        foreach (['immediate_fee', 'scheduled_fee'] as $feeKey) {
            if (preg_match('/^([A-Z]{3})\\s+/', (string) ($rules[$feeKey] ?? ''), $matches) === 1) {
                $feeCurrencies[$feeKey] = DB::table('currencies')->where('code', $matches[1])->where('is_active', true)->exists();
            } else {
                $feeCurrencies[$feeKey] = false;
            }
        }

        return [
            'consultation_fees' => [
                'enforced' => $current['version'] > 0 && ! in_array(false, $feeCurrencies, true),
                'booking_types' => ['immediate', 'scheduled'],
                'active_currencies' => $feeCurrencies,
                'note' => 'Fee overrides apply to new quotes when the configured currency is active.',
            ],
            'assignment_timeout' => ['enforced' => true, 'unit' => 'minutes', 'applies_to' => 'clinician acceptance'],
            'report_target' => ['enforced' => true, 'unit' => 'minutes', 'returned_as' => 'report_due_at and report_overdue'],
            'service_availability' => ['enforced' => true, 'applies_to' => 'specialist directory, slot lookup, slot holds, consultation submission'],
            'require_consent_before_ecg' => ['enforced' => $this->privacyEnabled('require_consent_before_ecg', true), 'applies_to' => 'ECG recording creation'],
            'mask_data_in_exports' => ['enforced' => $this->maskExportData(), 'applies_to' => 'administrator CSV exports'],
            'session_timeout' => ['enforced' => $this->privacyEnabled('session_timeout_enabled', true), 'minutes' => 15, 'applies_to' => 'Sanctum platform bearer tokens'],
        ];
    }
}
