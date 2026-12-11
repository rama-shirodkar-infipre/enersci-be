<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EcgSharingController extends Controller
{
    /** List ECG access grants created by the signed-in patient. */
    public function index(Request $request): JsonResponse
    {
        $ownerId = (int) $request->user()->id;
        if (! $this->isPatient($ownerId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $grants = $this->grantQuery()
            ->where('share_grants.owner_id', $ownerId)
            ->orderByDesc('share_grants.created_at')
            ->paginate(20);

        return response()->json($grants->through(fn (object $grant): array => $this->grantData($grant)));
    }

    /** Share one available recording with one verified clinician. */
    public function store(Request $request, int $recording): JsonResponse
    {
        $ownerId = (int) $request->user()->id;
        if (! $this->isPatient($ownerId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
            'category_id' => ['required', 'integer', 'exists:share_data_categories,id'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        if ((int) $validated['recipient_id'] === $ownerId) {
            return response()->json(['message' => 'Choose another user as the recipient.'], 422);
        }

        $recipient = DB::table('users')->where('id', $validated['recipient_id'])->where('status', 'active')->exists();
        $verifiedClinician = DB::table('clinician_profiles')
            ->where('user_id', $validated['recipient_id'])
            ->where('verification_status', 'verified')
            ->exists();
        $clinicianRole = $this->hasActiveRole((int) $validated['recipient_id'], 4);
        if (! $recipient || ! $verifiedClinician || ! $clinicianRole) {
            return response()->json(['message' => 'Choose an active, verified clinician as the recipient.'], 422);
        }

        $category = DB::table('share_data_categories')
            ->where('id', $validated['category_id'])
            ->where('code', 'ecg_waveform')
            ->where('is_active', true)
            ->first();
        if (! $category) {
            return response()->json(['message' => 'Choose the active ECG waveform sharing category.'], 422);
        }

        $result = DB::transaction(function () use ($validated, $ownerId, $recording, $category): int|JsonResponse {
            $record = DB::table('ecg_recordings')->where('id', $recording)->lockForUpdate()->first();
            if (! $record || (int) $record->patient_id !== $ownerId || $record->state !== 'available') {
                return response()->json(['message' => 'Available ECG recording not found.'], 404);
            }

            $existing = DB::table('share_grants')
                ->where('owner_id', $ownerId)
                ->where('recipient_id', $validated['recipient_id'])
                ->where('category_id', $category->id)
                ->where('resource_type', 'ecg_recording')
                ->where('resource_id', $recording)
                ->whereNull('revoked_at')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->first();
            if ($existing) {
                return response()->json(['message' => 'This clinician already has active access to this recording.'], 409);
            }

            $grantId = DB::table('share_grants')->insertGetId([
                'owner_id' => $ownerId,
                'recipient_id' => $validated['recipient_id'],
                'category_id' => $category->id,
                'resource_type' => 'ecg_recording',
                'resource_id' => $recording,
                'expires_at' => isset($validated['expires_at']) ? Carbon::parse($validated['expires_at'])->utc()->toDateTimeString() : null,
                'revoked_at' => null,
                'created_at' => now(),
            ]);
            $this->recordAudit($ownerId, 'ecg.share.created', $recording);

            return $grantId;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $grant = $this->grantQuery()->where('share_grants.id', $result)->first();

        return response()->json(['data' => $this->grantData($grant)], 201);
    }

    /** Revoke a share immediately while retaining its access history. */
    public function revoke(Request $request, int $grant): JsonResponse
    {
        $ownerId = (int) $request->user()->id;
        if (! $this->isPatient($ownerId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $result = DB::transaction(function () use ($ownerId, $grant): JsonResponse|bool {
            $shareGrant = DB::table('share_grants')
                ->where('id', $grant)
                ->where('owner_id', $ownerId)
                ->lockForUpdate()
                ->first();
            if (! $shareGrant) {
                return response()->json(['message' => 'ECG share grant not found.'], 404);
            }
            if ($shareGrant->revoked_at !== null) {
                return response()->json(['message' => 'This ECG share grant is already revoked.'], 409);
            }

            DB::table('share_grants')->where('id', $grant)->update(['revoked_at' => now()]);
            $this->recordAudit($ownerId, 'ecg.share.revoked', (int) $shareGrant->resource_id);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['message' => 'ECG sharing access revoked.']);
    }

    /** Show the owner a history of views and downloads made under one grant. */
    public function accessHistory(Request $request, int $grant): JsonResponse
    {
        $ownerId = (int) $request->user()->id;
        if (! $this->isPatient($ownerId)) {
            return response()->json(['message' => 'Patient access is required.'], 403);
        }

        $shareGrant = DB::table('share_grants')
            ->where('id', $grant)
            ->where('owner_id', $ownerId)
            ->first();
        if (! $shareGrant) {
            return response()->json(['message' => 'ECG share grant not found.'], 404);
        }

        $events = DB::table('share_access_events')
            ->join('users', 'users.id', '=', 'share_access_events.accessed_by')
            ->where('share_access_events.share_grant_id', $grant)
            ->orderByDesc('share_access_events.accessed_at')
            ->paginate(20, [
                'share_access_events.id',
                'share_access_events.accessed_at',
                'share_access_events.purpose',
                'users.id as user_id',
                'users.name as user_name',
            ]);

        return response()->json($events->through(fn (object $event): array => [
            'id' => (int) $event->id,
            'accessed_by' => ['id' => (int) $event->user_id, 'name' => $event->user_name],
            'purpose' => $event->purpose,
            'accessed_at' => $event->accessed_at,
        ]));
    }

    private function grantQuery(): Builder
    {
        return DB::table('share_grants')
            ->join('users as recipients', 'recipients.id', '=', 'share_grants.recipient_id')
            ->join('share_data_categories', 'share_data_categories.id', '=', 'share_grants.category_id')
            ->select(
                'share_grants.*',
                'recipients.name as recipient_name',
                'recipients.email as recipient_email',
                'share_data_categories.code as category_code',
                'share_data_categories.name as category_name',
            );
    }

    private function grantData(object $grant): array
    {
        return [
            'id' => (int) $grant->id,
            'recipient' => [
                'id' => (int) $grant->recipient_id,
                'name' => $grant->recipient_name,
                'email' => $grant->recipient_email,
            ],
            'category' => [
                'id' => (int) $grant->category_id,
                'code' => $grant->category_code,
                'name' => $grant->category_name,
            ],
            'resource' => ['type' => $grant->resource_type, 'id' => (int) $grant->resource_id],
            'emergency_case_id' => $grant->emergency_case_id === null ? null : (int) $grant->emergency_case_id,
            'purpose' => $grant->purpose,
            'expires_at' => $grant->expires_at,
            'revoked_at' => $grant->revoked_at,
            'created_at' => $grant->created_at,
        ];
    }

    private function isPatient(int $userId): bool
    {
        return $this->hasActiveRole($userId, 3);
    }

    private function hasActiveRole(int $userId, int $roleId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, int $recordingId): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => 'ecg_recording',
            'resource_id' => (string) $recordingId,
            'created_at' => now(),
        ]);
    }
}
