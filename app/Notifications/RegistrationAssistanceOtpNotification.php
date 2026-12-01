<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RegistrationAssistanceOtpNotification extends Notification
{
    public function __construct(
        public readonly string $code,
        public readonly string $purpose = 'submit_claim',
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $actionDescription = $this->purpose === 'lookup_status'
            ? 'verify your identity for checking or updating an alumni claim request'
            : 'verify your email address for a SEAIT Registrar Claim Assistance request';

        return (new MailMessage)
            ->subject("Your SEAIT Verification Code: {$this->code}")
            ->greeting('SEAIT Alumni Identity Verification')
            ->line("Use the 6-digit verification code below to {$actionDescription}:")
            ->line("**{$this->code}**")
            ->line('This code expires in 10 minutes. Never share this code with anyone, including staff.')
            ->line('If you did not initiate this request, you can safely ignore this email.');
    }
}

