<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminApiDemoSeeder extends Seeder
{
    /** Populate local-only records used by the admin API directory endpoints. */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Admin API demo data can only be seeded locally or in testing.');
        }

        $this->call(ConsultationDemoSeeder::class);
        $adminId = (int) DB::table('users')->where('email', 'demo.admin@example.test')->value('id');
        $patientId = (int) DB::table('users')->where('email', 'demo.patient@example.test')->value('id');
        $clinicianId = (int) DB::table('users')->where('email', 'demo.cardiologist@example.test')->value('id');
        $now = now();

        DB::table('patient_profiles')->updateOrInsert(
            ['user_id' => $patientId],
            ['birth_date' => '1990-06-12', 'gender' => 'Female', 'blood_group' => 'O+', 'address' => 'Local demo address for API testing.', 'identity_status' => 'verified', 'profile_version' => 2, 'updated_at' => $now],
        );

        foreach ([
            [
                'issuer' => 'Demo Cardiac Centre',
                'registration_number' => 'DEMO-EXP-008',
                'document_type' => 'experience_certificate',
                'issued_at' => '2024-03-01',
                'file_name' => 'demo-experience-certificate.txt',
                'file_content' => 'DEMO ONLY - Sample cardiology experience certificate for local API testing.',
            ],
            [
                'issuer' => 'Demo Medical Board',
                'registration_number' => 'DEMO-SPEC-008',
                'document_type' => 'specialty_certificate',
                'issued_at' => '2023-08-15',
                'file_name' => 'demo-specialty-certificate.txt',
                'file_content' => 'DEMO ONLY - Sample cardiology specialty certificate for local API testing.',
            ],
        ] as $demoCredential) {
            $credentialPath = 'demo/clinicians/'.$clinicianId.'/'.$demoCredential['file_name'];
            Storage::disk('local')->put($credentialPath, $demoCredential['file_content']);
            DB::table('clinician_credentials')->updateOrInsert(
                ['issuer' => $demoCredential['issuer'], 'registration_number' => $demoCredential['registration_number']],
                ['clinician_id' => $clinicianId, 'document_type' => $demoCredential['document_type'], 'issued_at' => $demoCredential['issued_at'], 'expires_at' => null, 'current_revision' => 1, 'state' => 'approved', 'created_at' => $now, 'updated_at' => $now],
            );
            $credentialId = (int) DB::table('clinician_credentials')->where('issuer', $demoCredential['issuer'])->where('registration_number', $demoCredential['registration_number'])->value('id');
            $uploadValues = [
                'owner_id' => $clinicianId,
                'purpose' => 'clinician_credential',
                'disk' => 'local',
                'path' => $credentialPath,
                'original_name' => $demoCredential['file_name'],
                'mime_type' => 'text/plain',
                'size_bytes' => strlen($demoCredential['file_content']),
                'sha256' => hash('sha256', $demoCredential['file_content']),
                'scan_status' => 'clean',
                'upload_status' => 'stored',
                'updated_at' => $now,
            ];
            $upload = DB::table('uploads')->where('owner_id', $clinicianId)->where('purpose', 'clinician_credential')->where('path', $credentialPath)->first();
            if ($upload) {
                DB::table('uploads')->where('id', $upload->id)->update($uploadValues);
                $uploadId = (int) $upload->id;
            } else {
                $uploadId = (int) DB::table('uploads')->insertGetId($uploadValues + ['created_at' => $now]);
            }
            DB::table('credential_revisions')->updateOrInsert(
                ['credential_id' => $credentialId, 'revision' => 1],
                ['upload_id' => $uploadId, 'checksum' => hash('sha256', $demoCredential['file_content']), 'submitted_at' => $now->copy()->subDays(3), 'created_at' => $now->copy()->subDays(3)],
            );
            DB::table('credential_review_decisions')->updateOrInsert(
                ['credential_id' => $credentialId, 'reviewer_id' => $adminId, 'decision' => 'approved'],
                ['reason' => 'Approved local demo credential fixture.', 'reviewed_at' => $now->copy()->subDay(), 'valid_until' => null, 'created_at' => $now->copy()->subDay()],
            );
        }

        $demoConsultations = [
            ['key' => 'admin-api-requested', 'state' => 'requested', 'requested_at' => $now->copy()->subDays(2), 'starts_at' => null, 'ends_at' => null],
            ['key' => 'admin-api-completed', 'state' => 'completed', 'requested_at' => $now->copy()->subDays(10), 'starts_at' => $now->copy()->subDays(9), 'ends_at' => $now->copy()->subDays(9)->addMinutes(30)],
            ['key' => 'admin-api-released', 'state' => 'report_released', 'requested_at' => $now->copy()->subDays(20), 'starts_at' => $now->copy()->subDays(19), 'ends_at' => $now->copy()->subDays(19)->addMinutes(30)],
        ];

        foreach ($demoConsultations as $demo) {
            DB::table('consultations')->updateOrInsert(
                ['patient_id' => $patientId, 'idempotency_key' => $demo['key']],
                [
                    'created_by' => $patientId,
                    'clinician_id' => $clinicianId,
                    'service_tier_id' => DB::table('service_tiers')->where('code', 'demo-cardiology')->value('id'),
                    'service_mode_id' => DB::table('service_modes')->where('code', 'video')->value('id'),
                    'state' => $demo['state'],
                    'reason' => 'Local demo record for admin API testing.',
                    'requested_at' => $demo['requested_at'],
                    'starts_at' => $demo['starts_at'],
                    'ends_at' => $demo['ends_at'],
                    'timezone' => 'Asia/Kolkata',
                    'version' => 1,
                    'created_at' => $demo['requested_at'],
                    'updated_at' => $now,
                ],
            );
            $consultationId = (int) DB::table('consultations')->where('patient_id', $patientId)->where('idempotency_key', $demo['key'])->value('id');

            if ($demo['key'] === 'admin-api-completed' || $demo['key'] === 'admin-api-released') {
                $reportState = $demo['key'] === 'admin-api-released' ? 'released' : 'draft';
                DB::table('clinical_reports')->updateOrInsert(
                    ['consultation_id' => $consultationId],
                    ['current_version' => 1, 'state' => $reportState, 'created_at' => $demo['requested_at'], 'updated_at' => $now],
                );
                $reportId = (int) DB::table('clinical_reports')->where('consultation_id', $consultationId)->value('id');
                DB::table('clinical_report_versions')->updateOrInsert(
                    ['report_id' => $reportId, 'version_number' => 1],
                    [
                        'author_id' => $clinicianId,
                        'content' => 'Local demo clinical report for Postman testing.',
                        'signed_at' => $reportState === 'released' ? $demo['ends_at'] : null,
                        'released_at' => $reportState === 'released' ? $now->copy()->subDays(18) : null,
                        'created_at' => $demo['ends_at'] ?? $now,
                    ],
                );
            }
        }

        DB::table('permissions')->upsert([
            ['code' => 'demo_view_patients', 'name' => 'View patients (demo)', 'description' => 'Local-only permission fixture.', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'demo_manage_consultations', 'name' => 'Manage consultations (demo)', 'description' => 'Local-only permission fixture.', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'demo_review_reports', 'name' => 'Review reports (demo)', 'description' => 'Local-only permission fixture.', 'created_at' => $now, 'updated_at' => $now],
        ], ['code'], ['name', 'description', 'updated_at']);
        $roleId = (int) DB::table('roles')->where('code', 'audit_read_only')->value('id');
        foreach (DB::table('permissions')->where('code', 'like', 'demo_%')->pluck('id') as $permissionId) {
            DB::table('role_permissions')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId], ['created_at' => $now]);
        }

        DB::table('device_vendors')->updateOrInsert(['code' => 'demo-postman-vendor'], ['name' => 'Demo Device Vendor', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $vendorId = (int) DB::table('device_vendors')->where('code', 'demo-postman-vendor')->value('id');
        DB::table('device_models')->updateOrInsert(['vendor_id' => $vendorId, 'code' => 'demo-ecg-model'], ['name' => 'Demo ECG Device', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $modelId = (int) DB::table('device_models')->where('vendor_id', $vendorId)->where('code', 'demo-ecg-model')->value('id');
        DB::table('devices')->updateOrInsert(['serial_number' => 'DEMO-POSTMAN-ECG-001'], ['vendor_id' => $vendorId, 'model_id' => $modelId, 'vendor_device_id' => 'DEMO-API-DEVICE-001', 'firmware' => '1.0-demo', 'stock_status' => 'assigned', 'created_at' => $now, 'updated_at' => $now]);
        $deviceId = (int) DB::table('devices')->where('serial_number', 'DEMO-POSTMAN-ECG-001')->value('id');
        DB::table('device_assignments')->updateOrInsert(
            ['device_id' => $deviceId, 'patient_id' => $patientId, 'assigned_from' => '2025-01-01 09:00:00'],
            ['facility_id' => null, 'assigned_by' => $adminId, 'assigned_to' => null, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        );

        DB::table('medical_item_types')->upsert([
            ['code' => 'allergy', 'name' => 'Allergy', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'condition', 'name' => 'Condition', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'medication', 'name' => 'Medication', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ], ['code'], ['name', 'is_active', 'updated_at']);
        DB::table('measurement_units')->updateOrInsert(
            ['code' => 'mg'],
            ['name' => 'Milligram', 'symbol' => 'mg', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        );
        $medicationTypeId = (int) DB::table('medical_item_types')->where('code', 'medication')->value('id');
        $mgUnitId = (int) DB::table('measurement_units')->where('code', 'mg')->value('id');
        DB::table('medical_items')->updateOrInsert(
            ['patient_id' => $patientId, 'type_id' => $medicationTypeId, 'label' => 'Demo medication'],
            ['onset_date' => $now->copy()->subMonths(2)->toDateString(), 'dose' => '10', 'unit_id' => $mgUnitId, 'frequency' => 'Once daily', 'severity' => null, 'reaction' => null, 'status' => 'active', 'source' => 'patient_reported', 'note' => 'Local-only fixture for patient profile testing.', 'version' => 1, 'created_by' => $patientId, 'archived_at' => null, 'archived_by' => null, 'archive_reason' => null, 'created_at' => $now->copy()->subMonths(2), 'updated_at' => $now],
        );
        $medicalItemId = (int) DB::table('medical_items')->where('patient_id', $patientId)->where('type_id', $medicationTypeId)->where('label', 'Demo medication')->value('id');
        DB::table('medical_item_revisions')->updateOrInsert(
            ['medical_item_id' => $medicalItemId, 'version' => 1],
            ['change_type' => 'created', 'item_snapshot' => json_encode(['label' => 'Demo medication', 'dose' => '10 mg', 'frequency' => 'Once daily']), 'changed_by' => $patientId, 'created_at' => $now->copy()->subMonths(2)],
        );

        DB::table('data_rights_request_types')->upsert([
            ['code' => 'access', 'name' => 'Access my data', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'correction', 'name' => 'Correct my data', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ], ['code'], ['name', 'is_active', 'updated_at']);
        $accessTypeId = (int) DB::table('data_rights_request_types')->where('code', 'access')->value('id');
        DB::table('data_rights_requests')->updateOrInsert(
            ['user_id' => $patientId, 'request_type_id' => $accessTypeId, 'description' => 'Local demo request for patient profile testing.'],
            ['identity_verified_at' => $now->copy()->subDay(), 'state' => 'submitted', 'decision' => null, 'handler_id' => null, 'closed_at' => null, 'created_at' => $now->copy()->subDay(), 'updated_at' => $now],
        );
        $dataRightsId = (int) DB::table('data_rights_requests')->where('user_id', $patientId)->where('request_type_id', $accessTypeId)->where('description', 'Local demo request for patient profile testing.')->value('id');
        DB::table('data_rights_events')->updateOrInsert(
            ['request_id' => $dataRightsId, 'event_type' => 'submitted'],
            ['actor_id' => $patientId, 'details' => json_encode(['state' => 'submitted', 'demo' => true]), 'created_at' => $now->copy()->subDay()],
        );

        $recordingUuid = '00000000-0000-4000-8000-000000000360';
        DB::table('ecg_recordings')->updateOrInsert(
            ['recording_uuid' => $recordingUuid],
            ['patient_id' => $patientId, 'device_id' => $deviceId, 'device_profile_id' => null, 'recorded_at' => $now->copy()->subDays(4), 'device_offset_minutes' => 0, 'lead_configuration' => 'Lead II', 'sampling_rate' => 250, 'sample_count' => 15000, 'duration_ms' => 60000, 'units' => 'mV', 'gain' => '10 mm/mV', 'checksum' => hash('sha256', 'local-demo-waveform'), 'file_format' => 'csv', 'signal_quality' => 'good', 'state' => 'available', 'capture_source' => 'device', 'symptoms' => 'Local demo recording for API testing.', 'version' => 1, 'created_at' => $now->copy()->subDays(4), 'updated_at' => $now],
        );
        $recordingId = (int) DB::table('ecg_recordings')->where('recording_uuid', $recordingUuid)->value('id');

        foreach ([
            ['action' => 'demo.patient_profile_view_fixture', 'resource_type' => 'patient', 'resource_id' => (string) $patientId],
            ['action' => 'demo.medical_item_fixture', 'resource_type' => 'medical_item', 'resource_id' => (string) $medicalItemId],
            ['action' => 'demo.ecg_recording_fixture', 'resource_type' => 'ecg_recording', 'resource_id' => (string) $recordingId],
            ['action' => 'demo.data_rights_fixture', 'resource_type' => 'data_rights_request', 'resource_id' => (string) $dataRightsId],
        ] as $event) {
            DB::table('audit_events')->updateOrInsert(
                ['action' => $event['action'], 'resource_type' => $event['resource_type'], 'resource_id' => $event['resource_id']],
                ['actor_id' => $adminId, 'purpose' => 'Local Postman fixture.', 'ip_address' => '127.0.0.1', 'trace_id' => 'demo-patient-'.$patientId, 'details' => json_encode(['patient_id' => $patientId]), 'created_at' => $now],
            );
        }

        DB::table('integration_configs')->updateOrInsert(
            ['provider_code' => 'demo-provider', 'environment' => 'sandbox'],
            ['capabilities' => json_encode(['demo' => true]), 'endpoint_url' => 'https://example.invalid/health', 'secret_reference' => 'local/demo-provider-token', 'timeout_seconds' => 10, 'retry_policy' => json_encode(['max_attempts' => 1]), 'is_enabled' => false, 'updated_by' => $adminId, 'created_at' => $now, 'updated_at' => $now],
        );
        $integrationId = (int) DB::table('integration_configs')->where('provider_code', 'demo-provider')->where('environment', 'sandbox')->value('id');
        DB::table('integration_test_results')->updateOrInsert(
            ['integration_config_id' => $integrationId, 'tested_by' => $adminId],
            ['state' => 'configured', 'message' => 'Local test fixture. No provider connection was made.', 'tested_at' => $now],
        );

        DB::table('business_settings')->updateOrInsert(
            ['scope_type' => 'system', 'scope_id' => null, 'setting_key' => 'demo_api_banner', 'version' => 1],
            ['setting_value' => json_encode(['enabled' => true, 'message' => 'Local admin API fixture']), 'effective_from' => $now, 'effective_to' => null, 'changed_by' => $adminId, 'reason' => 'Local Postman fixture.', 'created_at' => $now, 'updated_at' => $now],
        );
        DB::table('audit_events')->updateOrInsert(
            ['action' => 'demo.admin_api_fixture', 'resource_type' => 'demo', 'resource_id' => 'admin-api'],
            ['actor_id' => $adminId, 'purpose' => 'Local Postman fixture.', 'ip_address' => '127.0.0.1', 'trace_id' => 'demo-admin-api', 'details' => json_encode(['patient_id' => $patientId, 'clinician_id' => $clinicianId, 'device_id' => $deviceId]), 'created_at' => $now],
        );

        $this->command?->info('Admin API demo records are ready (local/test only).');
        $this->command?->line('Admin login: demo.admin@example.test / DemoPassword123!');
        $this->command?->line('Patient ID: '.$patientId.'; Cardiologist ID: '.$clinicianId.'; Device ID: '.$deviceId.'; ECG ID: '.$recordingId.'; Integration ID: '.$integrationId);
    }
}
