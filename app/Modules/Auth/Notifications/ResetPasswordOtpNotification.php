<?php

namespace App\Modules\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordOtpNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $otp)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $name = !empty($notifiable->name) ? $notifiable->name : 'User';

        return (new MailMessage)
            ->subject('DMARMS - Your Password Reset Verification Code')
            ->greeting("Hello {$name},")
            ->line('A password reset request was initiated for your DMARMS account.')
            ->line('Use the following 6-digit verification code to reset your password:')
            ->line("# {$this->otp}")
            ->line('This verification code is single-use and will expire in 15 minutes.')
            ->line('If you did not request this verification code, please ignore this email or contact your Plant Administrator immediately.');
    }
}

