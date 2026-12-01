<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlumniMoreInfoRequested extends Notification
{
    public function __construct(
        public readonly string $recipientName,
        public readonly string $trackingCode,
        public readonly ?string $reviewNote,
        public readonly string $statusUrl,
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
        $mail = (new MailMessage)
            ->subject("Additional Verification Needed ({$this->trackingCode})")
            ->greeting("Hello {$this->recipientName},")
            ->line("Your SEAIT Registrar Claim Assistance request (**{$this->trackingCode}**) requires additional identity verification before credentials can be released.");

        if (filled($this->reviewNote)) {
            $mail->line("Reviewer Instructions: {$this->reviewNote}");
        }

        return $mail
            ->action('Check Status & Upload Verification', $this->statusUrl)
            ->line('Use your tracking code and verified email address to view instructions or attach a Selfie holding your Valid ID.');
    }
}

