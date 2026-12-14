<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $timestamp = now();
        $modules = [
            [
                'key' => 'access-control',
                'display_name' => 'Access Control',
                'parent_key' => 'users',
                'sort_order' => 190,
                'page_key' => 'access-control',
                'nav_group' => 'SYSTEM',
                'icon_name' => 'settings',
                'is_active' => true,
                'is_navigation' => true,
            ],
            [
                'key' => 'module-master',
                'display_name' => 'Module Master',
                'parent_key' => 'users',
                'sort_order' => 200,
                'page_key' => 'module-master',
                'nav_group' => 'SYSTEM',
                'icon_name' => 'grid',
                'is_active' => true,
                'is_navigation' => true,
            ],
        ];

        foreach ($modules as $module) {
            DB::table('modules')->updateOrInsert(
                ['key' => $module['key']],
                [...$module, 'updated_at' => $timestamp, 'created_at' => $timestamp],
            );
        }

        $roleIds = DB::table('roles')->whereIn('id', [1, 2])->pluck('id');
        foreach ($roleIds as $roleId) {
            foreach ($modules as $module) {
                DB::table('role_module_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'module_key' => $module['key']],
                    [
                        'can_view' => true,
                        'can_add' => true,
                        'can_edit' => true,
                        'can_delete' => true,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ],
                );
            }
        }
    }

    public function down(): void
    {
        DB::table('role_module_permissions')->whereIn('module_key', ['access-control', 'module-master'])->delete();
        DB::table('modules')->whereIn('key', ['access-control', 'module-master'])->delete();
    }
};
