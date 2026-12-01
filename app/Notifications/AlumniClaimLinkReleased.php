<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AlumniClaimLinkReleased extends Notification
{
    public function __construct(
        public readonly string $recipientName,
        public readonly string $username,
        public readonly string $trackingCode,
        public readonly string $claimUrl,
        public readonly ?string $reviewNote = null,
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
            ->subject("Activate Your SEAIT Alumni Account ({$this->trackingCode})")
            ->greeting("Hello {$this->recipientName},")
            ->line('Your SEAIT Registrar Claim Assistance request has been verified and approved.')
            ->line("Assigned Username: **{$this->username}**")
            ->line("Reference Code: **{$this->trackingCode}**");

        if (filled($this->reviewNote)) {
            $mail->line("Reviewer Note: {$this->reviewNote}");
        }

        return $mail
            ->action('Activate Account & Set Password', $this->claimUrl)
            ->line('For your protection, this one-time activation link expires in **24 hours** and no plaintext password is ever stored or displayed.')
            ->line('You will be asked to confirm your date of birth before setting your new password.');
    }
}

