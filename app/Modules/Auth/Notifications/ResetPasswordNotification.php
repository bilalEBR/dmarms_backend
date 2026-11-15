<?php

namespace App\Modules\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $resetUrl)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('DMARMS - Password Reset Request')
            ->greeting("Hello {$notifiable->name},")
            ->line('You are receiving this email because a password reset request was initiated for your DMARMS industrial account.')
            ->action('Reset Password', $this->resetUrl)
            ->line('This password reset link is single-use and will expire in 60 minutes.')
            ->line('If you did not request a password reset, please ignore this email or notify your Plant Operations Administrator.');
    }
}

