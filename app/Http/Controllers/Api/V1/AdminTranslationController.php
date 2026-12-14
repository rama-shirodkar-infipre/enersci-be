<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminTranslationController extends Controller
{
    /** List active UI locales and the configured default for the header selector. */
    public function locales(PlatformConfigurationService $configuration): JsonResponse
    {
        $locales = DB::table('locales')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'fallback_code']);

        return response()->json([
            'data' => $locales,
            'default_locale_code' => $configuration->current()['data']['default_locale_code'] ?? null,
        ])->header('Cache-Control', 'public, max-age=60');
    }

    /** List catalogue versions for the administration translation workspace. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'locale_id' => ['sometimes', 'integer', 'exists:locales,id'],
            'application' => ['sometimes', Rule::in(['admin_web', 'patient_mobile_app', 'cardiologist_mobile_app'])],
            'module' => ['sometimes', 'string', 'max:55'],
            'namespace' => ['sometimes', 'string', 'max:80'],
            'state' => ['sometimes', Rule::in(['draft', 'published', 'superseded'])],
            'search' => ['sometimes', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $query = DB::table('translation_entries')
            ->join('locales', 'locales.id', '=', 'translation_entries.locale_id')
            ->leftJoin('users as editors', 'editors.id', '=', 'translation_entries.updated_by')
            ->when(isset($filters['locale_id']), fn (Builder $builder) => $builder->where('translation_entries.locale_id', $filters['locale_id']))
            ->when(isset($filters['namespace']), fn (Builder $builder) => $builder->where('translation_entries.namespace', $filters['namespace']))
            ->when(isset($filters['application']), fn (Builder $builder) => $builder->where('translation_entries.namespace', 'like', $filters['application'].'.%'))
            ->when(isset($filters['module']), fn (Builder $builder) => $builder->where('translation_entries.namespace', 'like', '%.'.trim($filters['module'])))
            ->when(isset($filters['state']), fn (Builder $builder) => $builder->where('translation_entries.state', $filters['state']))
            ->when(isset($filters['search']), function (Builder $builder) use ($filters): void {
                $search = '%'.trim($filters['search']).'%';
                $builder->where(fn (Builder $query) => $query->where('translation_entries.translation_key', 'like', $search)
                    ->orWhere('translation_entries.value', 'like', $search));
            })
            ->select(
                'translation_entries.*',
                'locales.code as locale_code',
                'locales.name as locale_name',
                'editors.name as updated_by_name',
            )
            ->orderBy('translation_entries.namespace')
            ->orderBy('translation_entries.translation_key')
            ->orderByDesc('translation_entries.version');

        return response()->json($query->paginate($filters['per_page'] ?? 50));
    }

    /** Create a translation draft, or publish it immediately when requested. */
    public function store(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'application' => ['required', Rule::in(['admin_web', 'patient_mobile_app', 'cardiologist_mobile_app'])],
            'module' => ['required', 'string', 'min:2', 'max:55', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'translation_key' => ['required', 'string', 'min:1', 'max:160'],
            'locale_id' => ['required', 'integer', 'exists:locales,id'],
            'value' => ['required', 'string', 'max:10000'],
            'source_value' => ['required', 'string', 'max:10000'],
            'translator_note' => ['nullable', 'string', 'max:2000'],
            'publish' => ['sometimes', 'boolean'],
        ]);

        if (! DB::table('locales')->where('id', $validated['locale_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active locale.'], 422);
        }

        $namespace = $validated['application'].'.'.$validated['module'];
        $publishImmediately = (bool) ($validated['publish'] ?? false);
        $entryId = DB::transaction(function () use ($validated, $namespace, $adminId, $request, $publishImmediately): int {
            $latest = DB::table('translation_entries')
                ->where('namespace', $namespace)
                ->where('translation_key', $validated['translation_key'])
                ->where('locale_id', $validated['locale_id'])
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            $now = now();
            DB::table('translation_entries')
                ->where('namespace', $namespace)
                ->where('translation_key', $validated['translation_key'])
                ->where('locale_id', $validated['locale_id'])
                ->where('state', 'draft')
                ->update(['state' => 'superseded', 'updated_at' => $now]);

            if ($publishImmediately) {
                DB::table('translation_entries')
                    ->where('namespace', $namespace)
                    ->where('translation_key', $validated['translation_key'])
                    ->where('locale_id', $validated['locale_id'])
                    ->where('state', 'published')
                    ->update(['state' => 'superseded', 'updated_at' => $now]);
            }

            $entryId = (int) DB::table('translation_entries')->insertGetId([
                'namespace' => $namespace,
                'translation_key' => $validated['translation_key'],
                'locale_id' => $validated['locale_id'],
                'source_value' => $validated['source_value'],
                'value' => $validated['value'],
                'version' => ((int) ($latest->version ?? 0)) + 1,
                'state' => $publishImmediately ? 'published' : 'draft',
                'translator_note' => $validated['translator_note'] ?? null,
                'updated_by' => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordAudit(
                $adminId,
                $publishImmediately ? 'translation.published_directly' : 'translation.draft_created',
                $entryId,
                $namespace,
                $validated['translation_key'],
                $request,
            );

            return $entryId;
        });

        return response()->json(['data' => $this->entryData($entryId)], 201);
    }

    /** Update a draft, with an option to publish it in the same request. */
    public function updateDraft(Request $request, int $entry): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'value' => ['required', 'string', 'max:10000'],
            'source_value' => ['required', 'string', 'max:10000'],
            'translator_note' => ['nullable', 'string', 'max:2000'],
            'publish' => ['sometimes', 'boolean'],
        ]);

        $publishImmediately = (bool) ($validated['publish'] ?? false);
        $result = DB::transaction(function () use ($entry, $validated, $adminId, $request, $publishImmediately): JsonResponse|bool {
            $record = DB::table('translation_entries')->where('id', $entry)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Translation entry not found.'], 404);
            }
            if ($record->state !== 'draft') {
                return response()->json(['message' => 'Only draft translations can be edited. Save a new draft version for a published translation.'], 409);
            }

            if ($publishImmediately) {
                $latestVersion = DB::table('translation_entries')
                    ->where('namespace', $record->namespace)
                    ->where('translation_key', $record->translation_key)
                    ->where('locale_id', $record->locale_id)
                    ->max('version');
                if ((int) $latestVersion !== (int) $record->version) {
                    return response()->json(['message' => 'Only the latest draft version can be published.'], 409);
                }
                if (! DB::table('locales')->where('id', $record->locale_id)->where('is_active', true)->exists()) {
                    return response()->json(['message' => 'The locale must be active before this translation can be published.'], 409);
                }
            }

            $now = now();
            if ($publishImmediately) {
                DB::table('translation_entries')
                    ->where('namespace', $record->namespace)
                    ->where('translation_key', $record->translation_key)
                    ->where('locale_id', $record->locale_id)
                    ->where('state', 'published')
                    ->update(['state' => 'superseded', 'updated_at' => $now]);
            }

            DB::table('translation_entries')->where('id', $entry)->update([
                'value' => $validated['value'],
                'source_value' => $validated['source_value'],
                'translator_note' => $validated['translator_note'] ?? null,
                'state' => $publishImmediately ? 'published' : 'draft',
                'updated_by' => $adminId,
                'updated_at' => $now,
            ]);
            $this->recordAudit(
                $adminId,
                $publishImmediately ? 'translation.published_directly' : 'translation.draft_updated',
                $entry,
                $record->namespace,
                $record->translation_key,
                $request,
            );

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->entryData($entry)]);
    }

    /** Publish a draft translation as the current immutable version. */
    public function publish(Request $request, int $entry): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $result = DB::transaction(function () use ($entry, $adminId, $request): JsonResponse|bool {
            $record = DB::table('translation_entries')->where('id', $entry)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Translation entry not found.'], 404);
            }
            if ($record->state !== 'draft') {
                return response()->json(['message' => 'Only draft translations can be published.'], 409);
            }
            $latestVersion = DB::table('translation_entries')
                ->where('namespace', $record->namespace)
                ->where('translation_key', $record->translation_key)
                ->where('locale_id', $record->locale_id)
                ->max('version');
            if ((int) $latestVersion !== (int) $record->version) {
                return response()->json(['message' => 'Only the latest draft version can be published.'], 409);
            }
            if (! DB::table('locales')->where('id', $record->locale_id)->where('is_active', true)->exists()) {
                return response()->json(['message' => 'The locale must be active before this translation can be published.'], 409);
            }

            $now = now();
            DB::table('translation_entries')
                ->where('namespace', $record->namespace)
                ->where('translation_key', $record->translation_key)
                ->where('locale_id', $record->locale_id)
                ->where('state', 'published')
                ->update(['state' => 'superseded', 'updated_at' => $now]);
            DB::table('translation_entries')->where('id', $entry)->update([
                'state' => 'published',
                'updated_by' => $adminId,
                'updated_at' => $now,
            ]);
            $this->recordAudit($adminId, 'translation.published', $entry, $record->namespace, $record->translation_key, $request);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->entryData($entry)]);
    }

    /** Return per-locale completeness against the keys currently in the catalogue. */
    public function coverage(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $totalKeys = DB::table('translation_entries')
            ->select('namespace', 'translation_key')
            ->groupBy('namespace', 'translation_key');
        $totalKeys = (int) DB::query()->fromSub($totalKeys, 'catalogue_keys')->count();

        $locales = DB::table('locales')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $data = $locales->map(function (object $locale) use ($totalKeys): array {
            $localeKeys = DB::table('translation_entries')
                ->where('locale_id', $locale->id)
                ->where('state', 'published')
                ->select('namespace', 'translation_key')
                ->groupBy('namespace', 'translation_key');
            $publishedKeys = (int) DB::query()->fromSub($localeKeys, 'published_keys')->count();

            return [
                'locale_id' => (int) $locale->id,
                'locale_code' => $locale->code,
                'locale_name' => $locale->name,
                'published_keys' => $publishedKeys,
                'total_keys' => $totalKeys,
                'coverage_percent' => $totalKeys === 0 ? 0 : round(($publishedKeys / $totalKeys) * 100, 1),
            ];
        });

        return response()->json(['data' => $data, 'catalogue_key_count' => $totalKeys]);
    }

    /** Serve only published strings for application clients. */
    public function catalogue(Request $request, PlatformConfigurationService $configuration, ?string $locale = null): JsonResponse
    {
        $locale ??= $configuration->current()['data']['default_locale_code'] ?? null;
        if (! $locale) {
            return response()->json(['message' => 'No active default locale is configured.'], 404);
        }
        $localeRecord = DB::table('locales')->where('code', $locale)->where('is_active', true)->first(['id', 'code', 'name', 'fallback_code']);
        if (! $localeRecord) {
            return response()->json(['message' => 'Active locale not found.'], 404);
        }

        $catalogue = $this->publishedCatalogue((int) $localeRecord->id);
        if ($localeRecord->fallback_code) {
            $fallback = DB::table('locales')->where('code', $localeRecord->fallback_code)->where('is_active', true)->first(['id']);
            if ($fallback) {
                $fallbackCatalogue = $this->publishedCatalogue((int) $fallback->id);
                $catalogue = [
                    'translations' => array_replace_recursive($fallbackCatalogue['translations'], $catalogue['translations']),
                    'strings' => array_replace($fallbackCatalogue['strings'], $catalogue['strings']),
                ];
            }
        }

        return response()->json([
            'data' => [
                'locale' => $localeRecord,
                'translations' => $catalogue['translations'],
                'strings' => $catalogue['strings'],
            ],
        ])->header('Cache-Control', 'public, max-age=60');
    }

    private function publishedCatalogue(int $localeId): array
    {
        $entries = DB::table('translation_entries')
            ->where('locale_id', $localeId)
            ->where('state', 'published')
            ->orderBy('namespace')
            ->orderBy('translation_key')
            ->get(['namespace', 'translation_key', 'source_value', 'value']);
        $translations = [];
        $strings = [];
        foreach ($entries as $entry) {
            $translations[$entry->namespace][$entry->translation_key] = $entry->value;
            if ($entry->source_value !== null && $entry->source_value !== '') {
                $strings[$entry->source_value] = $entry->value;
            }
        }

        return ['translations' => $translations, 'strings' => $strings];
    }

    private function entryData(int $entryId): array
    {
        $entry = DB::table('translation_entries')
            ->join('locales', 'locales.id', '=', 'translation_entries.locale_id')
            ->leftJoin('users as editors', 'editors.id', '=', 'translation_entries.updated_by')
            ->where('translation_entries.id', $entryId)
            ->first([
                'translation_entries.*',
                'locales.code as locale_code',
                'locales.name as locale_name',
                'editors.name as updated_by_name',
            ]);

        if (! $entry) {
            return [];
        }
        [$application, $module] = array_pad(explode('.', $entry->namespace, 2), 2, '');

        return [
            'id' => (int) $entry->id,
            'application' => $application,
            'module' => $module,
            'namespace' => $entry->namespace,
            'translation_key' => $entry->translation_key,
            'source_value' => $entry->source_value ?? $entry->translation_key,
            'locale' => ['id' => (int) $entry->locale_id, 'code' => $entry->locale_code, 'name' => $entry->locale_name],
            'value' => $entry->value,
            'translator_note' => $entry->translator_note,
            'version' => (int) $entry->version,
            'state' => $entry->state,
            'updated_by' => $entry->updated_by === null ? null : (int) $entry->updated_by,
            'updated_by_name' => $entry->updated_by_name,
            'created_at' => $entry->created_at,
            'updated_at' => $entry->updated_at,
        ];
    }

    private function recordAudit(int $actorId, string $action, int $entryId, string $namespace, string $key, Request $request): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => 'translation_entry',
            'resource_id' => (string) $entryId,
            'purpose' => 'Translation catalogue management',
            'ip_address' => $request->ip(),
            'trace_id' => $request->header('X-Trace-Id'),
            'details' => json_encode(['namespace' => $namespace, 'translation_key' => $key], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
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
