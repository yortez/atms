<?php

namespace App\Services;

use App\Models\AlumniProfile;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Models\AlumniStudentNumber;
use Illuminate\Support\Str;

class ClaimRiskAssessmentService
{
    public function __construct(private AlumniCredentialService $credentialService) {}

    /**
     * Pre-submission evaluation to determine if high-risk conditions (mismatch, unimported, or already-claimed active account)
     * require an immediate Selfie-with-ID upload before the request can be queued.
     *
     * @param  array{
     *     first_name?: string|null,
     *     middle_name?: string|null,
     *     last_name?: string|null,
     *     name?: string|null,
     *     email: string,
     *     date_of_birth: string,
     *     student_number?: string|null,
     *     academic_program_id?: int|null,
     *     graduation_year?: int|null,
     *     ip_address?: string|null
     * }  $input
     * @return array{
     *     requires_selfie: bool,
     *     risk_level: 'low'|'elevated'|'high_escalation',
     *     risk_flags: array<int, string>,
     *     reason: string|null,
     *     matched_profile: AlumniProfile|null,
     *     matched_education: AlumniStudentNumber|null
     * }
     */
    public function evaluatePreSubmission(array $input): array
    {
        $tempRequest = new AlumniRegistrationAssistanceRequest([
            'name' => $input['name'] ?? trim(($input['first_name'] ?? '').' '.($input['middle_name'] ?? '').' '.($input['last_name'] ?? '')),
            'first_name' => $input['first_name'] ?? null,
            'middle_name' => $input['middle_name'] ?? null,
            'last_name' => $input['last_name'] ?? null,
            'email' => Str::lower(trim($input['email'])),
            'date_of_birth' => $input['date_of_birth'],
            'student_number' => ! empty($input['student_number']) ? Str::upper(trim((string) $input['student_number'])) : null,
            'academic_program_id' => $input['academic_program_id'] ?? null,
            'graduation_year' => $input['graduation_year'] ?? null,
            'submitted_ip' => $input['ip_address'] ?? null,
        ]);

        [$edu, $profile] = $this->locateRegistrarRecord($tempRequest);
        $diagnostic = $this->evaluateRequest($tempRequest, $edu, $profile);

        return [
            'requires_selfie' => (bool) $diagnostic['requires_selfie'],
            'risk_level' => $diagnostic['risk_level'],
            'risk_flags' => $diagnostic['risk_flags'],
            'reason' => $diagnostic['selfie_reason'],
            'matched_profile' => $profile,
            'matched_education' => $edu,
        ];
    }

