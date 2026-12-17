<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FaqController extends Controller
{
    /** List enabled FAQs for the selected audience and language. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'audience' => ['sometimes', Rule::in(['general', 'patient', 'doctor'])],
            'locale_id' => ['sometimes', 'integer', 'exists:locales,id'],
        ]);
        $audience = $filters['audience'] ?? 'general';
        $localeId = $this->localeId($request, $filters['locale_id'] ?? null);

        $faqAudienceCodes = $audience === 'general' ? ['general'] : ['general', $audience];
        $faqs = DB::table('faqs')
            ->join('faq_translations', 'faq_translations.faq_id', '=', 'faqs.id')
            ->join('locales', 'locales.id', '=', 'faq_translations.locale_id')
            ->where('faqs.is_enabled', true)
            ->whereIn('faqs.topic_code', $faqAudienceCodes)
            ->when($localeId !== null, fn (Builder $query) => $query->where('faq_translations.locale_id', $localeId))
            ->select(
                'faqs.id',
                'faqs.topic_code as audience',
                'faqs.sort_order',
                'faq_translations.question',
                'faq_translations.answer',
                'locales.id as locale_id',
                'locales.code as locale_code',
            )
            ->orderByRaw("CASE WHEN faqs.topic_code = 'general' THEN 0 ELSE 1 END")
            ->orderBy('faqs.sort_order')
            ->orderBy('faqs.id')
            ->paginate(30)
            ->through(fn (object $faq): array => [
                'id' => (int) $faq->id,
                'audience' => $faq->audience,
                'sort_order' => (int) $faq->sort_order,
                'question' => $faq->question,
                'answer' => $faq->answer,
                'locale' => ['id' => (int) $faq->locale_id, 'code' => $faq->locale_code],
            ]);

        return response()->json($faqs);
    }

    /** List all FAQs, including disabled items, for an administrator. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'audience' => ['sometimes', Rule::in(['general', 'patient', 'doctor'])],
            'is_enabled' => ['sometimes', 'boolean'],
        ]);
        $faqs = DB::table('faqs')
            ->when(isset($filters['audience']), fn (Builder $query) => $query->where('topic_code', $filters['audience']))
            ->when(isset($filters['is_enabled']), fn (Builder $query) => $query->where('is_enabled', $filters['is_enabled']))
            ->orderBy('topic_code')->orderBy('sort_order')->orderBy('id')
            ->paginate(20);
        $faqIds = $faqs->getCollection()->pluck('id')->all();
        $translations = DB::table('faq_translations')
            ->join('locales', 'locales.id', '=', 'faq_translations.locale_id')
            ->whereIn('faq_translations.faq_id', $faqIds)
            ->select('faq_translations.faq_id', 'faq_translations.locale_id', 'locales.code as locale_code', 'faq_translations.question', 'faq_translations.answer')
            ->orderBy('faq_translations.locale_id')
            ->get()
            ->groupBy('faq_id');

        return response()->json($faqs->through(fn (object $faq): array => $this->faqData($faq, $translations->get($faq->id, collect()))));
    }

    /** Create an FAQ and its translations. */
    public function store(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'audience' => ['required', Rule::in(['general', 'patient', 'doctor'])],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'translations' => ['required', 'array', 'min:1'],
            'translations.*.locale_id' => ['required', 'integer', 'distinct', 'exists:locales,id'],
            'translations.*.question' => ['required', 'string', 'max:500'],
            'translations.*.answer' => ['required', 'string', 'max:10000'],
        ]);

        if (! $this->translationsUseActiveLocales($validated['translations'])) {
            return response()->json(['message' => 'Choose active locales for all FAQ translations.'], 422);
        }

        $faqId = DB::transaction(function () use ($validated, $adminId): int {
            $now = now();
            $faqId = DB::table('faqs')->insertGetId([
                'topic_code' => $validated['audience'],
                'sort_order' => $validated['sort_order'] ?? 0,
                'is_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->saveTranslations($faqId, $validated['translations']);
            $this->recordAudit($adminId, 'faq.created', $faqId);

            return $faqId;
        });

        return response()->json(['data' => $this->loadFaqData($faqId)], 201);
    }

    /** Show one FAQ and its translations to an administrator. */
    public function show(Request $request, int $faq): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $data = $this->loadFaqData($faq);
        if ($data === null) {
            return response()->json(['message' => 'FAQ not found.'], 404);
        }

        return response()->json(['data' => $data]);
    }

    /** Update an FAQ and optionally add or replace its translations. */
    public function update(Request $request, int $faq): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('faqs')->where('id', $faq)->exists()) {
            return response()->json(['message' => 'FAQ not found.'], 404);
        }

        $validated = $request->validate([
            'audience' => ['sometimes', Rule::in(['general', 'patient', 'doctor'])],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_enabled' => ['sometimes', 'boolean'],
            'translations' => ['sometimes', 'array', 'min:1'],
            'translations.*.locale_id' => ['required_with:translations', 'integer', 'distinct', 'exists:locales,id'],
            'translations.*.question' => ['required_with:translations', 'string', 'max:500'],
            'translations.*.answer' => ['required_with:translations', 'string', 'max:10000'],
        ]);

        if (isset($validated['translations']) && ! $this->translationsUseActiveLocales($validated['translations'])) {
            return response()->json(['message' => 'Choose active locales for all FAQ translations.'], 422);
        }

        DB::transaction(function () use ($validated, $adminId, $faq): void {
            $faqChanges = collect($validated)->only(['audience', 'sort_order', 'is_enabled'])->all();
            if (isset($faqChanges['audience'])) {
                $faqChanges['topic_code'] = $faqChanges['audience'];
                unset($faqChanges['audience']);
            }
            if ($faqChanges !== []) {
                $faqChanges['updated_at'] = now();
                DB::table('faqs')->where('id', $faq)->update($faqChanges);
            }
            if (isset($validated['translations'])) {
                $this->saveTranslations($faq, $validated['translations']);
            }
            $this->recordAudit($adminId, 'faq.updated', $faq);
        });

        return response()->json(['data' => $this->loadFaqData($faq)]);
    }

    private function localeId(Request $request, ?int $requestedLocaleId): ?int
    {
        if ($requestedLocaleId !== null) {
            if (! DB::table('locales')->where('id', $requestedLocaleId)->where('is_active', true)->exists()) {
                abort(422, 'Choose an active locale.');
            }

            return $requestedLocaleId;
        }

        $requestedCode = $request->header('X-Locale') ?: $request->query('locale');
        if (is_string($requestedCode) && $requestedCode !== '') {
            $requestedId = DB::table('locales')->where('code', $requestedCode)->where('is_active', true)->value('id');
            if ($requestedId !== null) {
                return (int) $requestedId;
            }
        }

        $preferredLocaleId = $request->user()?->preferred_locale_id;
        if ($preferredLocaleId !== null && DB::table('locales')->where('id', $preferredLocaleId)->where('is_active', true)->exists()) {
            return (int) $preferredLocaleId;
        }

        $defaultCode = app(PlatformConfigurationService::class)->current()['data']['default_locale_code'] ?? 'en';
        $defaultLocaleId = DB::table('locales')->where('code', $defaultCode)->where('is_active', true)->value('id')
            ?: DB::table('locales')->where('is_active', true)->orderBy('id')->value('id');

        return $defaultLocaleId === null ? null : (int) $defaultLocaleId;
    }

    private function translationsUseActiveLocales(array $translations): bool
    {
        $localeIds = array_map(fn (array $translation): int => (int) $translation['locale_id'], $translations);

        return DB::table('locales')->whereIn('id', $localeIds)->where('is_active', true)->count() === count($localeIds);
    }

    private function saveTranslations(int $faqId, array $translations): void
    {
        foreach ($translations as $translation) {
            DB::table('faq_translations')->updateOrInsert(
                ['faq_id' => $faqId, 'locale_id' => $translation['locale_id']],
                ['question' => $translation['question'], 'answer' => $translation['answer']],
            );
        }
    }

    private function loadFaqData(int $faqId): ?array
    {
        $faq = DB::table('faqs')->where('id', $faqId)->first();
        if (! $faq) {
            return null;
        }

        $translations = DB::table('faq_translations')
            ->join('locales', 'locales.id', '=', 'faq_translations.locale_id')
            ->where('faq_translations.faq_id', $faqId)
            ->select('faq_translations.locale_id', 'locales.code as locale_code', 'faq_translations.question', 'faq_translations.answer')
            ->orderBy('faq_translations.locale_id')
            ->get();

        return $this->faqData($faq, $translations);
    }

    private function faqData(object $faq, iterable $translations): array
    {
        return [
            'id' => (int) $faq->id,
            'audience' => $faq->topic_code,
            'sort_order' => (int) $faq->sort_order,
            'is_enabled' => (bool) $faq->is_enabled,
            'translations' => collect($translations)->map(fn (object $translation): array => [
                'locale' => ['id' => (int) $translation->locale_id, 'code' => $translation->locale_code],
                'question' => $translation->question,
                'answer' => $translation->answer,
            ])->values(),
        ];
    }

    private function recordAudit(int $adminId, string $action, int $faqId): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $adminId,
            'action' => $action,
            'resource_type' => 'faq',
            'resource_id' => (string) $faqId,
            'created_at' => now(),
        ]);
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
