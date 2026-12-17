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
        Schema::create('notification_event_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 120)->unique();
            $table->string('module_name', 80);
            $table->string('event_name', 180);
            $table->text('recipient_rule');
            $table->json('channels');
            $table->json('available_channels');
            $table->string('provider_note', 255)->nullable();
            $table->boolean('dispatch_configured')->default(true);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        $events = [
            ['user.invitation_sent', 'User Access', 'Staff invitation sent or invitation resent', 'Invited staff member', ['email'], ['email']],
            ['user.access_approved', 'User Access', 'Staff access approved by an admin', 'Approved staff member', ['email'], ['email']],
            ['account.password_reset_requested', 'Account', 'Password reset requested', 'Account owner', ['email'], ['email']],
            ['clinician.application_submitted', 'Clinician Onboarding', 'Clinician application submitted', 'Admins', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['clinician.credential_reviewed', 'Clinician Onboarding', 'Clinician credential reviewed', 'Clinician whose credential was reviewed', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['consultation.requested', 'Consultations', 'Consultation requested', 'Admins; assigned clinician too if selected during booking', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['consultation.assigned', 'Consultations', 'Consultation assigned', 'Assigned clinician', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['consultation.accepted', 'Consultations', 'Clinician accepts consultation', 'Patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['consultation.declined', 'Consultations', 'Clinician declines consultation', 'Admins and patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['clinical_report.released', 'Clinical Reports', 'Report released', 'Patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.created', 'Emergencies', 'Emergency case created by a patient or operations staff', 'Admins and all verified clinicians', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.assigned', 'Emergencies', 'Clinician assigned to an emergency', 'Patient and assigned clinician', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.ecg_shared', 'Emergencies', 'ECG recording shared', 'Selected clinician', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.acknowledged', 'Emergencies', 'Emergency case acknowledged', 'Patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.triaged', 'Emergencies', 'Emergency case triaged', 'Patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['emergency.resolved', 'Emergencies', 'Emergency case resolved', 'Patient', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['referral.submitted', 'Referrals', 'Referral submitted', 'Patient and active admins at the destination facility', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['referral.updated', 'Referrals', 'Referral updated', 'Patient, referral submitter, and active admins at the destination facility', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['support_ticket.created', 'Support', 'Support ticket created by a user or on behalf of a requester', 'Admins, patient support staff, requester when applicable', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['support_ticket.updated', 'Support', 'Requester closes a support ticket or support staff updates a ticket', 'Admins, patient support staff, requester as applicable', ['in_app', 'email', 'push'], ['in_app', 'email', 'push']],
            ['communication.manual', 'Communications', 'Admin sends a manual message', 'Selected patient, selected cardiologist, regional group, or platform users', ['email', 'push'], ['email', 'push']],
            ['consultation.cancelled', 'Consultations', 'Patient cancels consultation', 'No automatic recipient notification (disabled by default)', [], ['in_app', 'email', 'push']],
        ];

        $now = now();
        foreach ($events as [$key, $module, $name, $recipients, $channels, $available]) {
            DB::table('notification_event_settings')->insert([
                'event_key' => $key,
                'module_name' => $module,
                'event_name' => $name,
                'recipient_rule' => $recipients,
                'channels' => json_encode($channels, JSON_THROW_ON_ERROR),
                'available_channels' => json_encode($available, JSON_THROW_ON_ERROR),
                'provider_note' => $key === 'consultation.cancelled' ? 'No automatic recipient notification is currently configured.' : null,
                'dispatch_configured' => $key !== 'consultation.cancelled',
                'enabled' => $key !== 'consultation.cancelled',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_event_settings');
    }
};
