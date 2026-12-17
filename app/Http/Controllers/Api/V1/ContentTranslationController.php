<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\LocalizedContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContentTranslationController extends Controller
{
    private const TABLES = [
        'countries' => 'countries', 'regions' => 'regions', 'districts' => 'districts',
        'specialties' => 'specialties', 'service-tiers' => 'service_tiers', 'service-modes' => 'service_modes',
        'facility-types' => 'facility_types', 'facility-capabilities' => 'facility_capabilities', 'facilities' => 'facilities',
        'medical-item-types' => 'medical_item_types', 'relationship-types' => 'relationship_types',
        'measurement-units' => 'measurement_units', 'currencies' => 'currencies', 'device-vendors' => 'device_vendors',
        'device-models' => 'device_models', 'payment-providers' => 'payment_providers', 'payment-methods' => 'payment_methods',
        'subscription-plans' => 'subscription_plans', 'emergency-trigger-types' => 'emergency_trigger_types',
        'emergency-urgency-levels' => 'emergency_urgency_levels', 'clinical-dispositions' => 'clinical_dispositions',
        'cancellation-reasons' => 'cancellation_reasons', 'decline-reasons' => 'decline_reasons',
        'field-document-types' => 'field_document_types', 'application-decision-reasons' => 'application_decision_reasons',
        'policy-types' => 'policy_types', 'data-rights-request-types' => 'data_rights_request_types',
        'share-data-categories' => 'share_data_categories', 'support-categories' => 'support_categories',
        'support-priorities' => 'support_priorities', 'notification-categories' => 'notification_categories',
        'export-formats' => 'export_formats',
    ];

    public function show(string $type, int $id, LocalizedContentService $localizer): JsonResponse
    {
        $recordType = $type === 'states' ? 'regions' : $type;
        $this->ensureSupportedRecord($recordType, $id, $localizer);
        $rows = DB::table('record_translations')->join('locales', 'locales.id', '=', 'record_translations.locale_id')
            ->where('translatable_type', $recordType)->where('translatable_id', $id)->where('locales.is_active', true)
            ->orderBy('locales.code')->get(['locales.code as locale', 'field_key', 'field_value']);
        $data = [];
        foreach ($rows as $row) {
            $data[$row->locale][$row->field_key] = $row->field_value;
        }

        return response()->json(['data' => ['type' => $type, 'id' => $id, 'fields' => $localizer->translatableFields()[$recordType], 'locales' => $localizer->locales(), 'translations' => $data]]);
    }

    public function update(Request $request, string $type, int $id, LocalizedContentService $localizer): JsonResponse
    {
        $recordType = $type === 'states' ? 'regions' : $type;
        $this->ensureSupportedRecord($recordType, $id, $localizer);
        $validated = $request->validate(['translations' => ['required', 'array']]);
        DB::transaction(fn () => $localizer->save($recordType, $id, $validated['translations'], (int) $request->user()->id));

        return $this->show($type, $id, $localizer);
    }

    private function ensureSupportedRecord(string $type, int $id, LocalizedContentService $localizer): void
    {
        $table = self::TABLES[$type] ?? null;
        if ($table === null || ! isset($localizer->translatableFields()[$type])) {
            throw ValidationException::withMessages(['type' => 'This record type does not support translations.']);
        }
        if (! DB::table($table)->where('id', $id)->exists()) {
            abort(404, 'Translated record not found.');
        }
    }
}
