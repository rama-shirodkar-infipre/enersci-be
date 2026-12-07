<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MedicalItemController extends Controller
{
    /** List the available categories for patient medical history forms. */
    public function types(): JsonResponse
    {
        $types = DB::table('medical_item_types')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        return response()->json(['data' => $types]);
    }

    /** List the signed-in patient's medical history. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $filters = $request->validate([
            'type_id' => ['sometimes', 'integer', 'exists:medical_item_types,id'],
            'include_archived' => ['sometimes', 'boolean'],
        ]);

        $query = DB::table('medical_items')
            ->leftJoin('medical_item_types', 'medical_item_types.id', '=', 'medical_items.type_id')
            ->leftJoin('measurement_units', 'measurement_units.id', '=', 'medical_items.unit_id')
            ->where('medical_items.patient_id', $user->id)
            ->select(
                'medical_items.*',
                'medical_item_types.code as type_code',
                'medical_item_types.name as type_name',
                'measurement_units.code as unit_code',
                'measurement_units.name as unit_name',
                'measurement_units.symbol as unit_symbol',
            )
            ->orderByDesc('medical_items.created_at')
            ->orderByDesc('medical_items.id');

        if (! filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNull('medical_items.archived_at');
        }

        if (isset($filters['type_id'])) {
            $query->where('medical_items.type_id', $filters['type_id']);
        }

        return response()->json(
            $query->paginate(20)->through(
                fn (object $item): array => $this->medicalItemListData($item),
            ),
        );
    }

    /** Add a patient-reported condition, allergy, or medication. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'type_id' => ['required', 'integer', 'exists:medical_item_types,id'],
            'label' => ['required', 'string', 'min:1', 'max:120'],
            'onset_date' => ['nullable', 'date'],
            'dose' => ['nullable', 'string', 'max:100'],
            'unit_id' => ['nullable', 'integer', 'exists:measurement_units,id'],
            'frequency' => ['nullable', 'string', 'max:100'],
            'severity' => ['nullable', 'string', 'max:40'],
            'reaction' => ['nullable', 'string', 'max:500'],
            'status' => ['sometimes', 'in:active,resolved,discontinued'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $item = DB::transaction(function () use ($validated, $user): object {
            $now = now();
            $id = DB::table('medical_items')->insertGetId([
                'patient_id' => $user->id,
                'type_id' => $validated['type_id'],
                'label' => $validated['label'],
                'onset_date' => $validated['onset_date'] ?? null,
                'dose' => $validated['dose'] ?? null,
                'unit_id' => $validated['unit_id'] ?? null,
                'frequency' => $validated['frequency'] ?? null,
                'severity' => $validated['severity'] ?? null,
                'reaction' => $validated['reaction'] ?? null,
                'status' => $validated['status'] ?? 'active',
                'source' => 'patient_reported',
                'note' => $validated['note'] ?? null,
                'version' => 1,
                'created_by' => $user->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $item = DB::table('medical_items')->where('id', $id)->first();
            $this->saveRevision($item, $user->id, 'created');

            return $item;
        });

        return response()->json(['data' => $item], 201);
    }

    /** Update an item owned by the signed-in patient and preserve its previous version. */
    public function update(Request $request, int $medicalItem): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'type_id' => ['sometimes', 'required', 'integer', 'exists:medical_item_types,id'],
            'label' => ['sometimes', 'required', 'string', 'min:1', 'max:120'],
            'onset_date' => ['sometimes', 'nullable', 'date'],
            'dose' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unit_id' => ['sometimes', 'nullable', 'integer', 'exists:measurement_units,id'],
            'frequency' => ['sometimes', 'nullable', 'string', 'max:100'],
            'severity' => ['sometimes', 'nullable', 'string', 'max:40'],
            'reaction' => ['sometimes', 'nullable', 'string', 'max:500'],
            'status' => ['sometimes', 'in:active,resolved,discontinued'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $allowedFields = [
            'type_id', 'label', 'onset_date', 'dose', 'unit_id',
            'frequency', 'severity', 'reaction', 'status', 'note',
        ];
        $changes = array_intersect_key($validated, array_flip($allowedFields));

        if ($changes === []) {
            return response()->json(['message' => 'Provide at least one medical item field to update.'], 422);
        }

        $result = DB::transaction(function () use ($changes, $validated, $medicalItem, $user): array|JsonResponse {
            $item = DB::table('medical_items')
                ->where('id', $medicalItem)
                ->where('patient_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                return response()->json(['message' => 'Medical item not found.'], 404);
            }

            if ($item->archived_at !== null) {
                return response()->json(['message' => 'Archived medical items cannot be edited.'], 409);
            }

            if ((int) $validated['version'] !== (int) $item->version) {
                return response()->json([
                    'message' => 'This medical item has changed. Reload it and try again.',
                    'current_version' => (int) $item->version,
                ], 409);
            }

            $changes['version'] = (int) $item->version + 1;
            $changes['updated_at'] = now();

            DB::table('medical_items')->where('id', $item->id)->update($changes);

            $updatedItem = DB::table('medical_items')->where('id', $item->id)->first();
            $this->saveRevision($updatedItem, $user->id, 'updated');

            return ['item' => $updatedItem];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['item']]);
    }

    /** Archive an item while keeping its data and revision history. */
    public function archive(Request $request, int $medicalItem): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $result = DB::transaction(function () use ($validated, $medicalItem, $user): array|JsonResponse {
            $item = DB::table('medical_items')
                ->where('id', $medicalItem)
                ->where('patient_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $item) {
                return response()->json(['message' => 'Medical item not found.'], 404);
            }

            if ($item->archived_at !== null) {
                return response()->json(['message' => 'This medical item is already archived.'], 409);
            }

            if ((int) $validated['version'] !== (int) $item->version) {
                return response()->json([
                    'message' => 'This medical item has changed. Reload it and try again.',
                    'current_version' => (int) $item->version,
                ], 409);
            }

            DB::table('medical_items')->where('id', $item->id)->update([
                'archived_at' => now(),
                'archived_by' => $user->id,
                'archive_reason' => $validated['reason'],
                'version' => (int) $item->version + 1,
                'updated_at' => now(),
            ]);

            $archivedItem = DB::table('medical_items')->where('id', $item->id)->first();
            $this->saveRevision($archivedItem, $user->id, 'archived');

            return ['item' => $archivedItem];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['item']]);
    }

    private function saveRevision(object $item, int $userId, string $changeType): void
    {
        $snapshot = (array) $item;

        DB::table('medical_item_revisions')->insert([
            'medical_item_id' => $item->id,
            'version' => $item->version,
            'change_type' => $changeType,
            'item_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'changed_by' => $userId,
            'created_at' => now(),
        ]);
    }

    private function medicalItemListData(object $item): array
    {
        $data = (array) $item;

        unset(
            $data['type_id'],
            $data['type_code'],
            $data['type_name'],
            $data['unit_id'],
            $data['unit_code'],
            $data['unit_name'],
            $data['unit_symbol'],
        );

        $data['type'] = [
            'id' => (int) $item->type_id,
            'code' => $item->type_code,
            'name' => $item->type_name,
        ];

        $data['unit'] = $item->unit_id === null ? null : [
            'id' => (int) $item->unit_id,
            'code' => $item->unit_code,
            'name' => $item->unit_name,
            'symbol' => $item->unit_symbol,
        ];

        return $data;
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 3)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }
}
