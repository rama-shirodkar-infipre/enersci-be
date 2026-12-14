<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ClinicianOnboardingController extends Controller
{
    /** Show the signed-in user's clinician application and credentials. */
    public function myApplication(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->applicationData((int) $request->user()->id),
        ]);
    }

    /** Save the signed-in user's clinician profile before admin review. */
    public function saveProfile(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate([
            'public_name' => ['required', 'string', 'min:2', 'max:180'],
            'professional_title' => ['required', 'string', 'min:2', 'max:120'],
            'biography' => ['nullable', 'string', 'max:2000'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id'],
            'specialty_ids' => ['required', 'array', 'min:1'],
            'specialty_ids.*' => ['integer', 'distinct', 'exists:specialties,id'],
            'language_ids' => ['sometimes', 'array'],
            'language_ids.*' => ['integer', 'distinct', 'exists:languages,id'],
        ]);

        if (isset($validated['region_id'])
            && ! DB::table('regions')->where('id', $validated['region_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active region.'], 422);
        }

        if (! $this->allValuesAreActive('specialties', $validated['specialty_ids'])) {
            return response()->json(['message' => 'Choose active specialties.'], 422);
        }

        $languageIds = $validated['language_ids'] ?? [];
        if (! $this->allValuesAreActive('languages', $languageIds)) {
            return response()->json(['message' => 'Choose active languages.'], 422);
        }

        $profile = DB::transaction(function () use ($validated, $languageIds, $userId): array|JsonResponse {
            $profile = DB::table('clinician_profiles')->where('user_id', $userId)->lockForUpdate()->first();

            if ($profile && ! in_array($profile->verification_status, ['unverified', 'rejected'], true)) {
                return response()->json([
                    'message' => 'This application cannot be edited while it is pending or verified.',
                ], 409);
            }

            $values = [
                'public_name' => $validated['public_name'],
                'professional_title' => $validated['professional_title'],
                'biography' => $validated['biography'] ?? null,
                'region_id' => $validated['region_id'] ?? null,
                'verification_status' => 'unverified',
                'updated_at' => now(),
            ];

            if ($profile) {
                DB::table('clinician_profiles')->where('user_id', $userId)->update($values);
            } else {
                $values['user_id'] = $userId;
                $values['created_at'] = now();
                DB::table('clinician_profiles')->insert($values);
            }

            $this->syncIds('clinician_specialties', 'specialty_id', $userId, $validated['specialty_ids']);
            $this->syncIds('clinician_languages', 'language_id', $userId, $languageIds);

            return ['saved' => true];
        });

        if ($profile instanceof JsonResponse) {
            return $profile;
        }

        $this->recordAudit($userId, 'clinician.application.profile_saved', 'clinician_profile', $userId);

        return response()->json(['data' => $this->applicationData($userId)]);
    }

    /** Add a professional credential and its first private document revision. */
    public function storeCredential(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate([
            'issuer' => ['required', 'string', 'max:180'],
            'registration_number' => ['required', 'string', 'max:120', Rule::unique('clinician_credentials', 'registration_number')->where('issuer', $request->input('issuer'))],
            'document_type' => ['required', 'string', 'max:80'],
            'issued_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', ...($request->filled('issued_at') ? ['after:issued_at'] : [])],
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $storedPath = null;

        try {
            $credentialId = DB::transaction(function () use ($validated, $userId, &$storedPath): int {
                $profile = DB::table('clinician_profiles')->where('user_id', $userId)->lockForUpdate()->first();
                if (! $profile || ! in_array($profile->verification_status, ['unverified', 'rejected'], true)) {
                    abort(409, 'Save an editable clinician profile before adding credentials.');
                }

                $document = $validated['document'];
                $storedPath = $document->store('clinician-credentials/'.$userId, 'local');
                if (! $storedPath) {
                    abort(500, 'The credential document could not be stored.');
                }

                $now = now();
                $credentialId = DB::table('clinician_credentials')->insertGetId([
                    'clinician_id' => $userId,
                    'issuer' => $validated['issuer'],
                    'registration_number' => $validated['registration_number'],
                    'document_type' => $validated['document_type'],
                    'issued_at' => $validated['issued_at'] ?? null,
                    'expires_at' => $validated['expires_at'] ?? null,
                    'current_revision' => 1,
                    'state' => 'draft',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $uploadId = $this->createUploadRecord($document, $storedPath, $userId, $now);
                DB::table('credential_revisions')->insert([
                    'credential_id' => $credentialId,
                    'revision' => 1,
                    'upload_id' => $uploadId,
                    'checksum' => hash_file('sha256', $document->getRealPath()),
                    'submitted_at' => null,
                    'created_at' => $now,
                ]);

                return $credentialId;
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }

        $this->recordAudit($userId, 'clinician.credential.created', 'clinician_credential', $credentialId);

        return response()->json(['data' => $this->applicationData($userId)], 201);
    }

    /** Upload a replacement document while preserving the older revision. */
    public function addCredentialRevision(Request $request, int $credential): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $validated = $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        $storedPath = null;

        try {
            $revisionNumber = DB::transaction(function () use ($validated, $credential, $userId, &$storedPath): int|JsonResponse {
                $profile = DB::table('clinician_profiles')->where('user_id', $userId)->lockForUpdate()->first();
                $credentialRecord = DB::table('clinician_credentials')
                    ->where('id', $credential)
                    ->where('clinician_id', $userId)
                    ->lockForUpdate()
                    ->first();

                if (! $profile || ! $credentialRecord) {
                    return response()->json(['message' => 'Credential not found.'], 404);
                }

                if (! in_array($profile->verification_status, ['unverified', 'rejected', 'verified'], true)) {
                    return response()->json(['message' => 'Wait for the current application review before replacing a document.'], 409);
                }

                $document = $validated['document'];
                $storedPath = $document->store('clinician-credentials/'.$userId, 'local');
                if (! $storedPath) {
                    abort(500, 'The credential document could not be stored.');
                }

                $now = now();
                $revisionNumber = (int) $credentialRecord->current_revision + 1;
                $uploadId = $this->createUploadRecord($document, $storedPath, $userId, $now);
                DB::table('credential_revisions')->insert([
                    'credential_id' => $credential,
                    'revision' => $revisionNumber,
                    'upload_id' => $uploadId,
                    'checksum' => hash_file('sha256', $document->getRealPath()),
                    'submitted_at' => null,
                    'created_at' => $now,
                ]);
                DB::table('clinician_credentials')->where('id', $credential)->update([
                    'current_revision' => $revisionNumber,
                    'state' => 'draft',
                    'updated_at' => $now,
                ]);

                if ($profile->verification_status === 'verified') {
                    DB::table('clinician_profiles')->where('user_id', $userId)->update([
                        'verification_status' => 'unverified',
                        'updated_at' => $now,
                    ]);
                    $this->deactivateClinicianRole($userId, $now);
                }

                return $revisionNumber;
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }

        if ($revisionNumber instanceof JsonResponse) {
            return $revisionNumber;
        }

        $this->recordAudit($userId, 'clinician.credential.revised', 'clinician_credential', $credential);

        return response()->json(['data' => $this->applicationData($userId)]);
    }

    /** Submit the profile and all current credential documents for admin review. */
    public function submitApplication(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($userId): array|JsonResponse {
            $profile = DB::table('clinician_profiles')->where('user_id', $userId)->lockForUpdate()->first();
            if (! $profile) {
                return response()->json(['message' => 'Save your clinician profile before submitting it.'], 409);
            }

            if (! in_array($profile->verification_status, ['unverified', 'rejected'], true)) {
                return response()->json(['message' => 'This application is already pending or verified.'], 409);
            }

            if (! DB::table('clinician_specialties')->where('clinician_id', $userId)->exists()) {
                return response()->json(['message' => 'Add at least one specialty before submitting.'], 422);
            }

            $credentials = DB::table('clinician_credentials')
                ->where('clinician_id', $userId)
                ->lockForUpdate()
                ->get();
            if ($credentials->isEmpty()) {
                return response()->json(['message' => 'Add at least one credential before submitting.'], 422);
            }

            foreach ($credentials as $credential) {
                if ($credential->expires_at !== null && $credential->expires_at < now()->toDateString()) {
                    return response()->json([
                        'message' => 'A credential has expired. Upload a current credential before submitting.',
                        'credential_id' => (int) $credential->id,
                    ], 422);
                }

                $revision = DB::table('credential_revisions')
                    ->join('uploads', 'uploads.id', '=', 'credential_revisions.upload_id')
                    ->where('credential_revisions.credential_id', $credential->id)
                    ->where('credential_revisions.revision', $credential->current_revision)
                    ->where('uploads.upload_status', 'stored')
                    ->first();

                if (! $revision) {
                    return response()->json([
                        'message' => 'Every credential needs a stored document before the application can be submitted.',
                        'credential_id' => (int) $credential->id,
                    ], 422);
                }
            }

            foreach ($credentials as $credential) {
                DB::table('clinician_credentials')->where('id', $credential->id)->update([
                    'state' => 'submitted',
                    'updated_at' => now(),
                ]);
                DB::table('credential_revisions')
                    ->where('credential_id', $credential->id)
                    ->where('revision', $credential->current_revision)
                    ->update(['submitted_at' => now()]);
            }

            DB::table('clinician_profiles')->where('user_id', $userId)->update([
                'verification_status' => 'pending',
                'updated_at' => now(),
            ]);
            $this->deactivateClinicianRole($userId, now());

            return ['submitted' => true];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $this->recordAudit($userId, 'clinician.application.submitted', 'clinician_profile', $userId);

        app(NotificationService::class)->notifyAdmins(
            'clinician.application_submitted', 'clinician:'.$userId.':application-submitted:'.now()->timestamp,
            ['clinician_id' => $userId],
        );

        return response()->json(['data' => $this->applicationData($userId)]);
    }

    /** List clinician applications for an administrator. */
    public function adminApplications(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['unverified', 'pending', 'verified', 'rejected'])],
        ]);

        $applications = DB::table('clinician_profiles')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->where('clinician_profiles.verification_status', $filters['status'] ?? 'pending')
            ->select(
                'clinician_profiles.user_id',
                'clinician_profiles.public_name',
                'clinician_profiles.professional_title',
                'clinician_profiles.verification_status',
                'clinician_profiles.created_at',
                'users.name',
                'users.email',
            )
            ->orderBy('clinician_profiles.created_at')
            ->orderBy('clinician_profiles.user_id')
            ->paginate(20);

        return response()->json($applications);
    }

    /** Show a clinician application with its credential and review history. */
    public function showAdminApplication(Request $request, int $clinician): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $application = $this->applicationData($clinician);
        if ($application === null) {
            return response()->json(['message' => 'Clinician application not found.'], 404);
        }

        return response()->json(['data' => $application]);
    }

    /** Let an administrator approve or reject a submitted credential. */
    public function reviewCredential(Request $request, int $credential): JsonResponse
    {
        $reviewerId = (int) $request->user()->id;
        if (! $this->isAdmin($reviewerId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:2000'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $result = DB::transaction(function () use ($credential, $reviewerId, $validated): array|JsonResponse {
            $credentialRecord = DB::table('clinician_credentials')
                ->where('id', $credential)
                ->lockForUpdate()
                ->first();
            if (! $credentialRecord) {
                return response()->json(['message' => 'Credential not found.'], 404);
            }

            $profile = DB::table('clinician_profiles')
                ->where('user_id', $credentialRecord->clinician_id)
                ->lockForUpdate()
                ->first();
            if (! $profile || $profile->verification_status !== 'pending' || $credentialRecord->state !== 'submitted') {
                return response()->json(['message' => 'Only submitted credentials in a pending application can be reviewed.'], 409);
            }

            $revisionHasDocument = DB::table('credential_revisions')
                ->join('uploads', 'uploads.id', '=', 'credential_revisions.upload_id')
                ->where('credential_revisions.credential_id', $credential)
                ->where('credential_revisions.revision', $credentialRecord->current_revision)
                ->where('uploads.upload_status', 'stored')
                ->exists();
            if (! $revisionHasDocument) {
                return response()->json(['message' => 'The current credential document is missing.'], 409);
            }

            $validUntil = $validated['valid_until'] ?? $credentialRecord->expires_at;
            if ($validUntil !== null && $credentialRecord->expires_at !== null
                && $validUntil > $credentialRecord->expires_at) {
                return response()->json(['message' => 'The review validity cannot extend past the credential expiry date.'], 422);
            }

            $now = now();
            DB::table('credential_review_decisions')->insert([
                'credential_id' => $credential,
                'reviewer_id' => $reviewerId,
                'decision' => $validated['decision'],
                'reason' => $validated['reason'] ?? null,
                'reviewed_at' => $now,
                'valid_until' => $validated['decision'] === 'approved' ? $validUntil : null,
                'created_at' => $now,
            ]);
            DB::table('clinician_credentials')->where('id', $credential)->update([
                'state' => $validated['decision'],
                'updated_at' => $now,
            ]);

            $credentialStates = DB::table('clinician_credentials')
                ->where('clinician_id', $credentialRecord->clinician_id)
                ->pluck('state');
            $nextStatus = $credentialStates->contains('submitted') || $credentialStates->contains('draft')
                ? 'pending'
                : ($credentialStates->contains('rejected') ? 'rejected' : 'verified');

            DB::table('clinician_profiles')->where('user_id', $credentialRecord->clinician_id)->update([
                'verification_status' => $nextStatus,
                'updated_at' => $now,
            ]);

            if ($nextStatus === 'verified') {
                $this->activateClinicianRole((int) $credentialRecord->clinician_id, $reviewerId, $now);
            } else {
                $this->deactivateClinicianRole((int) $credentialRecord->clinician_id, $now);
            }

            return ['clinician_id' => (int) $credentialRecord->clinician_id, 'status' => $nextStatus];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $this->recordAudit($reviewerId, 'clinician.credential.'.$validated['decision'], 'clinician_credential', $credential);

        app(NotificationService::class)->notify(
            'clinician.credential_reviewed', [$result['clinician_id']],
            'clinician:'.$result['clinician_id'].':credential:'.$credential.':'.$validated['decision'],
            ['credential_id' => $credential, 'decision' => $validated['decision']],
        );

        return response()->json([
            'data' => [
                'credential_id' => $credential,
                'application' => $this->applicationData($result['clinician_id']),
            ],
        ]);
    }

    /** Download a revision only for its clinician or an administrator. */
    public function downloadRevision(Request $request, int $credential, int $revision): StreamedResponse|JsonResponse
    {
        $userId = (int) $request->user()->id;
        $record = DB::table('credential_revisions')
            ->join('clinician_credentials', 'clinician_credentials.id', '=', 'credential_revisions.credential_id')
            ->join('uploads', 'uploads.id', '=', 'credential_revisions.upload_id')
            ->where('credential_revisions.credential_id', $credential)
            ->where('credential_revisions.revision', $revision)
            ->select('clinician_credentials.clinician_id', 'uploads.disk', 'uploads.path', 'uploads.original_name')
            ->first();

        if (! $record) {
            return response()->json(['message' => 'Credential document not found.'], 404);
        }

        if ((int) $record->clinician_id !== $userId && ! $this->isAdmin($userId)) {
            return response()->json(['message' => 'Credential document not found.'], 404);
        }

        if (! Storage::disk($record->disk)->exists($record->path)) {
            return response()->json(['message' => 'Credential document file is missing.'], 404);
        }

        return Storage::disk($record->disk)->download(
            $record->path,
            $record->original_name,
            ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function applicationData(int $userId): ?array
    {
        $profile = DB::table('clinician_profiles')
            ->join('users', 'users.id', '=', 'clinician_profiles.user_id')
            ->leftJoin('regions', 'regions.id', '=', 'clinician_profiles.region_id')
            ->where('clinician_profiles.user_id', $userId)
            ->select(
                'clinician_profiles.*',
                'users.name as account_name',
                'users.email',
                'regions.id as linked_region_id',
                'regions.code as region_code',
                'regions.name as region_name',
            )
            ->first();

        if (! $profile) {
            return null;
        }

        $specialties = DB::table('clinician_specialties')
            ->join('specialties', 'specialties.id', '=', 'clinician_specialties.specialty_id')
            ->where('clinician_specialties.clinician_id', $userId)
            ->orderBy('specialties.name')
            ->get(['specialties.id', 'specialties.code', 'specialties.name']);
        $languages = DB::table('clinician_languages')
            ->join('languages', 'languages.id', '=', 'clinician_languages.language_id')
            ->where('clinician_languages.clinician_id', $userId)
            ->orderBy('languages.name')
            ->get(['languages.id', 'languages.code', 'languages.name']);
        $credentials = DB::table('clinician_credentials')
            ->where('clinician_id', $userId)
            ->orderBy('id')
            ->get()
            ->map(function (object $credential): array {
                $revisions = DB::table('credential_revisions')
                    ->leftJoin('uploads', 'uploads.id', '=', 'credential_revisions.upload_id')
                    ->where('credential_revisions.credential_id', $credential->id)
                    ->orderByDesc('credential_revisions.revision')
                    ->get([
                        'credential_revisions.revision',
                        'credential_revisions.checksum',
                        'credential_revisions.submitted_at',
                        'credential_revisions.created_at',
                        'uploads.id as upload_id',
                        'uploads.original_name',
                        'uploads.mime_type',
                        'uploads.size_bytes',
                        'uploads.scan_status',
                        'uploads.upload_status',
                    ]);
                $decisions = DB::table('credential_review_decisions')
                    ->where('credential_id', $credential->id)
                    ->orderByDesc('reviewed_at')
                    ->get(['decision', 'reason', 'reviewed_at', 'valid_until']);

                return [
                    'id' => (int) $credential->id,
                    'issuer' => $credential->issuer,
                    'registration_number' => $credential->registration_number,
                    'document_type' => $credential->document_type,
                    'issued_at' => $credential->issued_at,
                    'expires_at' => $credential->expires_at,
                    'current_revision' => (int) $credential->current_revision,
                    'state' => $credential->state,
                    'revisions' => $revisions,
                    'review_decisions' => $decisions,
                ];
            });

        return [
            'clinician_id' => (int) $profile->user_id,
            'account' => ['name' => $profile->account_name, 'email' => $profile->email],
            'public_name' => $profile->public_name,
            'professional_title' => $profile->professional_title,
            'biography' => $profile->biography,
            'region' => $profile->linked_region_id === null ? null : [
                'id' => (int) $profile->linked_region_id,
                'code' => $profile->region_code,
                'name' => $profile->region_name,
            ],
            'verification_status' => $profile->verification_status,
            'specialties' => $specialties,
            'languages' => $languages,
            'credentials' => $credentials,
            'created_at' => $profile->created_at,
            'updated_at' => $profile->updated_at,
        ];
    }

    private function createUploadRecord(UploadedFile $document, string $path, int $ownerId, Carbon $now): int
    {
        return (int) DB::table('uploads')->insertGetId([
            'owner_id' => $ownerId,
            'purpose' => 'clinician_credential',
            'disk' => 'local',
            'path' => $path,
            'original_name' => mb_substr($document->getClientOriginalName(), 0, 255),
            'mime_type' => $document->getMimeType() ?: 'application/octet-stream',
            'size_bytes' => $document->getSize(),
            'sha256' => hash_file('sha256', $document->getRealPath()),
            'scan_status' => 'pending',
            'upload_status' => 'stored',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param list<int> $ids */
    private function syncIds(string $table, string $idColumn, int $clinicianId, array $ids): void
    {
        DB::table($table)->where('clinician_id', $clinicianId)->delete();
        foreach ($ids as $id) {
            DB::table($table)->insert(['clinician_id' => $clinicianId, $idColumn => $id]);
        }
    }

    /** @param list<int> $ids */
    private function allValuesAreActive(string $table, array $ids): bool
    {
        if ($ids === []) {
            return true;
        }

        return DB::table($table)->whereIn('id', $ids)->where('is_active', true)->count() === count($ids);
    }

    private function activateClinicianRole(int $clinicianId, int $reviewerId, Carbon $now): void
    {
        $assignment = DB::table('role_assignments')
            ->where('user_id', $clinicianId)
            ->where('role_id', 4)
            ->whereNull('scope_type')
            ->whereNull('scope_id')
            ->orderByDesc('id')
            ->first();

        if ($assignment) {
            DB::table('role_assignments')->where('id', $assignment->id)->update([
                'assigned_by' => $reviewerId,
                'starts_at' => null,
                'ends_at' => null,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('role_assignments')->insert([
            'user_id' => $clinicianId,
            'role_id' => 4,
            'scope_type' => null,
            'scope_id' => null,
            'assigned_by' => $reviewerId,
            'starts_at' => null,
            'ends_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function deactivateClinicianRole(int $clinicianId, Carbon $now): void
    {
        DB::table('role_assignments')
            ->where('user_id', $clinicianId)
            ->where('role_id', 4)
            ->where(function ($query) use ($now): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->update(['ends_at' => $now, 'updated_at' => $now]);
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', 2)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }

    private function recordAudit(int $actorId, string $action, string $resource, int $id): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId,
            'action' => $action,
            'resource_type' => $resource,
            'resource_id' => (string) $id,
            'created_at' => now(),
        ]);
    }
}
