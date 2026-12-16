<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LiveKitVideoSessionTest extends TestCase
{
    private User $patient;

    private User $clinician;

    private User $otherUser;

    private int $consultationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestSchema();
        $this->seedTestData();
    }

    public function test_returns_503_when_livekit_credentials_are_missing(): void
    {
        config([
            'services.livekit.url' => '',
            'services.livekit.api_key' => '',
            'services.livekit.api_secret' => '',
        ]);

        Sanctum::actingAs($this->patient, ['platform']);

        $this->postJson('/api/v1/consultations/'.$this->consultationId.'/video-session/join', [
            'version' => 1,
        ])->assertStatus(503)
            ->assertJsonPath('livekit_configured', false);
    }

    public function test_patient_and_clinician_join_same_livekit_room_and_clinician_can_end_session(): void
    {
        config([
            'services.livekit.url' => 'https://demo.livekit.cloud/',
            'services.livekit.api_key' => 'APIKEY12345',
            'services.livekit.api_secret' => 'SECRET_KEY_VALUE_LONG_ENOUGH_FOR_HMAC',
            'services.livekit.token_ttl_seconds' => 3600,
        ]);

        Sanctum::actingAs($this->patient, ['platform']);

        $patientJoin = $this->postJson('/api/v1/consultations/'.$this->consultationId.'/video-session/join', [
            'version' => 1,
        ]);

        $patientJoin->assertStatus(200)
            ->assertJsonPath('data.provider', 'livekit')
            ->assertJsonPath('data.url', 'wss://demo.livekit.cloud')
            ->assertJsonPath('data.room_name', 'consultation-'.$this->consultationId)
            ->assertJsonPath('data.participant_identity', 'user-'.$this->patient->id)
            ->assertJsonPath('data.consultation.state', 'in_progress');

        $token = (string) $patientJoin->json('data.token');
        $parts = explode('.', $token);
        $this->assertCount(3, $parts);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('APIKEY12345', $payload['iss']);
        $this->assertSame('user-'.$this->patient->id, $payload['sub']);
        $this->assertSame('consultation-'.$this->consultationId, $payload['video']['room']);
        $this->assertTrue($payload['video']['roomJoin']);

        // Unrelated user cannot join.
        Sanctum::actingAs($this->otherUser, ['platform']);
        $this->postJson('/api/v1/consultations/'.$this->consultationId.'/video-session/join')
            ->assertStatus(404);

        // Clinician joins the already in_progress room and gets the same room_name.
        Sanctum::actingAs($this->clinician, ['platform']);
        $clinicianJoin = $this->postJson('/api/v1/consultations/'.$this->consultationId.'/video-session/join');

        $clinicianJoin->assertStatus(200)
            ->assertJsonPath('data.provider', 'livekit')
            ->assertJsonPath('data.room_name', 'consultation-'.$this->consultationId)
            ->assertJsonPath('data.participant_identity', 'user-'.$this->clinician->id)
            ->assertJsonPath('data.session.provider', 'livekit');

        // Clinician ends the live visit cleanly.
        $endResponse = $this->postJson('/api/v1/consultations/'.$this->consultationId.'/video-session/end', [
            'version' => 2,
        ]);

        $endResponse->assertStatus(200)
            ->assertJsonPath('data.consultation.state', 'completed')
            ->assertJsonPath('data.session.state', 'completed');

        $this->assertDatabaseHas('clinical_reports', [
            'consultation_id' => $this->consultationId,
            'state' => 'draft',
        ]);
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
        Schema::create('consultation_sessions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('consultation_id');
            $table->string('provider');
            $table->string('provider_room_ref')->nullable();
            $table->string('state');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });
        Schema::create('consultation_session_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('session_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('event_type');
            $table->timestamp('provider_at')->nullable();
            $table->string('connectivity_state')->nullable();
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
        Schema::create('clinical_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('consultation_id')->unique();
            $table->string('state')->default('draft');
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
        $this->otherUser = User::query()->create(['name' => 'Other User', 'email' => 'o@example.test', 'password' => 'Pass1234!', 'status' => 'active']);

        DB::table('role_assignments')->insert([
            ['user_id' => $this->patient->id, 'role_id' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->clinician->id, 'role_id' => 4, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $this->otherUser->id, 'role_id' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('clinician_profiles')->insert([
            'user_id' => $this->clinician->id,
            'verification_status' => 'verified',
        ]);

        $this->consultationId = (int) DB::table('consultations')->insertGetId([
            'patient_id' => $this->patient->id,
            'clinician_id' => $this->clinician->id,
            'service_tier_id' => 1,
            'service_mode_id' => 3,
            'booking_type' => 'scheduled',
            'state' => 'confirmed',
            'requested_at' => now(),
            'idempotency_key' => (string) Str::uuid(),
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
