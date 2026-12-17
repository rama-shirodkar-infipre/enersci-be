<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformConfigurationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FamilyEcgRecordingTest extends TestCase
{
    private User $guardian;

    private User $familyMember;

    private User $unrelatedPatient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createTestSchema();
        $this->seedTestData();
    }

    public function test_guardian_can_upload_complete_list_and_download_family_member_ecg(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->guardian, ['platform']);

        $csv = "sample,voltage_mV\n0,0.10\n1,0.20\n";
        $checksum = hash('sha256', $csv);
        $uuid = (string) Str::uuid();

        $manifestResponse = $this->postJson('/api/v1/me/ecg-recordings/family/'.$this->familyMember->id, [
            'recording_uuid' => $uuid,
            'recorded_at' => now()->subMinute()->toIso8601String(),
            'lead_configuration' => 'Lead II (SIMULATED, 72 BPM)',
            'sampling_rate' => 250,
            'speed_mm_s' => 25,
            'sample_count' => 2500,
            'duration_ms' => 10000,
            'units' => 'mV',
            'checksum' => $checksum,
            'file_format' => 'csv',
            'capture_source' => 'mobile',
            'heart_rate_bpm' => 72,
        ]);

        $manifestResponse->assertStatus(201)
            ->assertJsonPath('data.patient_id', $this->familyMember->id)
            ->assertJsonPath('data.state', 'uploading');

        $recordingId = (int) $manifestResponse->json('data.id');
        $file = UploadedFile::fake()->createWithContent('waveform.csv', $csv);

        $completeResponse = $this->post('/api/v1/me/ecg-recordings/'.$recordingId.'/complete', [
            'waveform' => $file,
        ], ['Accept' => 'application/json']);

        $completeResponse->assertStatus(200)
            ->assertJsonPath('data.id', $recordingId)
            ->assertJsonPath('data.patient_id', $this->familyMember->id)
            ->assertJsonPath('data.uploaded_by_family', true)
            ->assertJsonPath('data.state', 'available');

        $listResponse = $this->getJson('/api/v1/me/ecg-recordings/family/'.$this->familyMember->id);
        $listResponse->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $recordingId)
            ->assertJsonPath('data.0.patient_id', $this->familyMember->id)
            ->assertJsonPath('data.0.state', 'available');

        $showResponse = $this->getJson('/api/v1/me/ecg-recordings/'.$recordingId);
        $showResponse->assertStatus(200)
            ->assertJsonPath('data.id', $recordingId);

        $downloadResponse = $this->get('/api/v1/me/ecg-recordings/'.$recordingId.'/waveform');
        $downloadResponse->assertStatus(200);
    }

    public function test_unlinked_patient_cannot_list_or_upload_another_patients_ecg(): void
    {
        Sanctum::actingAs($this->unrelatedPatient, ['platform']);

        $this->getJson('/api/v1/me/ecg-recordings/family/'.$this->familyMember->id)
            ->assertStatus(404);

        $this->postJson('/api/v1/me/ecg-recordings/family/'.$this->familyMember->id, [
            'recording_uuid' => (string) Str::uuid(),
            'recorded_at' => now()->subMinute()->toIso8601String(),
            'lead_configuration' => 'Lead II',
            'sampling_rate' => 250,
            'sample_count' => 2500,
            'duration_ms' => 10000,
            'units' => 'mV',
            'checksum' => str_repeat('a', 64),
            'file_format' => 'csv',
            'capture_source' => 'mobile',
        ])->assertStatus(404);
    }

    public function test_family_upload_and_attach_consent_uses_guardians_policy(): void
    {
        $configuration = app(PlatformConfigurationService::class);

        // Guardian consented, family member did not: guardian can act for family member.
        $this->assertTrue($configuration->hasEcgUploadConsent($this->guardian->id, $this->familyMember->id));
        $this->assertTrue($configuration->hasEcgUploadConsent($this->guardian->id, $this->guardian->id));
        // Unrelated/unconsented actor cannot upload for family member even if member consented.
        $this->assertFalse($configuration->hasEcgUploadConsent($this->unrelatedPatient->id, $this->familyMember->id));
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
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
        });
        Schema::create('patient_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('gender')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('identity_status')->default('unverified');
            $table->integer('profile_version')->default(1);
            $table->timestamps();
        });
        Schema::create('relationship_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('patient_relationships', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('related_patient_id');
            $table->unsignedBigInteger('relationship_type_id')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('locales', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('policy_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
            $table->boolean('requires_acceptance')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('policies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('policy_type_id');
            $table->unsignedBigInteger('locale_id');
            $table->string('version');
            $table->text('content');
            $table->string('content_digest');
            $table->string('state');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('consents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('policy_id');
            $table->string('channel');
            $table->string('method');
            $table->timestamp('accepted_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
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
        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('vendor_device_id')->nullable();
            $table->string('firmware')->nullable();
        });
        Schema::create('device_models', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
        });
        Schema::create('device_vendors', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->string('name');
        });
        Schema::create('ecg_device_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('profile_version')->nullable();
            $table->string('format_code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
        });
        Schema::create('ecg_recordings', function (Blueprint $table): void {
            $table->id();
            $table->string('recording_uuid')->unique();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('device_profile_id')->nullable();
            $table->timestamp('recorded_at');
            $table->integer('device_offset_minutes')->nullable();
            $table->string('lead_configuration');
            $table->integer('sampling_rate');
            $table->integer('speed_mm_s')->nullable();
            $table->integer('sample_count');
            $table->integer('duration_ms');
            $table->string('units');
            $table->string('gain')->nullable();
            $table->string('checksum');
            $table->string('file_format');
            $table->string('signal_quality')->default('pending');
            $table->string('state')->default('uploading');
            $table->string('capture_source');
            $table->text('symptoms')->nullable();
            $table->integer('heart_rate_bpm')->nullable();
            $table->integer('battery_percent')->nullable();
            $table->float('quality_percent')->nullable();
            $table->integer('version')->default(1);
            $table->timestamps();
        });
        Schema::create('ecg_upload_attempts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('recording_id');
            $table->integer('attempt_number');
            $table->string('state');
            $table->string('error_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('uploads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('purpose');
            $table->string('disk');
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('sha256');
            $table->string('scan_status');
            $table->string('upload_status');
            $table->timestamps();
        });
        Schema::create('ecg_recording_artifacts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('recording_id');
            $table->unsignedBigInteger('upload_id');
            $table->string('artifact_type');
            $table->timestamps();
        });
        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->string('action');
            $table->string('resource_type');
            $table->string('resource_id');
            $table->timestamps();
        });
        Schema::create('clinician_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('verification_status')->default('verified');
        });
        Schema::create('consultations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('clinician_id')->nullable();
        });
        Schema::create('consultation_ecg_recordings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('consultation_id');
            $table->unsignedBigInteger('recording_id');
        });
        Schema::create('share_data_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            $table->boolean('is_active')->default(true);
        });
        Schema::create('share_grants', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('recipient_id');
            $table->unsignedBigInteger('category_id');
            $table->string('resource_type');
            $table->unsignedBigInteger('resource_id');
            $table->string('purpose')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });
    }

    private function seedTestData(): void
    {
        DB::table('roles')->insert([
            'id' => 3,
            'code' => 'patient',
            'name' => 'Patient',
            'is_active' => true,
        ]);
        DB::table('modules')->insert([
            'key' => 'ecg',
            'display_name' => 'ECG Monitoring',
            'sort_order' => 30,
            'is_active' => true,
        ]);
        DB::table('role_module_permissions')->insert([
            'role_id' => 3,
            'module_key' => 'ecg',
            'can_view' => true,
            'can_add' => true,
            'can_edit' => true,
            'can_delete' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->guardian = User::query()->create([
            'name' => 'Guardian Patient',
            'email' => 'guardian@example.test',
            'password' => 'Password123!',
            'status' => 'active',
        ]);
        $this->familyMember = User::query()->create([
            'name' => 'Family Member',
            'email' => 'member@example.test',
            'password' => 'Password123!',
            'status' => 'active',
        ]);
        $this->unrelatedPatient = User::query()->create([
            'name' => 'Unrelated Patient',
            'email' => 'other@example.test',
            'password' => 'Password123!',
            'status' => 'active',
        ]);

        foreach ([$this->guardian, $this->familyMember, $this->unrelatedPatient] as $user) {
            DB::table('role_assignments')->insert([
                'user_id' => $user->id,
                'role_id' => 3,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('patient_profiles')->insert([
                'user_id' => $user->id,
                'identity_status' => 'unverified',
                'profile_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('relationship_types')->insert([
            'id' => 1,
            'code' => 'family',
            'name' => 'Family Member',
            'is_active' => true,
        ]);

        DB::table('patient_relationships')->insert([
            'patient_id' => $this->guardian->id,
            'related_patient_id' => $this->familyMember->id,
            'relationship_type_id' => 1,
            'created_by' => $this->guardian->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $localeId = DB::table('locales')->insertGetId([
            'code' => 'en',
            'name' => 'English',
            'is_active' => true,
        ]);
        $policyTypeId = DB::table('policy_types')->insertGetId([
            'code' => 'ecg_data_processing',
            'name' => 'ECG Data Processing Policy',
            'requires_acceptance' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $policyId = DB::table('policies')->insertGetId([
            'policy_type_id' => $policyTypeId,
            'locale_id' => $localeId,
            'version' => '1.0',
            'content' => 'Consent to process ECG recordings.',
            'content_digest' => hash('sha256', 'Consent to process ECG recordings.'),
            'state' => 'published',
            'published_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // Only guardian has accepted ECG consent — family member has never signed in.
        DB::table('consents')->insert([
            'user_id' => $this->guardian->id,
            'policy_id' => $policyId,
            'channel' => 'mobile',
            'method' => 'checkbox',
            'accepted_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
