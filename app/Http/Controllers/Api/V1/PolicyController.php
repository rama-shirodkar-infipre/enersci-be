<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PolicyController extends Controller
{
    /** List policy versions for administrators. */
    public function index(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $filters = $request->validate([
            'state' => ['sometimes', 'in:draft,published,withdrawn'],
            'policy_type_id' => ['sometimes', 'integer', 'exists:policy_types,id'],
            'locale_id' => ['sometimes', 'integer', 'exists:locales,id'],
        ]);

        $policies = $this->policyQuery()
            ->when(isset($filters['state']), fn (Builder $query) => $query->where('policies.state', $filters['state']))
            ->when(isset($filters['policy_type_id']), fn (Builder $query) => $query->where('policies.policy_type_id', $filters['policy_type_id']))
            ->when(isset($filters['locale_id']), fn (Builder $query) => $query->where('policies.locale_id', $filters['locale_id']))
            ->orderByDesc('policies.created_at')
            ->paginate(20)
            ->through(fn (object $policy): array => $this->policyData($policy));

        return response()->json($policies);
    }

    /** Create a draft policy and calculate its content digest on the server. */
    public function store(Request $request): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $request->merge(['version' => trim((string) $request->input('version'))]);
        $validated = $request->validate([
            'policy_type_id' => ['required', 'integer', 'exists:policy_types,id'],
            'locale_id' => ['required', 'integer', 'exists:locales,id'],
            'version' => [
                'required', 'string', 'max:40',
                Rule::unique('policies')->where('policy_type_id', $request->input('policy_type_id'))
                    ->where('locale_id', $request->input('locale_id')),
            ],
            'content' => ['required', 'string', 'min:10'],
        ]);

        $referencesAreActive = DB::table('policy_types')->where('id', $validated['policy_type_id'])->where('is_active', true)->exists()
            && DB::table('locales')->where('id', $validated['locale_id'])->where('is_active', true)->exists();
        if (! $referencesAreActive) {
            return response()->json(['message' => 'Choose an active policy type and locale.'], 422);
        }

        $policyId = DB::table('policies')->insertGetId([
            'policy_type_id' => $validated['policy_type_id'],
            'locale_id' => $validated['locale_id'],
            'version' => $validated['version'],
            'content' => $validated['content'],
            'content_digest' => hash('sha256', $validated['content']),
            'state' => 'draft',
            'published_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->recordAudit($adminId, 'policy.draft_created', $policyId);

        return response()->json(['data' => $this->policyData($this->policyQuery()->where('policies.id', $policyId)->first())], 201);
    }

    /** Edit content only while the policy is still a draft. */
    public function updateDraft(Request $request, int $policy): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $validated = $request->validate(['content' => ['required', 'string', 'min:10']]);

        $result = DB::transaction(function () use ($adminId, $policy, $validated): JsonResponse|bool {
            $record = DB::table('policies')->where('id', $policy)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Policy not found.'], 404);
            }
            if ($record->state !== 'draft') {
                return response()->json(['message' => 'Published policies cannot be edited. Create a new version instead.'], 409);
            }

            DB::table('policies')->where('id', $policy)->update([
                'content' => $validated['content'],
                'content_digest' => hash('sha256', $validated['content']),
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'policy.draft_updated', $policy);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->policyData($this->policyQuery()->where('policies.id', $policy)->first())]);
    }

    /** Publish a draft as an immutable, effective policy version. */
    public function publish(Request $request, int $policy): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $result = DB::transaction(function () use ($adminId, $policy): JsonResponse|bool {
            $record = DB::table('policies')->where('id', $policy)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Policy not found.'], 404);
            }
            if ($record->state !== 'draft') {
                return response()->json(['message' => 'Only draft policies can be published.'], 409);
            }

            DB::table('policies')->where('id', $policy)->update([
                'state' => 'published',
                'published_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordAudit($adminId, 'policy.published', $policy);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $this->policyData($this->policyQuery()->where('policies.id', $policy)->first())]);
    }

    private function policyQuery(): Builder
    {
        return DB::table('policies')
            ->join('policy_types', 'policy_types.id', '=', 'policies.policy_type_id')
            ->join('locales', 'locales.id', '=', 'policies.locale_id')
            ->select(
                'policies.*',
                'policy_types.code as type_code',
                'policy_types.name as type_name',
                'policy_types.requires_acceptance',
                'locales.code as locale_code',
            );
    }

    private function policyData(?object $policy): array
    {
        if ($policy === null) {
            return [];
        }

        return [
            'id' => (int) $policy->id,
            'type' => ['id' => (int) $policy->policy_type_id, 'code' => $policy->type_code, 'name' => $policy->type_name],
            'locale' => ['id' => (int) $policy->locale_id, 'code' => $policy->locale_code],
            'version' => $policy->version,
            'content' => $policy->content,
            'content_digest' => $policy->content_digest,
            'state' => $policy->state,
            'published_at' => $policy->published_at,
        ];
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

    private function recordAudit(int $actorId, string $action, int $policyId): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => 'policy',
            'resource_id' => (string) $policyId,
            'created_at' => now(),
        ]);
    }
}
