<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Local-only connected records for the main ENERSCI admin workflows. */
class FullWorkflowDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('Workflow demo data can only be seeded locally or in testing.');
        }

        $now = now();
        $admin = User::where('email', 'demo.admin@example.test')->firstOrFail();
        $patient = User::where('email', 'demo.patient@example.test')->firstOrFail();
        $clinician = User::where('email', 'demo.cardiologist@example.test')->firstOrFail();
        $regionId = (int) DB::table('regions')->where('is_active', true)->orderBy('id')->value('id');
        $facilityId = (int) DB::table('facilities')->where('name', 'Demo Facility for Postman Testing')->value('id');
        $tierId = (int) DB::table('service_tiers')->where('code', 'demo-cardiology')->value('id');
        $modeId = (int) DB::table('service_modes')->where('code', 'video')->value('id');
        $currencyId = (int) DB::table('currencies')->where('code', 'TST')->value('id');

        $support = $this->user('demo.support@example.test', 'Demo Support Officer', 'patient_support', $now);
        $agent = $this->user('demo.agent@example.test', 'Demo Field Agent', 'sponsoring_agent', $now);
        $driver = $this->user('demo.driver@example.test', 'Demo Driver', 'driver', $now);
        $finance = $this->user('demo.finance@example.test', 'Demo Finance Officer', 'finance', $now);
        $patientTwo = $this->user('demo.patient2@example.test', 'Demo Patient Two', 'patient', $now);

        DB::table('patient_profiles')->updateOrInsert(['user_id' => $patientTwo->id], [
            'birth_date' => '1985-02-18', 'gender' => 'Male', 'blood_group' => 'A+', 'region_id' => $regionId,
            'address' => 'Demo address, Panaji, Goa', 'identity_status' => 'verified', 'profile_version' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('agent_profiles')->updateOrInsert(['user_id' => $agent->id], [
            'sponsor_code' => 'DEMO-AGENT-001', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('driver_profiles')->updateOrInsert(['user_id' => $driver->id], [
            'sponsor_agent_id' => $agent->id, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ([$admin, $patient, $clinician, $support, $agent, $driver, $finance, $patientTwo] as $user) {
            $done = $user->status === 'active';
            foreach (['invitation_sent', 'password_changed', 'mfa_enabled', 'admin_approved', 'user_verified', 'platform_access'] as $step) {
                $isDone = $done && ! ($step === 'mfa_enabled' && ! $user->mfa_required);
                DB::table('user_onboarding_steps')->updateOrInsert(
                    ['user_id' => $user->id, 'step_key' => $step],
                    ['status' => $isDone ? 'done' : 'pending', 'completed_at' => $isDone ? $now->copy()->subDays(6 - array_search($step, ['invitation_sent', 'password_changed', 'mfa_enabled', 'admin_approved', 'user_verified', 'platform_access'])) : null,
                        'details' => $isDone ? json_encode(['source' => 'Local demo workflow fixture']) : null, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }

        if ($facilityId) {
            DB::table('facility_contacts')->updateOrInsert(['facility_id' => $facilityId, 'name' => 'Demo Facility Desk'], [
                'role_title' => 'Care coordination', 'phone' => '+91-832-555-0100', 'email' => 'facility@example.test', 'verified_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            for ($day = 0; $day < 7; $day++) {
                DB::table('facility_hours')->updateOrInsert(['facility_id' => $facilityId, 'day_of_week' => $day], [
                    'opens_at' => $day === 0 ? null : '08:00:00', 'closes_at' => $day === 0 ? null : '20:00:00', 'is_closed' => $day === 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            DB::table('clinician_facility_affiliations')->updateOrInsert(['clinician_id' => $clinician->id, 'facility_id' => $facilityId], [
                'starts_at' => $now->toDateString(), 'ends_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $languageId = (int) DB::table('languages')->orderBy('id')->value('id');
        if ($languageId) {
            DB::table('clinician_languages')->updateOrInsert(['clinician_id' => $clinician->id, 'language_id' => $languageId], []);
        }

        $consultation = DB::table('consultations')->where('patient_id', $patient->id)->where('idempotency_key', 'admin-api-completed')->first();
        $recording = DB::table('ecg_recordings')->where('patient_id', $patient->id)->orderBy('id')->first();
        if ($consultation && $recording) {
            DB::table('consultation_ecg_recordings')->updateOrInsert(['consultation_id' => $consultation->id, 'recording_id' => $recording->id], ['attached_by' => $clinician->id, 'created_at' => $now]);
            DB::table('clinical_notes')->updateOrInsert(['consultation_id' => $consultation->id, 'clinician_id' => $clinician->id], [
                'note' => 'Demo note: symptoms improved; review ECG and continue routine follow-up.', 'visibility' => 'clinical_team', 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('consultation_messages')->updateOrInsert(['consultation_id' => $consultation->id, 'client_message_id' => 'demo-consultation-message-001'], [
                'sender_id' => $patient->id, 'body' => 'I have attached my latest ECG recording for review.', 'sent_at' => $now->copy()->subDays(9), 'read_at' => $now->copy()->subDays(9)->addMinutes(3), 'created_at' => $now->copy()->subDays(9),
            ]);
        }
        DB::table('availability_exceptions')->updateOrInsert(['clinician_id' => $clinician->id, 'starts_at' => $now->copy()->addDays(2)->setTime(13, 0)], [
            'ends_at' => $now->copy()->addDays(2)->setTime(15, 0), 'reason' => 'Demo blocked clinic time', 'created_by' => $clinician->id, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->seedCareOperations($patient, $patientTwo, $clinician, $admin, $facilityId, $consultation, $recording, $now);
        $this->seedEmergency($patient, $patientTwo, $clinician, $admin, $facilityId, $recording?->id, $now);
        $this->seedSupport($patient, $patientTwo, $support, $now);
        $this->seedFieldNetwork($agent, $driver, $admin, $regionId, $now);
        $this->seedCommunications([$admin, $patient, $clinician, $support], $now);
        $this->seedFinance($admin, $clinician, $consultation, $tierId, $modeId, $currencyId, $finance, $now);
        $this->seedAuxiliaryFlows($patient, $patientTwo, $clinician, $admin, $tierId, $regionId, $recording, $now);
        $this->seedGovernance($admin, $patient, $regionId, $now);
        $this->seedExportsAndAudit($admin, $patient, $now);

        $this->command?->info('Connected local demo workflows are ready: users, care, ECG, emergency, facility, support, field network, communications, payments, governance and audit.');
        $this->command?->line('Local demo passwords: Admin demo.admin@example.test / Admin@123; Patient and Cardiologist / DemoPassword123!.');
    }

    private function user(string $email, string $name, string $roleCode, $now): User
    {
        $user = User::updateOrCreate(['email' => $email], ['name' => $name, 'phone' => null, 'password' => $email === 'demo.admin@example.test' ? 'Admin@123' : 'DemoPassword123!', 'status' => 'active', 'mfa_required' => false]);
        $roleId = (int) DB::table('roles')->where('code', $roleCode)->value('id');
        if ($roleId) {
            DB::table('role_assignments')->updateOrInsert(['user_id' => $user->id, 'role_id' => $roleId], ['scope_type' => null, 'scope_id' => null, 'assigned_by' => null, 'starts_at' => null, 'ends_at' => null, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $user;
    }

    private function seedEmergency(User $patient, User $patientTwo, User $clinician, User $admin, int $facilityId, ?int $recordingId, $now): void
    {
        DB::table('emergency_contacts')->updateOrInsert(['patient_id' => $patient->id, 'name' => 'Demo Emergency Contact'], [
            'relationship' => 'Family member', 'phone' => '+91-90000-00001', 'authorized_at' => $now->copy()->subDays(30), 'visibility' => 'emergency_only', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $triggerId = (int) DB::table('emergency_trigger_types')->where('code', 'patient_help_request')->value('id');
        $urgencyHigh = (int) DB::table('emergency_urgency_levels')->where('code', 'high')->value('id');
        $urgencyCritical = (int) DB::table('emergency_urgency_levels')->where('code', 'critical')->value('id');
        $dispositionId = (int) DB::table('clinical_dispositions')->where('code', 'refer_to_facility')->value('id');
        if (! $triggerId || ! $urgencyHigh || ! $urgencyCritical) {
            return;
        }
        foreach ([
            ['key' => 'demo-emergency-open-001', 'patient' => $patientTwo, 'urgency' => $urgencyHigh, 'status' => 'open', 'ack' => false],
            ['key' => 'demo-emergency-ack-001', 'patient' => $patient, 'urgency' => $urgencyCritical, 'status' => 'acknowledged', 'ack' => true],
        ] as $row) {
            DB::table('emergency_cases')->updateOrInsert(['dedupe_key' => $row['key']], [
                'patient_id' => $row['patient']->id, 'trigger_type_id' => $triggerId, 'urgency_id' => $row['urgency'], 'recording_id' => $recordingId,
                'status' => $row['status'], 'symptoms' => 'Demo report of chest discomfort and palpitations.', 'onset_at' => $now->copy()->subMinutes(25),
                'latitude' => 15.4909, 'longitude' => 73.8278, 'location_accuracy_m' => 15, 'location_recorded_at' => $now,
                'acknowledged_by' => $row['ack'] ? $clinician->id : null, 'acknowledged_at' => $row['ack'] ? $now->copy()->subMinutes(18) : null,
                'resolved_at' => null, 'version' => 1, 'created_at' => $now->copy()->subMinutes(25), 'updated_at' => $now,
            ]);
            $caseId = (int) DB::table('emergency_cases')->where('dedupe_key', $row['key'])->value('id');
            DB::table('emergency_case_events')->updateOrInsert(['emergency_case_id' => $caseId, 'event_type' => 'case_created'], ['actor_id' => $row['patient']->id, 'details' => json_encode(['demo' => true, 'urgency' => $row['status']]), 'created_at' => $now->copy()->subMinutes(25)]);
            if ($row['ack']) {
                DB::table('emergency_case_events')->updateOrInsert(['emergency_case_id' => $caseId, 'event_type' => 'case_acknowledged'], ['actor_id' => $clinician->id, 'details' => json_encode(['demo' => true]), 'created_at' => $now->copy()->subMinutes(18)]);
                if ($dispositionId) {
                    DB::table('emergency_triages')->updateOrInsert(['emergency_case_id' => $caseId, 'clinician_id' => $clinician->id], [
                        'recording_id' => $recordingId, 'disposition_id' => $dispositionId, 'clinical_note' => 'Demo triage: urgent in-person assessment recommended.', 'referral_recommended' => true, 'reviewed_at' => $now->copy()->subMinutes(15), 'created_at' => $now->copy()->subMinutes(15),
                    ]);
                }
                if ($facilityId) {
                    $serviceType = DB::table('referral_service_types')->where('code', 'emergency_care')->value('id');
                    DB::table('referrals')->updateOrInsert(['emergency_case_id' => $caseId], [
                        'patient_id' => $row['patient']->id, 'consultation_id' => null, 'destination_facility_id' => $facilityId, 'service_type_id' => $serviceType,
                        'clinical_summary' => 'Demo urgent referral for further assessment.', 'status' => 'submitted', 'submitted_by' => $clinician->id,
                        'accepted_at' => null, 'arrived_at' => null, 'closed_at' => null, 'cancellation_reason' => null, 'created_at' => $now->copy()->subMinutes(14), 'updated_at' => $now,
                    ]);
                    $referralId = (int) DB::table('referrals')->where('emergency_case_id', $caseId)->value('id');
                    DB::table('referral_events')->updateOrInsert(['referral_id' => $referralId, 'event_type' => 'submitted'], ['actor_id' => $clinician->id, 'reason' => 'Demo referral submitted for triage follow-up.', 'created_at' => $now->copy()->subMinutes(14)]);
                }
            }
        }
        $categoryId = (int) DB::table('share_data_categories')->where('code', 'ecg_waveform')->value('id');
        if ($recordingId && $categoryId) {
            $caseId = (int) DB::table('emergency_cases')->where('dedupe_key', 'demo-emergency-ack-001')->value('id');
            DB::table('share_grants')->updateOrInsert(['owner_id' => $patient->id, 'recipient_id' => $clinician->id, 'resource_type' => 'ecg_recording', 'resource_id' => $recordingId], [
                'category_id' => $categoryId, 'emergency_case_id' => $caseId, 'purpose' => 'Emergency triage review', 'expires_at' => $now->copy()->addHours(4), 'revoked_at' => null, 'created_at' => $now,
            ]);
            $grantId = (int) DB::table('share_grants')->where('owner_id', $patient->id)->where('recipient_id', $clinician->id)->where('resource_id', $recordingId)->value('id');
            DB::table('share_access_events')->updateOrInsert(['share_grant_id' => $grantId, 'accessed_by' => $clinician->id], ['accessed_at' => $now, 'purpose' => 'Emergency triage review', 'created_at' => $now]);
        }
    }

    private function seedSupport(User $patient, User $patientTwo, User $support, $now): void
    {
        $categoryId = (int) DB::table('support_categories')->where('code', 'account_help')->value('id');
        $priorityId = (int) DB::table('support_priorities')->where('code', 'normal')->value('id');
        if (! $categoryId || ! $priorityId) {
            return;
        }
        foreach ([[$patient, 'Unable to update profile details', 'open'], [$patientTwo, 'Question about consultation booking', 'resolved']] as [$requester, $subject, $state]) {
            DB::table('support_tickets')->updateOrInsert(['subject' => $subject], [
                'requester_id' => $requester->id, 'category_id' => $categoryId, 'priority_id' => $priorityId, 'subject' => $subject,
                'description' => 'Local demo support request used to show the ticket lifecycle.', 'assigned_to' => $support->id, 'state' => $state, 'created_at' => $now->copy()->subDays($state === 'open' ? 0 : 4), 'updated_at' => $now,
            ]);
            $ticketId = (int) DB::table('support_tickets')->where('subject', $subject)->value('id');
            DB::table('support_ticket_events')->updateOrInsert(['ticket_id' => $ticketId, 'event_type' => 'created'], ['actor_id' => $requester->id, 'note' => 'Ticket opened by demo user.', 'created_at' => $now->copy()->subDays($state === 'open' ? 0 : 4)]);
            DB::table('support_ticket_events')->updateOrInsert(['ticket_id' => $ticketId, 'event_type' => 'assigned'], ['actor_id' => $support->id, 'note' => 'Assigned to demo support officer.', 'created_at' => $now->copy()->subDays($state === 'open' ? 0 : 4)->addMinutes(5)]);
            if ($state === 'resolved') {
                DB::table('support_ticket_events')->updateOrInsert(['ticket_id' => $ticketId, 'event_type' => 'resolved'], ['actor_id' => $support->id, 'note' => 'Resolved after sharing booking instructions.', 'created_at' => $now->copy()->subDays(3)]);
            }
        }
    }

    private function seedFieldNetwork(User $agent, User $driver, User $admin, int $regionId, $now): void
    {
        $agentAppId = $this->application($agent, 'agent', null, $regionId, 'approved', $now);
        $driverAppId = $this->application($driver, 'driver', $agent->id, $regionId, 'agent_review', $now);
        foreach ([[$agentAppId, 'agent', $agent->id, 'verified'], [$driverAppId, 'driver', $driver->id, 'submitted']] as [$appId, $type, $ownerId, $documentState]) {
            $docs = DB::table('field_document_types')->where('application_type', $type)->where('is_active', true)->where('required', true)->orderBy('id')->get();
            if ($docs->isEmpty()) {
                $docs = DB::table('field_document_types')->where('application_type', $type)->where('is_active', true)->orderBy('id')->limit(1)->get();
            }
            foreach ($docs as $doc) {
                $fileName = 'demo-'.$type.'-'.$doc->code.'.txt';
                $path = 'demo/field-applications/'.$appId.'/'.$fileName;
                $content = 'DEMO ONLY - sample '.$type.' '.$doc->name.' for local workflow preview.';
                Storage::disk('local')->put($path, $content);
                $uploadId = (int) DB::table('uploads')->insertGetId(['owner_id' => $ownerId, 'purpose' => 'field_application_document', 'disk' => 'local', 'path' => $path, 'original_name' => $fileName, 'mime_type' => 'text/plain', 'size_bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'scan_status' => 'clean', 'upload_status' => 'stored', 'created_at' => $now, 'updated_at' => $now]);
                DB::table('field_application_documents')->updateOrInsert(['application_id' => $appId, 'document_type_id' => $doc->id, 'revision' => 1], ['upload_id' => $uploadId, 'state' => $documentState, 'created_at' => $now]);
            }
        }
        DB::table('field_application_decisions')->updateOrInsert(['application_id' => $agentAppId, 'stage' => 'final'], ['decision' => 'approve', 'reason_id' => null, 'note' => 'Local demo application approved after document review.', 'reviewer_id' => $admin->id, 'decided_at' => $now->copy()->subDays(2), 'created_at' => $now->copy()->subDays(2)]);
        DB::table('field_application_decisions')->updateOrInsert(['application_id' => $driverAppId, 'stage' => 'application'], ['decision' => 'submitted', 'reason_id' => null, 'note' => 'Local demo driver application submitted and awaiting agent review.', 'reviewer_id' => $driver->id, 'decided_at' => $now->copy()->subDays(3), 'created_at' => $now->copy()->subDays(3)]);
    }

    private function application(User $user, string $type, ?int $sponsor, int $regionId, string $state, $now): int
    {
        DB::table('field_applications')->updateOrInsert(['user_id' => $user->id, 'application_type' => $type], [
            'sponsor_agent_id' => $sponsor, 'region_id' => $regionId, 'operating_area' => 'Panaji and nearby communities', 'address' => 'Local demo address, Goa',
            'state' => $state, 'submitted_at' => $now->copy()->subDays(3), 'declaration_accepted_at' => $now->copy()->subDays(3), 'final_decided_at' => $state === 'approved' ? $now->copy()->subDays(2) : null, 'created_at' => $now->copy()->subDays(3), 'updated_at' => $now,
        ]);

        return (int) DB::table('field_applications')->where('user_id', $user->id)->where('application_type', $type)->value('id');
    }

    private function seedCommunications(array $users, $now): void
    {
        foreach ([['care_updates', 'Care updates'], ['account_security', 'Account security'], ['support_updates', 'Support updates']] as [$code, $name]) {
            DB::table('notification_categories')->updateOrInsert(['code' => $code], ['name' => $name, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        $categoryId = (int) DB::table('notification_categories')->where('code', 'care_updates')->value('id');
        $templateId = (int) DB::table('notification_templates')->where('code', 'consultation.requested')->value('id');
        foreach ($users as $user) {
            if ($categoryId) {
                DB::table('notification_preferences')->updateOrInsert(['user_id' => $user->id, 'category_id' => $categoryId, 'channel' => 'email'], ['enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
            $eventKey = 'demo-welcome-'.$user->id;
            DB::table('notification_deliveries')->updateOrInsert(['user_id' => $user->id, 'event_key' => $eventKey, 'channel' => 'email'], ['template_id' => $templateId ?: null, 'state' => 'delivered', 'provider_reference' => 'demo-mail-'.$user->id, 'delivered_at' => $now->copy()->subDays(6), 'error_code' => null, 'created_at' => $now->copy()->subDays(6)]);
            DB::table('notifications')->updateOrInsert(['type' => 'demo.care_update', 'notifiable_type' => User::class, 'notifiable_id' => $user->id], ['id' => (string) Str::uuid(), 'data' => json_encode(['title' => 'Welcome to ENERSCI demo', 'message' => 'Your local demo account is ready.']), 'read_at' => null, 'created_at' => $now->copy()->subDays(6), 'updated_at' => $now->copy()->subDays(6)]);
        }
        DB::table('outbox_messages')->updateOrInsert(['event_type' => 'demo.workflow.seeded', 'resource_type' => 'demo', 'resource_id' => 'full-workflows'], ['payload' => json_encode(['local_demo' => true, 'users' => count($users)]), 'available_at' => $now, 'processed_at' => $now, 'attempts' => 1, 'created_at' => $now]);
    }

    private function seedFinance(User $admin, User $clinician, ?object $consultation, int $tierId, int $modeId, int $currencyId, User $finance, $now): void
    {
        if (! $consultation || ! $tierId || ! $modeId || ! $currencyId) {
            return;
        }
        $providerId = (int) DB::table('payment_providers')->where('code', 'simulated')->value('id');
        if (! $providerId) {
            DB::table('payment_providers')->insert(['code' => 'simulated', 'name' => 'Local Simulated Payment Provider', 'environment' => 'sandbox', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            $providerId = (int) DB::table('payment_providers')->where('code', 'simulated')->value('id');
        }
        DB::table('payment_methods')->updateOrInsert(['code' => 'demo-card'], ['name' => 'Demo card', 'provider_id' => $providerId, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $methodId = (int) DB::table('payment_methods')->where('code', 'demo-card')->value('id');
        DB::table('subscription_plans')->updateOrInsert(['code' => 'demo-monthly'], ['name' => 'Demo monthly care', 'currency_id' => $currencyId, 'amount_minor' => 9900, 'duration_days' => 30, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $planId = (int) DB::table('subscription_plans')->where('code', 'demo-monthly')->value('id');
        DB::table('subscription_entitlements')->updateOrInsert(['plan_id' => $planId, 'code' => 'consultation_access'], ['value' => '1', 'is_active' => true, 'created_at' => $now]);
        $quoteValues = ['currency_id' => $currencyId, 'amount_minor' => 2500, 'tariff_version' => 'demo-2026-01', 'checksum' => hash('sha256', 'demo-quote-'.$consultation->id), 'expires_at' => $now->copy()->addDays(7), 'created_at' => $now->copy()->subDays(9)];
        DB::table('quotes')->updateOrInsert(['consultation_id' => $consultation->id], $quoteValues);
        $quoteId = (int) DB::table('quotes')->where('consultation_id', $consultation->id)->value('id');
        DB::table('quote_items')->updateOrInsert(['quote_id' => $quoteId, 'code' => 'video_consult'], ['description' => 'Video consultation', 'amount_minor' => 2500, 'created_at' => $now->copy()->subDays(9)]);
        DB::table('consultations')->where('id', $consultation->id)->update(['quote_id' => $quoteId]);
        DB::table('payment_attempts')->updateOrInsert(['idempotency_key' => 'demo-payment-'.$quoteId], [
            'quote_id' => $quoteId, 'provider_id' => $providerId, 'method_id' => $methodId, 'external_reference' => 'DEMO-PAY-'.$quoteId,
            'amount_minor' => 2500, 'currency_id' => $currencyId, 'state' => 'succeeded', 'provider_status' => 'success', 'created_at' => $now->copy()->subDays(9), 'updated_at' => $now->copy()->subDays(9),
        ]);
        $paymentId = (int) DB::table('payment_attempts')->where('idempotency_key', 'demo-payment-'.$quoteId)->value('id');
        DB::table('payment_provider_events')->updateOrInsert(['provider_id' => $providerId, 'event_id' => 'demo-event-'.$paymentId], ['payment_attempt_id' => $paymentId, 'signature_valid' => true, 'outcome' => 'payment_succeeded', 'payload' => json_encode(['demo' => true, 'amount_minor' => 2500]), 'received_at' => $now->copy()->subDays(9), 'reconciliation_state' => 'matched', 'created_at' => $now->copy()->subDays(9)]);
        DB::table('receipts')->updateOrInsert(['payment_attempt_id' => $paymentId], ['receipt_number' => 'DEMO-RCPT-'.str_pad((string) $paymentId, 6, '0', STR_PAD_LEFT), 'issued_at' => $now->copy()->subDays(9), 'upload_id' => null, 'created_at' => $now->copy()->subDays(9)]);
        DB::table('ledger_entries')->updateOrInsert(['reference' => 'demo-payment-revenue-'.$paymentId], ['consultation_id' => $consultation->id, 'payment_attempt_id' => $paymentId, 'entry_type' => 'consultation_revenue', 'amount_minor' => 2500, 'currency_id' => $currencyId, 'occurred_at' => $now->copy()->subDays(9), 'created_at' => $now->copy()->subDays(9)]);
        DB::table('ledger_entries')->updateOrInsert(['reference' => 'demo-clinician-share-'.$paymentId], ['consultation_id' => $consultation->id, 'payment_attempt_id' => $paymentId, 'entry_type' => 'clinician_share', 'amount_minor' => 2000, 'currency_id' => $currencyId, 'occurred_at' => $now->copy()->subDays(9), 'created_at' => $now->copy()->subDays(9)]);
        $ledgerId = (int) DB::table('ledger_entries')->where('reference', 'demo-clinician-share-'.$paymentId)->value('id');
        DB::table('settlement_batches')->updateOrInsert(['clinician_id' => $clinician->id, 'period_start' => $now->copy()->subDays(30)->toDateString(), 'period_end' => $now->copy()->subDay()->toDateString()], [
            'currency_id' => $currencyId, 'state' => 'approved', 'total_minor' => 2000, 'approved_by' => $finance->id, 'submitted_at' => $now->copy()->subDays(2), 'paid_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $batchId = (int) DB::table('settlement_batches')->where('clinician_id', $clinician->id)->where('period_start', $now->copy()->subDays(30)->toDateString())->value('id');
        DB::table('settlement_entries')->updateOrInsert(['settlement_batch_id' => $batchId, 'ledger_entry_id' => $ledgerId], []);
        DB::table('subscriptions')->updateOrInsert(['user_id' => $consultation->patient_id, 'plan_id' => $planId], ['state' => 'active', 'starts_at' => $now->copy()->subDays(10), 'ends_at' => $now->copy()->addDays(20), 'payment_attempt_id' => $paymentId, 'created_at' => $now->copy()->subDays(10), 'updated_at' => $now]);
        $subscriptionId = (int) DB::table('subscriptions')->where('user_id', $consultation->patient_id)->where('plan_id', $planId)->value('id');
        DB::table('subscription_events')->updateOrInsert(['subscription_id' => $subscriptionId, 'event_type' => 'activated'], ['details' => json_encode(['demo' => true, 'source' => 'successful payment']), 'created_at' => $now->copy()->subDays(10)]);
    }

    private function seedGovernance(User $admin, User $patient, int $regionId, $now): void
    {
        DB::table('application_decision_reasons')->updateOrInsert(['code' => 'demo_documents_verified'], ['name' => 'Demo documents verified', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('decline_reason_codes')->updateOrInsert(['code' => 'demo_missing_information'], ['name' => 'Demo information required', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('export_formats')->updateOrInsert(['code' => 'csv'], ['name' => 'CSV', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('export_formats')->updateOrInsert(['code' => 'pdf'], ['name' => 'PDF', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('policy_types')->updateOrInsert(['code' => 'privacy_notice'], ['name' => 'Privacy notice', 'requires_acceptance' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('policy_types')->updateOrInsert(['code' => 'terms_of_service'], ['name' => 'Terms of service', 'requires_acceptance' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $localeId = (int) DB::table('locales')->orderBy('id')->value('id');
        if ($localeId) {
            foreach (DB::table('policy_types')->whereIn('code', ['privacy_notice', 'terms_of_service'])->get() as $type) {
                DB::table('policies')->updateOrInsert(['policy_type_id' => $type->id, 'locale_id' => $localeId, 'version' => 'demo-1'], ['content' => 'DEMO ONLY. This sample policy exists to illustrate the local consent workflow.', 'content_digest' => hash('sha256', 'demo-policy-'.$type->code), 'state' => 'published', 'published_at' => $now->copy()->subDays(30), 'created_at' => $now->copy()->subDays(30), 'updated_at' => $now]);
                $policyId = (int) DB::table('policies')->where('policy_type_id', $type->id)->where('locale_id', $localeId)->where('version', 'demo-1')->value('id');
                DB::table('consents')->updateOrInsert(['user_id' => $patient->id, 'policy_id' => $policyId], ['channel' => 'web', 'method' => 'checkbox', 'accepted_at' => $now->copy()->subDays(29), 'withdrawn_at' => null, 'created_at' => $now->copy()->subDays(29)]);
            }
        }
        $region = DB::table('regions')->where('id', $regionId)->first();
        if ($region) {
            DB::table('districts')->updateOrInsert(['region_id' => $regionId, 'code' => 'DEMO-PANAJI'], ['name' => 'Demo Panaji District', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function seedExportsAndAudit(User $admin, User $patient, $now): void
    {
        $formatId = (int) DB::table('export_formats')->where('code', 'csv')->value('id');
        if ($formatId) {
            DB::table('export_requests')->updateOrInsert(['requester_id' => $admin->id, 'resource_type' => 'patients', 'reason' => 'Local demo export preview'], ['filters' => json_encode(['status' => 'active']), 'format_id' => $formatId, 'state' => 'completed', 'upload_id' => null, 'expires_at' => $now->copy()->addDays(7), 'created_at' => $now->copy()->subDay(), 'updated_at' => $now]);
        }
        foreach ([['demo.users.seeded', 'user', (string) $patient->id], ['demo.configuration.ready', 'demo', 'local-workflows']] as [$action, $resource, $id]) {
            DB::table('audit_events')->updateOrInsert(['action' => $action, 'resource_type' => $resource, 'resource_id' => $id], ['actor_id' => $admin->id, 'purpose' => 'Local demo audit trail.', 'ip_address' => '127.0.0.1', 'trace_id' => 'demo-seed-'.Str::uuid(), 'details' => json_encode(['demo' => true]), 'created_at' => $now]);
        }
    }

    private function seedCareOperations(User $patient, User $patientTwo, User $clinician, User $admin, int $facilityId, ?object $consultation, ?object $recording, $now): void
    {
        $relationshipTypeId = (int) DB::table('relationship_types')->where('code', 'spouse')->value('id');
        if ($relationshipTypeId) {
            DB::table('patient_relationships')->updateOrInsert(['patient_id' => $patient->id, 'related_patient_id' => $patientTwo->id], ['relationship_type_id' => $relationshipTypeId, 'created_by' => $patient->id, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($consultation) {
            DB::table('consultation_assignments')->updateOrInsert(['consultation_id' => $consultation->id, 'clinician_id' => $clinician->id], ['assigned_by' => $admin->id, 'state' => 'completed', 'reason' => 'Local demo assignment', 'assigned_at' => $now->copy()->subDays(9), 'ended_at' => $now->copy()->subDays(9)->addMinutes(30), 'created_at' => $now->copy()->subDays(9)]);
            DB::table('consultation_events')->updateOrInsert(['consultation_id' => $consultation->id, 'event_type' => 'demo_lifecycle', 'version' => 1], ['from_state' => 'requested', 'to_state' => $consultation->state, 'actor_id' => $clinician->id, 'reason' => 'Local demo lifecycle event', 'created_at' => $now->copy()->subDays(9)]);
            DB::table('consultation_sessions')->updateOrInsert(['consultation_id' => $consultation->id, 'provider' => 'demo_video'], ['provider_room_ref' => 'DEMO-ROOM-'.$consultation->id, 'state' => 'ended', 'starts_at' => $now->copy()->subDays(9), 'ends_at' => $now->copy()->subDays(9)->addMinutes(30), 'created_at' => $now->copy()->subDays(9), 'updated_at' => $now->copy()->subDays(9)->addMinutes(30)]);
            $sessionId = (int) DB::table('consultation_sessions')->where('consultation_id', $consultation->id)->where('provider', 'demo_video')->value('id');
            DB::table('consultation_session_events')->updateOrInsert(['session_id' => $sessionId, 'event_type' => 'participant_joined', 'user_id' => $patient->id], ['provider_at' => $now->copy()->subDays(9), 'connectivity_state' => 'connected', 'reason' => 'Demo patient joined video visit.', 'created_at' => $now->copy()->subDays(9)]);
            DB::table('consultation_session_events')->updateOrInsert(['session_id' => $sessionId, 'event_type' => 'session_ended', 'user_id' => $clinician->id], ['provider_at' => $now->copy()->subDays(9)->addMinutes(30), 'connectivity_state' => 'ended', 'reason' => 'Demo consultation completed.', 'created_at' => $now->copy()->subDays(9)->addMinutes(30)]);
        }
        if ($recording) {
            $path = 'demo/ecg/'.$recording->recording_uuid.'.csv';
            $content = "seconds,lead_ii_mv\n0.000,0.10\n0.004,0.12\n0.008,0.08\n0.012,-0.15\n0.016,0.30\n";
            Storage::disk('local')->put($path, $content);
            $uploadId = (int) DB::table('uploads')->insertGetId(['owner_id' => $patient->id, 'purpose' => 'ecg_waveform', 'disk' => 'local', 'path' => $path, 'original_name' => 'demo-waveform.csv', 'mime_type' => 'text/csv', 'size_bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'scan_status' => 'clean', 'upload_status' => 'stored', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('ecg_recording_artifacts')->updateOrInsert(['recording_id' => $recording->id, 'artifact_type' => 'waveform'], ['upload_id' => $uploadId, 'created_at' => $now]);
            $messageId = (int) DB::table('consultation_messages')->where('client_message_id', 'demo-consultation-message-001')->value('id');
            if ($messageId) {
                DB::table('consultation_message_attachments')->updateOrInsert(['message_id' => $messageId, 'upload_id' => $uploadId], []);
            }
        }
        if ($facilityId) {
            $vendorId = (int) DB::table('device_vendors')->where('code', 'demo-postman-vendor')->value('id');
            $modelId = (int) DB::table('device_models')->where('vendor_id', $vendorId)->where('code', 'demo-ecg-model')->value('id');
            if ($vendorId && $modelId) {
                DB::table('devices')->updateOrInsert(['serial_number' => 'DEMO-FACILITY-ECG-001'], ['vendor_id' => $vendorId, 'model_id' => $modelId, 'vendor_device_id' => 'DEMO-FACILITY-DEVICE-001', 'firmware' => '1.0-demo', 'stock_status' => 'assigned', 'created_at' => $now, 'updated_at' => $now]);
                $deviceId = (int) DB::table('devices')->where('serial_number', 'DEMO-FACILITY-ECG-001')->value('id');
                DB::table('facility_device_assignments')->updateOrInsert(['facility_id' => $facilityId, 'device_id' => $deviceId], ['custodian_id' => $clinician->id, 'status' => 'active', 'assigned_at' => $now->copy()->subDays(10), 'decommissioned_at' => null, 'decommission_reason' => null, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    private function seedAuxiliaryFlows(User $patient, User $patientTwo, User $clinician, User $admin, int $tierId, int $regionId, ?object $recording, $now): void
    {
        if ($tierId && $regionId) {
            DB::table('commission_rules')->updateOrInsert(['service_tier_id' => $tierId, 'region_id' => $regionId, 'effective_from' => $now->copy()->subDays(30)], ['percent_basis_points' => 2000, 'effective_to' => null, 'created_by' => $admin->id, 'created_at' => $now->copy()->subDays(30)]);
        }
        $modelId = (int) DB::table('device_models')->where('code', 'demo-ecg-model')->value('id');
        if ($modelId) {
            DB::table('ecg_device_profiles')->updateOrInsert(['model_id' => $modelId, 'profile_version' => 'demo-1'], ['min_firmware' => '1.0', 'max_firmware' => null, 'lead_configuration' => 'Lead II', 'sampling_rate_min' => 250, 'sampling_rate_max' => 500, 'format_code' => 'csv', 'is_active' => true, 'effective_from' => $now->copy()->subDays(30), 'effective_to' => null, 'created_at' => $now, 'updated_at' => $now]);
        }
        if ($recording) {
            DB::table('ecg_upload_attempts')->updateOrInsert(['recording_id' => $recording->id, 'attempt_number' => 1], ['state' => 'failed', 'error_code' => 'network_timeout', 'started_at' => $now->copy()->subDays(4)->subMinutes(3), 'completed_at' => $now->copy()->subDays(4)->subMinutes(2), 'created_at' => $now->copy()->subDays(4)->subMinutes(3)]);
            DB::table('ecg_upload_attempts')->updateOrInsert(['recording_id' => $recording->id, 'attempt_number' => 2], ['state' => 'completed', 'error_code' => null, 'started_at' => $now->copy()->subDays(4)->subMinutes(1), 'completed_at' => $now->copy()->subDays(4), 'created_at' => $now->copy()->subDays(4)->subMinutes(1)]);
        }
        DB::table('slot_holds')->updateOrInsert(['patient_id' => $patientTwo->id, 'clinician_id' => $clinician->id, 'starts_at' => $now->copy()->addDay()->setTime(10, 0)], ['created_by' => $patientTwo->id, 'service_tier_id' => $tierId, 'booking_type' => 'scheduled', 'ends_at' => $now->copy()->addDay()->setTime(10, 30), 'expires_at' => $now->copy()->addHours(2), 'state' => 'held', 'created_at' => $now, 'updated_at' => $now, 'consultation_id' => null, 'timezone' => 'Asia/Kolkata']);
        $localeId = (int) DB::table('locales')->where('code', 'en')->value('id');
        if ($localeId) {
            DB::table('translation_entries')->updateOrInsert(['namespace' => 'admin_web.dashboard', 'translation_key' => 'demo_welcome_title', 'locale_id' => $localeId, 'version' => 1], ['source_value' => 'Welcome to ENERSCI', 'value' => 'Welcome to ENERSCI', 'translator_note' => 'Local demo translation fixture.', 'state' => 'published', 'updated_by' => $admin->id, 'created_at' => $now, 'updated_at' => $now]);
        }
        $pushToken = 'demo-fcm-token-local-'.$patient->id;
        DB::table('push_devices')->updateOrInsert(['token_hash' => hash('sha256', $pushToken)], ['user_id' => $patient->id, 'app_code' => 'patient_mobile_app', 'platform' => 'android', 'device_name' => 'Demo Android device', 'token_encrypted' => Crypt::encryptString($pushToken), 'last_seen_at' => $now, 'revoked_at' => null, 'created_at' => $now, 'updated_at' => $now]);
        $payment = DB::table('payment_attempts')->where('idempotency_key', 'like', 'demo-payment-%')->orderBy('id')->first();
        if ($payment) {
            DB::table('refunds')->updateOrInsert(['payment_attempt_id' => $payment->id], ['amount_minor' => 500, 'reason' => 'Local demo partial refund request.', 'state' => 'pending', 'provider_refund_id' => null, 'approved_by' => null, 'completed_at' => null, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
