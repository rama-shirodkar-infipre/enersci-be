<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FamilyMemberController extends Controller
{
    /** List family members linked to the signed-in patient. */
    public function index(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;

        return response()->json([
            'data' => DB::table('patient_relationships')
                ->join('users as family_members', 'family_members.id', '=', 'patient_relationships.related_patient_id')
                ->join('relationship_types', 'relationship_types.id', '=', 'patient_relationships.relationship_type_id')
                ->where('patient_relationships.patient_id', $patientId)
                ->where('patient_relationships.is_active', true)
                ->where('relationship_types.is_active', true)
                ->orderBy('family_members.name')
                ->get([
                    'patient_relationships.id as relationship_id',
                    'family_members.id as patient_id',
                    'family_members.name',
                    'family_members.email',
                    'family_members.phone',
                    'relationship_types.id as relationship_type_id',
                    'relationship_types.code as relationship_code',
                    'relationship_types.name as relationship_name',
                    'patient_relationships.created_at',
                ]),
        ]);
    }

    /** Create or link a patient account as a family member of the signed-in patient. */
    public function store(Request $request): JsonResponse
    {
        $patientId = (int) $request->user()->id;
        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'regex:/^\\+[1-9]\\d{7,14}$/'],
            'relationship_type_id' => ['required', 'integer', 'exists:relationship_types,id'],
        ]);

        $email = Str::lower(trim($validated['email']));
        $phone = trim($validated['phone']);

        $result = DB::transaction(function () use ($patientId, $validated, $email, $phone): array|JsonResponse {
            $relationshipType = DB::table('relationship_types')
                ->where('id', $validated['relationship_type_id'])
                ->where('is_active', true)
                ->first();
            if (! $relationshipType) {
                return response()->json(['message' => 'Choose an active relationship type.'], 422);
            }

            $byEmail = User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            $byPhone = User::query()->where('phone', $phone)->lockForUpdate()->first();
            if ($byEmail && $byPhone && (int) $byEmail->id !== (int) $byPhone->id) {
                return response()->json(['message' => 'The email and phone number belong to different accounts.'], 409);
            }

            $familyMember = $byEmail ?? $byPhone;
            $created = false;
            if ($familyMember) {
                if ((int) $familyMember->id === $patientId) {
                    return response()->json(['message' => 'A patient cannot add their own account as a family member.'], 422);
                }
                if ($familyMember->status !== 'active' || ! $this->isPatient((int) $familyMember->id)) {
                    return response()->json(['message' => 'The matching account is not an active patient account.'], 409);
                }
                if (Str::lower((string) $familyMember->email) !== $email || $familyMember->phone !== $phone) {
                    return response()->json(['message' => 'The email and phone number must match the same existing patient account.'], 409);
                }
            } else {
                $familyMember = User::query()->create([
                    'name' => trim($validated['name']),
                    'email' => $email,
                    'phone' => $phone,
                    'password' => Str::random(64),
                    'status' => 'active',
                ]);

                DB::table('role_assignments')->insert([
                    'user_id' => $familyMember->id,
                    'role_id' => 3,
                    'assigned_by' => $patientId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('patient_profiles')->insert([
                    'user_id' => $familyMember->id,
                    'identity_status' => 'unverified',
                    'profile_version' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created = true;
            }

            DB::table('patient_relationships')->updateOrInsert(
                ['patient_id' => $patientId, 'related_patient_id' => $familyMember->id],
                [
                    'relationship_type_id' => $relationshipType->id,
                    'created_by' => $patientId,
                    'is_active' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );

            return [
                'patient_id' => (int) $familyMember->id,
                'name' => $familyMember->name,
                'email' => $familyMember->email,
                'phone' => $familyMember->phone,
                'relationship' => [
                    'id' => (int) $relationshipType->id,
                    'code' => $relationshipType->code,
                    'name' => $relationshipType->name,
                ],
                'account_created' => $created,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result], 201);
    }

    private function isPatient(int $userId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 3)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }
}
