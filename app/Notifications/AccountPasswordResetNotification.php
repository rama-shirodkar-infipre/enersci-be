<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class AccountPasswordResetNotification extends Notification
{
    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $template = DB::table('notification_templates')
            ->where('code', 'account.password_reset')
            ->where('channel', 'email')
            ->where('state', 'published')
            ->when(
                $notifiable->preferred_locale_id !== null,
                fn ($query) => $query->where('locale_id', $notifiable->preferred_locale_id),
            )
            ->orderByDesc('version')
            ->first();

        if (! $template) {
            $template = DB::table('notification_templates')
                ->where('code', 'account.password_reset')
                ->where('channel', 'email')
                ->where('state', 'published')
                ->orderByDesc('version')
                ->first();
        }

        $subject = $template?->subject ?? 'Reset your password';
        $frontendUrl = rtrim((string) config('app.frontend_url'), '/');
        $setupUrl = $frontendUrl.'/change-password?token='.urlencode($this->token).'&email='.urlencode((string) $notifiable->email);
        $templateBody = $template?->body
            ?? 'Hello {{ recipient_name }}, use the secure link below to choose your password. The link expires in 60 minutes: {{ reset_link }}';
        $body = strtr($templateBody, [
            '{{ recipient_name }}' => (string) $notifiable->name,
            '{{ reset_token }}' => $this->token,
            '{{ reset_link }}' => $setupUrl,
        ]);

        if (! str_contains($templateBody, '{{ reset_link }}') && ! str_contains($templateBody, '{{ reset_token }}')) {
            $body .= "\n\nSet your password: ".$setupUrl;
        }

        return (new MailMessage)->subject($subject)->line($body)->action('Set your password', $setupUrl);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
