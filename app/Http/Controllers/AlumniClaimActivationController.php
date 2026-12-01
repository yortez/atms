<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AlumniCredentialService;
use App\Services\AlumniRegistrationLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AlumniClaimActivationController extends Controller
{
    use PasswordValidationRules;

    public function show(Request $request, string $trackingCode): Response
    {
        $normalizedTracking = Str::upper(trim($trackingCode));
        $rawToken = trim((string) $request->query('token', ''));

        $assistanceRequest = AlumniRegistrationAssistanceRequest::query()
            ->with(['resolvedProfile.user'])
            ->where('tracking_code', $normalizedTracking)
            ->first();

        [$valid, $invalidReason] = $this->inspectClaimState($assistanceRequest, $rawToken);

        return Inertia::render('auth/claim-account', [
            'valid' => $valid,
            'invalidReason' => $invalidReason,
            'trackingCode' => $normalizedTracking,
            'token' => $valid ? $rawToken : null,
            'recipientName' => $valid ? ($assistanceRequest?->resolvedProfile?->name ?? $assistanceRequest?->name) : null,
            'username' => $valid ? ($assistanceRequest?->released_username ?? $assistanceRequest?->resolvedProfile?->user?->username) : null,
            'email' => $valid ? $assistanceRequest?->email : null,
            'expiresAt' => $valid ? $assistanceRequest?->claim_token_expires_at?->toIso8601String() : null,
        ]);
    }

    public function store(
        Request $request,
        string $trackingCode,
        ActivityLogger $activityLogger,
        AlumniRegistrationLogger $registrationLogger,
    ): RedirectResponse {
        $normalizedTracking = Str::upper(trim($trackingCode));

        $validated = $request->validate([
            'token' => ['required', 'string', 'min:32', 'max:128'],
            'date_of_birth' => ['required', 'date_format:Y-m-d'],
            'password' => $this->passwordRules(),
        ]);

        $rawToken = trim((string) $validated['token']);

        DB::transaction(function () use (
            $normalizedTracking,
            $rawToken,
            $validated,
            $activityLogger,
            $registrationLogger,
        ): void {
            $assistanceRequest = AlumniRegistrationAssistanceRequest::query()
                ->with(['resolvedProfile.user'])
                ->where('tracking_code', $normalizedTracking)
                ->lockForUpdate()
                ->first();

            [$valid, $invalidReason] = $this->inspectClaimState($assistanceRequest, $rawToken);

            if (! $valid || ! $assistanceRequest || ! $assistanceRequest->resolvedProfile) {
                throw ValidationException::withMessages([
                    'token' => $invalidReason === 'expired'
                        ? 'This activation link has expired. Please request a fresh claim link from the Status Checker.'
                        : 'This activation link is invalid or has already been used.',
                ]);
            }

            $profile = $assistanceRequest->resolvedProfile;
            $expectedDob = $profile->date_of_birth?->toDateString()
                ?? $assistanceRequest->date_of_birth?->toDateString();

            if ($expectedDob !== $validated['date_of_birth']) {
                throw ValidationException::withMessages([
                    'date_of_birth' => 'The date of birth entered does not match our verified graduate record.',
                ]);
            }

            $user = User::query()
                ->where('alumni_profile_id', $profile->id)
                ->lockForUpdate()
                ->first();

            $credentialService = app(AlumniCredentialService::class);
            $targetEmail = Str::lower(trim($assistanceRequest->email));

            $emailTakenByOther = User::withTrashed()
                ->where('email', $targetEmail)
                ->when($user !== null, fn ($q) => $q->whereKeyNot($user->id))
                ->exists();

            if ($emailTakenByOther) {
                throw ValidationException::withMessages([
                    'token' => 'This email address is already linked to another portal account. Please contact the Alumni Office.',
                ]);
            }

            if (! $user) {
                $username = $assistanceRequest->released_username ?: $credentialService->generateUniqueUsername(
                    $profile->first_name,
                    $profile->middle_name,
                    $profile->last_name,
                    $profile->name,
                );

                $user = new User([
                    'name' => $profile->name,
                    'username' => $username,
                    'email' => $targetEmail,
                    'password' => $validated['password'],
                    'alumni_profile_id' => $profile->id,
                ]);
            } else {
                $user->fill([
                    'username' => $user->username ?: ($assistanceRequest->released_username ?: $credentialService->generateUniqueUsername(
                        $profile->first_name,
                        $profile->middle_name,
                        $profile->last_name,
                        $profile->name,
                        $user->id,
                    )),
                    'email' => $targetEmail,
                    'password' => $validated['password'],
                ]);
            }

            $user->email_verified_at = $user->email_verified_at ?? now();
            $user->claimed_at = now();
            $user->setRememberToken(Str::random(60));
            $user->save();

            $alumniRole = \App\Models\Role::query()->firstOrCreate(
                ['name' => 'alumni'],
                ['label' => 'Alumni'],
            );
            $user->roles()->syncWithoutDetaching([
                $alumniRole->id => ['created_at' => now()],
            ]);

            $user->tokens()->delete();
            $user->clearReleasedAssistancePasswords();

            if (Str::endsWith(Str::lower((string) $profile->email), '@alumni.local') || blank($profile->email)) {
                $profile->forceFill(['email' => $targetEmail])->save();
            }

            $assistanceRequest->forceFill([
                'email_verified_at' => $assistanceRequest->email_verified_at ?? now(),
                'claim_token_hash' => null,
                'claim_token_expires_at' => null,
                'claimed_at' => now(),
                'released_username' => $user->username,
                'released_password' => null,
            ])->save();

            $registrationLogger->record(
                'registration_completed',
                $assistanceRequest->student_number ?? $user->username ?? $targetEmail,
                $user,
                $profile,
            );

            $activityLogger->record('alumni.account_claimed_via_link', $assistanceRequest, [
                'user_id' => $user->id,
                'alumni_profile_id' => $profile->id,
                'tracking_code' => $assistanceRequest->tracking_code,
            ]);
        });

        return to_route('login')->with(
            'status',
            'Your SEAIT Alumni account is now activated! Sign in below with your username or email and your new password.',
        );
    }

    /**
     * @return array{0: bool, 1: 'invalid'|'already_claimed'|'expired'|null}
     */
    private function inspectClaimState(?AlumniRegistrationAssistanceRequest $request, string $rawToken): array
    {
        if (! $request || $request->status !== 'reviewed' || $rawToken === '') {
            return [false, 'invalid'];
        }

        if ($request->claimed_at !== null) {
            return [false, 'already_claimed'];
        }

        if (blank($request->claim_token_hash) || $request->claim_token_expires_at === null) {
            return [false, 'invalid'];
        }

        $providedHash = hash('sha256', $rawToken);
        if (! hash_equals($request->claim_token_hash, $providedHash)) {
            return [false, 'invalid'];
        }

        if ($request->claim_token_expires_at->isPast()) {
            return [false, 'expired'];
        }

        return [true, null];
    }
}
