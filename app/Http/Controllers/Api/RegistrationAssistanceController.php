<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AlumniRegistrationAssistanceController;
use App\Http\Controllers\Controller;
use App\Models\AcademicProgram;
use App\Models\AlumniProfile;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Models\AlumniStudentNumber;
use App\Models\Degree;
use App\Models\ProgramDegree;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AlumniAccountRecoveryAlert;
use App\Notifications\AlumniClaimLinkReleased;
use App\Notifications\AlumniMoreInfoRequested;
use App\Services\ActivityLogger;
use App\Services\AlumniCredentialService;
use App\Services\ClaimRiskAssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RegistrationAssistanceController extends Controller
{
    public function index(Request $request, ClaimRiskAssessmentService $riskService): JsonResponse
    {
        $this->authorize('manageRegistrationAssistance');

        $statusParam = $request->query('status');

        $query = AlumniRegistrationAssistanceRequest::query()
            ->with(['program:id,code,name', 'reviewedBy:id,name']);

        if (is_string($statusParam) && $statusParam !== '' && $statusParam !== 'all') {
            $query->where('status', $statusParam);
        }

        if (
            $request->user()->hasRole('department-coordinator')
            && ! $request->user()->hasRole('system-administrator', 'alumni-coordinator')
        ) {
            $assignedProgramIds = $request->user()->assignedPrograms()->pluck('academic_programs.id');
            $query->where(function ($q) use ($assignedProgramIds) {
                $q->whereIn('academic_program_id', $assignedProgramIds)
                    ->orWhereNull('academic_program_id');
            });
        }

        $paginator = $query
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest()
            ->paginate(25);

        $studentNumbers = collect($paginator->items())
            ->pluck('student_number')
            ->filter()
            ->map(fn ($s) => Str::upper(trim((string) $s)))
            ->unique()
            ->values();

        $eduRecords = AlumniStudentNumber::query()
            ->with(['alumniProfile.user', 'alumniProfile.studentNumbers', 'programDegree.program:id,code,name'])
            ->whereIn('student_number', $studentNumbers)
            ->get()
            ->keyBy(fn (AlumniStudentNumber $rec) => Str::upper(trim($rec->student_number)));

        foreach ($paginator->items() as $item) {
            $normalizedSn = filled($item->student_number)
                ? Str::upper(trim((string) $item->student_number))
                : '';
            $edu = $normalizedSn !== '' ? $eduRecords->get($normalizedSn) : null;
            $matchedProfile = null;

            if ($edu === null) {
                $matchedProfile = $riskService->findMatchingProfile($item);
                if ($matchedProfile !== null) {
                    $edu = $riskService->selectBestStudentNumberRecord($item, $matchedProfile);
                }
            }

            $diagnostic = $riskService->evaluateRequest($item, $edu, $matchedProfile);

            $item->setAttribute('registrar_match', $diagnostic);
            $item->setAttribute('has_id_document', $item->hasIdEvidence());
            $item->setAttribute('has_selfie_document', $item->hasSelfieEvidence());
            $item->setAttribute('evidence_purged', $item->evidence_purged_at !== null);
            $item->setAttribute('is_email_verified', $item->email_verified_at !== null);
            $item->setAttribute('claim_link_active', $item->hasActiveClaimToken());
            $item->setAttribute('is_claimed_via_link', $item->claimed_at !== null);
        }

        return response()->json([
            'data' => $paginator,
            'meta' => [
                'can_approve_escalations' => $request->user()->hasRole('system-administrator', 'alumni-coordinator'),
            ],
        ]);
    }

    public function evidence(
        Request $request,
        AlumniRegistrationAssistanceRequest $assistanceRequest,
        string $kind,
        ActivityLogger $activityLogger,
        ClaimRiskAssessmentService $riskService,
    ): StreamedResponse {
        $this->authorize('manageRegistrationAssistance');
        abort_unless(in_array($kind, ['id', 'selfie'], true), 404);

        $this->ensureReviewerWithinProgramScope($request->user(), $assistanceRequest);

        [$edu, $matchedProfile] = $riskService->locateRegistrarRecord($assistanceRequest);
        $diagnostic = $riskService->evaluateRequest($assistanceRequest, $edu, $matchedProfile);

        if (
            $diagnostic['escalated_to_admin']
            && ! $request->user()->hasRole('system-administrator', 'alumni-coordinator')
        ) {
            abort(403, 'High-risk escalated evidence may only be viewed by an Alumni Coordinator or System Administrator.');
        }

        $disk = $assistanceRequest->id_document_disk ?: 'local';
        $path = $kind === 'selfie'
            ? $assistanceRequest->selfie_document_path
            : $assistanceRequest->id_document_path;
        $originalName = $kind === 'selfie'
            ? ($assistanceRequest->selfie_document_original_name ?: 'selfie-verification.jpg')
            : ($assistanceRequest->id_document_original_name ?: 'valid-id.jpg');

        abort_unless(
            filled($path)
            && $assistanceRequest->evidence_purged_at === null
            && Storage::disk($disk)->exists((string) $path),
            404,
            'Verification document not found or purged under data retention policy.',
        );

        $activityLogger->record('alumni.claim_evidence_viewed', $assistanceRequest, [
            'evidence_kind' => $kind,
            'tracking_code' => $assistanceRequest->tracking_code,
        ]);

        return Storage::disk($disk)->response((string) $path, $originalName, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(
        Request $request,
        AlumniRegistrationAssistanceRequest $assistanceRequest,
        ActivityLogger $activityLogger,
        ClaimRiskAssessmentService $riskService,
    ): JsonResponse {
        $this->authorize('manageRegistrationAssistance');
        $this->ensureReviewerWithinProgramScope($request->user(), $assistanceRequest);

        $data = $request->validate([
            'status' => ['required', Rule::in(['reviewed', 'needs_more_information', 'rejected'])],
            'review_note' => ['nullable', 'string', 'max:2000'],
            'identity_verified_attestation' => ['sometimes', 'boolean'],
            'resolution_action' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(['manual_review', 'sync_record', 'create_record', 'provision_account']),
            ],
            'academic_program_id' => ['sometimes', 'nullable', 'integer', 'exists:academic_programs,id'],
            'graduation_year' => ['sometimes', 'nullable', 'integer', 'min:1950', 'max:2100'],
            'student_number' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);

        [$edu, $matchedProfile] = $riskService->locateRegistrarRecord($assistanceRequest);
        $diagnostic = $riskService->evaluateRequest($assistanceRequest, $edu, $matchedProfile);

        if (
            $diagnostic['escalated_to_admin']
            && $data['status'] === 'reviewed'
            && ! $request->user()->hasRole('system-administrator', 'alumni-coordinator')
        ) {
            abort(
                403,
                'Already-claimed or high-risk recovery requests must be reviewed and approved by an Alumni Coordinator or System Administrator.',
            );
        }

        $resolutionAction = $data['resolution_action'] ?? ($data['status'] === 'reviewed' ? 'manual_review' : null);

        if ($data['status'] === 'reviewed' && in_array($resolutionAction, ['sync_record', 'create_record', 'provision_account'], true)) {
            if (empty($data['identity_verified_attestation'])) {
                throw ValidationException::withMessages([
                    'identity_verified_attestation' => 'You must confirm that you verified the applicant’s photo identification against SEAIT Registrar records before approving.',
                ]);
            }

            if (! $assistanceRequest->hasIdEvidence()) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot approve credentials without a Valid ID upload on file. Request more information from the applicant first.',
                ]);
            }

            if ($diagnostic['requires_selfie'] && ! $assistanceRequest->hasSelfieEvidence()) {
                throw ValidationException::withMessages([
                    'status' => 'This high-risk or mismatched claim requires a Selfie holding a Valid ID before approval. Set status to "Needs More Information" so the applicant can upload one.',
                ]);
            }
        }

        $resolvedProfileId = $assistanceRequest->resolved_alumni_profile_id;
        $releasedUsername = $assistanceRequest->released_username;
        $resolvedName = $assistanceRequest->name;
        $rawClaimToken = null;
        $previousEmailToAlert = null;

        DB::transaction(function () use (
            $request,
            $assistanceRequest,
            $data,
            $diagnostic,
            &$resolutionAction,
            &$resolvedProfileId,
            &$releasedUsername,
            &$resolvedName,
            &$rawClaimToken,
            &$previousEmailToAlert,
        ): void {
            if (! empty($data['academic_program_id'])) {
                $assistanceRequest->academic_program_id = (int) $data['academic_program_id'];
            }
            if (! empty($data['graduation_year'])) {
                $assistanceRequest->graduation_year = (int) $data['graduation_year'];
            }
            if (! empty($data['student_number'])) {
                $assistanceRequest->student_number = Str::upper(trim((string) $data['student_number']));
            }

            if ($data['status'] === 'reviewed' && in_array($resolutionAction, ['sync_record', 'create_record', 'provision_account'], true)) {
                $profile = $this->resolveAlumniProfile(
                    $assistanceRequest,
                    $resolutionAction,
                    $request->user()->id,
                );
                $resolvedProfileId = $profile->id;
                $resolvedName = $profile->name;

                $studentNumber = Str::upper(trim((string) (
                    $assistanceRequest->student_number
                    ?: $profile->studentNumbers()->orderBy('id')->value('student_number')
                    ?: ''
                )));

                if ($studentNumber !== '' && blank($assistanceRequest->student_number)) {
                    $assistanceRequest->student_number = $studentNumber;
                }

                $existingUser = User::query()->where('alumni_profile_id', $profile->id)->first();
                $wasActivelyClaimed = $existingUser !== null && $existingUser->isActivelyClaimedAlumni();

                if ($wasActivelyClaimed) {
                    $priorEmail = Str::lower(trim((string) ($existingUser->email ?: $profile->email)));
                    if (
                        $priorEmail !== ''
                        && ! Str::endsWith($priorEmail, '@alumni.local')
                        && $priorEmail !== Str::lower(trim($assistanceRequest->email))
                    ) {
                        $previousEmailToAlert = $priorEmail;
                    }
                }

                $user = $this->prepareUserForClaimLink(
                    $profile,
                    $assistanceRequest->email,
                    $profile->name,
                );

                $releasedUsername = $user->username;
                $rawClaimToken = Str::random(64);
            }

            $assistanceRequest->forceFill([
                'status' => $data['status'],
                'risk_level' => $diagnostic['risk_level'],
                'risk_flags' => $diagnostic['risk_flags'],
                'reviewed_by_user_id' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
                'identity_verified_attestation' => $data['status'] === 'reviewed'
                    ? (bool) ($data['identity_verified_attestation'] ?? false)
                    : false,
                'resolution_action' => $resolutionAction,
                'resolved_alumni_profile_id' => $resolvedProfileId,
                'credential_delivery_method' => $data['status'] === 'reviewed' ? 'claim_link' : null,
                'released_username' => $releasedUsername,
                'released_password' => null,
                'claim_token_hash' => $rawClaimToken !== null ? hash('sha256', $rawClaimToken) : null,
                'claim_token_expires_at' => $rawClaimToken !== null ? now()->addHours(24) : null,
                'claimed_at' => $rawClaimToken !== null ? null : $assistanceRequest->claimed_at,
                'previous_email_snapshot' => $previousEmailToAlert ?? $assistanceRequest->previous_email_snapshot,
            ])->save();
        });

        if ($rawClaimToken !== null && filled($releasedUsername)) {
            $claimUrl = route('alumni.claim-account.show', [
                'trackingCode' => $assistanceRequest->tracking_code,
                'token' => $rawClaimToken,
            ]);

            Notification::route('mail', $assistanceRequest->email)->notify(
                new AlumniClaimLinkReleased(
                    $resolvedName,
                    (string) $releasedUsername,
                    $assistanceRequest->tracking_code,
                    $claimUrl,
                    $data['review_note'] ?? null,
                ),
            );
        }

        if ($previousEmailToAlert !== null) {
            Notification::route('mail', $previousEmailToAlert)->notify(
                new AlumniAccountRecoveryAlert(
                    $resolvedName,
                    AlumniRegistrationAssistanceController::maskEmail($assistanceRequest->email),
                    $assistanceRequest->tracking_code,
                ),
            );
        }

        if ($data['status'] === 'needs_more_information') {
            $statusUrl = route('alumni.registration-assistance.create', [
                'lookup_reference' => $assistanceRequest->tracking_code,
                'lookup_identifier' => $assistanceRequest->email,
            ]);

            Notification::route('mail', $assistanceRequest->email)->notify(
                new AlumniMoreInfoRequested(
                    $assistanceRequest->name,
                    $assistanceRequest->tracking_code,
                    $data['review_note'] ?? null,
                    $statusUrl,
                ),
            );
        }

        $activityLogger->record('alumni.registration_assistance_reviewed', $assistanceRequest, [
            'tracking_code' => $assistanceRequest->tracking_code,
            'status' => $data['status'],
            'risk_level' => $assistanceRequest->risk_level,
            'identity_verified_attestation' => $assistanceRequest->identity_verified_attestation,
            'resolution_action' => $resolutionAction,
            'resolved_alumni_profile_id' => $resolvedProfileId,
            'alerted_previous_email' => $previousEmailToAlert !== null,
        ]);

        return response()->json(['data' => [
            'id' => $assistanceRequest->id,
            'tracking_code' => $assistanceRequest->tracking_code,
            'status' => $assistanceRequest->status,
            'resolution_action' => $assistanceRequest->resolution_action,
            'resolved_alumni_profile_id' => $assistanceRequest->resolved_alumni_profile_id,
            'credential_delivery_method' => $assistanceRequest->credential_delivery_method,
            'released_username' => $assistanceRequest->released_username,
        ]]);
    }

    private function ensureReviewerWithinProgramScope(
        User $reviewer,
        AlumniRegistrationAssistanceRequest $assistanceRequest,
    ): void {
        if (
            $reviewer->hasRole('department-coordinator')
            && ! $reviewer->hasRole('system-administrator', 'alumni-coordinator')
            && $assistanceRequest->academic_program_id !== null
        ) {
            abort_unless(
                $reviewer->assignedPrograms()->where('academic_programs.id', $assistanceRequest->academic_program_id)->exists(),
                403,
                'You are not authorized to review assistance requests outside your assigned programs.',
            );
        }
    }

    private function resolveAlumniProfile(
        AlumniRegistrationAssistanceRequest $req,
        string $resolutionAction,
        int $actorUserId,
    ): AlumniProfile {
        $riskService = app(ClaimRiskAssessmentService::class);
        $normalizedSn = filled($req->student_number) ? Str::upper(trim((string) $req->student_number)) : '';
        $existingEdu = $normalizedSn !== ''
            ? AlumniStudentNumber::query()->with('alumniProfile')->where('student_number', $normalizedSn)->first()
            : null;

        if (filled($req->last_name) || filled($req->first_name)) {
            $firstName = trim((string) $req->first_name);
            $middleName = trim((string) $req->middle_name);
            $lastName = trim((string) $req->last_name);
        } else {
            [$firstName, $middleName, $lastName] = app(AlumniCredentialService::class)->parseFullName($req->name);
        }

        $profile = $existingEdu?->alumniProfile ?? $riskService->findMatchingProfile($req);

        if ($profile !== null) {
            // Only overwrite official Registrar name / DOB when reviewer explicitly selects sync_record
            if ($resolutionAction === 'sync_record') {
                $profile->forceFill([
                    'name' => $req->name,
                    'first_name' => $firstName !== '' ? $firstName : $profile->first_name,
                    'middle_name' => $middleName !== '' ? $middleName : $profile->middle_name,
                    'last_name' => $lastName !== '' ? $lastName : $profile->last_name,
                    'email' => $req->email,
                    'date_of_birth' => $req->date_of_birth->toDateString(),
                ])->save();
            } elseif (
                $resolutionAction === 'provision_account'
                && (blank($profile->email) || Str::endsWith(Str::lower($profile->email), '@alumni.local'))
            ) {
                $profile->forceFill(['email' => $req->email])->save();
            }

            if ($normalizedSn !== '' && ! $profile->studentNumbers()->where('student_number', $normalizedSn)->exists()) {
                $programDegreeId = $this->resolveProgramDegreeId($req->academic_program_id);
                DB::table('alumni_education_records')->insert([
                    'alumni_profile_id' => $profile->id,
                    'student_number' => $normalizedSn,
                    'program_degree_id' => $programDegreeId,
                    'graduation_year' => $req->graduation_year,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $profile;
        }

        $profile = AlumniProfile::create([
            'name' => $req->name,
            'first_name' => $firstName,
            'middle_name' => $middleName !== '' ? $middleName : null,
            'last_name' => $lastName,
            'email' => $req->email,
            'date_of_birth' => $req->date_of_birth->toDateString(),
            'profile_status' => 'active',
            'created_by_user_id' => $actorUserId,
        ]);

        $programDegreeId = $this->resolveProgramDegreeId($req->academic_program_id);
        $studentNumberToStore = $normalizedSn !== '' ? $normalizedSn : sprintf('REG-%05d', $req->id);

        DB::table('alumni_education_records')->insert([
            'alumni_profile_id' => $profile->id,
            'student_number' => $studentNumberToStore,
            'program_degree_id' => $programDegreeId,
            'graduation_year' => $req->graduation_year,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $profile;
    }

    private function resolveProgramDegreeId(?int $programId): ?int
    {
        if (! $programId) {
            return null;
        }

        $existingOffering = ProgramDegree::query()
            ->where('program_id', $programId)
            ->first();

        if ($existingOffering) {
            return $existingOffering->id;
        }

        $program = AcademicProgram::find($programId);
        if (! $program) {
            return null;
        }

        $degree = Degree::firstOrCreate(
            ['code' => $program->code],
            [
                'title' => $program->name,
                'degree_level' => 'bachelor',
                'is_active' => true,
            ],
        );

        $offering = ProgramDegree::firstOrCreate(
            [
                'program_id' => $program->id,
                'degree_id' => $degree->id,
            ],
            ['is_active' => true],
        );

        return $offering->id;
    }

    /**
     * Ensures a User record with an assigned username exists for the profile without setting a predictable plaintext password.
     * The graduate sets their own password privately using the 24-hour signed activation link.
     */
    private function prepareUserForClaimLink(
        AlumniProfile $profile,
        string $email,
        string $name,
    ): User {
        $credentialService = app(AlumniCredentialService::class);
        $normalizedEmail = Str::lower(trim($email));

        $existingByProfile = User::query()->where('alumni_profile_id', $profile->id)->first();
        if ($existingByProfile) {
            if (blank($existingByProfile->username)) {
                $existingByProfile->username = $credentialService->generateUniqueUsername(
                    $profile->first_name,
                    $profile->middle_name,
                    $profile->last_name,
                    $profile->name,
                    $existingByProfile->id,
                );
                $existingByProfile->save();
            }

            $alumniRole = Role::query()->firstOrCreate(
                ['name' => 'alumni'],
                ['label' => 'Alumni'],
            );
            $existingByProfile->roles()->syncWithoutDetaching([
                $alumniRole->id => ['created_at' => now()],
            ]);

            return $existingByProfile;
        }

        $user = User::query()->where('email', $normalizedEmail)->whereNull('alumni_profile_id')->first();
        if (! $user) {
            $emailToAssign = User::withTrashed()->where('email', $normalizedEmail)->exists()
                ? Str::lower(Str::random(10)).'@alumni.local'
                : $normalizedEmail;

            $user = new User([
                'name' => $name,
                'username' => $credentialService->generateUniqueUsername(
                    $profile->first_name,
                    $profile->middle_name,
                    $profile->last_name,
                    $profile->name,
                ),
                'email' => $emailToAssign,
                'password' => Str::random(48),
                'alumni_profile_id' => $profile->id,
            ]);
            $user->email_verified_at = now();
            $user->save();
        } else {
            $user->forceFill([
                'alumni_profile_id' => $profile->id,
                'email_verified_at' => $user->email_verified_at ?? now(),
                'username' => $user->username ?: $credentialService->generateUniqueUsername(
                    $profile->first_name,
                    $profile->middle_name,
                    $profile->last_name,
                    $profile->name,
                    $user->id,
                ),
            ])->save();
        }

        $alumniRole = Role::query()->firstOrCreate(
            ['name' => 'alumni'],
            ['label' => 'Alumni'],
        );
        $user->roles()->syncWithoutDetaching([
            $alumniRole->id => ['created_at' => now()],
        ]);

        return $user;
    }
}
