<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlumniAccountRecoveryAlert extends Notification
{
    public function __construct(
        public readonly string $alumniName,
        public readonly string $newEmailMasked,
        public readonly string $trackingCode,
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
        return (new MailMessage)
            ->subject('Security Alert: Your SEAIT Alumni Account Recovery Was Approved')
            ->greeting("Hello {$this->alumniName},")
            ->line("An account recovery request ({$this->trackingCode}) for your SEAIT Alumni Portal profile was verified using government/school photo identification and approved by an institutional administrator.")
            ->line("A one-time password reset & activation link has been issued to **{$this->newEmailMasked}**.")
            ->line('**Did not request this change?** Contact the SEAIT Registrar or Alumni Office immediately so your account can be locked and investigated.');
    }
}

