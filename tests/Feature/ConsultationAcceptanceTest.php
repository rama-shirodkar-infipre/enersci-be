<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ConsultationAcceptanceTest extends TestCase
{
    private User $patient;

    private User $clinician;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestSchema();
        $this->seedTestData();
    }

    public function test_clinician_can_accept_scheduled_consultation_hours_after_assignment_before_start_time(): void
    {
        $consultationId = (int) DB::table('consultations')->insertGetId([
            'patient_id' => $this->patient->id,
            'clinician_id' => $this->clinician->id,
            'service_tier_id' => 1,
            'service_mode_id' => 3,
            'booking_type' => 'scheduled',
            'state' => 'assigned',
            'requested_at' => now()->subHours(3),
            'starts_at' => now()->addHours(12)->utc(),
            'ends_at' => now()->addHours(12)->addMinutes(30)->utc(),
            'idempotency_key' => (string) Str::uuid(),
            'version' => 2,
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(2),
        ]);

        DB::table('consultation_assignments')->insert([
            'consultation_id' => $consultationId,
            'clinician_id' => $this->clinician->id,
            'assigned_by' => 1,
            'state' => 'assigned',
            'assigned_at' => now()->subHours(2),
            'created_at' => now()->subHours(2),
        ]);

        Sanctum::actingAs($this->clinician, ['platform']);

        $this->postJson('/api/v1/consultations/'.$consultationId.'/accept', [
            'version' => 2,
        ])->assertStatus(200)
            ->assertJsonPath('data.state', 'accepted');
    }

    public function test_scheduled_consultation_past_start_time_still_times_out_on_accept(): void
    {
        $consultationId = (int) DB::table('consultations')->insertGetId([
            'patient_id' => $this->patient->id,
            'clinician_id' => $this->clinician->id,
            'service_tier_id' => 1,
            'service_mode_id' => 3,
            'booking_type' => 'scheduled',
            'state' => 'assigned',
            'requested_at' => now()->subHours(5),
            'starts_at' => now()->subMinutes(10)->utc(),
            'ends_at' => now()->addMinutes(20)->utc(),
            'idempotency_key' => (string) Str::uuid(),
            'version' => 2,
            'created_at' => now()->subHours(5),
            'updated_at' => now()->subHours(4),
        ]);

        DB::table('consultation_assignments')->insert([
            'consultation_id' => $consultationId,
            'clinician_id' => $this->clinician->id,
            'assigned_by' => 1,
            'state' => 'assigned',
            'assigned_at' => now()->subHours(4),
            'created_at' => now()->subHours(4),
        ]);

        Sanctum::actingAs($this->clinician, ['platform']);

        $this->postJson('/api/v1/consultations/'.$consultationId.'/accept', [
            'version' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'The consultation assignment timed out. The patient must request a new appointment.');
    }

    private function createTestSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->string('status')->default('active');
            $table->boolean('mfa_required')->default(false);
            $table->unsignedInteger('preferred_locale_id')->nullable();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('role_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
        Schema::create('modules', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('display_name');
            $table->string('parent_key')->nullable();
            $table->string('page_key')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
        });
        Schema::create('role_module_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->string('module_key');
            $table->boolean('can_view')->default(false);
            $table->boolean('can_add')->default(false);
            $table->boolean('can_edit')->default(false);
            $table->boolean('can_delete')->default(false);
            $table->timestamps();
        });
        Schema::create('clinician_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('verification_status')->default('verified');
        });
        Schema::create('locales', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('business_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_type');
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->string('setting_key');
            $table->text('setting_value');
            $table->integer('version')->default(1);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();
        });
        Schema::create('consultations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('clinician_id')->nullable();
            $table->unsignedBigInteger('service_tier_id');
            $table->unsignedBigInteger('service_mode_id');
            $table->string('booking_type')->default('scheduled');
            $table->string('state')->default('requested');
            $table->text('reason')->nullable();
            $table->timestamp('requested_at');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('idempotency_key');
            $table->integer('version')->default(1);
            $table->timestamps();
        });
        Schema::create('consultation_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('consultation_id');
            $table->unsignedBigInteger('clinician_id');
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->string('state');
            $table->string('reason')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
        Schema::create('consultation_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('consultation_id');
            $table->string('event_type');
            $table->string('from_state')->nullable();
            $table->string('to_state');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('reason')->nullable();
            $table->integer('version');
            $table->timestamps();
        });
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type');
            $table->string('resource_type');
            $table->string('resource_id');
            $table->json('payload');
            $table->timestamp('available_at');
            $table->timestamps();
        });
        Schema::create('notification_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->unsignedBigInteger('locale_id');
            $table->string('channel');
            $table->integer('version');
            $table->string('subject')->nullable();
            $table->text('body');
            $table->string('state')->default('draft');
            $table->timestamps();
        });
        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('event_key');
            $table->string('channel');
            $table->string('state')->default('queued');
            $table->timestamps();
        });
    }

    private function seedTestData(): void
    {
        DB::table('roles')->insert([
            ['id' => 3, 'code' => 'patient', 'name' => 'Patient', 'is_active' => true],
            ['id' => 4, 'code' => 'cardiologist', 'name' => 'Cardiologist', 'is_active' => true],
        ]);
        DB::table('modules')->insert([
            'key' => 'consultations',
            'display_name' => 'Consultations',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        DB::table('role_module_permissions')->insert([
            ['role_id' => 3, 'module_key' => 'consultations', 'can_view' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => false, 'created_at' => now(), 'updated_at' => now()],
            ['role_id' => 4, 'module_key' => 'consultations', 'can_view' => true, 'can_add' => true, 'can_edit' => true, 'can_delete' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->patient = User::query()->create(['name' => 'Patient User', 'email' => 'p@example.test', 'password' => 'Pass1234!', 'status' => 'active']);
        $this->clinician = User::query()->create(['name' => 'Dr. Card', 'email' => 'd@example.test', 'password' => 'Pass1234!', 'status' => 'active']);

        DB::table('role_assignments')->insert([
            ['user_id' => $this->patient->id, 'role_id' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->clinician->id, 'role_id' => 4, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('clinician_profiles')->insert([
            'user_id' => $this->clinician->id,
            'verification_status' => 'verified',
        ]);
        DB::table('business_settings')->insert([
            'scope_type' => 'platform',
            'scope_id' => null,
            'setting_key' => 'platform_configuration',
            'setting_value' => json_encode([
                'consultation_rules' => ['assignment_timeout' => '3 minutes'],
            ]),
            'version' => 1,
            'effective_from' => now()->subDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
