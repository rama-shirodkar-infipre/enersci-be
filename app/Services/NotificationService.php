<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class NotificationService
{
    public function __construct(private readonly FirebaseMessagingService $firebase) {}

    /** Whether a configured workflow event permits a channel; absent rules preserve legacy behavior. */
    public function isChannelEnabled(string $code, string $channel): bool
    {
        $setting = DB::table('notification_event_settings')->where('event_key', $code)->first();
        if (! $setting) {
            return $channel !== 'push' || $this->firebaseConfigured();
        }

        return (bool) $setting->enabled
            && in_array($channel, json_decode($setting->channels, true) ?: [], true)
            && ($channel !== 'push' || $this->firebaseConfigured());
    }

    /** Notify currently active administrators about a workflow event. */
    public function notifyAdmins(string $code, string $eventKey, array $values = []): void
    {
        $adminIds = DB::table('role_assignments')
            ->where('role_id', 2)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->pluck('user_id')->all();

        $this->notify($code, $adminIds, $eventKey, $values);
    }

    /** Notify currently active and verified clinicians about an urgent event. */
    public function notifyVerifiedClinicians(string $code, string $eventKey, array $values = []): void
    {
        $clinicianIds = DB::table('clinician_profiles')
            ->join('role_assignments', 'role_assignments.user_id', '=', 'clinician_profiles.user_id')
            ->where('clinician_profiles.verification_status', 'verified')
            ->where('role_assignments.role_id', 4)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->distinct()->pluck('clinician_profiles.user_id')->all();

        $this->notify($code, $clinicianIds, $eventKey, $values);
    }

    /** Notify active facility administrators assigned to one facility. */
    public function notifyFacilityStaff(int $facilityId, string $code, string $eventKey, array $values = []): void
    {
        $staffIds = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('roles.code', 'facility_admin')->where('roles.is_active', true)
            ->where('role_assignments.scope_type', 'facility')->where('role_assignments.scope_id', $facilityId)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->distinct()->pluck('role_assignments.user_id')->all();

        $this->notify($code, $staffIds, $eventKey, $values);
    }

    /** Notify a list of users using published templates for this event code. */
    public function notify(string $code, array $userIds, string $eventKey, array $values = []): void
    {
        $eventSetting = DB::table('notification_event_settings')->where('event_key', $code)->first();
        if ($eventSetting && ! (bool) $eventSetting->enabled) {
            return;
        }
        $enabledChannels = $eventSetting ? json_decode($eventSetting->channels, true) : ['email', 'push', 'in_app'];
        $enabledChannels = is_array($enabledChannels) ? $enabledChannels : [];
        if (! $this->firebaseConfigured()) {
            $enabledChannels = array_values(array_diff($enabledChannels, ['push']));
        }
        $deliveryChannels = array_values(array_intersect($enabledChannels, ['email', 'push']));
        $inAppEnabled = in_array('in_app', $enabledChannels, true);

        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $user = DB::table('users')->where('id', $userId)->first();
            if (! $user) {
                continue;
            }

            $localeId = $user->preferred_locale_id ?? null;
            $templates = DB::table('notification_templates')
                ->where('code', $code)
                ->where('state', 'published')
                ->whereIn('channel', $deliveryChannels === [] ? ['__none__'] : $deliveryChannels)
                ->when($localeId !== null, fn ($query) => $query->where('locale_id', $localeId))
                ->orderByDesc('version')
                ->get()
                ->keyBy('channel');

            if ($templates->isEmpty()) {
                $templates = DB::table('notification_templates')
                    ->where('code', $code)->where('state', 'published')
                    ->whereIn('channel', $deliveryChannels === [] ? ['__none__'] : $deliveryChannels)->orderByDesc('version')->get()->keyBy('channel');
            }

            $displayTemplate = $templates->get('push') ?? $templates->get('email');
            if ($inAppEnabled && ! $displayTemplate) {
                $displayTemplate = DB::table('notification_templates')->where('code', $code)->where('state', 'published')
                    ->whereIn('channel', ['push', 'email'])->when($localeId !== null, fn ($query) => $query->where('locale_id', $localeId))
                    ->orderByDesc('version')->first();
                if (! $displayTemplate) {
                    $displayTemplate = DB::table('notification_templates')->where('code', $code)->where('state', 'published')
                        ->whereIn('channel', ['push', 'email'])->orderByDesc('version')->first();
                }
            }
            if ($inAppEnabled && $displayTemplate) {
                $this->createInboxNotification($userId, $displayTemplate, $eventKey, $values, $user->name);
            }

            foreach ($templates as $channel => $template) {
                $this->deliver($user, $template, $channel, $eventKey, $values);
            }
        }
    }

    /** Send a chosen template to one user for a Postman test. */
    public function sendTemplateToUser(object $template, int $userId): array
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if (! $user) {
            return ['sent' => false, 'message' => 'User not found.'];
        }

        $eventKey = 'manual-test-'.$template->id.'-'.Str::uuid();
        $this->createInboxNotification($userId, $template, $eventKey, [], $user->name);
        $this->deliver($user, $template, $template->channel, $eventKey, []);
        $delivery = DB::table('notification_deliveries')
            ->where('user_id', $userId)->where('event_key', $eventKey)
            ->where('channel', $template->channel)->first();

        return [
            'sent' => $delivery?->state === 'delivered',
            'delivery_status' => $delivery?->state,
            'error_code' => $delivery?->error_code,
            'event_key' => $eventKey,
        ];
    }

    /** Send an administrator-authored message and retain its channel delivery status. */
    public function sendManualMessage(int $userId, string $channel, string $subject, string $body, string $eventKey, ?int $templateId = null): array
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if (! $user) {
            return ['user_id' => $userId, 'state' => 'failed', 'error_code' => 'recipient_not_found'];
        }
        $delivery = $this->startDelivery($userId, $templateId, $eventKey, $channel);
        if (! $delivery['created']) {
            return ['user_id' => $userId, 'delivery_id' => $delivery['id'], 'state' => 'duplicate'];
        }

        try {
            $subject = str_replace('{{ recipient_name }}', (string) $user->name, $subject);
            $body = str_replace('{{ recipient_name }}', (string) $user->name, $body);
            if ($channel === 'email') {
                if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                    throw new \RuntimeException('recipient_email_missing');
                }
                Mail::raw($body, fn ($message) => $message->to($user->email)->subject($subject));
                $providerReference = 'mail_sent';
            } elseif ($channel === 'push') {
                $devices = DB::table('push_devices')->where('user_id', $userId)->whereNull('revoked_at')->get();
                if ($devices->isEmpty()) {
                    throw new \RuntimeException('push_device_not_registered');
                }
                $providerReference = null;
                foreach ($devices as $device) {
                    $providerReference = $this->firebase->send(decrypt($device->token_encrypted), $subject, $body);
                    DB::table('push_devices')->where('id', $device->id)->update(['last_seen_at' => now()]);
                }
            } else {
                throw new \RuntimeException($channel.'_provider_not_configured');
            }
            DB::table('notification_deliveries')->where('id', $delivery['id'])->update([
                'state' => 'delivered', 'provider_reference' => $providerReference, 'delivered_at' => now(),
            ]);
            $state = 'delivered';
            $errorCode = null;
        } catch (Throwable $exception) {
            $errorCode = substr($exception->getMessage(), 0, 100);
            DB::table('notification_deliveries')->where('id', $delivery['id'])->update(['state' => 'failed', 'error_code' => $errorCode]);
            $state = 'failed';
        }

        return ['user_id' => $userId, 'delivery_id' => $delivery['id'], 'state' => $state, 'error_code' => $errorCode];
    }

    private function createInboxNotification(int $userId, object $template, string $eventKey, array $values, string $name): void
    {
        $delivery = $this->startDelivery($userId, (int) $template->id, $eventKey, 'in_app');
        if (! $delivery['created']) {
            return;
        }

        $subject = $this->render((string) ($template->subject ?? $template->code), $values, $name);
        $body = $this->render((string) $template->body, $values, $name);
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'workflow',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => $userId,
            'data' => json_encode([
                'title' => $subject,
                'message' => $body,
                'event_key' => $eventKey,
                'template_code' => $template->code,
            ], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notification_deliveries')->where('id', $delivery['id'])->update([
            'state' => 'delivered',
            'delivered_at' => now(),
        ]);
    }

    private function deliver(object $user, object $template, string $channel, string $eventKey, array $values): void
    {
        $delivery = $this->startDelivery((int) $user->id, (int) $template->id, $eventKey, $channel);
        if (! $delivery['created']) {
            return;
        }

        $subject = $this->render((string) ($template->subject ?? $template->code), $values, (string) $user->name);
        $body = $this->render((string) $template->body, $values, (string) $user->name);

        try {
            if ($channel === 'email') {
                if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                    throw new \RuntimeException('recipient_email_missing');
                }
                Mail::raw($body, function ($message) use ($user, $subject): void {
                    $message->to($user->email)->subject($subject);
                });
                $providerReference = 'mail_sent';
            } elseif ($channel === 'push') {
                $devices = DB::table('push_devices')->where('user_id', $user->id)->whereNull('revoked_at')->get();
                if ($devices->isEmpty()) {
                    throw new \RuntimeException('push_device_not_registered');
                }

                $providerReference = null;
                foreach ($devices as $device) {
                    try {
                        $providerReference = $this->firebase->send(
                            decrypt($device->token_encrypted),
                            $subject,
                            $body,
                        );
                        DB::table('push_devices')->where('id', $device->id)->update(['last_seen_at' => now()]);
                    } catch (Throwable $exception) {
                        throw $exception;
                    }
                }
            } else {
                throw new \RuntimeException($channel.'_provider_not_configured');
            }

            DB::table('notification_deliveries')->where('id', $delivery['id'])->update([
                'state' => 'delivered',
                'provider_reference' => $providerReference,
                'delivered_at' => now(),
            ]);
        } catch (Throwable $exception) {
            DB::table('notification_deliveries')->where('id', $delivery['id'])->update([
                'state' => 'failed',
                'error_code' => substr($exception->getMessage(), 0, 100),
            ]);
        }
    }

    /** @return array{id: int, created: bool} */
    private function startDelivery(int $userId, ?int $templateId, string $eventKey, string $channel): array
    {
        $created = DB::table('notification_deliveries')->insertOrIgnore([
            'user_id' => $userId,
            'template_id' => $templateId,
            'event_key' => $eventKey,
            'channel' => $channel,
            'state' => 'queued',
            'created_at' => now(),
        ]) === 1;

        $delivery = DB::table('notification_deliveries')
            ->where('user_id', $userId)->where('event_key', $eventKey)->where('channel', $channel)->first();

        return ['id' => (int) $delivery->id, 'created' => $created];
    }

    private function render(string $text, array $values, string $name): string
    {
        $values['recipient_name'] = $name;
        $replacements = [];
        foreach ($values as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $replacements['{{ '.$key.' }}'] = (string) ($value ?? '');
            }
        }

        return strtr($text, $replacements);
    }

    private function firebaseConfigured(): bool
    {
        $path = (string) config('services.firebase.service_account_path');

        return (string) config('services.firebase.project_id') !== '' && $path !== '' && is_file($path);
    }
}
