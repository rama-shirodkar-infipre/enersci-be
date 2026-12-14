<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ModulePermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminModulePermissionController extends Controller
{
    public function __construct(private readonly ModulePermissionService $permissions) {}

    public function modules(Request $request): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        return response()->json(['data' => $this->permissions->moduleCatalog()]);
    }

    public function createModule(Request $request): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $data = $request->validate([
            'key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', 'unique:modules,key'],
            'display_name' => ['required', 'string', 'max:120'],
            'parent_key' => ['nullable', 'string', 'max:80', 'exists:modules,key'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'page_key' => ['nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'nav_group' => ['nullable', 'string', 'max:60'],
            'icon_name' => ['nullable', 'string', 'max:40', Rule::in($this->sidebarIconKeys())],
            'is_navigation' => ['sometimes', 'boolean'],
        ]);
        $data += ['sort_order' => 0, 'is_active' => true, 'is_navigation' => false];
        $data['created_at'] = now();
        $data['updated_at'] = now();
        DB::table('modules')->insert($data);

        return response()->json(['message' => 'Module created.', 'data' => DB::table('modules')->where('key', $data['key'])->first()], 201);
    }

    public function updateModule(Request $request, string $module): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $record = DB::table('modules')->where('key', $module)->first();
        if (! $record) {
            return response()->json(['message' => 'Module not found.'], 404);
        }
        $data = $request->validate([
            'display_name' => ['sometimes', 'required', 'string', 'max:120'],
            'parent_key' => ['sometimes', 'nullable', 'string', 'max:80', Rule::exists('modules', 'key')->whereNot('key', $module)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'page_key' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'nav_group' => ['sometimes', 'nullable', 'string', 'max:60'],
            'icon_name' => ['sometimes', 'nullable', 'string', 'max:40', Rule::in($this->sidebarIconKeys())],
            'is_navigation' => ['sometimes', 'boolean'],
        ]);
        if ($data !== []) {
            $data['updated_at'] = now();
            DB::table('modules')->where('key', $module)->update($data);
        }

        return response()->json(['message' => 'Module updated.', 'data' => DB::table('modules')->where('key', $module)->first()]);
    }

    public function rolePermissions(Request $request, int $role): JsonResponse
    {
        if (! $this->isAdministrator((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $roleData = DB::table('roles')->where('id', $role)->where('is_active', true)->first(['id', 'code', 'name']);
        if (! $roleData) {
            return response()->json(['message' => 'Active role not found.'], 404);
        }

        $rolePermissions = $this->permissions->rolePermissions($role);

        return response()->json([
            'data' => [
                'role' => $roleData,
                'modules' => $this->permissions->modules()->map(fn (object $module): array => [
                    'key' => $module->key,
                    'display_name' => $module->display_name,
                    'parent_key' => $module->parent_key,
                    'permissions' => $rolePermissions[$module->key],
                ]),
            ],
        ]);
    }

    public function saveRolePermissions(Request $request, int $role): JsonResponse
    {
        $adminId = (int) $request->user()->id;
        if (! $this->isAdministrator($adminId)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        if (! DB::table('roles')->where('id', $role)->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Active role not found.'], 404);
        }

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*.module_key' => ['required', 'string', 'distinct', Rule::exists('modules', 'key')->where('is_active', true)],
            'permissions.*.can_view' => ['required', 'boolean'],
            'permissions.*.can_add' => ['required', 'boolean'],
            'permissions.*.can_edit' => ['required', 'boolean'],
            'permissions.*.can_delete' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($validated, $role, $adminId, $request): void {
            DB::table('role_module_permissions')->where('role_id', $role)->delete();
            $timestamp = now();
            foreach ($validated['permissions'] as $permission) {
                DB::table('role_module_permissions')->insert([
                    'role_id' => $role,
                    'module_key' => $permission['module_key'],
                    'can_view' => $permission['can_view'],
                    'can_add' => $permission['can_add'],
                    'can_edit' => $permission['can_edit'],
                    'can_delete' => $permission['can_delete'],
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
            DB::table('audit_events')->insert([
                'actor_id' => $adminId,
                'action' => 'admin.role_module_permissions_updated',
                'resource_type' => 'role',
                'resource_id' => (string) $role,
                'ip_address' => $request->ip(),
                'trace_id' => $request->header('X-Trace-Id'),
                'details' => json_encode(['permissions' => $validated['permissions']], JSON_THROW_ON_ERROR),
                'created_at' => $timestamp,
            ]);
        });

        return response()->json(['message' => 'Role module permissions saved.', 'data' => $this->permissions->rolePermissions($role)]);
    }

    public function currentUserPermissions(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $roles = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->where('roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->orderBy('roles.name')->get(['roles.id', 'roles.code', 'roles.name']);

        return response()->json(['data' => [
            'user_id' => $userId,
            'roles' => $roles,
            'permissions' => $this->permissions->userPermissions($userId),
            'modules' => $this->permissions->modules()->values(),
        ]]);
    }

    private function isAdministrator(int $userId): bool
    {
        return $this->permissions->isAdministrator($userId);
    }

    private function sidebarIconKeys(): array
    {
        return ['grid', 'chart', 'users', 'stethoscope', 'activity', 'video', 'wallet', 'file', 'bell', 'support', 'device', 'settings'];
    }
}
