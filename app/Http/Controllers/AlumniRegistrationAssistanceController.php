<?php

namespace App\Http\Controllers;

use App\Models\AcademicProgram;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Notifications\AlumniClaimLinkReleased;
use App\Services\ActivityLogger;
use App\Services\AlumniCredentialService;
use App\Services\AlumniRegistrationLogger;
use App\Services\ClaimRiskAssessmentService;
use App\Services\RegistrationAssistanceOtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AlumniRegistrationAssistanceController extends Controller
{
    public const VALID_ID_TYPES = [
        'school_id',
        'diploma_tor',
        'national_id',
        'drivers_license',
        'passport',
        'prc_id',
        'other_gov_id',
    ];

    public function create(Request $request): Response
    {
        $programs = AcademicProgram::query()
            ->where('is_active', true)
            ->with('department:id,code,name')
            ->orderBy('name')
            ->get(['id', 'department_id', 'code', 'name'])
            ->map(fn (AcademicProgram $prog) => [
                'id' => $prog->id,
                'code' => $prog->code,
                'name' => $prog->name,
                'department_code' => $prog->department?->code,
            ])
            ->values();

        $lookupResult = null;
        $lookupError = null;

        if ($request->filled('lookup_reference') || $request->filled('lookup_identifier')) {
            $rateKey = 'assistance-status-lookup:'.$request->ip();
            if (RateLimiter::tooManyAttempts($rateKey, 10)) {
                abort(429, 'Too many status lookup attempts. Please wait a minute and try again.');
            }
            RateLimiter::hit($rateKey, 60);

            $trackingCode = Str::upper(trim((string) $request->query('lookup_reference', '')));
            $emailIdentifier = Str::lower(trim((string) $request->query('lookup_identifier', '')));

            // Enforce non-enumerable CLM-* tracking codes and verified email matching only
            $found = preg_match('/^CLM-\d{4}-[A-Z0-9]{8}$/', $trackingCode) === 1
                ? AlumniRegistrationAssistanceRequest::query()
                    ->with(['program:id,code,name', 'resolvedProfile.user:id,alumni_profile_id,username'])
                    ->where('tracking_code', $trackingCode)
                    ->first()
                : null;

            if ($found && $emailIdentifier !== '' && Str::lower($found->email) === $emailIdentifier) {
                $username = $found->status === 'reviewed'
                    ? ($found->released_username ?? $found->resolvedProfile?->user?->username)
                    : null;

                $claimLinkState = null;
                if ($found->status === 'reviewed') {
                    if ($found->claimed_at !== null) {
                        $claimLinkState = 'claimed';
                    } elseif ($found->hasActiveClaimToken()) {
                        $claimLinkState = 'active';
                    } else {
                        $claimLinkState = 'expired';
                    }
                }

                $lookupResult = [
                    'tracking_code' => $found->tracking_code,
                    'name' => $found->name,
                    'masked_email' => self::maskEmail($found->email),
                    'username' => $username,
                    'program' => $found->program ? "{$found->program->code} · {$found->program->name}" : null,
                    'graduation_year' => $found->graduation_year,
                    'status' => $found->status,
                    'claim_link_state' => $claimLinkState,
                    'claim_expires_at' => $found->hasActiveClaimToken()
                        ? $found->claim_token_expires_at?->toIso8601String()
                        : null,
                    'claimed_at' => $found->claimed_at?->toDateTimeString(),
                    'has_selfie_uploaded' => $found->hasSelfieEvidence(),
                    'review_note' => $found->review_note,
                    'reviewed_at' => $found->reviewed_at?->toDateTimeString(),
                    'created_at' => $found->created_at?->toDateTimeString(),
                ];
            } else {
                $lookupError = 'No matching claim request was found. Enter your exact Reference Code (e.g. CLM-2026-XXXXXXXX) and the email address used on your request.';
            }
        }

        return Inertia::render('auth/registration-assistance', [
            'status' => $request->session()->get('status'),
            'reference' => $request->session()->get('reference'),
            'programs' => $programs,
            'lookupResult' => $lookupResult,
            'lookupError' => $lookupError,
        ]);
    }

    public function sendOtp(Request $request, RegistrationAssistanceOtpService $otpService): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'purpose' => ['nullable', 'string', Rule::in(['submit_claim', 'lookup_status'])],
        ]);

        $email = Str::lower(trim((string) $validated['email']));
        if (Str::endsWith($email, '@alumni.local')) {
            throw ValidationException::withMessages([
                'email' => 'Please use an active personal or institutional email address you can receive messages on.',
            ]);
        }

        $purpose = $validated['purpose'] ?? 'submit_claim';
        $emailRateKey = "assistance-otp-email:{$purpose}:{$email}";
        if (RateLimiter::tooManyAttempts($emailRateKey, 4)) {
            throw ValidationException::withMessages([
                'email' => 'Too many verification codes sent to this email. Please wait a few minutes before trying again.',
            ]);
        }
        RateLimiter::hit($emailRateKey, 300);

        $otpService->issueOtp($email, $purpose, $request->ip());

        return response()->json([
            'message' => 'A 6-digit verification code has been sent to your email address.',
        ]);
    }

    public function verifyOtp(Request $request, RegistrationAssistanceOtpService $otpService): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'code' => ['required', 'string', 'min:6', 'max:10'],
            'purpose' => ['nullable', 'string', Rule::in(['submit_claim', 'lookup_status'])],
        ]);

        $email = Str::lower(trim((string) $validated['email']));
        $purpose = $validated['purpose'] ?? 'submit_claim';

        $verifiedToken = $otpService->verifyOtp($email, (string) $validated['code'], $purpose);
        if ($verifiedToken === null) {
            throw ValidationException::withMessages([
                'code' => 'Invalid or expired verification code. Please check your inbox and try again.',
            ]);
        }

        return response()->json([
            'verified_token' => $verifiedToken,
            'email' => $email,
        ]);
    }

    public function precheck(
        Request $request,
        ClaimRiskAssessmentService $riskService,
    ): JsonResponse {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'academic_program_id' => ['required', 'integer', 'exists:academic_programs,id'],
            'graduation_year' => ['required', 'integer', 'min:1950', 'max:2100'],
            'date_of_birth' => ['required', 'date_format:Y-m-d'],
            'student_number' => ['nullable', 'string', 'max:64'],
        ]);

        $email = Str::lower(trim((string) $validated['email']));
        if (Str::endsWith($email, '@alumni.local')) {
            throw ValidationException::withMessages([
                'email' => 'Please use an active personal or institutional email address you can receive messages on.',
            ]);
        }

        $assessment = $riskService->evaluatePreSubmission([
            ...$validated,
            'email' => $email,
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'requires_selfie' => $assessment['requires_selfie'],
            'reason' => $assessment['reason'],
        ]);
    }

    public function store(
        Request $request,
        AlumniRegistrationLogger $logger,
        ClaimRiskAssessmentService $riskService,
    ): RedirectResponse {
        $usesStructuredName = $request->filled('last_name') || $request->filled('first_name');

        $commonRules = [
            'email' => ['required', 'string', 'email', 'max:255'],
            'email_confirmation' => ['sometimes', 'nullable', 'string', 'same:email'],
            'date_of_birth' => ['required', 'date_format:Y-m-d'],
            'student_number' => ['nullable', 'string', 'max:64'],
            'message' => ['nullable', 'string', 'max:1000'],
            'id_document_type' => ['required', 'string', Rule::in(self::VALID_ID_TYPES)],
            'id_document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'selfie_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];

        if ($usesStructuredName) {
            $validated = $request->validate([
                ...$commonRules,
                'last_name' => ['required', 'string', 'max:100'],
                'first_name' => ['required', 'string', 'max:100'],
                'middle_name' => ['nullable', 'string', 'max:100'],
                'academic_program_id' => ['required', 'integer', 'exists:academic_programs,id'],
                'graduation_year' => ['required', 'integer', 'min:1950', 'max:2100'],
            ]);

            $firstName = trim((string) $validated['first_name']);
            $middleName = isset($validated['middle_name']) ? trim((string) $validated['middle_name']) : '';
            $lastName = trim((string) $validated['last_name']);
            $fullName = trim($firstName.' '.($middleName !== '' ? $middleName.' ' : '').$lastName);

            $validated['name'] = $fullName;
            $validated['first_name'] = $firstName;
            $validated['middle_name'] = $middleName !== '' ? $middleName : null;
            $validated['last_name'] = $lastName;
        } else {
            $validated = $request->validate([
                ...$commonRules,
                'name' => ['required', 'string', 'max:255'],
                'academic_program_id' => ['nullable', 'integer', 'exists:academic_programs,id'],
                'graduation_year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            ]);

            $validated['name'] = trim((string) $validated['name']);
            [$firstName, $middleName, $lastName] = app(AlumniCredentialService::class)->parseFullName($validated['name']);
            $validated['first_name'] = $firstName !== '' ? $firstName : null;
            $validated['middle_name'] = $middleName !== '' ? $middleName : null;
            $validated['last_name'] = $lastName !== '' ? $lastName : null;
        }

        $email = Str::lower(trim((string) $validated['email']));
        if (Str::endsWith($email, '@alumni.local')) {
            throw ValidationException::withMessages([
                'email' => 'Please use an active personal or institutional email address you can receive messages on.',
            ]);
        }

        $existingDuplicate = AlumniRegistrationAssistanceRequest::query()
            ->where('email', $email)
            ->whereDate('date_of_birth', $validated['date_of_birth'])
            ->whereIn('status', ['pending', 'needs_more_information'])
            ->latest('id')
            ->first();

        if ($existingDuplicate !== null) {
            return to_route('alumni.registration-assistance.create')
                ->with('status', 'You already have an active verification request in the queue. Track its progress using your Reference Code below.')
                ->with('reference', $existingDuplicate->tracking_code);
        }

        $validated['email'] = $email;
        $validated['student_number'] = ! empty($validated['student_number'])
            ? Str::upper(trim((string) $validated['student_number']))
            : null;

        $precheck = $riskService->evaluatePreSubmission([
            'name' => $validated['name'],
            'first_name' => $validated['first_name'],
            'middle_name' => $validated['middle_name'],
            'last_name' => $validated['last_name'],
            'email' => $email,
            'date_of_birth' => $validated['date_of_birth'],
            'student_number' => $validated['student_number'],
            'academic_program_id' => $validated['academic_program_id'] ?? null,
            'graduation_year' => $validated['graduation_year'] ?? null,
            'ip_address' => $request->ip(),
        ]);

        if ($precheck['requires_selfie'] && ! $request->hasFile('selfie_document')) {
            throw ValidationException::withMessages([
                'selfie_document' => $precheck['reason']
                    ?? 'High-risk verification triggered: please attach a clear Selfie holding your Valid ID to complete this request.',
            ]);
        }

        if ($validated['student_number'] === null && $precheck['matched_education'] !== null) {
            $validated['student_number'] = Str::upper(trim((string) $precheck['matched_education']->student_number));
            if (empty($validated['academic_program_id'])) {
                $validated['academic_program_id'] = $precheck['matched_education']->programDegree?->program_id;
            }
        } elseif (empty($validated['academic_program_id']) && $precheck['matched_education'] !== null) {
            $validated['academic_program_id'] = $precheck['matched_education']->programDegree?->program_id;
        }

        $trackingCode = AlumniRegistrationAssistanceRequest::generateUniqueTrackingCode();
        $disk = 'local';
        $idFile = $request->file('id_document');
        $selfieFile = $request->file('selfie_document');
        $idPath = $idFile->store("claim-evidence/{$trackingCode}", $disk);
        $selfiePath = $selfieFile ? $selfieFile->store("claim-evidence/{$trackingCode}", $disk) : null;

        try {
            $assistanceRequest = DB::transaction(function () use (
                $validated,
                $trackingCode,
                $disk,
                $idFile,
                $idPath,
                $selfieFile,
                $selfiePath,
                $precheck,
                $request,
                $logger,
            ): AlumniRegistrationAssistanceRequest {
                $assistanceRequest = AlumniRegistrationAssistanceRequest::create([
                    'tracking_code' => $trackingCode,
                    'name' => $validated['name'],
                    'first_name' => $validated['first_name'],
                    'middle_name' => $validated['middle_name'],
                    'last_name' => $validated['last_name'],
                    'email' => $validated['email'],
                    'email_verified_at' => null,
                    'date_of_birth' => $validated['date_of_birth'],
                    'student_number' => $validated['student_number'],
                    'academic_program_id' => $validated['academic_program_id'] ?? null,
                    'graduation_year' => $validated['graduation_year'] ?? null,
                    'message' => $validated['message'] ?? null,
                    'id_document_type' => $validated['id_document_type'],
                    'id_document_disk' => $disk,
                    'id_document_path' => $idPath,
                    'id_document_original_name' => $idFile->getClientOriginalName(),
                    'id_document_mime_type' => $idFile->getMimeType() ?? 'application/octet-stream',
                    'selfie_document_path' => $selfiePath,
                    'selfie_document_original_name' => $selfieFile?->getClientOriginalName(),
                    'selfie_document_mime_type' => $selfieFile?->getMimeType(),
                    'status' => 'pending',
                    'risk_level' => $precheck['risk_level'],
                    'risk_flags' => $precheck['risk_flags'],
                    'submitted_ip' => $request->ip(),
                ]);

                $logger->record('assistance_requested', $validated['student_number'] ?? $validated['email']);

                return $assistanceRequest;
            });
        } catch (Throwable $e) {
            Storage::disk($disk)->delete(array_filter([$idPath, $selfiePath]));
            throw $e;
        }

        return to_route('alumni.registration-assistance.create')
            ->with('status', 'Your identity claim request has been submitted for Registrar / Coordinator review. Save your Reference Code below.')
            ->with('reference', $assistanceRequest->tracking_code);
    }

    public function uploadAdditionalEvidence(
        Request $request,
        RegistrationAssistanceOtpService $otpService,
        ClaimRiskAssessmentService $riskService,
        ActivityLogger $activityLogger,
    ): RedirectResponse {
        $validated = $request->validate([
            'tracking_code' => ['required', 'string', 'max:32'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'email_verification_token' => ['required', 'string'],
            'selfie_document' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'id_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $trackingCode = Str::upper(trim((string) $validated['tracking_code']));
        $email = Str::lower(trim((string) $validated['email']));

        $assistanceRequest = AlumniRegistrationAssistanceRequest::query()
            ->where('tracking_code', $trackingCode)
            ->first();

        if (! $assistanceRequest || Str::lower($assistanceRequest->email) !== $email || $assistanceRequest->status !== 'needs_more_information') {
            throw ValidationException::withMessages([
                'tracking_code' => 'This request is not currently awaiting additional verification files.',
            ]);
        }

        if (! $otpService->validateVerifiedToken($email, $validated['email_verification_token'], 'lookup_status', consume: true)) {
            throw ValidationException::withMessages([
                'email_verification_token' => 'Please verify your email with a 6-digit OTP code before uploading verification documents.',
            ]);
        }

        $disk = $assistanceRequest->id_document_disk ?: 'local';
        $selfieFile = $request->file('selfie_document');
        $newSelfiePath = $selfieFile->store("claim-evidence/{$trackingCode}", $disk);
        $oldSelfiePath = $assistanceRequest->selfie_document_path;

        $idFile = $request->file('id_document');
        $newIdPath = $idFile ? $idFile->store("claim-evidence/{$trackingCode}", $disk) : null;
        $oldIdPath = $idFile ? $assistanceRequest->id_document_path : null;

        [$edu, $profile] = $riskService->locateRegistrarRecord($assistanceRequest);
        $diagnostic = $riskService->evaluateRequest($assistanceRequest, $edu, $profile);

        $appendedMessage = $assistanceRequest->message;
        if (! empty($validated['message'])) {
            $appendedMessage = trim(($appendedMessage ? $appendedMessage."\n\n" : '').'[Follow-up]: '.trim((string) $validated['message']));
        }

        $assistanceRequest->forceFill([
            'selfie_document_path' => $newSelfiePath,
            'selfie_document_original_name' => $selfieFile->getClientOriginalName(),
            'selfie_document_mime_type' => $selfieFile->getMimeType() ?? 'image/jpeg',
            'id_document_path' => $newIdPath ?? $assistanceRequest->id_document_path,
            'id_document_original_name' => $idFile ? $idFile->getClientOriginalName() : $assistanceRequest->id_document_original_name,
            'id_document_mime_type' => $idFile ? ($idFile->getMimeType() ?? 'application/octet-stream') : $assistanceRequest->id_document_mime_type,
            'evidence_purged_at' => null,
            'message' => $appendedMessage,
            'status' => 'pending',
            'risk_level' => $diagnostic['risk_level'],
            'risk_flags' => $diagnostic['risk_flags'],
        ])->save();

        Storage::disk($disk)->delete(array_filter([$oldSelfiePath, $oldIdPath]));

        $activityLogger->record('alumni.claim_additional_evidence_uploaded', $assistanceRequest, [
            'tracking_code' => $assistanceRequest->tracking_code,
        ]);

        return to_route('alumni.registration-assistance.create', [
            'lookup_reference' => $trackingCode,
            'lookup_identifier' => $email,
        ])->with('status', 'Your additional verification photo has been uploaded and returned to the review queue.');
    }

    public function resendClaimLink(
        Request $request,
        RegistrationAssistanceOtpService $otpService,
        ActivityLogger $activityLogger,
    ): RedirectResponse {
        $validated = $request->validate([
            'tracking_code' => ['required', 'string', 'max:32'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'email_verification_token' => ['required', 'string'],
        ]);

        $trackingCode = Str::upper(trim((string) $validated['tracking_code']));
        $email = Str::lower(trim((string) $validated['email']));

        $assistanceRequest = AlumniRegistrationAssistanceRequest::query()
            ->with(['resolvedProfile.user'])
            ->where('tracking_code', $trackingCode)
            ->first();

        if (
            ! $assistanceRequest
            || Str::lower($assistanceRequest->email) !== $email
            || $assistanceRequest->status !== 'reviewed'
            || $assistanceRequest->claimed_at !== null
            || ! $assistanceRequest->resolvedProfile
        ) {
            throw ValidationException::withMessages([
                'tracking_code' => 'A new activation link cannot be issued for this request.',
            ]);
        }

        if (! $otpService->validateVerifiedToken($email, $validated['email_verification_token'], 'lookup_status', consume: true)) {
            throw ValidationException::withMessages([
                'email_verification_token' => 'Please verify your email with a 6-digit OTP code to request a fresh activation link.',
            ]);
        }

        $rawClaimToken = Str::random(64);
        $assistanceRequest->forceFill([
            'claim_token_hash' => hash('sha256', $rawClaimToken),
            'claim_token_expires_at' => now()->addHours(24),
            'released_password' => null,
        ])->save();

        $username = $assistanceRequest->released_username
            ?? $assistanceRequest->resolvedProfile->user?->username
            ?? 'alumni';

        $claimUrl = route('alumni.claim-account.show', [
            'trackingCode' => $assistanceRequest->tracking_code,
            'token' => $rawClaimToken,
        ]);

        Notification::route('mail', $assistanceRequest->email)->notify(
            new AlumniClaimLinkReleased(
                $assistanceRequest->resolvedProfile->name,
                $username,
                $assistanceRequest->tracking_code,
                $claimUrl,
                $assistanceRequest->review_note,
            ),
        );

        $activityLogger->record('alumni.claim_link_resent', $assistanceRequest, [
            'tracking_code' => $assistanceRequest->tracking_code,
        ]);

        return to_route('alumni.registration-assistance.create', [
            'lookup_reference' => $trackingCode,
            'lookup_identifier' => $email,
        ])->with('status', 'A fresh 24-hour Set-Password activation link has been sent to your verified email.');
    }

    public static function maskEmail(string $email): string
    {
        $parts = explode('@', trim($email), 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $len = strlen($local);
        if ($len <= 2) {
            $maskedLocal = substr($local, 0, 1).'***';
        } else {
            $maskedLocal = substr($local, 0, 2).'***'.substr($local, -1);
        }

        return "{$maskedLocal}@{$domain}";
    }
}
