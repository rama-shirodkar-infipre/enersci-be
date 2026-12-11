<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_onboarding_steps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('step_key', 40);
            $table->string('status', 20)->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->json('details')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'step_key']);
            $table->index(['step_key', 'status']);
        });

        $staffUsers = DB::table('users')
            ->join('role_assignments', 'role_assignments.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('roles.is_active', true)
            ->whereNotIn('roles.code', ['patient', 'cardiologist'])
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->distinct()
            ->get(['users.id', 'users.status', 'users.created_at']);

        foreach ($staffUsers as $user) {
            $timestamp = now();
            foreach (['invitation_sent', 'password_changed', 'mfa_enabled', 'admin_approved', 'user_verified', 'platform_access'] as $step) {
                $isActiveAccess = $step === 'platform_access' && $user->status === 'active';
                DB::table('user_onboarding_steps')->insert([
                    'user_id' => $user->id,
                    'step_key' => $step,
                    'status' => $isActiveAccess ? 'done' : 'pending',
                    'completed_at' => $isActiveAccess ? $user->created_at : null,
                    'details' => $isActiveAccess ? json_encode(['source' => 'Account existed before onboarding tracking.'], JSON_THROW_ON_ERROR) : null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_onboarding_steps');
    }
};
