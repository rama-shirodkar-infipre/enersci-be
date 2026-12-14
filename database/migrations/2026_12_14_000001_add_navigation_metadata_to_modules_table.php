<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modules', function (Blueprint $table): void {
            $table->string('page_key', 80)->nullable()->after('parent_key');
            $table->string('nav_group', 60)->nullable()->after('page_key');
            $table->string('icon_name', 40)->nullable()->after('nav_group');
            $table->boolean('is_navigation')->default(false)->after('icon_name');
        });

        $navigation = [
            'dashboard' => ['dashboard', 'OVERVIEW', 'grid'],
            'patients' => ['patients', 'CARE NETWORK', 'users'],
            'ecg' => ['ecg', 'CARE NETWORK', 'activity'],
            'emergency' => ['emergency', 'CARE NETWORK', 'activity'],
            'consultations' => ['consultations', 'CARE NETWORK', 'video'],
            'specialists' => ['specialists', 'CARE NETWORK', 'stethoscope'],
            'facilities' => ['facilities', 'OPERATIONS', 'grid'],
            'devices' => ['infrastructure', 'OPERATIONS', 'device'],
            'support' => ['support', 'OPERATIONS', 'support'],
            'users' => ['users', 'SYSTEM', 'users'],
            'audit' => ['settings', 'SYSTEM', 'settings'],
            'settings' => ['coremaster', 'SYSTEM', 'file'],
            'notifications' => ['notifications', 'OPERATIONS', 'bell'],
            'exports' => ['reports', 'OPERATIONS', 'file'],
            'finance' => ['payments', 'OPERATIONS', 'wallet'],
        ];
        foreach ($navigation as $key => [$page, $group, $icon]) {
            DB::table('modules')->where('key', $key)->update(['page_key' => $page, 'nav_group' => $group, 'icon_name' => $icon, 'is_navigation' => true]);
        }

        $aliases = [
            ['key' => 'analytics', 'display_name' => 'Analytics', 'parent_key' => 'dashboard', 'sort_order' => 11, 'page_key' => 'analytics', 'nav_group' => 'OVERVIEW', 'icon_name' => 'chart', 'source' => 'dashboard'],
            ['key' => 'cardiologists', 'display_name' => 'Cardiologists', 'parent_key' => 'specialists', 'sort_order' => 61, 'page_key' => 'cardiologists', 'nav_group' => 'CARE NETWORK', 'icon_name' => 'stethoscope', 'source' => 'specialists'],
            ['key' => 'fieldnetwork', 'display_name' => 'Agents & drivers', 'parent_key' => 'specialists', 'sort_order' => 62, 'page_key' => 'fieldnetwork', 'nav_group' => 'OPERATIONS', 'icon_name' => 'users', 'source' => 'specialists'],
        ];
        foreach ($aliases as $module) {
            $source = $module['source'];
            unset($module['source']);
            DB::table('modules')->insert([...$module, 'is_active' => true, 'is_navigation' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::statement('INSERT INTO role_module_permissions (role_id, module_key, can_view, can_add, can_edit, can_delete, created_at, updated_at) SELECT role_id, ?, can_view, can_add, can_edit, can_delete, NOW(), NOW() FROM role_module_permissions WHERE module_key = ?', [$module['key'], $source]);
        }
    }

    public function down(): void
    {
        Schema::table('modules', function (Blueprint $table): void {
            $table->dropColumn(['page_key', 'nav_group', 'icon_name', 'is_navigation']);
        });
    }
};
