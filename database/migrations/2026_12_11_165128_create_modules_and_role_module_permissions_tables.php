<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 80)->unique();
            $table->string('display_name', 120);
            $table->string('parent_key', 80)->nullable()->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('role_module_permissions', function (Blueprint $table): void {
            $table->unsignedInteger('role_id');
            $table->string('module_key', 80);
            $table->boolean('can_view')->default(false);
            $table->boolean('can_add')->default(false);
            $table->boolean('can_edit')->default(false);
            $table->boolean('can_delete')->default(false);
            $table->timestamps();
            $table->primary(['role_id', 'module_key']);
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->foreign('module_key')->references('key')->on('modules')->cascadeOnDelete();
        });

        $now = now();
        DB::table('modules')->insert(array_map(
            fn (array $module): array => [...$module, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            [
                ['key' => 'dashboard', 'display_name' => 'Dashboard', 'parent_key' => null, 'sort_order' => 10],
                ['key' => 'patients', 'display_name' => 'Patients', 'parent_key' => 'clinical', 'sort_order' => 20],
                ['key' => 'ecg', 'display_name' => 'ECG Monitoring', 'parent_key' => 'clinical', 'sort_order' => 30],
                ['key' => 'emergency', 'display_name' => 'Emergency', 'parent_key' => 'clinical', 'sort_order' => 40],
                ['key' => 'consultations', 'display_name' => 'Consultations', 'parent_key' => 'clinical', 'sort_order' => 50],
                ['key' => 'specialists', 'display_name' => 'Specialists', 'parent_key' => 'clinical', 'sort_order' => 60],
                ['key' => 'facilities', 'display_name' => 'Facilities', 'parent_key' => 'operations', 'sort_order' => 70],
                ['key' => 'devices', 'display_name' => 'Devices', 'parent_key' => 'operations', 'sort_order' => 80],
                ['key' => 'support', 'display_name' => 'Support Tickets', 'parent_key' => 'operations', 'sort_order' => 90],
                ['key' => 'users', 'display_name' => 'Users & Roles', 'parent_key' => 'administration', 'sort_order' => 100],
                ['key' => 'audit', 'display_name' => 'Audit Events', 'parent_key' => 'administration', 'sort_order' => 110],
                ['key' => 'settings', 'display_name' => 'Settings & Masters', 'parent_key' => 'administration', 'sort_order' => 120],
                ['key' => 'notifications', 'display_name' => 'Notifications', 'parent_key' => 'administration', 'sort_order' => 130],
                ['key' => 'content', 'display_name' => 'FAQs & Content', 'parent_key' => 'administration', 'sort_order' => 140],
                ['key' => 'exports', 'display_name' => 'Exports', 'parent_key' => 'administration', 'sort_order' => 150],
                ['key' => 'privacy', 'display_name' => 'Privacy & Data Rights', 'parent_key' => 'administration', 'sort_order' => 160],
                ['key' => 'finance', 'display_name' => 'Finance & Settlements', 'parent_key' => 'operations', 'sort_order' => 170],
                ['key' => 'subscriptions', 'display_name' => 'Subscriptions', 'parent_key' => 'operations', 'sort_order' => 180],
            ],
        ));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('role_module_permissions');
        Schema::dropIfExists('modules');
    }
};
