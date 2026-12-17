<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ModulePermissionService
{
    /** @return Collection<int, object> */
    public function modules(): Collection
    {
        return DB::table('modules')->where('is_active', true)->orderBy('sort_order')->orderBy('display_name')->get();
    }

    /** @return Collection<int, object> */
    public function moduleCatalog(): Collection
    {
        return DB::table('modules')->orderBy('sort_order')->orderBy('display_name')->get();
    }

    /** @return array<string, array{can_view: bool, can_add: bool, can_edit: bool, can_delete: bool}> */
    public function rolePermissions(int $roleId): array
    {
        $permissions = [];
        foreach ($this->modules() as $module) {
            $permissions[$module->key] = ['can_view' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false];
        }

        DB::table('role_module_permissions')->where('role_id', $roleId)->get()->each(function (object $permission) use (&$permissions): void {
            if (isset($permissions[$permission->module_key])) {
                $permissions[$permission->module_key] = [
                    'can_view' => (bool) $permission->can_view,
                    'can_add' => (bool) $permission->can_add,
                    'can_edit' => (bool) $permission->can_edit,
                    'can_delete' => (bool) $permission->can_delete,
                ];
            }
        });

        return $permissions;
    }

    /** @return array<string, array{can_view: bool, can_add: bool, can_edit: bool, can_delete: bool}> */
    public function userPermissions(int $userId): array
    {
        $permissions = [];
        foreach ($this->modules() as $module) {
            $permissions[$module->key] = ['can_view' => false, 'can_add' => false, 'can_edit' => false, 'can_delete' => false];
        }

        $rows = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->join('role_module_permissions', 'role_module_permissions.role_id', '=', 'roles.id')
            ->where('role_assignments.user_id', $userId)
            ->where('roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->get(['role_module_permissions.module_key', 'role_module_permissions.can_view', 'role_module_permissions.can_add', 'role_module_permissions.can_edit', 'role_module_permissions.can_delete']);

        foreach ($rows as $row) {
            if (! isset($permissions[$row->module_key])) {
                continue;
            }
            foreach (['can_view', 'can_add', 'can_edit', 'can_delete'] as $action) {
                $permissions[$row->module_key][$action] = $permissions[$row->module_key][$action] || (bool) $row->{$action};
            }
        }

        return $permissions;
    }

    public function allows(int $userId, string $moduleKey, string $action): bool
    {
        $flag = 'can_'.$action;

        return (bool) ($this->userPermissions($userId)[$moduleKey][$flag] ?? false);
    }

    public function isAdministrator(int $userId): bool
    {
        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->whereIn('roles.code', ['admin', 'super_admin'])
            ->where('roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->exists();
    }

    public function isSuperAdministrator(int $userId): bool
    {
        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->where('roles.code', 'super_admin')
            ->where('roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->exists();
    }

    /** @return array{module: ?string, action: string} */
    public function permissionForAdminPath(string $path, string $method): array
    {
        $segments = explode('/', trim($path, '/'));
        $root = $segments[0] ?? '';
        $resource = $root === 'admin' ? ($segments[1] ?? '') : ($root === 'me' ? ($segments[1] ?? '') : $root);
        $module = match ($resource) {
            'users', 'user-invitations', 'admins', 'coordinators' => 'users',
            'modules' => 'module-master',
            'roles', 'permissions' => 'access-control',
            'audit-events' => 'audit',
            'data-rights-requests' => 'privacy',
            'support-tickets' => 'support',
            'agents', 'drivers', 'field-applications', 'agent-applications', 'driver-applications' => 'fieldnetwork',
            'faqs' => 'content',
            'notification-templates', 'notification-deliveries', 'notification-event-settings', 'communications' => 'notifications',
            // The Cardiologists page and the Specialist Network page are
            // separate sidebar modules. Resolve each API family to the same
            // module key that controls its page so a menu grant also governs
            // every endpoint used by that page.
            'specialists', 'routing-rules' => 'specialists',
            'clinicians', 'cardiologists', 'clinician-applications', 'clinician-application', 'clinician-credentials', 'clinician-facility-affiliations' => 'cardiologists',
            'consultations' => 'consultations',
            'clinical-reports' => 'exports',
            'emergencies', 'referrals' => 'emergency',
            'devices', 'device-assignments' => 'devices',
            'ecg-recordings', 'ecg-monitoring' => 'ecg',
            'facilities', 'facility-contacts', 'facility-staff', 'facility', 'facility-affiliations' => 'facilities',
            'patients' => 'patients',
            'patient-profile', 'family-members', 'medical-items', 'medical-item-types', 'emergency-contacts' => 'patients',
            // Settings & audit is a parent workspace with several tabs. Keep
            // each tab's API resources under the same module permission so a
            // grant on Settings applies to Configuration, Integrations,
            // Policies, and Languages alike.
            'masters', 'settings', 'integrations', 'policies', 'translations', 'locales', 'platform-configuration', 'content-translations' => 'settings',
            'exports', 'export-requests' => 'exports',
            'dashboard' => 'dashboard',
            'earnings', 'settlements', 'settlement-requests', 'settlement-batches' => 'finance',
            'subscriptions', 'entitlements', 'subscription-plans' => 'subscriptions',
            'availability', 'slot-holds', 'requests', 'consultations' => 'consultations',
            'notifications' => 'notifications',
            'push-devices' => 'notifications',
            default => null,
        };

        if ($root === 'me' && $resource === 'support-tickets') {
            $module = 'support';
        } elseif ($root === 'me' && $resource === 'ecg-recordings') {
            $module = 'ecg';
        } elseif ($root === 'me' && in_array($resource, ['ecg-share-grants', 'shared-ecg-recordings'], true)) {
            $module = 'ecg';
        } elseif (in_array($root, ['consultations', 'specialists', 'facilities', 'facility', 'emergencies', 'emergency', 'referrals', 'masters', 'subscription-plans', 'policies', 'medical-item-types', 'clinician'], true)) {
            $module = match ($root) {
                'consultations', 'clinician' => 'consultations',
                'specialists' => 'specialists',
                'facilities', 'facility' => 'facilities',
                'emergencies', 'emergency', 'referrals' => 'emergency',
                'masters', 'policies' => 'settings',
                'subscription-plans' => 'subscriptions',
                'medical-item-types' => 'patients',
            };
            if ($root === 'clinician' && ($segments[1] ?? '') === 'emergencies') {
                $module = 'emergency';
            }
            if ($root === 'facility' && ($segments[1] ?? '') === 'referrals') {
                $module = 'emergency';
            }
        } elseif ($root === 'me' && $resource === 'consents') {
            $module = 'privacy';
        }

        // Let newly configured modules protect matching API resources without
        // requiring another hard-coded switch entry. Unknown resources still deny.
        if ($module === null && $resource !== '') {
            $module = DB::table('modules')
                ->where('is_active', true)
                ->where(fn ($query) => $query->where('key', $resource)->orWhere('page_key', $resource))
                ->value('key');
        }

        $action = match (strtoupper($method)) {
            'GET', 'HEAD' => 'view',
            'DELETE' => 'delete',
            'PATCH', 'PUT' => 'edit',
            'POST' => $this->isMutationAction($segments) ? 'edit' : 'add',
            default => 'view',
        };

        return ['module' => $module, 'action' => $action];
    }

    /** @param list<string> $segments */
    private function isMutationAction(array $segments): bool
    {
        return in_array(end($segments), [
            'approve', 'resend-invitation', 'responses', 'assign', 'release', 'verify', 'deactivate', 'review',
            'publish', 'test', 'transitions', 'complete', 'close', 'resolve', 'acknowledge', 'withdraw',
            'triage', 'share-ecg', 'capabilities', 'revoke', 'decide', 'verify-identity', 'end', 'read',
            'cancel', 'accept', 'decline', 'sign', 'submit', 'start', 'simulate-payment-success',
        ], true);
    }
}
