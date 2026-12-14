<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlatformConfigurationController extends Controller
{
    public function show(Request $request, PlatformConfigurationService $configuration): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        return response()->json($configuration->current() + ['enforcement' => $configuration->enforcementStatus()]);
    }

    public function update(Request $request, PlatformConfigurationService $configuration): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $values = $request->validate([
            'consultation_rules' => ['required', 'array'],
            'consultation_rules.immediate_fee' => ['required', 'string', 'regex:/^[A-Z]{3}\\s+[0-9,]+(?:\\.[0-9]{1,2})?$/'],
            'consultation_rules.scheduled_fee' => ['required', 'string', 'regex:/^[A-Z]{3}\\s+[0-9,]+(?:\\.[0-9]{1,2})?$/'],
            'consultation_rules.assignment_timeout' => ['required', 'string', 'regex:/^[1-9][0-9]* minutes?$/'],
            'consultation_rules.report_target' => ['required', 'string', 'regex:/^[1-9][0-9]* minutes?$/'],
            'service_availability' => ['required', 'array'],
            'service_availability.*' => ['required', 'boolean'],
            'privacy_controls' => ['required', 'array'],
            'privacy_controls.require_consent_before_ecg' => ['required', 'boolean'],
            'privacy_controls.mask_data_in_exports' => ['required', 'boolean'],
            'privacy_controls.session_timeout_enabled' => ['required', 'boolean'],
            'default_locale_code' => ['nullable', 'string', 'max:20', Rule::exists('locales', 'code')->where('is_active', true)],
        ]);

        $values['consultation_rules']['immediate_fee'] = $this->normalizeMoney($values['consultation_rules']['immediate_fee']);
        $values['consultation_rules']['scheduled_fee'] = $this->normalizeMoney($values['consultation_rules']['scheduled_fee']);
        $values['consultation_rules']['assignment_timeout'] = $this->normalizeMinutes($values['consultation_rules']['assignment_timeout']);
        $values['consultation_rules']['report_target'] = $this->normalizeMinutes($values['consultation_rules']['report_target']);

        $id = DB::transaction(function () use ($values, $adminId, $request): int {
            $now = now();
            $current = DB::table('business_settings')
                ->where('scope_type', 'platform')
                ->whereNull('scope_id')
                ->where('setting_key', 'platform_configuration')
                ->where(fn (Builder $query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $now))
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();
            if ($current) {
                DB::table('business_settings')->where('id', $current->id)->update([
                    'effective_to' => $now,
                    'updated_at' => $now,
                ]);
            }

            $version = ((int) ($current->version ?? 0)) + 1;
            $id = DB::table('business_settings')->insertGetId([
                'scope_type' => 'platform',
                'scope_id' => null,
                'setting_key' => 'platform_configuration',
                'setting_value' => json_encode($values, JSON_THROW_ON_ERROR),
                'version' => $version,
                'effective_from' => $now,
                'effective_to' => null,
                'changed_by' => $adminId,
                'reason' => 'Updated platform configuration from Settings & audit.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('audit_events')->insert([
                'actor_id' => $adminId,
                'action' => 'admin.platform_configuration_updated',
                'resource_type' => 'business_setting',
                'resource_id' => (string) $id,
                'purpose' => 'Platform configuration',
                'ip_address' => $request->ip(),
                'trace_id' => $request->header('X-Trace-Id'),
                'details' => json_encode(['version' => $version, 'keys' => array_keys($values)], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            return $id;
        });

        return response()->json([
            'data' => $values,
            'version' => (int) DB::table('business_settings')->where('id', $id)->value('version'),
            'updated_at' => DB::table('business_settings')->where('id', $id)->value('updated_at'),
            'enforcement' => $configuration->enforcementStatus(),
        ], 200);
    }

    private function normalizeMoney(string $value): string
    {
        [$currency, $amount] = array_pad(preg_split('/\\s+/', trim($value), 2), 2, null);

        $formatted = number_format((float) str_replace(',', '', $amount), 2, '.', ',');
        $formatted = str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : rtrim(rtrim($formatted, '0'), '.');

        return strtoupper($currency).' '.$formatted;
    }

    private function normalizeMinutes(string $value): string
    {
        preg_match('/^([1-9][0-9]*)/', $value, $matches);

        return (int) $matches[1].' minutes';
    }

    private function isAdmin(int $userId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 2)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }
}
