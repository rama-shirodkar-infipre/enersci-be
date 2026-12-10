<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PatientProfileController extends Controller
{
    /** Return the current user's patient profile. */
    public function show(Request $request): JsonResponse
    {
        if (! $this->isPatient($request->user()->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $user = $request->user();
        $profile = DB::table('patient_profiles')
            ->leftJoin('regions', 'regions.id', '=', 'patient_profiles.region_id')
            ->leftJoin('districts', 'districts.id', '=', 'patient_profiles.district_id')
            ->where('patient_profiles.user_id', $user->id)
            ->select(
                'patient_profiles.birth_date',
                'patient_profiles.gender',
                'patient_profiles.blood_group',
                'regions.id as region_id',
                'regions.code as region_code',
                'regions.name as region_name',
                'districts.id as district_id',
                'districts.code as district_code',
                'districts.name as district_name',
                'patient_profiles.address',
                'patient_profiles.profile_version',
                'patient_profiles.identity_status',
            )
            ->first();

        return response()->json([
            'data' => [
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'profile' => $profile ? [
                    'birth_date' => $profile->birth_date,
                    'gender' => $profile->gender,
                    'blood_group' => $profile->blood_group,
                    'region' => $profile->region_id === null ? null : [
                        'id' => (int) $profile->region_id,
                        'code' => $profile->region_code,
                        'name' => $profile->region_name,
                    ],
                    'district' => $profile->district_id === null ? null : [
                        'id' => (int) $profile->district_id,
                        'code' => $profile->district_code,
                        'name' => $profile->district_name,
                    ],
                    'address' => $profile->address,
                    'version' => $profile->profile_version,
                    'identity_status' => $profile->identity_status,
                ] : null,
            ],
        ]);
    }

    /** Update only the signed-in patient's own profile. */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->isPatient($user->id)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'birth_date' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:30'],
            'blood_group' => ['sometimes', 'nullable', 'string', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'region_id' => ['sometimes', 'nullable', 'integer', 'exists:regions,id'],
            'district_id' => ['sometimes', 'nullable', 'integer', 'exists:districts,id'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'version' => ['sometimes', 'integer', 'min:1'],
        ]);

        $profileFields = ['birth_date', 'gender', 'blood_group', 'region_id', 'district_id', 'address'];
        $profileChanges = array_intersect_key($validated, array_flip($profileFields));

        if (! array_key_exists('name', $validated) && $profileChanges === []) {
            return response()->json(['message' => 'Provide at least one profile field to update.'], 422);
        }

        $result = DB::transaction(function () use ($validated, $profileChanges, $profileFields, $user): array|JsonResponse {
            $profile = DB::table('patient_profiles')
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($profile && isset($validated['version']) && (int) $validated['version'] !== (int) $profile->profile_version) {
                return response()->json([
                    'message' => 'This profile was updated elsewhere. Reload it and try again.',
                    'current_version' => (int) $profile->profile_version,
                ], 409);
            }

            $regionId = array_key_exists('region_id', $profileChanges)
                ? $profileChanges['region_id']
                : ($profile->region_id ?? null);
            $districtId = array_key_exists('district_id', $profileChanges)
                ? $profileChanges['district_id']
                : ($profile->district_id ?? null);

            if ($districtId !== null && ! DB::table('districts')
                ->where('id', $districtId)
                ->where('region_id', $regionId)
                ->exists()) {
                return response()->json([
                    'message' => 'The selected district does not belong to the selected region.',
                    'errors' => ['district_id' => ['Choose a district in the selected region.']],
                ], 422);
            }

            if (array_key_exists('name', $validated)) {
                $user->update(['name' => $validated['name']]);
            }

            if ($profileChanges !== []) {
                $nextVersion = $profile ? ((int) $profile->profile_version + 1) : 1;
                $values = array_intersect_key($profileChanges, array_flip($profileFields));
                $values['profile_version'] = $nextVersion;
                $values['updated_at'] = now();

                if ($profile) {
                    DB::table('patient_profiles')->where('user_id', $user->id)->update($values);
                } else {
                    $values['user_id'] = $user->id;
                    $values['identity_status'] = 'unverified';
                    $values['created_at'] = now();
                    DB::table('patient_profiles')->insert($values);
                }
            }

            return ['ok' => true];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return $this->show($request);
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
