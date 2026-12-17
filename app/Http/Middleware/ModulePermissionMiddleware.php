<?php

namespace App\Http\Middleware;

use App\Services\ModulePermissionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ModulePermissionMiddleware
{
    public function __construct(private readonly ModulePermissionService $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $path = preg_replace('~^api/v\d+/~', '', $request->path()) ?? $request->path();
        if (in_array($path, ['me', 'me/permissions', 'me/locale', 'logout'], true)) {
            return $next($request);
        }

        $userId = (int) $request->user()->id;
        // Keep access administration reachable to admin roles so they can
        // correct a permission change that removed their own menu access.
        if ($this->permissions->isAdministrator($userId) && $this->isPermissionAdministrationPath($path)) {
            $request->attributes->set('module_permission_authorized', true);

            return $next($request);
        }

        $required = $this->permissions->permissionForAdminPath($path, $request->method());
        if ($required['module'] === null || ! $this->permissions->allows($userId, $required['module'], $required['action'])) {
            return response()->json([
                'message' => 'You do not have permission to perform this action.',
                'module' => $required['module'],
                'action' => $required['action'],
            ], 403);
        }

        $request->attributes->set('module_permission_authorized', true);
        $request->attributes->set('module_permission_module', $required['module']);
        $request->attributes->set('module_permission_action', $required['action']);

        return $next($request);
    }

    private function isPermissionAdministrationPath(string $path): bool
    {
        return in_array($path, ['admin/roles', 'admin/modules', 'admin/permissions'], true)
            || preg_match('~^admin/(roles/[^/]+/(?:module-)?permissions|modules/[^/]+)$~', $path) === 1;
    }
}
