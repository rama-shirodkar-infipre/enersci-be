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
        $templateBody = $template?->body
            ?? 'Hello {{ recipient_name }}, use this reset token to choose a new password: {{ reset_token }}. The token expires in 60 minutes.';
        $body = strtr($templateBody, [
            '{{ recipient_name }}' => (string) $notifiable->name,
            '{{ reset_token }}' => $this->token,
        ]);

        if (! str_contains($templateBody, '{{ reset_token }}')) {
            $body .= "\n\nPassword reset token: ".$this->token;
        }

        return (new MailMessage)->subject($subject)->line($body);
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
