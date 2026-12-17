<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocalizedContentService
{
    /** @return list<object> */
    public function locales(): array
    {
        return DB::table('locales')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'fallback_code'])->all();
    }

    public function activeLocaleCode(?string $requested = null): string
    {
        $user = request()->user();
        $preferred = null;
        if ($user && $user->preferred_locale_id) {
            $preferred = DB::table('locales')->where('id', $user->preferred_locale_id)->where('is_active', true)->value('code');
        }

        $code = $requested ?: request()->header('X-Locale') ?: request()->query('locale') ?: $preferred;
        if ($code && DB::table('locales')->where('code', $code)->where('is_active', true)->exists()) {
            return (string) $code;
        }

        $default = app(PlatformConfigurationService::class)->current()['data']['default_locale_code'] ?? 'en';

        return DB::table('locales')->where('code', $default)->where('is_active', true)->value('code')
            ?: (string) (DB::table('locales')->where('code', 'en')->where('is_active', true)->value('code') ?: 'en');
    }

    /** @return list<string> */
    public function fallbackChain(?string $requested = null): array
    {
        $code = $this->activeLocaleCode($requested);
        $chain = [];
        for ($i = 0; $i < 5 && $code !== ''; $i++) {
            if (in_array($code, $chain, true)) {
                break;
            }
            $chain[] = $code;
            $code = (string) (DB::table('locales')->where('code', $code)->where('is_active', true)->value('fallback_code') ?? '');
        }
        if (! in_array('en', $chain, true) && DB::table('locales')->where('code', 'en')->where('is_active', true)->exists()) {
            $chain[] = 'en';
        }

        return $chain;
    }

    /** @param list<array<string, mixed>> $records @param list<string> $fields @return list<array<string, mixed>> */
    public function localizeMany(string $type, array $records, array $fields): array
    {
        if ($records === [] || ! isset($this->translatableFields()[$type])) {
            return $records;
        }
        $ids = array_values(array_filter(array_map(static fn (array $record): int => (int) ($record['id'] ?? 0), $records)));
        if ($ids === []) {
            return $records;
        }

        $chain = $this->fallbackChain();
        $localeRows = DB::table('locales')->whereIn('code', $chain)->get(['id', 'code'])->keyBy('code');
        $localeIds = collect($chain)->map(fn (string $code) => $localeRows->get($code)?->id)->filter()->values();
        $translations = DB::table('record_translations')->where('translatable_type', $type)
            ->whereIn('translatable_id', $ids)->whereIn('locale_id', $localeIds)->whereIn('field_key', $fields)
            ->get(['translatable_id', 'locale_id', 'field_key', 'field_value']);
        $values = [];
        foreach ($translations as $translation) {
            $localeCode = $localeRows->firstWhere('id', $translation->locale_id)?->code;
            $values[$translation->translatable_id][$translation->field_key][$localeCode] = $translation->field_value;
        }
        $active = $this->activeLocaleCode();

        foreach ($records as &$record) {
            $missing = [];
            $sourceFields = [];
            foreach ($fields as $field) {
                $sourceFields[$field] = $record[$field] ?? null;
                foreach ($chain as $code) {
                    if (isset($values[$record['id']][$field][$code]) && $values[$record['id']][$field][$code] !== '') {
                        $record[$field] = $values[$record['id']][$field][$code];
                        if ($code !== $active) {
                            $missing[] = $field;
                        }

                        continue 2;
                    }
                }
                if ($active !== 'en') {
                    $missing[] = $field;
                }
            }
            $record['content_locale'] = $active;
            $record['translation_fallback_fields'] = array_values(array_unique($missing));
            $record['source_fields'] = $sourceFields;
        }
        unset($record);

        return $records;
    }

    /** @return array<string, list<string>> */
    public function translatableFields(): array
    {
        return [
            'countries' => ['name'], 'regions' => ['name'], 'districts' => ['name'],
            'specialties' => ['name'], 'service-tiers' => ['name', 'summary'],
            'service-modes' => ['name'], 'facility-types' => ['name'],
            'facility-capabilities' => ['name'], 'facilities' => ['name', 'address'],
            'medical-item-types' => ['name'], 'relationship-types' => ['name'],
            'measurement-units' => ['name'], 'currencies' => ['name'],
            'device-vendors' => ['name'], 'device-models' => ['name'],
            'payment-providers' => ['name'], 'payment-methods' => ['name'],
            'subscription-plans' => ['name'], 'emergency-trigger-types' => ['name'],
            'emergency-urgency-levels' => ['name'], 'clinical-dispositions' => ['name'],
            'cancellation-reasons' => ['name'], 'decline-reasons' => ['name'],
            'field-document-types' => ['name'], 'application-decision-reasons' => ['name'],
            'policy-types' => ['name'], 'data-rights-request-types' => ['name'],
            'share-data-categories' => ['name'], 'support-categories' => ['name'],
            'support-priorities' => ['name'], 'notification-categories' => ['name'],
            'export-formats' => ['name'],
        ];
    }

    /** Save locale-code keyed field values without replacing other locales or fields. */
    public function save(string $type, int $id, array $translations, ?int $actorId): void
    {
        $fieldsByType = $this->translatableFields();
        if (! isset($fieldsByType[$type])) {
            throw ValidationException::withMessages(['type' => 'This record type does not support translations.']);
        }

        $knownLocales = DB::table('locales')->where('is_active', true)->pluck('id', 'code')->all();
        $now = now();
        foreach ($translations as $code => $fields) {
            if (! isset($knownLocales[$code])) {
                throw ValidationException::withMessages(["translations.$code" => 'Choose an active locale.']);
            }
            if (! is_array($fields)) {
                throw ValidationException::withMessages(["translations.$code" => 'Translations must be an object of field values.']);
            }
            foreach ($fields as $field => $value) {
                if (! in_array($field, $fieldsByType[$type], true)) {
                    throw ValidationException::withMessages(["translations.$code.$field" => 'This field is not translatable for this record type.']);
                }
                if (! is_string($value) || mb_strlen($value) > 20000) {
                    throw ValidationException::withMessages(["translations.$code.$field" => 'Translation must be text no longer than 20,000 characters.']);
                }
                DB::table('record_translations')->updateOrInsert(
                    ['translatable_type' => $type, 'translatable_id' => $id, 'locale_id' => $knownLocales[$code], 'field_key' => $field],
                    ['field_value' => $value, 'updated_by' => $actorId, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }
    }
}
