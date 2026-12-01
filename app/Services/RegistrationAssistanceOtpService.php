<?php

namespace App\Services;

use App\Models\RegistrationAssistanceOtp;
use App\Notifications\RegistrationAssistanceOtpNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class RegistrationAssistanceOtpService
{
    public const MAX_ATTEMPTS = 5;

    public function issueOtp(string $email, string $purpose = 'submit_claim', ?string $ipAddress = null): string
    {
        $normalizedEmail = Str::lower(trim($email));
        $code = sprintf('%06d', random_int(0, 999999));

        RegistrationAssistanceOtp::query()
            ->where('email', $normalizedEmail)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        RegistrationAssistanceOtp::create([
            'email' => $normalizedEmail,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(10),
            'ip_address' => $ipAddress,
        ]);

        Notification::route('mail', $normalizedEmail)->notify(
            new RegistrationAssistanceOtpNotification($code, $purpose),
        );

        return $code;
    }

    public function verifyOtp(string $email, string $code, string $purpose = 'submit_claim'): ?string
    {
        $normalizedEmail = Str::lower(trim($email));
        $cleanedCode = preg_replace('/\D/', '', $code) ?? '';

        if (strlen($cleanedCode) !== 6) {
            return null;
        }

        $otp = RegistrationAssistanceOtp::query()
            ->where('email', $normalizedEmail)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->whereNull('verified_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $otp || $otp->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }

        $otp->increment('attempts');

        if (! Hash::check($cleanedCode, $otp->code_hash)) {
            return null;
        }

        $rawToken = Str::random(64);
        $otp->forceFill([
            'verified_token_hash' => hash('sha256', $rawToken),
            'verified_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ])->save();

        return $rawToken;
    }

    public function validateVerifiedToken(
        string $email,
        ?string $rawToken,
        string $purpose = 'submit_claim',
        bool $consume = true,
    ): bool {
        if (blank($rawToken)) {
            return false;
        }

        $normalizedEmail = Str::lower(trim($email));
        $tokenHash = hash('sha256', trim((string) $rawToken));

        $otp = RegistrationAssistanceOtp::query()
            ->where('email', $normalizedEmail)
            ->where('purpose', $purpose)
            ->where('verified_token_hash', $tokenHash)
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $otp) {
            return false;
        }

        if ($consume) {
            $otp->forceFill(['consumed_at' => now()])->save();
        }

        return true;
    }
}

