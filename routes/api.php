<?php

use App\Http\Controllers\Api\V1\AdminAccountController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AdminExportController;
use App\Http\Controllers\Api\V1\AdminModulePermissionController;
use App\Http\Controllers\Api\V1\AdminOperationsController;
use App\Http\Controllers\Api\V1\AdminTranslationController;
use App\Http\Controllers\Api\V1\AgentApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClinicalReportController;
use App\Http\Controllers\Api\V1\ClinicianEarningsController;
use App\Http\Controllers\Api\V1\ClinicianOnboardingController;
use App\Http\Controllers\Api\V1\ConsultationController;
use App\Http\Controllers\Api\V1\ConsultationSchedulingController;
use App\Http\Controllers\Api\V1\ConsultationWorkflowController;
use App\Http\Controllers\Api\V1\ContentTranslationController;
use App\Http\Controllers\Api\V1\CoreMasterController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\DriverApplicationController;
use App\Http\Controllers\Api\V1\EcgRecordingController;
use App\Http\Controllers\Api\V1\EcgSharingController;
use App\Http\Controllers\Api\V1\EmergencyController;
use App\Http\Controllers\Api\V1\FacilityController;
use App\Http\Controllers\Api\V1\FamilyMemberController;
use App\Http\Controllers\Api\V1\FaqController;
use App\Http\Controllers\Api\V1\FieldApplicationController;
use App\Http\Controllers\Api\V1\MedicalItemController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Api\V1\PatientAdministrationController;
use App\Http\Controllers\Api\V1\PatientProfileController;
use App\Http\Controllers\Api\V1\PlatformConfigurationController;
use App\Http\Controllers\Api\V1\PolicyController;
use App\Http\Controllers\Api\V1\PrivacyDataRightsController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SupportTicketController;
use App\Services\EnforcePlatformSessionTimeout;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/admin/bootstrap', [AdminAccountController::class, 'bootstrap'])->middleware('throttle:3,1');

    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
    });

    Route::post('/forgot-password', [PasswordRecoveryController::class, 'sendResetToken'])->middleware('throttle:5,1');
    Route::post('/reset-password', [PasswordRecoveryController::class, 'resetPassword'])->middleware('throttle:5,1');

    Route::get('/faqs', [FaqController::class, 'index']);
    Route::get('/locales', [AdminTranslationController::class, 'locales']);
    Route::get('/translations', [AdminTranslationController::class, 'catalogue']);
    Route::get('/translations/{locale}', [AdminTranslationController::class, 'catalogue']);

    Route::middleware([EnforcePlatformSessionTimeout::class, 'auth:sanctum'])->group(function (): void {
        Route::post('/me/onboarding/mfa', [AuthController::class, 'completeOnboardingMfa'])->middleware('ability:onboarding');
        Route::post('/me/onboarding/mfa/setup', [AuthController::class, 'setupOnboardingMfa'])->middleware('ability:onboarding');
        Route::post('/me/mfa/verify', [AuthController::class, 'verifyMfaChallenge'])->middleware('ability:mfa-challenge');

        Route::middleware(['ability:platform', 'module.permission'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'me']);
            Route::patch('/me/locale', [AuthController::class, 'updateLocale']);
            Route::get('/me/permissions', [AdminModulePermissionController::class, 'currentUserPermissions']);
            Route::post('/logout', [AuthController::class, 'logout']);

            Route::get('/me/support-tickets', [SupportTicketController::class, 'index']);
            Route::post('/me/support-tickets', [SupportTicketController::class, 'store'])->middleware('throttle:5,1');
            Route::get('/me/support-tickets/{ticket}', [SupportTicketController::class, 'show']);
            Route::post('/me/support-tickets/{ticket}/close', [SupportTicketController::class, 'close']);

            Route::get('/admin/faqs', [FaqController::class, 'adminIndex']);
            Route::post('/admin/faqs', [FaqController::class, 'store']);
            Route::get('/admin/faqs/{faq}', [FaqController::class, 'show']);
            Route::patch('/admin/faqs/{faq}', [FaqController::class, 'update']);
            Route::get('/admin/support-tickets', [SupportTicketController::class, 'adminIndex']);
            Route::post('/admin/support-tickets', [SupportTicketController::class, 'adminStore'])->middleware('throttle:10,1');
            Route::get('/admin/support-tickets/{ticket}', [SupportTicketController::class, 'adminShow']);
            Route::post('/admin/support-tickets/{ticket}/responses', [SupportTicketController::class, 'respond']);

            Route::get('/me/notifications', [NotificationController::class, 'inbox']);
            Route::post('/me/notifications/{notification}/read', [NotificationController::class, 'markRead']);
            Route::post('/me/push-devices', [NotificationController::class, 'registerDevice']);
            Route::delete('/me/push-devices/{device}', [NotificationController::class, 'revokeDevice']);

            Route::get('/admin/dashboard', [AdminDashboardController::class, 'index']);
            Route::post('/admin/admins', [AdminAccountController::class, 'createAdmin']);
            Route::post('/admin/coordinators', [AdminAccountController::class, 'createCoordinator']);
            Route::get('/admin/roles', [AdminAccountController::class, 'roles']);
            Route::get('/admin/modules', [AdminModulePermissionController::class, 'modules']);
            Route::get('/admin/content-translations/{type}/{id}', [ContentTranslationController::class, 'show']);
            Route::put('/admin/content-translations/{type}/{id}', [ContentTranslationController::class, 'update']);
            Route::post('/admin/modules', [AdminModulePermissionController::class, 'createModule']);
            Route::patch('/admin/modules/{module}', [AdminModulePermissionController::class, 'updateModule']);
            Route::get('/admin/roles/{role}/module-permissions', [AdminModulePermissionController::class, 'rolePermissions']);
            Route::put('/admin/roles/{role}/module-permissions', [AdminModulePermissionController::class, 'saveRolePermissions']);
            Route::get('/admin/specialists', [AdminOperationsController::class, 'specialists']);
            Route::get('/admin/routing-rules', [AdminOperationsController::class, 'routingRules']);
            Route::put('/admin/routing-rules', [AdminOperationsController::class, 'saveRoutingRules']);
            Route::get('/admin/clinicians', [AdminOperationsController::class, 'clinicians']);
            Route::get('/admin/clinicians/{clinician}/assignment-options', [AdminOperationsController::class, 'clinicianAssignmentOptions']);
            Route::put('/admin/clinicians/{clinician}/assignments', [AdminOperationsController::class, 'updateClinicianAssignments']);
            Route::get('/admin/clinicians/{clinician}', [AdminOperationsController::class, 'clinician']);
            Route::get('/admin/users', [AdminOperationsController::class, 'users']);
            Route::post('/admin/users', [AdminOperationsController::class, 'storeUser']);
            Route::post('/admin/user-invitations', [AdminOperationsController::class, 'inviteUser']);
            Route::post('/admin/users/{user}/approve', [AdminOperationsController::class, 'approveUser']);
            Route::post('/admin/users/{user}/resend-invitation', [AdminOperationsController::class, 'resendUserInvitation']);
            Route::get('/admin/users/{user}', [AdminOperationsController::class, 'showUser']);
            Route::patch('/admin/users/{user}', [AdminOperationsController::class, 'updateUser']);
            Route::get('/admin/permissions', [AdminOperationsController::class, 'permissions']);
            Route::post('/admin/roles', [AdminOperationsController::class, 'storeRole']);
            Route::patch('/admin/roles/{role}', [AdminOperationsController::class, 'updateRole']);
            Route::put('/admin/roles/{role}/permissions', [AdminOperationsController::class, 'updateRolePermissions']);
            Route::get('/admin/audit-events', [AdminOperationsController::class, 'auditEvents']);
            Route::get('/admin/settings', [AdminOperationsController::class, 'settings']);
            Route::post('/admin/settings', [AdminOperationsController::class, 'saveSetting']);
            Route::get('/admin/platform-configuration', [PlatformConfigurationController::class, 'show']);
            Route::put('/admin/platform-configuration', [PlatformConfigurationController::class, 'update']);
            Route::get('/admin/translations/coverage', [AdminTranslationController::class, 'coverage']);
            Route::get('/admin/translations', [AdminTranslationController::class, 'index']);
            Route::post('/admin/translations', [AdminTranslationController::class, 'store']);
            Route::patch('/admin/translations/{entry}', [AdminTranslationController::class, 'updateDraft']);
            Route::post('/admin/translations/{entry}/publish', [AdminTranslationController::class, 'publish']);
            Route::get('/admin/integrations', [AdminOperationsController::class, 'integrations']);
            Route::post('/admin/integrations', [AdminOperationsController::class, 'saveIntegration']);
            Route::patch('/admin/integrations/{integration}', [AdminOperationsController::class, 'saveIntegration']);
            Route::post('/admin/integrations/{integration}/test', [AdminOperationsController::class, 'testIntegration']);
            Route::post('/admin/exports', [AdminExportController::class, 'store']);
            Route::get('/admin/export-requests', [AdminExportController::class, 'index']);

            Route::get('/admin/notification-templates', [NotificationController::class, 'templates']);
            Route::post('/admin/notification-templates', [NotificationController::class, 'storeTemplate']);
            Route::patch('/admin/notification-templates/{template}', [NotificationController::class, 'updateTemplate']);
            Route::post('/admin/notification-templates/{template}/publish', [NotificationController::class, 'publishTemplate']);
            Route::post('/admin/notification-templates/{template}/test', [NotificationController::class, 'testTemplate']);
            Route::get('/admin/notification-deliveries', [NotificationController::class, 'deliveries']);
            Route::get('/admin/communications/summary', [NotificationController::class, 'communicationSummary']);
            Route::post('/admin/communications', [NotificationController::class, 'sendCommunication']);
            Route::get('/admin/notification-event-settings', [NotificationController::class, 'eventSettings']);
            Route::put('/admin/notification-event-settings', [NotificationController::class, 'saveEventSettings']);

            Route::get('/policies', [PatientAdministrationController::class, 'policies']);
            Route::get('/policies/{key}', [PatientAdministrationController::class, 'showPolicy']);
            Route::get('/me/consents', [PatientAdministrationController::class, 'myConsents']);
            Route::post('/me/consents', [PatientAdministrationController::class, 'acceptConsent']);
            Route::post('/me/consents/{consent}/withdraw', [PatientAdministrationController::class, 'withdrawConsent']);
            Route::post('/me/data-rights-requests', [PrivacyDataRightsController::class, 'store'])->middleware('throttle:5,1');
            Route::get('/me/data-rights-requests', [PrivacyDataRightsController::class, 'index']);
            Route::get('/me/data-rights-requests/{dataRightsRequest}', [PrivacyDataRightsController::class, 'show']);
            Route::get('/subscription-plans', [SubscriptionController::class, 'plans']);
            Route::get('/me/subscriptions', [SubscriptionController::class, 'index']);
            Route::post('/me/subscriptions', [SubscriptionController::class, 'store'])->middleware('throttle:10,1');
            Route::post('/me/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel']);
            Route::get('/me/entitlements', [SubscriptionController::class, 'entitlements']);
            Route::get('/me/emergency-contacts', [PatientAdministrationController::class, 'emergencyContacts']);
            Route::post('/me/emergency-contacts', [PatientAdministrationController::class, 'storeEmergencyContact']);
            Route::patch('/me/emergency-contacts/{contact}', [PatientAdministrationController::class, 'updateEmergencyContact']);
            Route::delete('/me/emergency-contacts/{contact}', [PatientAdministrationController::class, 'deleteEmergencyContact']);
            Route::get('/me/family-members', [FamilyMemberController::class, 'index']);
            Route::post('/me/family-members', [FamilyMemberController::class, 'store']);

            Route::get('/me/earnings', [ClinicianEarningsController::class, 'earnings']);
            Route::get('/me/settlements', [ClinicianEarningsController::class, 'settlements']);
            Route::post('/me/settlement-requests', [ClinicianEarningsController::class, 'requestSettlement']);

            Route::get('/me/consultations', [ConsultationController::class, 'index']);
            Route::post('/consultations', [ConsultationController::class, 'store']);
            Route::get('/specialists', [ConsultationSchedulingController::class, 'specialists']);
            Route::get('/specialists/{clinician}/slots', [ConsultationSchedulingController::class, 'slots']);
            Route::put('/me/availability', [ConsultationSchedulingController::class, 'updateAvailability']);
            Route::post('/me/slot-holds', [ConsultationSchedulingController::class, 'holdSlot']);
            Route::delete('/me/slot-holds/{slotHold}', [ConsultationSchedulingController::class, 'releaseSlot']);
            Route::post('/consultations/{consultation}/cancel', [ConsultationController::class, 'cancel']);
            Route::get('/admin/consultations', [ConsultationController::class, 'adminRequests']);
            Route::get('/admin/clinical-reports', [ClinicalReportController::class, 'adminIndex']);
            Route::get('/admin/clinical-reports/{report}/history', [ClinicalReportController::class, 'adminHistory']);
            Route::get('/admin/clinical-reports/{report}/pdf', [ClinicalReportController::class, 'downloadPdf']);
            Route::get('/admin/clinical-reports/{report}', [ClinicalReportController::class, 'adminShow']);
            Route::get('/clinician/requests', [ConsultationController::class, 'clinicianRequests']);
            Route::get('/clinician/consultations', [ConsultationController::class, 'clinicianConsultations']);
            Route::post('/consultations/{consultation}/accept', [ConsultationController::class, 'accept']);
            Route::post('/consultations/{consultation}/decline', [ConsultationController::class, 'decline']);
            Route::post('/admin/consultations/{consultation}/assign', [ConsultationController::class, 'assign']);

            Route::post('/consultations/{consultation}/quote', [ConsultationWorkflowController::class, 'createQuote']);
            Route::post('/consultations/{consultation}/simulate-payment-success', [ConsultationWorkflowController::class, 'simulatePaymentSuccess']);
            Route::post('/consultations/{consultation}/simulate-video/start', [ConsultationWorkflowController::class, 'startVideoSession']);
            Route::post('/consultations/{consultation}/simulate-video/end', [ConsultationWorkflowController::class, 'endVideoSession']);
            Route::post('/consultations/{consultation}/video-session/join', [ConsultationWorkflowController::class, 'joinVideoSession']);
            Route::post('/consultations/{consultation}/video-session/end', [ConsultationWorkflowController::class, 'endLiveVideoSession']);

            Route::get('/consultations/{consultation}/report', [ClinicalReportController::class, 'show']);
            Route::post('/consultations/{consultation}/report', [ClinicalReportController::class, 'store']);
            Route::post('/consultations/{consultation}/report/sign', [ClinicalReportController::class, 'sign']);
            Route::post('/consultations/{consultation}/report/release', [ClinicalReportController::class, 'release']);

            Route::get('/facilities', [FacilityController::class, 'index']);
            Route::get('/facilities/{facility}', [FacilityController::class, 'show']);
            Route::get('/facilities/{facility}/clinicians', [FacilityController::class, 'facilityClinicians']);
            Route::get('/me/facility-affiliations', [FacilityController::class, 'myAffiliations']);
            Route::get('/facility/referrals', [FacilityController::class, 'staffReferrals']);
            Route::get('/facility/referrals/{referral}', [FacilityController::class, 'staffReferral']);
            Route::post('/emergencies', [EmergencyController::class, 'store'])->middleware('throttle:10,1');
            Route::post('/admin/emergencies', [EmergencyController::class, 'adminStore'])->middleware('throttle:10,1');
            Route::get('/me/emergencies', [EmergencyController::class, 'myCases']);
            Route::get('/emergencies/{emergency}', [EmergencyController::class, 'show']);
            Route::get('/clinician/emergencies', [EmergencyController::class, 'clinicianQueue']);
            Route::post('/emergencies/{emergency}/acknowledge', [EmergencyController::class, 'acknowledge']);
            Route::post('/emergencies/{emergency}/triage', [EmergencyController::class, 'triage']);
            Route::post('/emergencies/{emergency}/resolve', [EmergencyController::class, 'resolve']);
            Route::post('/referrals', [EmergencyController::class, 'createReferral']);
            Route::get('/me/referrals', [EmergencyController::class, 'myReferrals']);
            Route::post('/referrals/{referral}/transitions', [EmergencyController::class, 'transitionReferral']);

            Route::get('/masters/{resource}', [CoreMasterController::class, 'index']);
            Route::prefix('admin/masters')->group(function (): void {
                Route::get('/{resource}', [CoreMasterController::class, 'adminIndex']);
                Route::post('/{resource}', [CoreMasterController::class, 'store']);
                Route::patch('/{resource}/{id}', [CoreMasterController::class, 'update']);
                Route::patch('/{resource}/{id}/deactivate', [CoreMasterController::class, 'deactivate']);
            });

            Route::get('/me/patient-profile', [PatientProfileController::class, 'show']);
            Route::patch('/me/patient-profile', [PatientProfileController::class, 'update']);
            Route::get('/me/medical-items', [MedicalItemController::class, 'index']);
            Route::post('/me/medical-items', [MedicalItemController::class, 'store']);
            Route::patch('/me/medical-items/{medicalItem}', [MedicalItemController::class, 'update']);
            Route::delete('/me/medical-items/{medicalItem}', [MedicalItemController::class, 'archive']);
            Route::get('/medical-item-types', [MedicalItemController::class, 'types']);

            Route::get('/me/devices', [DeviceController::class, 'myDevices']);
            Route::get('/me/ecg-recordings', [EcgRecordingController::class, 'index']);
            Route::get('/me/ecg-recordings/family/{patient}', [EcgRecordingController::class, 'index'])->whereNumber('patient');
            Route::post('/me/ecg-recordings/family/{patient}', [EcgRecordingController::class, 'store'])
                ->whereNumber('patient')->middleware('throttle:10,1');
            Route::get('/me/shared-ecg-recordings', [EcgRecordingController::class, 'sharedWithMe']);
            Route::get('/me/ecg-share-grants', [EcgSharingController::class, 'index']);
            Route::post('/me/ecg-recordings/{recording}/shares', [EcgSharingController::class, 'store']);
            Route::post('/me/ecg-share-grants/{grant}/revoke', [EcgSharingController::class, 'revoke']);
            Route::get('/me/ecg-share-grants/{grant}/access-history', [EcgSharingController::class, 'accessHistory']);
            Route::post('/me/ecg-recordings', [EcgRecordingController::class, 'store'])->middleware('throttle:10,1');
            Route::post('/me/ecg-recordings/{recording}/complete', [EcgRecordingController::class, 'complete'])->middleware('throttle:10,1');
            Route::get('/me/ecg-recordings/{recording}', [EcgRecordingController::class, 'show']);
            Route::get('/me/ecg-recordings/{recording}/waveform', [EcgRecordingController::class, 'download']);
            Route::get('/me/ecg-recordings/{recording}/readable', [EcgRecordingController::class, 'downloadReadableCsv']);
            Route::get('/consultations/{consultation}/ecg-recordings', [EcgRecordingController::class, 'consultationRecordings']);

            Route::get('/admin/devices', [DeviceController::class, 'adminIndex']);
            Route::get('/admin/devices/{device}/assignments', [DeviceController::class, 'assignmentHistory']);
            Route::post('/admin/devices', [DeviceController::class, 'store']);
            Route::post('/admin/devices/{device}/assignments', [DeviceController::class, 'assignToPatient']);
            Route::post('/admin/device-assignments/{assignment}/release', [DeviceController::class, 'releaseAssignment']);
            Route::get('/admin/ecg-recordings', [EcgRecordingController::class, 'adminIndex']);
            Route::get('/admin/ecg-recordings/{recording}', [EcgRecordingController::class, 'adminShow']);
            Route::get('/admin/ecg-monitoring/summary', [EcgRecordingController::class, 'adminMonitoringSummary']);
            Route::get('/admin/emergencies', [EmergencyController::class, 'adminIndex']);
            Route::get('/admin/emergencies/summary', [EmergencyController::class, 'adminSummary']);
            Route::get('/admin/emergencies/clinicians', [EmergencyController::class, 'adminAvailableClinicians']);
            Route::get('/admin/emergencies/export', [EmergencyController::class, 'adminExport']);
            Route::post('/admin/emergencies/{emergency}/assign', [EmergencyController::class, 'adminAssign']);
            Route::post('/admin/emergencies/{emergency}/share-ecg', [EmergencyController::class, 'adminShareEcg']);
            Route::get('/admin/referrals', [EmergencyController::class, 'adminReferrals']);
            Route::get('/admin/facilities', [FacilityController::class, 'adminIndex']);
            Route::post('/admin/facilities', [FacilityController::class, 'store']);
            Route::get('/admin/facilities/{facility}', [FacilityController::class, 'adminShow']);
            Route::patch('/admin/facilities/{facility}', [FacilityController::class, 'update']);
            Route::post('/admin/facilities/{facility}/verify', [FacilityController::class, 'verify']);
            Route::post('/admin/facilities/{facility}/deactivate', [FacilityController::class, 'deactivate']);
            Route::post('/admin/facilities/{facility}/contacts', [FacilityController::class, 'addContact']);
            Route::patch('/admin/facilities/{facility}/contacts/{contact}', [FacilityController::class, 'updateContact']);
            Route::post('/admin/facilities/{facility}/devices', [FacilityController::class, 'assignDevice']);
            Route::post('/admin/facility-contacts/{contact}/verify', [FacilityController::class, 'verifyContact']);
            Route::put('/admin/facilities/{facility}/capabilities', [FacilityController::class, 'setCapabilities']);
            Route::put('/admin/facilities/{facility}/hours', [FacilityController::class, 'saveHours']);
            Route::post('/admin/facilities/{facility}/clinician-affiliations', [FacilityController::class, 'addAffiliation']);
            Route::get('/admin/facilities/{facility}/clinician-affiliations', [FacilityController::class, 'adminAffiliations']);
            Route::post('/admin/clinician-facility-affiliations/{affiliation}/end', [FacilityController::class, 'endAffiliation']);
            Route::get('/admin/facilities/{facility}/staff', [FacilityController::class, 'staffIndex']);
            Route::post('/admin/facilities/{facility}/staff', [FacilityController::class, 'addStaff']);
            Route::post('/admin/facility-staff/{assignment}/revoke', [FacilityController::class, 'revokeStaff']);

            Route::get('/me/clinician-application', [ClinicianOnboardingController::class, 'myApplication']);
            Route::put('/me/clinician-application', [ClinicianOnboardingController::class, 'saveProfile']);
            Route::post('/me/clinician-application/submit', [ClinicianOnboardingController::class, 'submitApplication']);
            Route::post('/me/clinician-credentials', [ClinicianOnboardingController::class, 'storeCredential'])->middleware('throttle:10,1');
            Route::post('/me/clinician-credentials/{credential}/revisions', [ClinicianOnboardingController::class, 'addCredentialRevision'])->middleware('throttle:10,1');
            Route::get('/me/clinician-credentials/{credential}/revisions/{revision}/document', [ClinicianOnboardingController::class, 'downloadRevision']);

            Route::get('/admin/clinician-applications', [ClinicianOnboardingController::class, 'adminApplications']);
            Route::get('/admin/clinician-applications/{clinician}', [ClinicianOnboardingController::class, 'showAdminApplication']);
            Route::get('/admin/clinician-credentials/{credential}/revisions/{revision}/document', [ClinicianOnboardingController::class, 'downloadRevision']);
            Route::post('/admin/clinician-credentials/{credential}/review', [ClinicianOnboardingController::class, 'reviewCredential']);

            Route::get('/admin/driver-applications/agents', [DriverApplicationController::class, 'agents']);
            Route::get('/admin/field-applications/export', [FieldApplicationController::class, 'export']);
            Route::get('/admin/field-applications', [FieldApplicationController::class, 'index']);
            Route::get('/admin/agent-applications/export', [AgentApplicationController::class, 'export']);
            Route::get('/admin/agent-applications', [AgentApplicationController::class, 'index']);
            Route::post('/admin/agent-applications', [AgentApplicationController::class, 'store']);
            Route::get('/admin/agent-applications/{application}', [AgentApplicationController::class, 'show']);
            Route::patch('/admin/agent-applications/{application}', [AgentApplicationController::class, 'update']);
            Route::post('/admin/agent-applications/{application}/documents', [AgentApplicationController::class, 'uploadDocuments']);
            Route::post('/admin/agent-applications/{application}/submit', [AgentApplicationController::class, 'submit']);
            Route::post('/admin/agent-applications/{application}/decision', [AgentApplicationController::class, 'decide']);
            Route::get('/admin/agent-applications/{application}/documents/{document}', [AgentApplicationController::class, 'downloadDocument']);
            Route::get('/admin/driver-applications/export', [DriverApplicationController::class, 'export']);
            Route::get('/admin/driver-applications', [DriverApplicationController::class, 'index']);
            Route::post('/admin/driver-applications', [DriverApplicationController::class, 'store']);
            Route::get('/admin/driver-applications/{application}', [DriverApplicationController::class, 'show']);
            Route::patch('/admin/driver-applications/{application}', [DriverApplicationController::class, 'update']);
            Route::post('/admin/driver-applications/{application}/documents', [DriverApplicationController::class, 'uploadDocuments']);
            Route::post('/admin/driver-applications/{application}/submit', [DriverApplicationController::class, 'submit']);
            Route::post('/admin/driver-applications/{application}/decision', [DriverApplicationController::class, 'decide']);
            Route::get('/admin/driver-applications/{application}/documents/{document}', [DriverApplicationController::class, 'downloadDocument']);

            Route::get('/admin/patients', [PatientAdministrationController::class, 'index']);
            Route::post('/admin/patients', [PatientAdministrationController::class, 'store']);
            Route::get('/admin/patients/{patient}/profile', [PatientAdministrationController::class, 'profile']);
            Route::get('/admin/patients/{patient}/history', [PatientAdministrationController::class, 'history']);
            Route::get('/admin/patients/{patient}', [PatientAdministrationController::class, 'show']);
            Route::post('/admin/patients/{patient}/verify', [PatientAdministrationController::class, 'verify']);

            Route::get('/admin/settlement-batches', [ClinicianEarningsController::class, 'adminIndex']);
            Route::post('/admin/settlement-batches', [ClinicianEarningsController::class, 'createBatch']);
            Route::post('/admin/settlement-batches/{batch}/approve', [ClinicianEarningsController::class, 'approve']);

            Route::get('/admin/data-rights-requests', [PrivacyDataRightsController::class, 'adminIndex']);
            Route::post('/admin/data-rights-requests/{dataRightsRequest}/verify-identity', [PrivacyDataRightsController::class, 'verifyIdentity']);
            Route::post('/admin/data-rights-requests/{dataRightsRequest}/decide', [PrivacyDataRightsController::class, 'decide']);
            Route::post('/admin/data-rights-requests/{dataRightsRequest}/complete', [PrivacyDataRightsController::class, 'complete']);

            Route::get('/admin/policies', [PolicyController::class, 'index']);
            Route::post('/admin/policies', [PolicyController::class, 'store']);
            Route::patch('/admin/policies/{policy}', [PolicyController::class, 'updateDraft']);
            Route::post('/admin/policies/{policy}/publish', [PolicyController::class, 'publish']);
        });
    });
});
