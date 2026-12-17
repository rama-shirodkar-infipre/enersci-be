<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** List the signed-in user's notifications. */
    public function inbox(Request $request): JsonResponse
    {
        $items = DB::table('notifications')
            ->where('notifiable_type', 'App\\Models\\User')
            ->where('notifiable_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($items);
    }

    /** Mark one of the signed-in user's notifications as read. */
    public function markRead(Request $request, string $notification): JsonResponse
    {
        $updated = DB::table('notifications')
            ->where('id', $notification)
            ->where('notifiable_type', 'App\\Models\\User')
            ->where('notifiable_id', $request->user()->id)
            ->update(['read_at' => now(), 'updated_at' => now()]);

        if ($updated === 0 && ! DB::table('notifications')->where('id', $notification)
            ->where('notifiable_type', 'App\\Models\\User')->where('notifiable_id', $request->user()->id)->exists()) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'Notification marked as read.']);
    }

    /** Save a mobile or web Firebase push token for the signed-in user. */
    public function registerDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'app_code' => ['required', Rule::in(['patient', 'clinician', 'admin'])],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $roleId = ['admin' => 2, 'patient' => 3, 'clinician' => 4][$validated['app_code']];
        $hasRole = DB::table('role_assignments')->where('user_id', $request->user()->id)->where('role_id', $roleId)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();

        if (! $hasRole) {
            return response()->json(['message' => 'This account does not have the role selected in app_code.'], 403);
        }

        $tokenHash = hash('sha256', $validated['token']);
        $device = DB::table('push_devices')->where('token_hash', $tokenHash)->first();
        $values = [
            'user_id' => $request->user()->id,
            'app_code' => $validated['app_code'],
            'platform' => $validated['platform'],
            'device_name' => $validated['device_name'] ?? null,
            'token_encrypted' => Crypt::encryptString($validated['token']),
            'last_seen_at' => now(),
            'revoked_at' => null,
            'updated_at' => now(),
        ];

        if ($device && (int) $device->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'This push token is already registered to another account.'], 409);
        }

        if ($device) {
            DB::table('push_devices')->where('id', $device->id)->update($values);
            $deviceId = (int) $device->id;
        } else {
            $deviceId = (int) DB::table('push_devices')->insertGetId($values + [
                'token_hash' => $tokenHash,
                'created_at' => now(),
            ]);
        }

        return response()->json(['data' => [
            'id' => $deviceId,
            'app_code' => $validated['app_code'],
            'platform' => $validated['platform'],
            'device_name' => $validated['device_name'] ?? null,
            'registered' => true,
        ]], 201);
    }

    /** Revoke one push token owned by the signed-in user. */
    public function revokeDevice(Request $request, int $device): JsonResponse
    {
        $updated = DB::table('push_devices')->where('id', $device)
            ->where('user_id', $request->user()->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        if ($updated === 0) {
            return response()->json(['message' => 'Push device not found.'], 404);
        }

        return response()->json(['message' => 'Push notifications were turned off for this device.']);
    }

    /** List notification templates for an administrator. */
    public function templates(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'channel' => ['sometimes', Rule::in(['email', 'push', 'sms', 'whatsapp'])],
            'state' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $page = DB::table('notification_templates')
            ->join('locales', 'locales.id', '=', 'notification_templates.locale_id')
            ->select('notification_templates.*', 'locales.code as locale_code')
            ->when(isset($filters['channel']), fn ($query) => $query->where('notification_templates.channel', $filters['channel']))
            ->when(isset($filters['state']), fn ($query) => $query->where('notification_templates.state', $filters['state']))
            ->orderBy('code')->orderByDesc('version')->paginate($filters['per_page'] ?? 20);
        $page->getCollection()->transform(function ($template) {
            $template->delivery_count = DB::table('notification_deliveries')->where('template_id', $template->id)->whereIn('channel', ['email', 'push', 'sms', 'whatsapp'])->count();

            return $template;
        });

        return response()->json(['data' => $page]);
    }

    /** Create the next draft version for one or more delivery channels. */
    public function storeTemplate(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/'],
            'locale_id' => ['required', 'integer', 'exists:locales,id'],
            'channel' => ['sometimes', 'required_without:channels', Rule::in(['email', 'push', 'sms', 'whatsapp'])],
            'channels' => ['sometimes', 'required_without:channel', 'array', 'min:1', 'max:4'],
            'channels.*' => ['required', 'distinct', Rule::in(['email', 'push', 'sms', 'whatsapp'])],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);

        if (array_key_exists('channel', $validated) && array_key_exists('channels', $validated)) {
            return response()->json(['message' => 'Send either channel or channels, not both.'], 422);
        }

        $channels = $validated['channels'] ?? [$validated['channel']];
        if (in_array('email', $channels, true) && trim((string) ($validated['subject'] ?? '')) === '') {
            return response()->json([
                'message' => 'An email subject is required when email is one of the selected channels.',
                'errors' => ['subject' => ['The subject field is required for email templates.']],
            ], 422);
        }

        if (! DB::table('locales')->where('id', $validated['locale_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active locale.'], 422);
        }

        $templates = DB::transaction(function () use ($channels, $validated, $request): array {
            $created = [];
            foreach ($channels as $channel) {
                $version = (int) DB::table('notification_templates')
                    ->where('code', $validated['code'])->where('locale_id', $validated['locale_id'])
                    ->where('channel', $channel)->max('version') + 1;

                $templateId = DB::table('notification_templates')->insertGetId([
                    'code' => $validated['code'],
                    'locale_id' => $validated['locale_id'],
                    'channel' => $channel,
                    'version' => $version,
                    'subject' => $validated['subject'] ?? null,
                    'body' => $validated['body'],
                    'state' => 'draft',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->recordCommunicationAudit((int) $request->user()->id, 'notification.template.created', $templateId, $request);
                $created[] = DB::table('notification_templates')->where('id', $templateId)->first();
            }

            return $created;
        });

        // Keep the original single-channel response shape for existing clients.
        if (count($templates) === 1) {
            return response()->json(['data' => $templates[0]], 201);
        }

        return response()->json(['data' => [
            'code' => $validated['code'],
            'locale_id' => (int) $validated['locale_id'],
            'state' => 'draft',
            'channels' => $templates,
        ]], 201);
    }

    /** Update the text of a draft template. */
    public function updateTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }
        if ($record->state !== 'draft') {
            return response()->json(['message' => 'Published templates cannot be edited. Create a new version.'], 409);
        }

        $validated = $request->validate([
            'subject' => [$record->channel === 'email' ? 'required' : 'nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        DB::table('notification_templates')->where('id', $template)->update($validated + ['updated_at' => now()]);
        $this->recordCommunicationAudit((int) $request->user()->id, 'notification.template.updated', $template, $request);

        return response()->json(['data' => DB::table('notification_templates')->where('id', $template)->first()]);
    }

    /** Publish a draft template version. */
    public function publishTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }
        if ($record->state !== 'draft') {
            return response()->json(['message' => 'Only draft templates can be published.'], 409);
        }

        DB::table('notification_templates')->where('id', $template)->update(['state' => 'published', 'updated_at' => now()]);
        $this->recordCommunicationAudit((int) $request->user()->id, 'notification.template.published', $template, $request);

        return response()->json(['data' => DB::table('notification_templates')->where('id', $template)->first()]);
    }

    /** Send one template to one user so an administrator can test delivery. */
    public function testTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }

        return response()->json(['data' => $this->notifications->sendTemplateToUser($record, (int) $validated['user_id'])], 202);
    }

    /** Show delivery results for an administrator. */
    public function deliveries(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $filters = $request->validate([
            'channel' => ['sometimes', Rule::in(['email', 'push', 'sms', 'whatsapp', 'in_app'])],
            'state' => ['sometimes', 'string', 'max:30'], 'search' => ['sometimes', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json(DB::table('notification_deliveries')
            ->leftJoin('users', 'users.id', '=', 'notification_deliveries.user_id')
            ->leftJoin('notification_templates', 'notification_templates.id', '=', 'notification_deliveries.template_id')
            ->select('notification_deliveries.*', 'users.name as recipient_name', 'users.email as recipient_email', 'notification_templates.code as template_code')
            ->when(isset($filters['channel']), fn ($query) => $query->where('notification_deliveries.channel', $filters['channel']))
            ->when(isset($filters['state']), fn ($query) => $query->where('notification_deliveries.state', $filters['state']))
            ->when(isset($filters['search']), fn ($query) => $query->where(fn ($search) => $search->where('users.name', 'like', '%'.$filters['search'].'%')
                ->orWhere('users.email', 'like', '%'.$filters['search'].'%')->orWhere('notification_templates.code', 'like', '%'.$filters['search'].'%')
                ->orWhere('notification_deliveries.event_key', 'like', '%'.$filters['search'].'%')))
            ->orderByDesc('notification_deliveries.id')->paginate($filters['per_page'] ?? 30));
    }

    /** List the delivery metrics shown in the communications centre. */
    public function communicationSummary(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $today = DB::table('notification_deliveries')->whereDate('created_at', today());
        $sentToday = (clone $today)->count();
        $delivered = (clone $today)->where('state', 'delivered')->count();
        $failed = (clone $today)->where('state', 'failed')->count();
        $acted = (clone $today)->whereIn('state', ['opened', 'acknowledged', 'read'])->count();

        return response()->json(['data' => [
            'sent_today' => $sentToday,
            'delivery_rate' => $sentToday ? round($delivered * 100 / $sentToday, 1) : 0,
            'action_rate' => $sentToday ? round($acted * 100 / $sentToday, 1) : 0,
            'failed' => $failed,
            'channels' => [
                'in_app' => ['available' => true],
                'email' => ['available' => true],
                'push' => ['available' => $this->firebaseConfigured(), 'reason' => $this->firebaseConfigured() ? null : 'Firebase project ID or service account is not configured.'],
                'sms' => ['available' => false, 'reason' => 'SMS provider is not configured.'],
                'whatsapp' => ['available' => false, 'reason' => 'WhatsApp provider is not configured.'],
            ],
        ]]);
    }

    /** List the editable workflow notification rules configured from the recipient matrix. */
    public function eventSettings(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $rules = DB::table('notification_event_settings')->orderBy('module_name')->orderBy('event_name')->get()
            ->map(function (object $rule): object {
                $rule->channels = json_decode($rule->channels, true) ?: [];
                $rule->available_channels = json_decode($rule->available_channels, true) ?: [];
                if (! $this->firebaseConfigured()) {
                    $rule->available_channels = array_values(array_diff($rule->available_channels, ['push']));
                    $rule->channels = array_values(array_diff($rule->channels, ['push']));
                }

                return $rule;
            });

        return response()->json(['data' => $rules]);
    }

    /** Save channel selections and enabled state without allowing client-defined recipients. */
    public function saveEventSettings(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'rules' => ['required', 'array', 'min:1', 'max:100'],
            'rules.*.event_key' => ['required', 'string', 'max:120', 'distinct', 'exists:notification_event_settings,event_key'],
            'rules.*.enabled' => ['required', 'boolean'],
            'rules.*.channels' => ['required', 'array', 'max:3'],
            'rules.*.channels.*' => ['required', 'distinct', Rule::in(['in_app', 'email', 'push'])],
        ]);

        DB::transaction(function () use ($validated, $request): void {
            foreach ($validated['rules'] as $rule) {
                $record = DB::table('notification_event_settings')->where('event_key', $rule['event_key'])->lockForUpdate()->first();
                $available = json_decode($record->available_channels, true) ?: [];
                if (! $this->firebaseConfigured()) {
                    $available = array_values(array_diff($available, ['push']));
                }
                $unsupported = array_diff($rule['channels'], $available);
                if ($unsupported !== []) {
                    abort(response()->json([
                        'message' => 'One or more selected channels are not available for '.$record->event_name.'.',
                        'event_key' => $record->event_key,
                        'unavailable_channels' => array_values($unsupported),
                    ], 422));
                }
                if (! $record->dispatch_configured && (bool) $rule['enabled']) {
                    abort(response()->json([
                        'message' => 'Recipient delivery has not been implemented for '.$record->event_name.'.',
                        'event_key' => $record->event_key,
                    ], 422));
                }

                DB::table('notification_event_settings')->where('id', $record->id)->update([
                    'enabled' => (bool) $rule['enabled'],
                    'channels' => json_encode(array_values($rule['channels']), JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            }

            DB::table('audit_events')->insert([
                'actor_id' => $request->user()->id,
                'action' => 'notification.event_settings.updated',
                'resource_type' => 'notification_event_settings',
                'resource_id' => 'matrix',
                'ip_address' => $request->ip(),
                'trace_id' => $request->header('X-Trace-Id'),
                'details' => json_encode(['updated_event_count' => count($validated['rules'])], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        });

        return response()->json(['message' => 'Notification settings saved.', 'updated_count' => count($validated['rules'])]);
    }

    /** Send a message to a selected account or an audience segment. */
    public function sendCommunication(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }
        $v = $request->validate([
            'audience' => ['required', Rule::in(['selected_patient', 'selected_cardiologist', 'regional_group', 'all_platform_users'])],
            'recipient_user_id' => ['required_if:audience,selected_patient,selected_cardiologist', 'nullable', 'integer', 'exists:users,id'],
            'region_id' => ['required_if:audience,regional_group', 'nullable', 'integer', 'exists:regions,id'],
            'role_code' => ['sometimes', 'string', 'max:50', 'exists:roles,code'],
            'channel' => ['required', Rule::in(['push', 'sms', 'email', 'whatsapp'])],
            'template_id' => ['nullable', 'integer', 'exists:notification_templates,id'],
            'subject' => ['nullable', 'string', 'max:255'], 'message' => ['required_without:template_id', 'nullable', 'string', 'max:10000'],
        ]);
        if (! $this->notifications->isChannelEnabled('communication.manual', $v['channel'])) {
            return response()->json(['message' => 'This channel is disabled in notification settings.'], 422);
        }
        $template = null;
        if (! empty($v['template_id'])) {
            $template = DB::table('notification_templates')->where('id', $v['template_id'])->where('state', 'published')->first();
            if (! $template || $template->channel !== $v['channel']) {
                return response()->json(['message' => 'Choose a published template for the selected channel.'], 422);
            }
        }
        $subject = $v['subject'] ?? $template?->subject ?? 'ENERSCI notification';
        $body = $v['message'] ?? $template?->body;
        if (! $body) {
            return response()->json(['message' => 'A message body or published template is required.'], 422);
        }
        $recipients = $this->communicationRecipients($v);
        if ($recipients === []) {
            return response()->json(['message' => 'No active recipients match this audience.'], 422);
        }
        if (count($recipients) > 5000) {
            return response()->json(['message' => 'This audience is too large for one send. Narrow the audience and retry.'], 422);
        }

        $eventKey = 'admin-communication-'.Str::uuid();
        $results = [];
        foreach ($recipients as $userId) {
            $results[] = $this->notifications->sendManualMessage((int) $userId, $v['channel'], $subject, $body, $eventKey, $template ? (int) $template->id : null);
        }
        DB::table('audit_events')->insert([
            'actor_id' => $request->user()->id, 'action' => 'communication.sent', 'resource_type' => 'communication',
            'resource_id' => $eventKey, 'ip_address' => $request->ip(), 'trace_id' => $request->header('X-Trace-Id'),
            'details' => json_encode(['audience' => $v['audience'], 'channel' => $v['channel'], 'recipient_count' => count($recipients), 'template_id' => $template?->id], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return response()->json(['data' => [
            'event_key' => $eventKey, 'audience' => $v['audience'], 'channel' => $v['channel'],
            'recipient_count' => count($recipients), 'delivered_count' => count(array_filter($results, fn ($result) => $result['state'] === 'delivered')),
            'failed_count' => count(array_filter($results, fn ($result) => $result['state'] === 'failed')),
            'deliveries' => $results,
        ]], 202);
    }

    private function communicationRecipients(array $v): array
    {
        if (in_array($v['audience'], ['selected_patient', 'selected_cardiologist'], true)) {
            $roleCode = $v['audience'] === 'selected_patient' ? 'patient' : 'cardiologist';

            return DB::table('users')->join('role_assignments', 'role_assignments.user_id', '=', 'users.id')
                ->join('roles', 'roles.id', '=', 'role_assignments.role_id')->where('users.id', $v['recipient_user_id'])
                ->where('users.status', 'active')->where('roles.code', $roleCode)->where('roles.is_active', true)
                ->where(fn ($q) => $q->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
                ->distinct()->pluck('users.id')->all();
        }
        $query = DB::table('users')->where('users.status', 'active');
        if ($v['audience'] === 'regional_group') {
            $regionId = (int) $v['region_id'];
            $query->where(fn ($q) => $q->whereExists(fn ($p) => $p->selectRaw('1')->from('patient_profiles')->whereColumn('patient_profiles.user_id', 'users.id')->where('patient_profiles.region_id', $regionId))
                ->orWhereExists(fn ($c) => $c->selectRaw('1')->from('clinician_profiles')->whereColumn('clinician_profiles.user_id', 'users.id')->where('clinician_profiles.region_id', $regionId))
                ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('role_assignments')->whereColumn('role_assignments.user_id', 'users.id')
                    ->where('role_assignments.scope_type', 'region')->where('role_assignments.scope_id', $regionId)
                    ->where(fn ($active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                    ->where(fn ($active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))));
        }
        if (! empty($v['role_code'])) {
            $query->whereExists(fn ($r) => $r->selectRaw('1')->from('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                ->whereColumn('role_assignments.user_id', 'users.id')->where('roles.code', $v['role_code'])->where('roles.is_active', true)
                ->where(fn ($active) => $active->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                ->where(fn ($active) => $active->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now())));
        }

        return $query->distinct()->pluck('users.id')->all();
    }

    private function recordCommunicationAudit(int $actorId, string $action, int $templateId, Request $request): void
    {
        DB::table('audit_events')->insert([
            'actor_id' => $actorId, 'action' => $action, 'resource_type' => 'message_template',
            'resource_id' => (string) $templateId, 'ip_address' => $request->ip(), 'trace_id' => $request->header('X-Trace-Id'),
            'created_at' => now(),
        ]);
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 2)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    private function firebaseConfigured(): bool
    {
        $path = (string) config('services.firebase.service_account_path');

        return (string) config('services.firebase.project_id') !== '' && $path !== '' && is_file($path);
    }
}
