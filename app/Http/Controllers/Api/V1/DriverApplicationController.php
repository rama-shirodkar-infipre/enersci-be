<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DriverApplicationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'], 'state' => ['sometimes', 'string', 'max:40'], 'stage' => ['sometimes', 'string', 'max:40'],
            'region_id' => ['sometimes', 'integer'], 'sponsor_agent_id' => ['sometimes', 'integer'],
            'needs_attention' => ['sometimes', 'boolean'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->baseQuery();
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('users.name', 'like', $term)->orWhere('users.email', 'like', $term)
                ->orWhere('users.phone', 'like', $term)->orWhere('field_applications.id', 'like', $term)
                ->orWhere('sponsors.name', 'like', $term)->orWhere('regions.name', 'like', $term)
                ->orWhereExists(fn ($docs) => $docs->selectRaw('1')->from('field_application_documents as fad')
                    ->join('field_document_types as fdt', 'fdt.id', '=', 'fad.document_type_id')
                    ->whereColumn('fad.application_id', 'field_applications.id')
                    ->where(fn ($terms) => $terms->where('fdt.name', 'like', $term)->orWhere('fdt.code', 'like', $term))));
        }
        $stage = $filters['stage'] ?? $filters['state'] ?? null;
        $query->when($stage !== null, fn ($q) => $q->where('field_applications.state', $stage))
            ->when(isset($filters['region_id']), fn ($q) => $q->where('field_applications.region_id', $filters['region_id']))
            ->when(isset($filters['sponsor_agent_id']), fn ($q) => $q->where('field_applications.sponsor_agent_id', $filters['sponsor_agent_id']))
            ->when(($filters['needs_attention'] ?? false), fn ($q) => $q->whereIn('field_applications.state', ['needs_information', 'rejected']));
        $page = $query->orderByDesc('field_applications.created_at')->paginate($filters['per_page'] ?? 20);
        $page->getCollection()->transform(fn ($row) => $this->applicationData((int) $row->id));

        return response()->json($page);
    }

    public function agents(Request $request): JsonResponse
    {
        $this->assertAdmin($request);

        return response()->json(['data' => DB::table('agent_profiles')->join('users', 'users.id', '=', 'agent_profiles.user_id')
            ->where('agent_profiles.status', 'active')->where('users.status', 'active')
            ->orderBy('users.name')->get(['users.id', 'users.name', 'users.phone', 'agent_profiles.sponsor_code'])]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->assertAdmin($request);
        $rows = $this->baseQuery()->orderByDesc('field_applications.created_at')->get();

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Application ID', 'Name', 'Email', 'Mobile', 'Region', 'Operating area', 'Sponsoring agent', 'Stage', 'Submitted at', 'Created at']);
            foreach ($rows as $item) {
                $data = $this->applicationData((int) $item->id);
                fputcsv($output, [$data['id'], $data['name'], $data['email'], $data['phone'], $data['region_name'], $data['operating_area'], $data['sponsor_name'], $data['state'], $data['submitted_at'], $data['created_at'] ?? null]);
            }
            fclose($output);
        }, 'driver-applications.csv', ['Content-Type' => 'text/csv']);
    }

    public function show(Request $request, int $application): JsonResponse
    {
        $this->assertAdmin($request);

        return response()->json(['data' => $this->applicationData($application)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'], 'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:25'], 'password' => ['required', 'string', 'min:8', 'confirmed'],
            'region_id' => ['required', 'integer', 'exists:regions,id'], 'sponsor_agent_id' => ['required', 'integer', 'exists:agent_profiles,user_id'],
            'operating_area' => ['nullable', 'string', 'max:180'], 'address' => ['required', 'string', 'max:2000'],
            'declaration_accepted' => ['sometimes', 'boolean'], 'submit' => ['sometimes', 'boolean'],
            'documents' => ['sometimes', 'array'], 'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:10240'],
        ]);
        abort_unless(DB::table('regions')->where('id', $v['region_id'])->where('is_active', true)->exists(), 422, 'Choose an active region.');
        abort_unless(DB::table('agent_profiles')->where('user_id', $v['sponsor_agent_id'])->where('status', 'active')->exists(), 422, 'Choose an active sponsoring agent.');
        $submit = (bool) ($v['submit'] ?? false);
        if ($submit && empty($v['declaration_accepted'])) {
            return response()->json(['message' => 'Accept the declaration before submitting.'], 422);
        }
        $files = $request->file('documents', []);
        if ($submit && ! $this->filesComplete($files)) {
            return response()->json(['message' => 'All six required driver documents must be uploaded before submission.'], 422);
        }
        $paths = [];
        try {
            $id = DB::transaction(function () use ($v, $files, $submit, $request, &$paths): int {
                $now = now();
                $userId = DB::table('users')->insertGetId(['name' => $v['name'], 'email' => $v['email'], 'phone' => $v['phone'],
                    'password' => Hash::make($v['password']), 'status' => 'pending', 'mfa_required' => false, 'created_at' => $now, 'updated_at' => $now]);
                $roleId = (int) DB::table('roles')->where('code', 'driver')->value('id');
                abort_if(! $roleId, 500, 'Driver role is not configured. Run the driver application migration.');
                DB::table('role_assignments')->insert(['user_id' => $userId, 'role_id' => $roleId, 'assigned_by' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now]);
                DB::table('driver_profiles')->insert(['user_id' => $userId, 'sponsor_agent_id' => $v['sponsor_agent_id'], 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
                $appId = DB::table('field_applications')->insertGetId(['user_id' => $userId, 'application_type' => 'driver',
                    'sponsor_agent_id' => $v['sponsor_agent_id'], 'region_id' => $v['region_id'], 'operating_area' => $v['operating_area'] ?? null,
                    'address' => $v['address'], 'declaration_accepted_at' => ! empty($v['declaration_accepted']) ? $now : null,
                    'state' => $submit ? 'agent_review' : 'draft', 'submitted_at' => $submit ? $now : null, 'created_at' => $now, 'updated_at' => $now]);
                foreach ($files as $code => $file) {
                    $this->saveDocument($appId, $userId, (string) $code, $file, $paths);
                }
                if ($submit) {
                    DB::table('field_application_decisions')->insert(['application_id' => $appId, 'stage' => 'application', 'decision' => 'submitted', 'reviewer_id' => $request->user()->id, 'decided_at' => $now, 'created_at' => $now]);
                }
                $this->audit((int) $request->user()->id, 'driver.application.created', $appId, $request);

                return $appId;
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        return response()->json(['data' => $this->applicationData($id)], 201);
    }

    public function update(Request $request, int $application): JsonResponse
    {
        $this->assertAdmin($request);
        $v = $request->validate(['region_id' => ['sometimes', 'integer', 'exists:regions,id'], 'sponsor_agent_id' => ['sometimes', 'integer', 'exists:agent_profiles,user_id'],
            'operating_area' => ['sometimes', 'nullable', 'string', 'max:180'], 'address' => ['sometimes', 'string', 'max:2000']]);
        $app = $this->driverApp($application);
        abort_unless(in_array($app->state, ['draft', 'needs_information'], true), 409, 'Only draft or returned applications can be edited.');
        if (isset($v['sponsor_agent_id'])) {
            abort_unless(DB::table('agent_profiles')->where('user_id', $v['sponsor_agent_id'])->where('status', 'active')->exists(), 422, 'Choose an active sponsoring agent.');
        }
        DB::table('field_applications')->where('id', $application)->update($v + ['updated_at' => now()]);
        if (isset($v['sponsor_agent_id'])) {
            DB::table('driver_profiles')->where('user_id', $app->user_id)->update(['sponsor_agent_id' => $v['sponsor_agent_id'], 'updated_at' => now()]);
        }

        return response()->json(['data' => $this->applicationData($application)]);
    }

    public function uploadDocuments(Request $request, int $application): JsonResponse
    {
        $this->assertAdmin($request);
        $v = $request->validate(['documents' => ['required', 'array', 'min:1'], 'documents.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'extensions:pdf,jpg,jpeg,png', 'max:10240']]);
        $app = $this->driverApp($application);
        abort_unless(in_array($app->state, ['draft', 'needs_information'], true), 409, 'Documents cannot be changed at this stage.');
        $paths = [];
        try {
            DB::transaction(function () use ($v, $app, &$paths): void {
                foreach ($v['documents'] as $code => $file) {
                    $this->saveDocument((int) $app->id, (int) $app->user_id, (string) $code, $file, $paths);
                }
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            } throw $e;
        }

        return response()->json(['data' => $this->applicationData($application)]);
    }

    public function submit(Request $request, int $application): JsonResponse
    {
        $this->assertAdmin($request);
        $request->validate(['declaration_accepted' => ['required', 'accepted']]);
        $app = $this->driverApp($application);
        abort_unless(in_array($app->state, ['draft', 'needs_information'], true), 409, 'Application cannot be submitted at this stage.');
        abort_unless($this->documentsComplete($application), 422, 'All six required driver documents must be uploaded.');
        $lastDecision = DB::table('field_application_decisions')->where('application_id', $application)->orderByDesc('id')->first();
        $nextStage = $lastDecision && $lastDecision->stage === 'final' ? 'final_review' : 'agent_review';
        DB::table('field_applications')->where('id', $application)->update(['state' => $nextStage, 'declaration_accepted_at' => now(), 'submitted_at' => now(), 'updated_at' => now()]);
        DB::table('field_application_decisions')->insert(['application_id' => $application, 'stage' => 'application', 'decision' => 'submitted', 'reviewer_id' => $request->user()->id, 'decided_at' => now(), 'created_at' => now()]);
        $this->audit((int) $request->user()->id, 'driver.application.submitted', $application, $request);

        return response()->json(['data' => $this->applicationData($application)]);
    }

    public function decide(Request $request, int $application): JsonResponse
    {
        $this->assertAdmin($request);
        $v = $request->validate(['decision' => ['required', Rule::in(['approve', 'request_information', 'reject'])], 'note' => ['nullable', 'string', 'max:2000']]);
        $app = $this->driverApp($application);
        abort_unless(in_array($app->state, ['agent_review', 'final_review'], true), 409, 'Application is not awaiting review.');
        if ($v['decision'] === 'approve' && $app->state === 'agent_review') {
            DB::table('field_applications')->where('id', $application)->update(['state' => 'final_review', 'updated_at' => now()]);
            DB::table('driver_profiles')->where('user_id', $app->user_id)->update(['status' => 'agent_approved', 'updated_at' => now()]);
            $stage = 'agent';
        } elseif ($v['decision'] === 'approve') {
            abort_unless($this->documentsComplete($application), 422, 'All required documents must be available before approval.');
            DB::table('field_applications')->where('id', $application)->update(['state' => 'approved', 'final_decided_at' => now(), 'updated_at' => now()]);
            DB::table('driver_profiles')->where('user_id', $app->user_id)->update(['status' => 'active', 'updated_at' => now()]);
            DB::table('users')->where('id', $app->user_id)->update(['status' => 'active', 'updated_at' => now()]);
            DB::table('field_application_documents')->where('application_id', $application)->update(['state' => 'verified']);
            $stage = 'final';
        } else {
            DB::table('field_applications')->where('id', $application)->update(['state' => $v['decision'] === 'reject' ? 'rejected' : 'needs_information', 'updated_at' => now()]);
            $stage = $app->state === 'agent_review' ? 'agent' : 'final';
        }
        DB::table('field_application_decisions')->insert(['application_id' => $application, 'stage' => $stage, 'decision' => $v['decision'], 'note' => $v['note'] ?? null, 'reviewer_id' => $request->user()->id, 'decided_at' => now(), 'created_at' => now()]);
        $this->audit((int) $request->user()->id, 'driver.application.'.$v['decision'], $application, $request);

        return response()->json(['data' => $this->applicationData($application)]);
    }

    public function downloadDocument(Request $request, int $application, int $document): StreamedResponse
    {
        $this->assertAdmin($request);
        $row = DB::table('field_application_documents')->join('uploads', 'uploads.id', '=', 'field_application_documents.upload_id')
            ->where('field_application_documents.application_id', $application)->where('field_application_documents.id', $document)->first();
        abort_unless($row, 404);
        abort_unless(Storage::disk($row->disk)->exists($row->path), 404);

        return Storage::disk($row->disk)->download($row->path, $row->original_name);
    }

    private function baseQuery()
    {
        return DB::table('field_applications')->join('users', 'users.id', '=', 'field_applications.user_id')
            ->leftJoin('users as sponsors', 'sponsors.id', '=', 'field_applications.sponsor_agent_id')
            ->leftJoin('regions', 'regions.id', '=', 'field_applications.region_id')->where('field_applications.application_type', 'driver')
            ->select('field_applications.id')->distinct();
    }

    private function driverApp(int $id): object
    {
        $app = DB::table('field_applications')->where('id', $id)->where('application_type', 'driver')->first();
        abort_unless($app, 404);

        return $app;
    }

    private function applicationData(int $id): array
    {
        $row = DB::table('field_applications')->join('users', 'users.id', '=', 'field_applications.user_id')
            ->leftJoin('users as sponsors', 'sponsors.id', '=', 'field_applications.sponsor_agent_id')->leftJoin('regions', 'regions.id', '=', 'field_applications.region_id')
            ->where('field_applications.id', $id)->where('field_applications.application_type', 'driver')
            ->first(['field_applications.*', 'users.name', 'users.email', 'users.phone', 'users.status as account_status', 'regions.name as region_name', 'sponsors.name as sponsor_name']);
        abort_unless($row, 404);
        $documents = DB::table('field_application_documents')->join('field_document_types', 'field_document_types.id', '=', 'field_application_documents.document_type_id')
            ->join('uploads', 'uploads.id', '=', 'field_application_documents.upload_id')->where('field_application_documents.application_id', $id)
            ->orderBy('field_application_documents.document_type_id')->orderByDesc('field_application_documents.revision')
            ->get(['field_application_documents.id', 'field_application_documents.revision', 'field_application_documents.state', 'field_document_types.code', 'field_document_types.name', 'uploads.original_name', 'uploads.mime_type', 'uploads.size_bytes'])
            ->unique('code')->values()->map(fn ($d) => [...(array) $d, 'download_url' => url('/api/v1/admin/driver-applications/'.$id.'/documents/'.$d->id)])->all();

        return ['id' => $row->id, 'user_id' => $row->user_id, 'name' => $row->name, 'email' => $row->email, 'phone' => $row->phone,
            'account_status' => $row->account_status, 'application_type' => 'driver', 'state' => $row->state, 'region_id' => $row->region_id,
            'region_name' => $row->region_name, 'operating_area' => $row->operating_area, 'address' => $row->address,
            'sponsor_agent_id' => $row->sponsor_agent_id, 'sponsor_name' => $row->sponsor_name, 'submitted_at' => $row->submitted_at,
            'created_at' => $row->created_at, 'final_decided_at' => $row->final_decided_at, 'documents' => $documents,
            'decisions' => DB::table('field_application_decisions')->where('application_id', $id)->orderBy('id')->get(),
            'timeline' => DB::table('audit_events')->where('resource_type', 'field_application')->where('resource_id', (string) $id)
                ->orderBy('created_at')->get(['action', 'actor_id', 'details', 'created_at'])];
    }

    private function filesComplete(array $files): bool
    {
        $required = DB::table('field_document_types')->where('application_type', 'driver')->where('required', true)->where('is_active', true)->pluck('code')->all();

        return $required !== [] && count(array_intersect($required, array_keys($files))) === count($required);
    }

    private function documentsComplete(int $id): bool
    {
        $required = DB::table('field_document_types')->where('application_type', 'driver')->where('required', true)->where('is_active', true)->pluck('id');
        $present = DB::table('field_application_documents')->where('application_id', $id)->whereIn('document_type_id', $required)->select('document_type_id')->distinct()->count();

        return $required->isNotEmpty() && $present === $required->count();
    }

    private function saveDocument(int $applicationId, int $userId, string $code, $file, array &$paths): void
    {
        $type = DB::table('field_document_types')->where('application_type', 'driver')->where('code', $code)->where('is_active', true)->first();
        abort_unless($type, 422, 'Unknown driver document type: '.$code);
        $now = now();
        $path = $file->store('driver-applications/'.$applicationId, 'local');
        abort_unless($path, 500, 'Document could not be stored.');
        $paths[] = $path;
        $uploadId = DB::table('uploads')->insertGetId(['owner_id' => $userId, 'purpose' => 'driver_application', 'disk' => 'local', 'path' => $path,
            'original_name' => $file->getClientOriginalName(), 'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(),
            'sha256' => hash_file('sha256', $file->getRealPath()), 'scan_status' => 'pending', 'upload_status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        $revision = (int) DB::table('field_application_documents')->where('application_id', $applicationId)->where('document_type_id', $type->id)->max('revision') + 1;
        DB::table('field_application_documents')->insert(['application_id' => $applicationId, 'document_type_id' => $type->id, 'upload_id' => $uploadId, 'revision' => $revision, 'state' => 'submitted', 'created_at' => $now]);
    }

    private function audit(int $actor, string $action, int $id, Request $request): void
    {
        DB::table('audit_events')->insert(['actor_id' => $actor, 'action' => $action, 'resource_type' => 'field_application', 'resource_id' => (string) $id,
            'ip_address' => $request->ip(), 'trace_id' => $request->header('X-Trace-Id'), 'created_at' => now()]);
    }

    private function assertAdmin(Request $request): void
    {
        if ($request->attributes->get('module_permission_authorized')) {
            return;
        }

        $adminRoleId = (int) DB::table('roles')->where('code', 'admin')->value('id');
        abort_unless($adminRoleId && DB::table('role_assignments')->where('user_id', $request->user()->id)->where('role_id', $adminRoleId)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists(), 403, 'Admin access is required.');
    }
}
