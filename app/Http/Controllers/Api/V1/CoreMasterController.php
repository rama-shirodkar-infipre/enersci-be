<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\LocalizedContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CoreMasterController extends Controller
{
    /** List active master values for signed-in app users. */
    public function index(Request $request, string $resource): JsonResponse
    {
        return $this->listMasters($request, $resource, false);
    }

    /** Let Admin list active and inactive master values. */
    public function adminIndex(Request $request, string $resource): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        return $this->listMasters($request, $resource, true);
    }

    /** Create one of the four supported core master records. */
    public function store(Request $request, string $resource): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $config = $this->resourceConfig($resource);
        if (! $config) {
            return $this->notFound();
        }

        $validated = Validator::make($request->all(), $this->createRules($resource, $request))->validate();

        if ($resource === 'service-tier-rates') {
            $validated['region_id'] ??= null;
            $validated['effective_to'] ??= null;
        }

        if ($resource === 'commission-rules') {
            $validated['service_tier_id'] ??= null;
            $validated['region_id'] ??= null;
            $validated['effective_to'] ??= null;
        }

        $this->validateActiveParent($resource, $validated);
        if ($resource === 'service-tiers') {
            $this->validateActiveSpecialties($validated['specialty_ids']);
        }

        if ($resource === 'regions') {
            $validated['region_type'] = 'region';
        } elseif ($resource === 'states') {
            $validated['region_type'] = $validated['region_type'] ?? 'state';
        }

        if ($resource === 'service-tier-rates') {
            return $this->storeServiceTierRate($request, $validated);
        }

        if ($resource === 'commission-rules') {
            return $this->storeCommissionRule($request, $validated);
        }

        if ($resource === 'locales' && $this->fallbackWouldLoop($validated['code'], $validated['fallback_code'] ?? null)) {
            return response()->json(['message' => 'The locale fallback would create a loop.'], 422);
        }

        $specialtyIds = $resource === 'service-tiers' ? ($validated['specialty_ids'] ?? []) : [];
        unset($validated['specialty_ids']);

        $now = now();
        $activeColumn = $config['active_column'] ?? 'is_active';
        $values = array_merge($validated, [
            $activeColumn => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = DB::transaction(function () use ($config, $resource, $values, $request, $specialtyIds): int {
            $id = DB::table($config['table'])->insertGetId($values);
            if ($resource === 'service-tiers') {
                $this->syncServiceTierSpecialties($id, $specialtyIds);
            }
            $this->recordAudit($request->user()->id, "master.{$resource}.created", $resource, $id);

            return $id;
        });

        return response()->json([
            'data' => $resource === 'service-tiers'
                ? $this->masterListData($resource, DB::table($config['table'])->where('id', $id)->first())
                : DB::table($config['table'])->where('id', $id)->first(),
        ], 201);
    }

    /** Update editable fields while keeping each master's code stable. */
    public function update(Request $request, string $resource, int $id): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $config = $this->resourceConfig($resource);
        if (! $config) {
            return $this->notFound();
        }

        if ($resource === 'ecg-device-profiles') {
            return response()->json([
                'message' => 'Device profiles are versioned. Create a new profile version, then deactivate the old one.',
            ], 409);
        }

        if ($resource === 'service-tier-rates') {
            return $this->closeServiceTierRate($request, $id);
        }

        if ($resource === 'commission-rules') {
            return $this->closeCommissionRule($request, $id);
        }

        $record = DB::table($config['table'])->where('id', $id)->first();
        if (! $record) {
            return $this->notFound();
        }

        $validated = Validator::make($request->all(), $this->updateRules($resource, $record))->validate();
        if ($validated === []) {
            return response()->json(['message' => 'Provide at least one field to update.'], 422);
        }

        if ($resource === 'locales'
            && array_key_exists('fallback_code', $validated)
            && $this->fallbackWouldLoop($record->code, $validated['fallback_code'])) {
            return response()->json(['message' => 'The locale fallback would create a loop.'], 422);
        }

        if ($resource === 'locales'
            && ! empty($validated['fallback_code'])
            && ! DB::table('locales')->where('code', $validated['fallback_code'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active fallback locale.'], 422);
        }

        if ($resource === 'payment-methods'
            && array_key_exists('provider_id', $validated)
            && ! empty($validated['provider_id'])
            && ! DB::table('payment_providers')->where('id', $validated['provider_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active payment provider.'], 422);
        }

        $specialtyIds = $resource === 'service-tiers' ? ($validated['specialty_ids'] ?? null) : null;
        unset($validated['specialty_ids']);
        if ($specialtyIds !== null) {
            $this->validateActiveSpecialties($specialtyIds);
        }
        $validated['updated_at'] = now();

        DB::transaction(function () use ($config, $resource, $id, $validated, $request, $specialtyIds): void {
            if ($validated !== ['updated_at' => $validated['updated_at']]) {
                DB::table($config['table'])->where('id', $id)->update($validated);
            }
            if ($resource === 'service-tiers' && $specialtyIds !== null) {
                $this->syncServiceTierSpecialties($id, $specialtyIds);
            }
            $this->recordAudit($request->user()->id, "master.{$resource}.updated", $resource, $id);
        });

        return response()->json([
            'data' => $resource === 'service-tiers'
                ? $this->masterListData($resource, DB::table($config['table'])->where('id', $id)->first())
                : DB::table($config['table'])->where('id', $id)->first(),
        ]);
    }

    /** Deactivate instead of deleting a master value that may already be referenced. */
    public function deactivate(Request $request, string $resource, int $id): JsonResponse
    {
        if (! $this->isAdmin($request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $config = $this->resourceConfig($resource);
        if (! $config) {
            return $this->notFound();
        }

        if (array_key_exists('active_column', $config) && $config['active_column'] === null) {
            return response()->json([
                'message' => 'This master uses effective dates. Update its effective_to value to close it.',
            ], 409);
        }

        $record = DB::table($config['table'])->where('id', $id)->first();
        if (! $record) {
            return $this->notFound();
        }

        DB::transaction(function () use ($config, $resource, $id, $request): void {
            DB::table($config['table'])->where('id', $id)->update([
                ($config['active_column'] ?? 'is_active') => false,
                'updated_at' => now(),
            ]);
            $this->recordAudit($request->user()->id, "master.{$resource}.deactivated", $resource, $id);
        });

        return response()->json([
            'data' => DB::table($config['table'])->where('id', $id)->first(),
        ]);
    }

    private function listMasters(Request $request, string $resource, bool $includeInactive): JsonResponse
    {
        $config = $this->resourceConfig($resource);
        if (! $config) {
            return $this->notFound();
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'region_id' => ['sometimes', 'integer', 'exists:regions,id'],
            'vendor_id' => ['sometimes', 'integer', 'exists:device_vendors,id'],
            'model_id' => ['sometimes', 'integer', 'exists:device_models,id'],
            'provider_id' => ['sometimes', 'integer', 'exists:payment_providers,id'],
            'service_tier_id' => ['sometimes', 'integer', 'exists:service_tiers,id'],
            'service_mode_id' => ['sometimes', 'integer', 'exists:service_modes,id'],
            'currency_id' => ['sometimes', 'integer', 'exists:currencies,id'],
            'plan_id' => ['sometimes', 'integer', 'exists:subscription_plans,id'],
            'application_type' => ['sometimes', Rule::in(['agent', 'driver'])],
        ]);

        $query = DB::table($config['table']);

        if (in_array($resource, ['regions', 'states'], true)) {
            $query->join('countries', 'countries.id', '=', 'regions.country_id')
                ->select(
                    'regions.*',
                    'countries.code as country_code',
                    'countries.name as country_name',
                );
            if (! $includeInactive) {
                $query->where('countries.is_active', true);
            }
            if ($resource === 'states') {
                $query->whereIn('regions.region_type', ['state', 'union_territory']);
            } else {
                $query->where('regions.region_type', 'region');
            }
            if (isset($filters['country_id'])) {
                $query->where('regions.country_id', $filters['country_id']);
            }
        } elseif ($resource === 'districts') {
            $query->join('regions', 'regions.id', '=', 'districts.region_id')
                ->join('countries', 'countries.id', '=', 'regions.country_id')
                ->select(
                    'districts.*',
                    'regions.code as region_code',
                    'regions.name as region_name',
                    'regions.region_type',
                    'countries.id as country_id',
                    'countries.code as country_code',
                    'countries.name as country_name',
                );
            if (! $includeInactive) {
                $query->where('regions.is_active', true)->where('countries.is_active', true);
            }
            if (isset($filters['region_id'])) {
                $query->where('districts.region_id', $filters['region_id']);
            }
        } elseif ($resource === 'device-models') {
            $query->join('device_vendors', 'device_vendors.id', '=', 'device_models.vendor_id')
                ->select('device_models.*', 'device_vendors.code as vendor_code', 'device_vendors.name as vendor_name');
            if (! $includeInactive) {
                $query->where('device_vendors.is_active', true);
            }
            if (isset($filters['vendor_id'])) {
                $query->where('device_models.vendor_id', $filters['vendor_id']);
            }
        } elseif ($resource === 'ecg-device-profiles') {
            $query->join('device_models', 'device_models.id', '=', 'ecg_device_profiles.model_id')
                ->join('device_vendors', 'device_vendors.id', '=', 'device_models.vendor_id')
                ->select(
                    'ecg_device_profiles.*',
                    'device_models.vendor_id as profile_vendor_id',
                    'device_models.code as model_code',
                    'device_models.name as model_name',
                    'device_vendors.code as vendor_code',
                    'device_vendors.name as vendor_name',
                );
            if (! $includeInactive) {
                $query->where('device_models.is_active', true)->where('device_vendors.is_active', true);
            }
            if (isset($filters['model_id'])) {
                $query->where('ecg_device_profiles.model_id', $filters['model_id']);
            }
            if (isset($filters['vendor_id'])) {
                $query->where('device_models.vendor_id', $filters['vendor_id']);
            }
        } elseif ($resource === 'service-tier-rates') {
            $query->join('service_tiers', 'service_tiers.id', '=', 'service_tier_rates.service_tier_id')
                ->join('service_modes', 'service_modes.id', '=', 'service_tier_rates.service_mode_id')
                ->join('currencies', 'currencies.id', '=', 'service_tier_rates.currency_id')
                ->leftJoin('regions', 'regions.id', '=', 'service_tier_rates.region_id')
                ->select(
                    'service_tier_rates.*',
                    'service_tiers.code as service_tier_code',
                    'service_tiers.name as service_tier_name',
                    'service_modes.name as service_mode_name',
                    'service_modes.code as service_mode_code',
                    'currencies.name as currency_name',
                    'currencies.code as currency_code',
                    'regions.id as rate_region_id',
                    'regions.code as region_code',
                    'regions.name as region_name',
                );
            if (! $includeInactive) {
                $query->where('service_tiers.is_enabled', true)
                    ->where('service_modes.is_active', true)
                    ->where('currencies.is_active', true)
                    ->where(function ($builder): void {
                        $builder->whereNull('service_tier_rates.region_id')
                            ->orWhere('regions.is_active', true);
                    })
                    ->where(function ($builder): void {
                        $builder->whereNull('service_tier_rates.effective_to')
                            ->orWhere('service_tier_rates.effective_to', '>', now());
                    });
            }
            foreach (['service_tier_id', 'service_mode_id', 'currency_id', 'region_id'] as $column) {
                if (isset($filters[$column])) {
                    $query->where('service_tier_rates.'.$column, $filters[$column]);
                }
            }
        } elseif ($resource === 'payment-methods') {
            $query->leftJoin('payment_providers', 'payment_providers.id', '=', 'payment_methods.provider_id')
                ->select('payment_methods.*', 'payment_providers.code as provider_code', 'payment_providers.name as provider_name');
            if (! $includeInactive) {
                $query->where(function ($builder): void {
                    $builder->whereNull('payment_methods.provider_id')
                        ->orWhere('payment_providers.is_active', true);
                });
            }
            if (isset($filters['provider_id'])) {
                $query->where('payment_methods.provider_id', $filters['provider_id']);
            }
        } elseif ($resource === 'commission-rules') {
            $query->leftJoin('service_tiers', 'service_tiers.id', '=', 'commission_rules.service_tier_id')
                ->leftJoin('regions', 'regions.id', '=', 'commission_rules.region_id')
                ->select(
                    'commission_rules.*',
                    'service_tiers.code as service_tier_code',
                    'service_tiers.name as service_tier_name',
                    'regions.code as region_code',
                    'regions.name as region_name',
                );
            if (! $includeInactive) {
                $query->where(function ($builder): void {
                    $builder->whereNull('commission_rules.effective_to')
                        ->orWhere('commission_rules.effective_to', '>', now());
                })->where(function ($builder): void {
                    $builder->whereNull('commission_rules.service_tier_id')
                        ->orWhere('service_tiers.is_enabled', true);
                })->where(function ($builder): void {
                    $builder->whereNull('commission_rules.region_id')
                        ->orWhere('regions.is_active', true);
                });
            }
            if (isset($filters['service_tier_id'])) {
                $query->where('commission_rules.service_tier_id', $filters['service_tier_id']);
            }
            if (isset($filters['region_id'])) {
                $query->where('commission_rules.region_id', $filters['region_id']);
            }
        } elseif ($resource === 'subscription-plans') {
            $query->join('currencies', 'currencies.id', '=', 'subscription_plans.currency_id')
                ->select(
                    'subscription_plans.*',
                    'currencies.code as currency_code',
                    'currencies.name as currency_name',
                );
        } elseif ($resource === 'subscription-entitlements') {
            $query->join('subscription_plans', 'subscription_plans.id', '=', 'subscription_entitlements.plan_id')
                ->select('subscription_entitlements.*', 'subscription_plans.code as plan_code', 'subscription_plans.name as plan_name');
            if (! $includeInactive) {
                $query->where('subscription_plans.is_active', true);
            }
            if (isset($filters['plan_id'])) {
                $query->where('subscription_entitlements.plan_id', $filters['plan_id']);
            }
        }

        if ($resource === 'commission-rules') {
            if (! empty($values['service_tier_id'])
                && ! DB::table('service_tiers')->where('id', $values['service_tier_id'])->where('is_enabled', true)->exists()) {
                abort(422, 'Choose an enabled service tier.');
            }

        }

        if (! $includeInactive && array_key_exists('active_column', $config) && $config['active_column'] !== null) {
            $query->where($config['table'].'.'.$config['active_column'], true);
        } elseif (! $includeInactive && ! array_key_exists('active_column', $config)) {
            $query->where($config['table'].'.is_active', true);
        }

        if (isset($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $searchColumns = $config['search_columns'] ?? ['code', 'name'];
            $query->where(function ($builder) use ($config, $searchColumns, $search): void {
                foreach ($searchColumns as $index => $column) {
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $builder->{$method}($config['table'].'.'.$column, 'like', $search);
                }
            });
        }

        if ($resource === 'field-document-types' && isset($filters['application_type'])) {
            $query->where('field_document_types.application_type', $filters['application_type']);
        }

        if (isset($config['sort'])) {
            $query->orderBy($config['table'].'.'.$config['sort'], $config['sort_direction'] ?? 'asc');
        }

        if (isset($config['secondary_sort'])) {
            $query->orderBy($config['table'].'.'.$config['secondary_sort'], $config['secondary_sort_direction'] ?? 'asc');
        } elseif (! in_array($resource, ['ecg-device-profiles', 'service-tier-rates', 'commission-rules', 'subscription-entitlements'], true)) {
            $query->orderBy($config['table'].'.name');
        }

        $page = $query->paginate(50);
        $items = $page->getCollection()->map(fn (object $record): array => $this->masterListData($resource, $record, false))->all();
        $localizer = app(LocalizedContentService::class);
        $translationType = $resource === 'states' ? 'regions' : $resource;
        $fields = $localizer->translatableFields();
        if (isset($fields[$translationType])) {
            $items = $localizer->localizeMany($translationType, $items, $fields[$translationType]);
        }
        if ($resource === 'service-tiers') {
            $specialties = [];
            foreach ($items as $item) {
                foreach ($item['specialties'] ?? [] as $specialty) {
                    $specialties[] = (array) $specialty;
                }
            }
            $localizedSpecialties = collect($localizer->localizeMany('specialties', $specialties, ['name']))->keyBy('id');
            foreach ($items as &$item) {
                $item['specialties'] = collect($item['specialties'] ?? [])->map(fn ($specialty) => $localizedSpecialties->get($specialty->id, (array) $specialty))->values()->all();
            }
            unset($item);
        }
        $page->setCollection(collect($items));

        return response()->json($page);
    }

    private function resourceConfig(string $resource): ?array
    {
        return match ($resource) {
            'countries' => ['table' => 'countries'],
            'regions' => ['table' => 'regions'],
            'states' => ['table' => 'regions'],
            'districts' => ['table' => 'districts'],
            'locales' => ['table' => 'locales'],
            'specialties' => ['table' => 'specialties', 'sort' => 'sort_order'],
            'languages' => ['table' => 'languages'],
            'medical-item-types' => ['table' => 'medical_item_types'],
            'relationship-types' => ['table' => 'relationship_types', 'sort' => 'sort_order'],
            'measurement-units' => ['table' => 'measurement_units'],
            'facility-types' => ['table' => 'facility_types'],
            'facility-capabilities' => ['table' => 'facility_capabilities'],
            'referral-service-types' => ['table' => 'referral_service_types'],
            'device-vendors' => ['table' => 'device_vendors'],
            'device-models' => ['table' => 'device_models'],
            'ecg-device-profiles' => [
                'table' => 'ecg_device_profiles',
                'sort' => 'effective_from',
                'sort_direction' => 'desc',
                'secondary_sort' => 'profile_version',
                'secondary_sort_direction' => 'desc',
                'search_columns' => ['profile_version', 'lead_configuration', 'format_code'],
            ],
            'service-modes' => ['table' => 'service_modes'],
            'currencies' => ['table' => 'currencies'],
            'service-tiers' => ['table' => 'service_tiers', 'active_column' => 'is_enabled'],
            'service-tier-rates' => [
                'table' => 'service_tier_rates',
                'active_column' => null,
                'sort' => 'effective_from',
                'sort_direction' => 'desc',
                'search_columns' => ['amount_minor'],
            ],
            'payment-providers' => ['table' => 'payment_providers'],
            'payment-methods' => ['table' => 'payment_methods'],
            'commission-rules' => [
                'table' => 'commission_rules',
                'active_column' => null,
                'sort' => 'effective_from',
                'sort_direction' => 'desc',
                'search_columns' => ['percent_basis_points'],
            ],
            'subscription-plans' => ['table' => 'subscription_plans'],
            'subscription-entitlements' => [
                'table' => 'subscription_entitlements',
                'sort' => 'code',
                'active_column' => 'is_active',
                'search_columns' => ['code', 'value'],
            ],
            'emergency-trigger-types' => ['table' => 'emergency_trigger_types'],
            'emergency-urgency-levels' => ['table' => 'emergency_urgency_levels', 'sort' => 'sort_order'],
            'clinical-dispositions' => ['table' => 'clinical_dispositions'],
            'cancellation-reasons' => ['table' => 'cancellation_reason_codes'],
            'decline-reasons' => ['table' => 'decline_reason_codes'],
            'field-document-types' => ['table' => 'field_document_types'],
            'application-decision-reasons' => ['table' => 'application_decision_reasons'],
            'policy-types' => ['table' => 'policy_types'],
            'data-rights-request-types' => ['table' => 'data_rights_request_types'],
            'share-data-categories' => ['table' => 'share_data_categories'],
            'support-categories' => ['table' => 'support_categories'],
            'support-priorities' => ['table' => 'support_priorities', 'sort' => 'sort_order'],
            'notification-categories' => ['table' => 'notification_categories'],
            'export-formats' => ['table' => 'export_formats'],
            'time-zones' => ['table' => 'time_zones'],
            default => null,
        };
    }

    private function createRules(string $resource, Request $request): array
    {
        return match ($resource) {
            'countries' => [
                'code' => ['required', 'string', 'regex:/^[A-Z]{2}$/', Rule::unique('countries', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
            ],
            'regions' => [
                'country_id' => ['required', 'integer', 'exists:countries,id'],
                'code' => ['required', 'string', 'max:40', Rule::unique('regions', 'code')->where('country_id', $request->input('country_id'))],
                'name' => ['required', 'string', 'min:2', 'max:120'],
            ],
            'states' => [
                'country_id' => ['required', 'integer', 'exists:countries,id'],
                'code' => ['required', 'string', 'max:40', Rule::unique('regions', 'code')->where('country_id', $request->input('country_id'))],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'region_type' => ['sometimes', 'in:state,union_territory'],
            ],
            'districts' => [
                'region_id' => ['required', 'integer', 'exists:regions,id'],
                'code' => ['required', 'string', 'max:40', Rule::unique('districts', 'code')->where('region_id', $request->input('region_id'))],
                'name' => ['required', 'string', 'min:2', 'max:120'],
            ],
            'locales' => [
                'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', Rule::unique('locales', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'fallback_code' => ['nullable', 'string', 'max:20', 'exists:locales,code'],
            ],
            'specialties' => [
                'code' => ['required', 'string', 'max:60', Rule::unique('specialties', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'sort_order' => ['sometimes', 'integer', 'min:0'],
            ],
            'languages' => [
                'code' => ['required', 'string', 'max:20', Rule::unique('languages', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
            ],
            'medical-item-types' => [
                'code' => ['required', 'string', 'max:40', Rule::unique('medical_item_types', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:100'],
            ],
            'relationship-types' => [
                'code' => ['required', 'string', 'max:40', Rule::unique('relationship_types', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:100'],
                'sort_order' => ['sometimes', 'integer', 'min:0'],
            ],
            'measurement-units' => [
                'code' => ['required', 'string', 'max:30', Rule::unique('measurement_units', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'symbol' => ['nullable', 'string', 'max:20'],
            ],
            'facility-types' => $this->simpleCatalogRules('facility_types', 60, 120),
            'facility-capabilities' => $this->simpleCatalogRules('facility_capabilities', 60, 120),
            'referral-service-types' => $this->simpleCatalogRules('referral_service_types', 50, 120),
            'device-vendors' => $this->simpleCatalogRules('device_vendors', 60, 120),
            'device-models' => [
                'vendor_id' => ['required', 'integer', 'exists:device_vendors,id'],
                'code' => ['required', 'string', 'max:80', Rule::unique('device_models', 'code')->where('vendor_id', $request->input('vendor_id'))],
                'name' => ['required', 'string', 'min:2', 'max:120'],
            ],
            'ecg-device-profiles' => [
                'model_id' => ['required', 'integer', 'exists:device_models,id'],
                'profile_version' => ['required', 'string', 'max:40', Rule::unique('ecg_device_profiles', 'profile_version')->where('model_id', $request->input('model_id'))],
                'min_firmware' => ['nullable', 'string', 'max:80'],
                'max_firmware' => ['nullable', 'string', 'max:80'],
                'lead_configuration' => ['required', 'string', 'max:80'],
                'sampling_rate_min' => ['required', 'integer', 'min:1'],
                'sampling_rate_max' => ['required', 'integer', 'gte:sampling_rate_min'],
                'format_code' => ['required', 'string', 'max:40'],
                'effective_from' => ['nullable', 'date'],
                'effective_to' => [
                    'nullable',
                    'date',
                    ...($request->filled('effective_from') ? ['after:effective_from'] : []),
                ],
            ],
            'service-modes' => $this->simpleCatalogRules('service_modes', 40, 100),
            'currencies' => [
                'code' => ['required', 'string', 'regex:/^[A-Z]{3}$/', Rule::unique('currencies', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'minor_unit' => ['sometimes', 'integer', 'min:0', 'max:4'],
            ],
            'service-tiers' => [
                'code' => ['required', 'string', 'max:60', Rule::unique('service_tiers', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'summary' => ['nullable', 'string', 'max:500'],
                'sla_minutes' => ['nullable', 'integer', 'min:1'],
                'consultation_duration_minutes' => ['required', 'integer', 'min:5', 'max:240'],
                'specialty_ids' => ['required', 'array', 'min:1'],
                'specialty_ids.*' => ['integer', 'distinct', 'exists:specialties,id'],
            ],
            'service-tier-rates' => [
                'service_tier_id' => ['required', 'integer', 'exists:service_tiers,id'],
                'service_mode_id' => ['required', 'integer', 'exists:service_modes,id'],
                'region_id' => ['nullable', 'integer', 'exists:regions,id'],
                'currency_id' => ['required', 'integer', 'exists:currencies,id'],
                'amount_minor' => ['required', 'integer', 'min:1'],
                'effective_from' => ['required', 'date'],
                'effective_to' => [
                    'nullable',
                    'date',
                    ...($request->filled('effective_from') ? ['after_or_equal:effective_from'] : []),
                ],
            ],
            'payment-providers' => [
                'code' => ['required', 'string', 'max:50', Rule::unique('payment_providers', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:100'],
                'environment' => ['sometimes', 'in:sandbox,production'],
            ],
            'payment-methods' => [
                'provider_id' => ['nullable', 'integer', 'exists:payment_providers,id'],
                'code' => ['required', 'string', 'max:50', Rule::unique('payment_methods', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:100'],
            ],
            'commission-rules' => [
                'service_tier_id' => ['nullable', 'integer', 'exists:service_tiers,id'],
                'region_id' => ['nullable', 'integer', 'exists:regions,id'],
                'percent_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
                'effective_from' => ['required', 'date'],
                'effective_to' => [
                    'nullable',
                    'date',
                    ...($request->filled('effective_from') ? ['after:effective_from'] : []),
                ],
            ],
            'subscription-plans' => [
                'code' => ['required', 'string', 'max:60', Rule::unique('subscription_plans', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'currency_id' => ['required', 'integer', 'exists:currencies,id'],
                'amount_minor' => ['required', 'integer', 'min:0'],
                'duration_days' => ['required', 'integer', 'min:1'],
            ],
            'subscription-entitlements' => [
                'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
                'code' => ['required', 'string', 'max:80', Rule::unique('subscription_entitlements', 'code')->where('plan_id', $request->input('plan_id'))],
                'value' => ['nullable', 'string', 'max:255'],
            ],
            'emergency-trigger-types' => $this->simpleCatalogRules('emergency_trigger_types', 50, 120),
            'emergency-urgency-levels' => [
                'code' => ['required', 'string', 'max:30', Rule::unique('emergency_urgency_levels', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'sort_order' => ['sometimes', 'integer', 'min:0'],
            ],
            'clinical-dispositions' => [
                'code' => ['required', 'string', 'max:50', Rule::unique('clinical_dispositions', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'requires_referral' => ['sometimes', 'boolean'],
            ],
            'cancellation-reasons' => $this->simpleCatalogRules('cancellation_reason_codes', 50, 120),
            'decline-reasons' => $this->simpleCatalogRules('decline_reason_codes', 50, 120),
            'field-document-types' => [
                'application_type' => ['required', 'in:agent,driver'],
                'code' => ['required', 'string', 'max:50', Rule::unique('field_document_types', 'code')->where('application_type', $request->input('application_type'))],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'required' => ['sometimes', 'boolean'],
            ],
            'application-decision-reasons' => $this->simpleCatalogRules('application_decision_reasons', 50, 120),
            'policy-types' => [
                'code' => ['required', 'string', 'max:50', Rule::unique('policy_types', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'requires_acceptance' => ['sometimes', 'boolean'],
            ],
            'data-rights-request-types' => $this->simpleCatalogRules('data_rights_request_types', 40, 100),
            'share-data-categories' => $this->simpleCatalogRules('share_data_categories', 50, 120),
            'support-categories' => $this->simpleCatalogRules('support_categories', 50, 100),
            'support-priorities' => [
                'code' => ['required', 'string', 'max:30', Rule::unique('support_priorities', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:80'],
                'sort_order' => ['sometimes', 'integer', 'min:0'],
                'sla_minutes' => ['nullable', 'integer', 'min:1', 'max:525600'],
            ],
            'notification-categories' => $this->simpleCatalogRules('notification_categories', 50, 100),
            'export-formats' => $this->simpleCatalogRules('export_formats', 20, 60),
            'time-zones' => [
                'code' => ['required', 'string', 'max:80', 'timezone', Rule::unique('time_zones', 'code')],
                'name' => ['required', 'string', 'min:2', 'max:120'],
            ],
        };
    }

    private function updateRules(string $resource, object $record): array
    {
        if ($resource === 'subscription-entitlements') {
            return [
                'value' => ['sometimes', 'nullable', 'string', 'max:255'],
            ];
        }

        $maxNameLength = match ($resource) {
            'locales', 'languages', 'measurement-units', 'currencies', 'emergency-urgency-levels', 'support-priorities' => 80,
            'medical-item-types', 'relationship-types', 'payment-providers', 'payment-methods' => 100,
            'data-rights-request-types', 'support-categories', 'notification-categories' => 100,
            'export-formats' => 60,
            default => 120,
        };
        $rules = ['name' => ['sometimes', 'required', 'string', 'min:2', 'max:'.$maxNameLength]];

        if ($resource === 'locales') {
            $rules['fallback_code'] = [
                'sometimes', 'nullable', 'string', 'max:20', 'exists:locales,code', Rule::notIn([$record->code]),
            ];
        }

        if ($resource === 'specialties') {
            $rules['sort_order'] = ['sometimes', 'integer', 'min:0'];
        }

        if ($resource === 'relationship-types') {
            $rules['sort_order'] = ['sometimes', 'integer', 'min:0'];
        }

        if ($resource === 'measurement-units') {
            $rules['symbol'] = ['sometimes', 'nullable', 'string', 'max:20'];
        }

        if ($resource === 'currencies') {
            $rules['minor_unit'] = ['sometimes', 'integer', 'min:0', 'max:4'];
        }

        if ($resource === 'service-tiers') {
            $rules['summary'] = ['sometimes', 'nullable', 'string', 'max:500'];
            $rules['sla_minutes'] = ['sometimes', 'nullable', 'integer', 'min:1'];
            $rules['consultation_duration_minutes'] = ['sometimes', 'required', 'integer', 'min:5', 'max:240'];
            $rules['specialty_ids'] = ['sometimes', 'required', 'array', 'min:1'];
            $rules['specialty_ids.*'] = ['integer', 'distinct', 'exists:specialties,id'];
        }

        if ($resource === 'payment-providers') {
            $rules['environment'] = ['sometimes', 'in:sandbox,production'];
        }

        if ($resource === 'payment-methods') {
            $rules['provider_id'] = ['sometimes', 'nullable', 'integer', 'exists:payment_providers,id'];
        }

        if (in_array($resource, ['emergency-urgency-levels', 'support-priorities'], true)) {
            $rules['sort_order'] = ['sometimes', 'integer', 'min:0'];
        }

        if ($resource === 'support-priorities') {
            $rules['sla_minutes'] = ['sometimes', 'nullable', 'integer', 'min:1', 'max:525600'];
        }

        if ($resource === 'clinical-dispositions') {
            $rules['requires_referral'] = ['sometimes', 'boolean'];
        }

        if ($resource === 'field-document-types') {
            $rules['required'] = ['sometimes', 'boolean'];
        }

        if ($resource === 'policy-types') {
            $rules['requires_acceptance'] = ['sometimes', 'boolean'];
        }

        if ($resource === 'ecg-device-profiles') {
            return [];
        }

        return $rules;
    }

    private function simpleCatalogRules(string $table, int $codeLength, int $nameLength): array
    {
        return [
            'code' => ['required', 'string', 'max:'.$codeLength, Rule::unique($table, 'code')],
            'name' => ['required', 'string', 'min:2', 'max:'.$nameLength],
        ];
    }

    private function validateActiveParent(string $resource, array $values): void
    {
        if (in_array($resource, ['regions', 'states'], true)
            && ! DB::table('countries')->where('id', $values['country_id'])->where('is_active', true)->exists()) {
            abort(422, 'Choose an active country.');
        }

        if ($resource === 'districts') {
            $activeRegion = DB::table('regions')
                ->join('countries', 'countries.id', '=', 'regions.country_id')
                ->where('regions.id', $values['region_id'])
                ->where('regions.is_active', true)
                ->where('countries.is_active', true)
                ->exists();

            if (! $activeRegion) {
                abort(422, 'Choose an active region in an active country.');
            }
        }

        if ($resource === 'device-models'
            && ! DB::table('device_vendors')->where('id', $values['vendor_id'])->where('is_active', true)->exists()) {
            abort(422, 'Choose an active device vendor.');
        }

        if ($resource === 'ecg-device-profiles') {
            $activeModel = DB::table('device_models')
                ->join('device_vendors', 'device_vendors.id', '=', 'device_models.vendor_id')
                ->where('device_models.id', $values['model_id'])
                ->where('device_models.is_active', true)
                ->where('device_vendors.is_active', true)
                ->exists();

            if (! $activeModel) {
                abort(422, 'Choose an active device model from an active vendor.');
            }
        }

        if ($resource === 'payment-methods' && ! empty($values['provider_id'])
            && ! DB::table('payment_providers')->where('id', $values['provider_id'])->where('is_active', true)->exists()) {
            abort(422, 'Choose an active payment provider.');
        }

        if ($resource === 'service-tier-rates') {
            $activeTier = DB::table('service_tiers')->where('id', $values['service_tier_id'])->where('is_enabled', true)->exists();
            $activeMode = DB::table('service_modes')->where('id', $values['service_mode_id'])->where('is_active', true)->exists();
            $activeCurrency = DB::table('currencies')->where('id', $values['currency_id'])->where('is_active', true)->exists();

            if (! $activeTier || ! $activeMode || ! $activeCurrency) {
                abort(422, 'Choose an enabled service tier, service mode, and currency.');
            }

            if (! empty($values['region_id'])) {
                $activeRegion = DB::table('regions')
                    ->join('countries', 'countries.id', '=', 'regions.country_id')
                    ->where('regions.id', $values['region_id'])
                    ->where('regions.is_active', true)
                    ->where('countries.is_active', true)
                    ->exists();

                if (! $activeRegion) {
                    abort(422, 'Choose an active region in an active country.');
                }
            }
        }

        if ($resource === 'locales' && ! empty($values['fallback_code'])
            && ! DB::table('locales')->where('code', $values['fallback_code'])->where('is_active', true)->exists()) {
            abort(422, 'Choose an active fallback locale.');
        }
    }

    private function fallbackWouldLoop(string $localeCode, ?string $fallbackCode): bool
    {
        $visited = [];

        while ($fallbackCode !== null) {
            if ($fallbackCode === $localeCode || isset($visited[$fallbackCode])) {
                return true;
            }

            $visited[$fallbackCode] = true;
            $fallbackCode = DB::table('locales')->where('code', $fallbackCode)->value('fallback_code');
        }

        return false;
    }

    private function storeServiceTierRate(Request $request, array $values): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $values): int|JsonResponse {
            DB::table('service_tiers')
                ->where('id', $values['service_tier_id'])
                ->lockForUpdate()
                ->first();

            if ($this->rateOverlaps($values)) {
                return response()->json([
                    'message' => 'This rate overlaps another rate for the same service tier, mode, region, and dates.',
                ], 422);
            }

            $values['created_by'] = $request->user()->id;
            $values['created_at'] = now();
            $values['updated_at'] = now();
            $id = DB::table('service_tier_rates')->insertGetId($values);
            $this->recordAudit($request->user()->id, 'master.service-tier-rates.created', 'service-tier-rates', $id);

            return $id;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'data' => DB::table('service_tier_rates')->where('id', $result)->first(),
        ], 201);
    }

    private function storeCommissionRule(Request $request, array $values): JsonResponse
    {
        $result = DB::transaction(function () use ($request, $values): int|JsonResponse {
            if ($values['service_tier_id'] !== null) {
                DB::table('service_tiers')->where('id', $values['service_tier_id'])->lockForUpdate()->first();
            }

            if ($values['region_id'] !== null) {
                DB::table('regions')->where('id', $values['region_id'])->lockForUpdate()->first();
            }

            if ($this->commissionRuleOverlaps($values)) {
                return response()->json([
                    'message' => 'This commission rule overlaps another rule with the same scope and dates.',
                ], 422);
            }

            $values['created_by'] = $request->user()->id;
            $values['created_at'] = now();
            $values['updated_at'] = now();
            $id = DB::table('commission_rules')->insertGetId($values);
            $this->recordAudit($request->user()->id, 'master.commission-rules.created', 'commission-rules', $id);

            return $id;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'data' => DB::table('commission_rules')->where('id', $result)->first(),
        ], 201);
    }

    private function closeServiceTierRate(Request $request, int $id): JsonResponse
    {
        $rate = DB::table('service_tier_rates')->where('id', $id)->first();
        if (! $rate) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'effective_to' => ['required', 'date'],
        ]);

        if (strtotime($validated['effective_to']) <= strtotime($rate->effective_from)) {
            return response()->json([
                'message' => 'The end date must be later than the start date.',
                'errors' => ['effective_to' => ['Choose a later end date.']],
            ], 422);
        }

        $result = DB::transaction(function () use ($id, $rate, $validated, $request): array|JsonResponse {
            DB::table('service_tiers')
                ->where('id', $rate->service_tier_id)
                ->lockForUpdate()
                ->first();

            $interval = (array) $rate;
            $interval['effective_to'] = $validated['effective_to'];

            if ($this->rateOverlaps($interval, $id)) {
                return response()->json([
                    'message' => 'This end date would overlap another rate. Choose an earlier date.',
                ], 422);
            }

            DB::table('service_tier_rates')->where('id', $id)->update([
                'effective_to' => $validated['effective_to'],
                'updated_at' => now(),
            ]);
            $this->recordAudit($request->user()->id, 'master.service-tier-rates.closed', 'service-tier-rates', $id);

            return ['rate' => DB::table('service_tier_rates')->where('id', $id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['rate']]);
    }

    private function closeCommissionRule(Request $request, int $id): JsonResponse
    {
        $rule = DB::table('commission_rules')->where('id', $id)->first();
        if (! $rule) {
            return $this->notFound();
        }

        $validated = $request->validate([
            'effective_to' => ['required', 'date'],
        ]);

        if (strtotime($validated['effective_to']) <= strtotime($rule->effective_from)) {
            return response()->json([
                'message' => 'The end date must be later than the start date.',
                'errors' => ['effective_to' => ['Choose a later end date.']],
            ], 422);
        }

        $result = DB::transaction(function () use ($id, $rule, $validated, $request): array|JsonResponse {
            if ($rule->service_tier_id !== null) {
                DB::table('service_tiers')->where('id', $rule->service_tier_id)->lockForUpdate()->first();
            }
            if ($rule->region_id !== null) {
                DB::table('regions')->where('id', $rule->region_id)->lockForUpdate()->first();
            }

            $interval = (array) $rule;
            $interval['effective_to'] = $validated['effective_to'];
            if ($this->commissionRuleOverlaps($interval, $id)) {
                return response()->json([
                    'message' => 'This end date would overlap another commission rule. Choose an earlier date.',
                ], 422);
            }

            DB::table('commission_rules')->where('id', $id)->update([
                'effective_to' => $validated['effective_to'],
                'updated_at' => now(),
            ]);
            $this->recordAudit($request->user()->id, 'master.commission-rules.closed', 'commission-rules', $id);

            return ['rule' => DB::table('commission_rules')->where('id', $id)->first()];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['rule']]);
    }

    private function rateOverlaps(array $rate, ?int $ignoreId = null): bool
    {
        $query = DB::table('service_tier_rates')
            ->where('service_tier_id', $rate['service_tier_id'])
            ->where('service_mode_id', $rate['service_mode_id']);

        if ($rate['region_id'] === null) {
            $query->whereNull('region_id');
        } else {
            $query->where('region_id', $rate['region_id']);
        }

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        if ($rate['effective_to'] !== null) {
            $query->where('effective_from', '<', $rate['effective_to']);
        }

        return $query
            ->where(function ($builder) use ($rate): void {
                $builder->whereNull('effective_to')
                    ->orWhere('effective_to', '>', $rate['effective_from']);
            })
            ->exists();
    }

    private function commissionRuleOverlaps(array $rule, ?int $ignoreId = null): bool
    {
        $query = DB::table('commission_rules');

        foreach (['service_tier_id', 'region_id'] as $scopeColumn) {
            if ($rule[$scopeColumn] === null) {
                $query->whereNull($scopeColumn);
            } else {
                $query->where($scopeColumn, $rule[$scopeColumn]);
            }
        }

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        if ($rule['effective_to'] !== null) {
            $query->where('effective_from', '<', $rule['effective_to']);
        }

        return $query
            ->where(function ($builder) use ($rule): void {
                $builder->whereNull('effective_to')
                    ->orWhere('effective_to', '>', $rule['effective_from']);
            })
            ->exists();
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 2)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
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

    /** @param list<int> $specialtyIds */
    private function syncServiceTierSpecialties(int $serviceTierId, array $specialtyIds): void
    {
        DB::table('service_tier_specialties')->where('service_tier_id', $serviceTierId)->delete();
        foreach ($specialtyIds as $specialtyId) {
            DB::table('service_tier_specialties')->insert([
                'service_tier_id' => $serviceTierId,
                'specialty_id' => $specialtyId,
            ]);
        }
    }

    /** @param list<int> $specialtyIds */
    private function validateActiveSpecialties(array $specialtyIds): void
    {
        if (DB::table('specialties')->whereIn('id', $specialtyIds)->where('is_active', true)->count() !== count($specialtyIds)) {
            abort(422, 'Select only active specialties for this service tier.');
        }
    }

    private function masterListData(string $resource, object $record, bool $localize = true): array
    {
        $data = (array) $record;

        if ($resource === 'service-tiers') {
            $data['specialties'] = DB::table('service_tier_specialties')
                ->join('specialties', 'specialties.id', '=', 'service_tier_specialties.specialty_id')
                ->where('service_tier_specialties.service_tier_id', $record->id)
                ->orderBy('specialties.name')
                ->get(['specialties.id', 'specialties.code', 'specialties.name']);
        } elseif (in_array($resource, ['regions', 'states'], true)) {
            $data['country'] = $this->masterObject(
                (int) $record->country_id,
                $record->country_code,
                $record->country_name,
            );

            unset($data['country_id'], $data['country_code'], $data['country_name']);
        } elseif ($resource === 'districts') {
            $data['region'] = [
                'id' => (int) $record->region_id,
                'code' => $record->region_code,
                'name' => $record->region_name,
                'region_type' => $record->region_type,
                'country' => $this->masterObject(
                    (int) $record->country_id,
                    $record->country_code,
                    $record->country_name,
                ),
            ];

            unset(
                $data['region_id'],
                $data['region_code'],
                $data['region_name'],
                $data['region_type'],
                $data['country_id'],
                $data['country_code'],
                $data['country_name'],
            );
        } elseif ($resource === 'device-models') {
            $data['vendor'] = $this->masterObject(
                (int) $record->vendor_id,
                $record->vendor_code,
                $record->vendor_name,
            );

            unset($data['vendor_id'], $data['vendor_code'], $data['vendor_name']);
        } elseif ($resource === 'ecg-device-profiles') {
            $data['model'] = [
                'id' => (int) $record->model_id,
                'code' => $record->model_code,
                'name' => $record->model_name,
                'vendor' => $this->masterObject(
                    (int) $record->profile_vendor_id,
                    $record->vendor_code,
                    $record->vendor_name,
                ),
            ];

            unset(
                $data['model_id'],
                $data['profile_vendor_id'],
                $data['model_code'],
                $data['model_name'],
                $data['vendor_code'],
                $data['vendor_name'],
            );
        } elseif ($resource === 'service-tier-rates') {
            $data['service_tier'] = $this->masterObject(
                (int) $record->service_tier_id,
                $record->service_tier_code,
                $record->service_tier_name,
            );
            $data['service_mode'] = $this->masterObject(
                (int) $record->service_mode_id,
                $record->service_mode_code,
                $record->service_mode_name,
            );
            $data['currency'] = $this->masterObject(
                (int) $record->currency_id,
                $record->currency_code,
                $record->currency_name,
            );
            $data['region'] = $record->rate_region_id === null ? null : [
                'id' => (int) $record->rate_region_id,
                'code' => $record->region_code,
                'name' => $record->region_name,
            ];

            unset(
                $data['service_tier_id'],
                $data['service_tier_code'],
                $data['service_tier_name'],
                $data['service_mode_id'],
                $data['service_mode_code'],
                $data['service_mode_name'],
                $data['currency_id'],
                $data['currency_code'],
                $data['currency_name'],
                $data['region_id'],
                $data['rate_region_id'],
                $data['region_code'],
                $data['region_name'],
            );
        } elseif ($resource === 'payment-methods') {
            $data['provider'] = $record->provider_id === null ? null : $this->masterObject(
                (int) $record->provider_id,
                $record->provider_code,
                $record->provider_name,
            );

            unset($data['provider_id'], $data['provider_code'], $data['provider_name']);
        } elseif ($resource === 'commission-rules') {
            $data['service_tier'] = $record->service_tier_id === null ? null : $this->masterObject(
                (int) $record->service_tier_id,
                $record->service_tier_code,
                $record->service_tier_name,
            );
            $data['region'] = $record->region_id === null ? null : [
                'id' => (int) $record->region_id,
                'code' => $record->region_code,
                'name' => $record->region_name,
            ];

            unset(
                $data['service_tier_id'],
                $data['service_tier_code'],
                $data['service_tier_name'],
                $data['region_id'],
                $data['region_code'],
                $data['region_name'],
            );
        } elseif ($resource === 'subscription-plans') {
            $data['currency'] = $this->masterObject(
                (int) $record->currency_id,
                $record->currency_code,
                $record->currency_name,
            );

            unset($data['currency_id'], $data['currency_code'], $data['currency_name']);
        } elseif ($resource === 'subscription-entitlements') {
            $data['plan'] = $this->masterObject(
                (int) $record->plan_id,
                $record->plan_code,
                $record->plan_name,
            );

            unset($data['plan_id'], $data['plan_code'], $data['plan_name']);
        }

        if ($localize) {
            $translationType = $resource === 'states' ? 'regions' : $resource;
            $localizer = app(LocalizedContentService::class);
            $translatable = $localizer->translatableFields();
            if (isset($translatable[$translationType])) {
                $data = $localizer->localizeMany($translationType, [$data], $translatable[$translationType])[0];
            }
            if ($resource === 'service-tiers' && ! empty($data['specialties'])) {
                $data['specialties'] = $localizer->localizeMany('specialties', array_map(static fn ($row): array => (array) $row, $data['specialties']), ['name']);
            }
        }

        return $data;
    }

    private function masterObject(int $id, string $code, string $name): array
    {
        return [
            'id' => $id,
            'code' => $code,
            'name' => $name,
        ];
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Master resource not found.'], 404);
    }
}
