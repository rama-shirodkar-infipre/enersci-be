<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PrivacyDataRightsController extends Controller
{
    /** Submit a data access, correction, export, restriction, or deletion request. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'request_type_id' => ['required', 'integer', 'exists:data_rights_request_types,id'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $requestType = DB::table('data_rights_request_types')
            ->where('id', $validated['request_type_id'])
            ->where('is_active', true)
            ->first();
        if (! $requestType) {
            return response()->json(['message' => 'Choose an active data rights request type.'], 422);
        }

        $userId = (int) $request->user()->id;
        $requestId = DB::transaction(function () use ($validated, $userId): int {
            $requestId = DB::table('data_rights_requests')->insertGetId([
                'user_id' => $userId,
                'request_type_id' => $validated['request_type_id'],
                'description' => $validated['description'] ?? null,
                'state' => 'submitted',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordEvent($requestId, 'submitted', $userId, ['request_type_id' => (int) $validated['request_type_id']]);

            return $requestId;
        });

        return response()->json([
            'message' => 'Data rights request submitted for review.',
            'data' => $this->requestData($this->requestQuery()->where('data_rights_requests.id', $requestId)->first(), true),
        ], 201);
    }

    /** List only data rights requests submitted by the signed-in user. */
    public function index(Request $request): JsonResponse
    {
        $requests = $this->requestQuery()
            ->where('data_rights_requests.user_id', $request->user()->id)
            ->orderByDesc('data_rights_requests.created_at')
            ->paginate(20)
            ->through(fn (object $item): array => $this->requestData($item));

        return response()->json($requests);
    }

    /** Show one data rights request owned by the signed-in user. */
    public function show(Request $request, int $dataRightsRequest): JsonResponse
    {
        $item = $this->requestQuery()
            ->where('data_rights_requests.id', $dataRightsRequest)
            ->where('data_rights_requests.user_id', $request->user()->id)
            ->first();
        if (! $item) {
            return response()->json(['message' => 'Data rights request not found.'], 404);
        }

        return response()->json(['data' => $this->requestData($item, true)]);
    }

    /** List requests for an administrator who reviews privacy cases. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $filters = $request->validate([
            'state' => ['sometimes', 'in:submitted,identity_verified,executing,denied,closed'],
            'request_type_id' => ['sometimes', 'integer', 'exists:data_rights_request_types,id'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        $requests = $this->requestQuery()
            ->when(isset($filters['state']), fn (Builder $query) => $query->where('data_rights_requests.state', $filters['state']))
            ->when(isset($filters['request_type_id']), fn (Builder $query) => $query->where('data_rights_requests.request_type_id', $filters['request_type_id']))
            ->orderBy('data_rights_requests.created_at')
            ->paginate($filters['per_page'] ?? 20)
            ->through(fn (object $item): array => $this->requestData($item));

        return response()->json($requests);
    }

    /** Record the administrator's identity check before the request is decided. */
    public function verifyIdentity(Request $request, int $dataRightsRequest): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $validated = $request->validate([
            'verified' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($validated, $adminId, $dataRightsRequest): JsonResponse|bool {
            $record = DB::table('data_rights_requests')->where('id', $dataRightsRequest)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Data rights request not found.'], 404);
            }
            if (! in_array($record->state, ['submitted', 'identity_verified'], true)) {
                return response()->json(['message' => 'Identity can only be checked before a request decision.'], 409);
            }

            if ($validated['verified']) {
                DB::table('data_rights_requests')->where('id', $dataRightsRequest)->update([
                    'identity_verified_at' => now(),
                    'state' => 'identity_verified',
                    'handler_id' => $adminId,
                    'updated_at' => now(),
                ]);
                $this->recordEvent($dataRightsRequest, 'identity_verified', $adminId, ['note' => $validated['note'] ?? null]);
            } else {
                DB::table('data_rights_requests')->where('id', $dataRightsRequest)->update([
                    'identity_verified_at' => null,
                    'state' => 'submitted',
                    'handler_id' => $adminId,
                    'updated_at' => now(),
                ]);
                $this->recordEvent($dataRightsRequest, 'identity_check_failed', $adminId, ['note' => $validated['note'] ?? null]);
            }

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => $validated['verified'] ? 'Identity marked as verified.' : 'Identity could not be verified; the request remains open.',
            'data' => $this->requestData($this->requestQuery()->where('data_rights_requests.id', $dataRightsRequest)->first(), true),
        ]);
    }

    /** Approve, partly approve, or deny a request after identity verification. */
    public function decide(Request $request, int $dataRightsRequest): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,partially_approved,denied'],
            'retention_basis' => ['required_if:decision,partially_approved,denied', 'nullable', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($validated, $adminId, $dataRightsRequest): JsonResponse|bool {
            $record = DB::table('data_rights_requests')->where('id', $dataRightsRequest)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Data rights request not found.'], 404);
            }
            if ($record->state !== 'identity_verified' || $record->identity_verified_at === null) {
                return response()->json(['message' => 'Verify the requester identity before deciding the request.'], 409);
            }

            $isDenied = $validated['decision'] === 'denied';
            DB::table('data_rights_requests')->where('id', $dataRightsRequest)->update([
                'state' => $isDenied ? 'denied' : 'executing',
                'handler_id' => $adminId,
                'decision' => $validated['decision'],
                'retention_basis' => $validated['retention_basis'] ?? null,
                'closed_at' => $isDenied ? now() : null,
                'updated_at' => now(),
            ]);
            $this->recordEvent($dataRightsRequest, 'decision_recorded', $adminId, [
                'decision' => $validated['decision'],
                'retention_basis' => $validated['retention_basis'] ?? null,
            ]);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => $validated['decision'] === 'denied'
                ? 'Request denied and closed with the recorded retention basis.'
                : 'Request approved for manual handling.',
            'data' => $this->requestData($this->requestQuery()->where('data_rights_requests.id', $dataRightsRequest)->first(), true),
        ]);
    }

    /** Record that the approved request was handled and close its case. */
    public function complete(Request $request, int $dataRightsRequest): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdmin($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $validated = $request->validate([
            'outcome' => ['required', 'in:completed,partially_completed,unable_to_complete'],
            'details' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($validated, $adminId, $dataRightsRequest): JsonResponse|bool {
            $record = DB::table('data_rights_requests')->where('id', $dataRightsRequest)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Data rights request not found.'], 404);
            }
            if ($record->state !== 'executing') {
                return response()->json(['message' => 'Only an approved request waiting for handling can be closed here.'], 409);
            }

            DB::table('data_rights_requests')->where('id', $dataRightsRequest)->update([
                'state' => 'closed',
                'handler_id' => $adminId,
                'closed_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordEvent($dataRightsRequest, 'handling_completed', $adminId, $validated);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Request handling result recorded and case closed.',
            'data' => $this->requestData($this->requestQuery()->where('data_rights_requests.id', $dataRightsRequest)->first(), true),
        ]);
    }

    private function requestQuery(): Builder
    {
        return DB::table('data_rights_requests')
            ->join('data_rights_request_types', 'data_rights_request_types.id', '=', 'data_rights_requests.request_type_id')
            ->join('users', 'users.id', '=', 'data_rights_requests.user_id')
            ->leftJoin('users as handlers', 'handlers.id', '=', 'data_rights_requests.handler_id')
            ->select(
                'data_rights_requests.*',
                'data_rights_request_types.code as request_type_code',
                'data_rights_request_types.name as request_type_name',
                'users.name as requester_name',
                'users.email as requester_email',
                'handlers.name as handler_name',
            );
    }

    private function requestData(?object $item, bool $includeEvents = false): array
    {
        if ($item === null) {
            return [];
        }

        $data = [
            'id' => (int) $item->id,
            'request_type' => ['id' => (int) $item->request_type_id, 'code' => $item->request_type_code, 'name' => $item->request_type_name],
            'description' => $item->description,
            'state' => $item->state,
            'identity_verified_at' => $item->identity_verified_at,
            'decision' => $item->decision,
            'retention_basis' => $item->retention_basis,
            'handler' => $item->handler_id === null ? null : ['id' => (int) $item->handler_id, 'name' => $item->handler_name],
            'closed_at' => $item->closed_at,
            'created_at' => $item->created_at,
        ];
        if (isset($item->requester_name)) {
            $data['requester'] = [
                'id' => (int) $item->user_id,
                'name' => $item->requester_name,
                'email' => $item->requester_email,
            ];
        }
        if ($includeEvents) {
            $data['events'] = DB::table('data_rights_events')
                ->leftJoin('users', 'users.id', '=', 'data_rights_events.actor_id')
                ->where('data_rights_events.request_id', $item->id)
                ->orderBy('data_rights_events.id')
                ->get(['data_rights_events.event_type', 'data_rights_events.details', 'data_rights_events.created_at', 'users.name as actor_name'])
                ->map(fn (object $event): array => [
                    'type' => $event->event_type,
                    'details' => $event->details === null ? null : json_decode($event->details, true),
                    'actor_name' => $event->actor_name,
                    'created_at' => $event->created_at,
                ])->all();
        }

        return $data;
    }

    /** @param array<string, int|string|null> $details */
    private function recordEvent(int $requestId, string $eventType, int $actorId, array $details = []): void
    {
        DB::table('data_rights_events')->insert([
            'request_id' => $requestId,
            'event_type' => $eventType,
            'actor_id' => $actorId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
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