    /**
     * @return array{0: AlumniStudentNumber|null, 1: AlumniProfile|null}
     */
    public function locateRegistrarRecord(AlumniRegistrationAssistanceRequest $req): array
    {
        $normalizedSn = filled($req->student_number)
            ? Str::upper(trim((string) $req->student_number))
            : '';

        if ($normalizedSn !== '') {
            $edu = AlumniStudentNumber::query()
                ->with(['alumniProfile.user', 'alumniProfile.studentNumbers', 'programDegree.program:id,code,name'])
                ->where('student_number', $normalizedSn)
                ->first();

            if ($edu !== null) {
                return [$edu, $edu->alumniProfile];
            }
        }

        $matchedProfile = $this->findMatchingProfile($req);
        if ($matchedProfile !== null) {
            $bestSn = $this->selectBestStudentNumberRecord($req, $matchedProfile);

            return [$bestSn, $matchedProfile];
        }

        return [null, null];
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateRequest(
        AlumniRegistrationAssistanceRequest $req,
        ?AlumniStudentNumber $edu = null,
        ?AlumniProfile $matchedProfile = null,
    ): array {
        $profile = $edu?->alumniProfile ?? $matchedProfile;
        $riskFlags = [];

        $multiSourceCount = $this->countDistinctTargetsFromSource($req);
        if ($multiSourceCount >= 2) {
            $riskFlags[] = 'multiple_identities_from_source';
        }

        if (! $profile) {
            $riskFlags[] = 'unimported_graduate_record';
            $riskLevel = in_array('multiple_identities_from_source', $riskFlags, true) ? 'high_escalation' : 'elevated';

            return [
                'found' => false,
                'match_status' => 'not_found',
                'summary' => 'No matching alumni record found in registrar records (Unimported graduate — verify ID & Selfie carefully)',
                'recommended_action' => 'create_record',
                'risk_level' => $riskLevel,
                'risk_flags' => $riskFlags,
                'requires_selfie' => true,
                'selfie_reason' => 'We could not find an exact match in the pre-imported Registrar masterlist. Please attach a Selfie holding your Valid ID so a coordinator can verify and encode your official record.',
                'escalated_to_admin' => $riskLevel === 'high_escalation',
                'email_matches_masterlist' => false,
                'profile' => null,
            ];
        }

        $user = $profile->user;
        $isPreprovisioned = $user !== null;
        $isActivelyClaimed = $user !== null && $user->isActivelyClaimedAlumni();

        $reqLastName = $this->normalizeLastName($req->last_name ?: $req->name);
        $profLastName = $this->normalizeLastName($profile->last_name ?: $profile->name);
        $reqDob = $req->date_of_birth?->toDateString();
        $profDob = $profile->date_of_birth?->toDateString();

        $lastNameMatches = $reqLastName === $profLastName;
        $firstNameMatches = blank($req->first_name) || blank($profile->first_name)
            ? true
            : Str::lower(trim((string) $req->first_name)) === Str::lower(trim((string) $profile->first_name));
        $nameMatches = $lastNameMatches && $firstNameMatches;
        $dobMatches = $reqDob === $profDob;

        $officialProgramId = $edu?->programDegree?->program_id;
        $programMatches = ! $req->academic_program_id || ! $officialProgramId || (int) $req->academic_program_id === (int) $officialProgramId;
        $yearMatches = ! $req->graduation_year || ! $edu?->graduation_year || (int) $req->graduation_year === (int) $edu->graduation_year;

        $officialEmail = Str::lower(trim((string) $profile->email));
        $hasRealOfficialEmail = $officialEmail !== '' && ! Str::endsWith($officialEmail, '@alumni.local');
        $emailMatchesMasterlist = $hasRealOfficialEmail && $officialEmail === Str::lower(trim($req->email));

        if ($hasRealOfficialEmail && ! $emailMatchesMasterlist) {
            $riskFlags[] = 'new_unrecognized_email';
        }

        $competingClaims = $this->countCompetingClaimsForGraduate($req, $profile, $edu?->student_number);
        if ($competingClaims > 0) {
            $riskFlags[] = 'competing_claim_requests';
        }

        if ($isActivelyClaimed) {
            $riskFlags[] = 'account_already_claimed';
        }
        if (! $nameMatches) {
            $riskFlags[] = 'name_discrepancy';
        }
        if (! $dobMatches) {
            $riskFlags[] = 'dob_discrepancy';
        }
        if (! $programMatches || ! $yearMatches) {
            $riskFlags[] = 'cohort_discrepancy';
        }

        $selfieReason = null;
        if ($isActivelyClaimed) {
            $matchStatus = 'already_claimed';
            $summary = 'HIGH RISK: Account is already actively claimed ('.($user->username ?: $user->email).') — Escalated to Admin / Alumni Coordinator';
            $recommendedAction = 'provision_account';
            $selfieReason = 'This alumni record is already actively claimed. To protect against unauthorized account takeover, please attach a Selfie holding your Valid ID for Administrator / Alumni Coordinator recovery review.';
        } elseif ($nameMatches && $dobMatches) {
            if (! $programMatches || ! $yearMatches) {
                $matchStatus = 'ready_to_claim';
                $summary = 'Identity matches registrar record (Minor program/batch year difference — verify ID before releasing claim link)';
                $recommendedAction = 'provision_account';
            } else {
                $matchStatus = 'ready_to_claim';
                $summary = $isPreprovisioned
                    ? 'Exact match with official registrar record (Pre-provisioned & unclaimed — verify ID and send claim link)'
                    : 'Exact match with registrar record (Ready to provision & send 24h claim link)';
                $recommendedAction = 'provision_account';
            }
        } elseif (! $dobMatches && $lastNameMatches) {
            $matchStatus = 'dob_mismatch';
            $summary = "Birthdate mismatch (Official: {$profDob} vs Submitted: {$reqDob})";
            $recommendedAction = 'sync_record';
            $selfieReason = 'Some details do not match our official Registrar masterlist. Please attach a Selfie holding your Valid ID so a coordinator can verify and synchronize your record.';
        } elseif ($dobMatches && ! $nameMatches) {
            $matchStatus = 'name_mismatch';
            $summary = "Name mismatch (Official: {$profile->name} vs Submitted: {$req->name})";
            $recommendedAction = 'sync_record';
            $selfieReason = 'Your submitted name differs from the official Registrar record (e.g., married name or spelling discrepancy). Please attach a Selfie holding your Valid ID for verification.';
        } else {
            $matchStatus = 'multiple_mismatches';
            $summary = "Name & Birthdate mismatch (Official: {$profile->name}, DOB {$profDob})";
            $recommendedAction = 'sync_record';
            $selfieReason = 'Multiple details differ from the official Registrar record. Please attach a Selfie holding your Valid ID for manual identity verification.';
        }

        $hasHighRiskFlag = $isActivelyClaimed
            || in_array('competing_claim_requests', $riskFlags, true)
            || in_array('multiple_identities_from_source', $riskFlags, true);

        $hasMismatch = ! $nameMatches || ! $dobMatches;

        if ($hasHighRiskFlag) {
            $riskLevel = 'high_escalation';
            $requiresSelfie = true;
            if ($selfieReason === null) {
                $selfieReason = 'Additional identity verification is required for security review. Please attach a Selfie holding your Valid ID.';
            }
        } elseif ($hasMismatch || ! $programMatches || ! $yearMatches || in_array('new_unrecognized_email', $riskFlags, true)) {
            $riskLevel = 'elevated';
            $requiresSelfie = $hasMismatch;
        } else {
            $riskLevel = 'low';
            $requiresSelfie = false;
        }

        $username = $user?->username
            ?? $this->credentialService->generateBaseUsername(
                $profile->first_name,
                $profile->middle_name,
                $profile->last_name,
                $profile->name,
            );

        return [
            'found' => true,
            'match_status' => $matchStatus,
            'summary' => $summary,
            'recommended_action' => $recommendedAction,
            'risk_level' => $riskLevel,
            'risk_flags' => array_values(array_unique($riskFlags)),
            'requires_selfie' => $requiresSelfie,
            'selfie_reason' => $selfieReason,
            'escalated_to_admin' => $riskLevel === 'high_escalation',
            'email_matches_masterlist' => $emailMatchesMasterlist,
            'profile' => [
                'id' => $profile->id,
                'name' => $profile->name,
                'first_name' => $profile->first_name,
                'middle_name' => $profile->middle_name,
                'last_name' => $profile->last_name,
                'student_number' => $edu?->student_number,
                'username' => $username,
                'email' => $profile->email,
                'date_of_birth' => $profDob,
                'is_claimed' => $isActivelyClaimed,
                'is_preprovisioned' => $isPreprovisioned,
                'program_id' => $edu?->programDegree?->program?->id,
                'program_code' => $edu?->programDegree?->program?->code,
                'graduation_year' => $edu?->graduation_year,
            ],
        ];
    }

    public function findMatchingProfile(AlumniRegistrationAssistanceRequest $req): ?AlumniProfile
    {
        [$firstName, , $lastName] = filled($req->last_name) || filled($req->first_name)
            ? [trim((string) $req->first_name), trim((string) $req->middle_name), trim((string) $req->last_name)]
            : $this->credentialService->parseFullName((string) $req->name);

        if ($lastName === '' && blank($req->name)) {
            return null;
        }

        $baseQuery = fn () => AlumniProfile::query()
            ->with(['user', 'studentNumbers', 'educationRecords.programDegree.program:id,code,name']);

        if ($firstName !== '' && $lastName !== '') {
            $match = $baseQuery()
                ->where(function ($query) use ($firstName, $lastName, $req): void {
                    $query->where(function ($sub) use ($firstName, $lastName): void {
                        $sub->whereRaw('LOWER(last_name) = ?', [Str::lower($lastName)])
                            ->whereRaw('LOWER(first_name) = ?', [Str::lower($firstName)]);
                    })->orWhereRaw('LOWER(name) = ?', [Str::lower(trim((string) $req->name))]);
                })
                ->orderByDesc('id')
                ->first();

            if ($match !== null) {
                return $match;
            }
        }

        if ($lastName !== '' && $req->date_of_birth !== null) {
            return $baseQuery()
                ->whereRaw('LOWER(last_name) = ?', [Str::lower($lastName)])
                ->whereDate('date_of_birth', $req->date_of_birth->toDateString())
                ->orderByDesc('id')
                ->first();
        }

        return null;
    }

    public function selectBestStudentNumberRecord(
        AlumniRegistrationAssistanceRequest $req,
        AlumniProfile $profile,
    ): ?AlumniStudentNumber {
        $records = AlumniStudentNumber::query()
            ->with(['alumniProfile.user', 'alumniProfile.studentNumbers', 'programDegree.program:id,code,name'])
            ->where('alumni_profile_id', $profile->id)
            ->orderBy('id')
            ->get();

        if ($records->isEmpty()) {
            return null;
        }

        return $records->first(function (AlumniStudentNumber $rec) use ($req): bool {
            $programMatches = ! $req->academic_program_id || (int) $rec->programDegree?->program_id === (int) $req->academic_program_id;
            $yearMatches = ! $req->graduation_year || (int) $rec->graduation_year === (int) $req->graduation_year;

            return $programMatches && $yearMatches;
        }) ?? $records->first();
    }

    private function countCompetingClaimsForGraduate(
        AlumniRegistrationAssistanceRequest $req,
        AlumniProfile $profile,
        ?string $studentNumber,
    ): int {
        $normalizedEmail = Str::lower(trim($req->email));
        $normalizedSn = filled($studentNumber) ? Str::upper(trim((string) $studentNumber)) : null;

        return AlumniRegistrationAssistanceRequest::query()
            ->when($req->exists, fn ($q) => $q->whereKeyNot($req->id))
            ->where('email', '!=', $normalizedEmail)
            ->whereIn('status', ['pending', 'needs_more_information', 'reviewed'])
            ->where('created_at', '>=', now()->subDays(30))
            ->where(function ($q) use ($profile, $normalizedSn): void {
                $q->where('resolved_alumni_profile_id', $profile->id);
                if ($normalizedSn !== null) {
                    $q->orWhere('student_number', $normalizedSn);
                }
            })
            ->count();
    }

    private function countDistinctTargetsFromSource(AlumniRegistrationAssistanceRequest $req): int
    {
        $normalizedEmail = Str::lower(trim($req->email));
        $currentLast = $this->normalizeLastName($req->last_name ?: $req->name);

        if ($currentLast === '') {
            return 0;
        }

        return AlumniRegistrationAssistanceRequest::query()
            ->when($req->exists, fn ($q) => $q->whereKeyNot($req->id))
            ->where('created_at', '>=', now()->subDays(7))
            ->where(function ($q) use ($normalizedEmail, $req): void {
                $q->where('email', $normalizedEmail);
                if (filled($req->submitted_ip) && ! in_array($req->submitted_ip, ['127.0.0.1', '::1'], true)) {
                    $q->orWhere('submitted_ip', $req->submitted_ip);
                }
            })
            ->get(['name', 'last_name'])
            ->filter(fn (AlumniRegistrationAssistanceRequest $other) => $this->normalizeLastName($other->last_name ?: $other->name) !== $currentLast)
            ->count();
    }

    private function normalizeLastName(?string $name): string
    {
        if (blank($name)) {
            return '';
        }

        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $last = $parts ? (string) end($parts) : (string) $name;

        return Str::lower(trim($last));
    }
}

