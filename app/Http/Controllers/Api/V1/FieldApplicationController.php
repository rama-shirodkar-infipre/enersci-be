<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FieldApplicationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->assertAdmin($request);
        $filters = $request->validate([
            'application_type' => ['sometimes', 'in:agent,driver'], 'stage' => ['sometimes', 'string', 'max:40'],
            'search' => ['sometimes', 'string', 'max:120'], 'needs_attention' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->baseQuery();
        $query->when(isset($filters['application_type']), fn ($q) => $q->where('field_applications.application_type', $filters['application_type']))
            ->when(isset($filters['stage']), fn ($q) => $q->where('field_applications.state', $filters['stage']))
            ->when(($filters['needs_attention'] ?? false), fn ($q) => $q->whereIn('field_applications.state', ['needs_information', 'rejected']));
        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $reference = preg_match('/^(AGT|DRV)-0*(\d+)$/i', trim($filters['search']), $matches) ? ['type' => strtolower($matches[1] === 'AGT' ? 'agent' : 'driver'), 'user_id' => (int) $matches[2]] : null;
            $query->where(fn ($q) => $q->where('users.name', 'like', $term)->orWhere('users.email', 'like', $term)
                ->orWhere('users.phone', 'like', $term)->orWhere('field_applications.id', 'like', $term)
                ->when($reference !== null, fn ($q) => $q->orWhere(fn ($ref) => $ref->where('field_applications.application_type', $reference['type'])->where('field_applications.user_id', $reference['user_id'])))
                ->orWhere('sponsors.name', 'like', $term)->orWhere('regions.name', 'like', $term)
                ->orWhereExists(fn ($docs) => $docs->selectRaw('1')->from('field_application_documents as fad')
                    ->join('field_document_types as fdt', 'fdt.id', '=', 'fad.document_type_id')
                    ->whereColumn('fad.application_id', 'field_applications.id')
                    ->where(fn ($terms) => $terms->where('fdt.name', 'like', $term)->orWhere('fdt.code', 'like', $term))));
        }
        $page = $query->orderByDesc('field_applications.updated_at')->paginate($filters['per_page'] ?? 20);
        $page->getCollection()->transform(fn ($row) => $this->listItem((int) $row->id));

        return response()->json($page);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->assertAdmin($request);
        $rows = $this->baseQuery()->orderByDesc('field_applications.updated_at')->get();

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Application ID', 'Applicant', 'Type', 'Region', 'Sponsor / Agent', 'Documents', 'Agent approval', 'ENERSCI approval', 'Updated at']);
            foreach ($rows as $row) {
                $item = $this->listItem((int) $row->id);
                fputcsv($output, [$item['reference'], $item['name'], $item['application_type'], $item['region_name'], $item['sponsor_name'], $item['documents_uploaded'].' / '.$item['documents_required'], $item['agent_approval'], $item['state'], $item['updated_at']]);
            }
            fclose($output);
        }, 'field-applications.csv', ['Content-Type' => 'text/csv']);
    }

    private function baseQuery()
    {
        return DB::table('field_applications')->join('users', 'users.id', '=', 'field_applications.user_id')
            ->leftJoin('regions', 'regions.id', '=', 'field_applications.region_id')
            ->leftJoin('users as sponsors', 'sponsors.id', '=', 'field_applications.sponsor_agent_id')
            ->select('field_applications.id');
    }

    private function listItem(int $id): array
    {
        $row = DB::table('field_applications')->join('users', 'users.id', '=', 'field_applications.user_id')
            ->leftJoin('regions', 'regions.id', '=', 'field_applications.region_id')
            ->leftJoin('users as sponsors', 'sponsors.id', '=', 'field_applications.sponsor_agent_id')
            ->where('field_applications.id', $id)->first([
                'field_applications.id', 'field_applications.user_id', 'field_applications.application_type', 'field_applications.state',
                'field_applications.sponsor_agent_id', 'field_applications.updated_at', 'users.name', 'users.email', 'users.phone',
                'regions.id as region_id', 'regions.name as region_name', 'sponsors.name as sponsor_name',
            ]);
        abort_unless($row, 404);
        $required = DB::table('field_document_types')->where('application_type', $row->application_type)->where('required', true)->where('is_active', true)->count();
        $uploaded = DB::table('field_application_documents')->join('field_document_types', 'field_document_types.id', '=', 'field_application_documents.document_type_id')
            ->where('field_application_documents.application_id', $id)->where('field_document_types.required', true)->select('field_document_types.id')->distinct()->count();
        $agentApproved = $row->application_type === 'agent' ? 'not_required' : (DB::table('field_application_decisions')->where('application_id', $id)->where('stage', 'agent')->where('decision', 'approve')->exists() ? 'approved' : 'pending');
        $prefix = $row->application_type === 'agent' ? 'AGT' : 'DRV';

        return [
            'id' => $row->id, 'reference' => $prefix.'-'.str_pad((string) $row->user_id, 6, '0', STR_PAD_LEFT),
            'application_type' => $row->application_type, 'user_id' => $row->user_id, 'name' => $row->name,
            'email' => $row->email, 'phone' => $row->phone, 'state' => $row->state,
            'region_id' => $row->region_id, 'region_name' => $row->region_name,
            'operating_area' => DB::table('field_applications')->where('id', $id)->value('operating_area'),
            'sponsor_agent_id' => $row->sponsor_agent_id, 'sponsor_name' => $row->sponsor_name ?? 'ENERSCI direct',
            'documents_uploaded' => $uploaded, 'documents_required' => $required,
            'agent_approval' => $agentApproved, 'final_approval' => $row->state === 'approved' ? 'approved' : 'pending',
            'updated_at' => $row->updated_at,
            'detail_url' => url('/api/v1/admin/'.($row->application_type === 'agent' ? 'agent' : 'driver').'-applications/'.$id),
        ];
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
