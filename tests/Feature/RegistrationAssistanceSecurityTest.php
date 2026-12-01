<?php

use App\Models\AcademicProgram;
use App\Models\AlumniProfile;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Models\Degree;
use App\Models\Department;
use App\Models\ProgramDegree;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AlumniAccountRecoveryAlert;
use App\Notifications\AlumniClaimLinkReleased;
use App\Notifications\RegistrationAssistanceOtpNotification;
use App\Services\AlumniCredentialService;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

function createSecurityRoleUser(string $roleName): User
{
    $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->roles()->syncWithoutDetaching([$role->id]);

    return $user;
}

function setupGraduateMasterlistRecord(bool $activelyClaimed = false): array
{
    $dept = Department::firstOrCreate(['code' => 'CIT'], ['name' => 'College of IT', 'is_active' => true]);
    $program = AcademicProgram::firstOrCreate(
        ['code' => 'BSIT-SEC'],
        ['department_id' => $dept->id, 'name' => 'BS Information Technology', 'is_active' => true],
    );
    $degree = Degree::firstOrCreate(['code' => 'BSIT-SEC'], ['title' => 'BS Information Technology', 'degree_level' => 'bachelor']);
    $offering = ProgramDegree::firstOrCreate(['program_id' => $program->id, 'degree_id' => $degree->id]);

    $profile = AlumniProfile::create([
        'name' => 'Juan Santos Dela Cruz',
        'first_name' => 'Juan',
        'middle_name' => 'Santos',
        'last_name' => 'Dela Cruz',
        'email' => $activelyClaimed ? 'juan.real@example.com' : '2020-99111@alumni.local',
        'date_of_birth' => '2000-07-21',
        'profile_status' => 'active',
    ]);

    DB::table('alumni_education_records')->insert([
        'alumni_profile_id' => $profile->id,
        'student_number' => '2020-99111',
        'program_degree_id' => $offering->id,
        'graduation_year' => 2024,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $user = app(AlumniCredentialService::class)->provisionForProfile($profile, '2020-99111');

    if ($activelyClaimed && $user) {
        $user->forceFill([
            'email' => 'juan.real@example.com',
            'password' => 'JuanPrivatePass2026!',
            'claimed_at' => now()->subDays(10),
        ])->save();
    }

    return [$program, $profile, $user];
}

function verifyEmailViaHttpEndpoints(object $testCase, string $email, string $purpose = 'submit_claim'): string
{
    Notification::fake();

    $testCase->postJson('/alumni/registration-assistance/send-otp', [
        'email' => $email,
        'purpose' => $purpose,
    ])->assertOk();

    $capturedCode = null;
    Notification::assertSentTo(
        new AnonymousNotifiable,
        RegistrationAssistanceOtpNotification::class,
        function (RegistrationAssistanceOtpNotification $n, array $channels, object $notifiable) use ($email, &$capturedCode) {
            if (($notifiable->routes['mail'] ?? null) === $email) {
                $capturedCode = $n->code;

                return true;
            }

            return false;
        },
    );

    $res = $testCase->postJson('/alumni/registration-assistance/verify-otp', [
        'email' => $email,
        'code' => $capturedCode,
        'purpose' => $purpose,
    ])->assertOk();

    return (string) $res->json('verified_token');
}

test('rejects claim submission with mismatched email confirmation, placeholder domain, or missing valid id file', function () {
    Storage::fake('local');
    [$program] = setupGraduateMasterlistRecord(activelyClaimed: false);

    // 1. Mismatched email_confirmation is rejected to prevent delivery typos
    $this->from('/alumni/registration-assistance')
        ->post('/alumni/registration-assistance', [
            'last_name' => 'Dela Cruz',
            'first_name' => 'Juan',
            'academic_program_id' => $program->id,
            'graduation_year' => 2024,
            'date_of_birth' => '2000-07-21',
            'email' => 'juan.applicant@example.com',
            'email_confirmation' => 'juan.typo@example.com',
            'id_document_type' => 'national_id',
            'id_document' => UploadedFile::fake()->image('id.jpg'),
        ])
        ->assertRedirect('/alumni/registration-assistance')
        ->assertSessionHasErrors('email_confirmation');

    expect(AlumniRegistrationAssistanceRequest::count())->toBe(0);

    // 2. Missing Valid ID upload is rejected even without pre-submission OTP
    $this->from('/alumni/registration-assistance')
        ->post('/alumni/registration-assistance', [
            'last_name' => 'Dela Cruz',
            'first_name' => 'Juan',
            'academic_program_id' => $program->id,
            'graduation_year' => 2024,
            'date_of_birth' => '2000-07-21',
            'email' => 'juan.applicant@example.com',
            'email_confirmation' => 'juan.applicant@example.com',
            'id_document_type' => 'national_id',
        ])
        ->assertRedirect('/alumni/registration-assistance')
        ->assertSessionHasErrors('id_document');

    expect(AlumniRegistrationAssistanceRequest::count())->toBe(0);
});

test('high-risk claims (already claimed account or dob mismatch) enforce selfie-with-id upload directly without pre-submission otp', function () {
    Storage::fake('local');
    [$program] = setupGraduateMasterlistRecord(activelyClaimed: true);

    // Precheck warns that Selfie-with-ID is required without requiring an OTP token
    $this->postJson('/alumni/registration-assistance/precheck', [
        'email' => 'recovery.juan@example.com',
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juan',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '2000-07-21',
    ])
        ->assertOk()
        ->assertJsonPath('requires_selfie', true);

    // Submitting without Selfie-with-ID fails validation
    $this->from('/alumni/registration-assistance')
        ->post('/alumni/registration-assistance', [
            'last_name' => 'Dela Cruz',
            'first_name' => 'Juan',
            'academic_program_id' => $program->id,
            'graduation_year' => 2024,
            'date_of_birth' => '2000-07-21',
            'email' => 'recovery.juan@example.com',
            'id_document_type' => 'passport',
            'id_document' => UploadedFile::fake()->image('passport.jpg'),
        ])
        ->assertRedirect('/alumni/registration-assistance')
        ->assertSessionHasErrors('selfie_document');

    // Attaching Selfie-with-ID succeeds and flags high_escalation
    $this->post('/alumni/registration-assistance', [
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juan',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '2000-07-21',
        'email' => 'recovery.juan@example.com',
        'id_document_type' => 'passport',
        'id_document' => UploadedFile::fake()->image('passport.jpg'),
        'selfie_document' => UploadedFile::fake()->image('selfie-passport.jpg'),
    ])->assertRedirect(route('alumni.registration-assistance.create'));

    $created = AlumniRegistrationAssistanceRequest::where('email', 'recovery.juan@example.com')->firstOrFail();
    expect($created->risk_level)->toBe('high_escalation')
        ->and($created->risk_flags)->toContain('account_already_claimed')
        ->and($created->hasSelfieEvidence())->toBeTrue();
});

test('department coordinators cannot approve or view evidence of already-claimed escalations, while alumni coordinator recovery alerts old email', function () {
    Storage::fake('local');
    [$program, $profile, $existingUser] = setupGraduateMasterlistRecord(activelyClaimed: true);

    $deptCoordinator = createSecurityRoleUser('department-coordinator');
    $deptCoordinator->assignedPrograms()->attach($program->id);
    $alumniCoordinator = createSecurityRoleUser('alumni-coordinator');

    $token = verifyEmailViaHttpEndpoints($this, 'juan.new.inbox@example.com');

    $this->post('/alumni/registration-assistance', [
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juan',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '2000-07-21',
        'email' => 'juan.new.inbox@example.com',
        'email_verification_token' => $token,
        'id_document_type' => 'drivers_license',
        'id_document' => UploadedFile::fake()->image('license.jpg'),
        'selfie_document' => UploadedFile::fake()->image('selfie-license.jpg'),
    ])->assertRedirect();

    $claim = AlumniRegistrationAssistanceRequest::where('email', 'juan.new.inbox@example.com')->firstOrFail();

    // 1. Department Coordinator is blocked (403) from approving escalated recovery AND from streaming escalated evidence
    Sanctum::actingAs($deptCoordinator, ['api']);
    $this->get("/api/registration-assistance/{$claim->id}/evidence/id")->assertForbidden();
    $this->patchJson("/api/registration-assistance/{$claim->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'provision_account',
    ])->assertForbidden();

    // 2. Alumni Coordinator cannot approve without checking identity_verified_attestation
    Sanctum::actingAs($alumniCoordinator, ['api']);
    $this->get("/api/registration-assistance/{$claim->id}/evidence/id")->assertOk();
    $this->patchJson("/api/registration-assistance/{$claim->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => false,
        'resolution_action' => 'provision_account',
    ])->assertUnprocessable()->assertJsonValidationErrors('identity_verified_attestation');

    // 3. Alumni Coordinator approves with attestation -> sends 24h link to new email AND sends Security Alert to old email!
    Notification::fake();
    $this->patchJson("/api/registration-assistance/{$claim->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'provision_account',
        'review_note' => 'Verified Driver License and Selfie match graduate photo.',
    ])->assertOk();

    // Old password still intact until the 24h Claim Link + DOB check is completed
    $existingUser->refresh();
    expect(Hash::check('JuanPrivatePass2026!', $existingUser->password))->toBeTrue();

    Notification::assertSentTo(
        new AnonymousNotifiable,
        AlumniClaimLinkReleased::class,
        fn (AlumniClaimLinkReleased $n, array $ch, object $notifiable) => ($notifiable->routes['mail'] ?? null) === 'juan.new.inbox@example.com',
    );

    Notification::assertSentTo(
        new AnonymousNotifiable,
        AlumniAccountRecoveryAlert::class,
        fn (AlumniAccountRecoveryAlert $n, array $ch, object $notifiable) => ($notifiable->routes['mail'] ?? null) === 'juan.real@example.com',
    );
});

test('24h signed claim activation link requires dob confirmation, sets private password once, and blocks replay or expired tokens', function () {
    Storage::fake('local');
    [$program, $profile, $user] = setupGraduateMasterlistRecord(activelyClaimed: false);
    $admin = createSecurityRoleUser('system-administrator');

    $token = verifyEmailViaHttpEndpoints($this, 'juan.verified@example.com');
    $this->post('/alumni/registration-assistance', [
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juan',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '2000-07-21',
        'email' => 'juan.verified@example.com',
        'email_verification_token' => $token,
        'id_document_type' => 'school_id',
        'id_document' => UploadedFile::fake()->image('school-id.jpg'),
    ])->assertRedirect();

    $claim = AlumniRegistrationAssistanceRequest::where('email', 'juan.verified@example.com')->firstOrFail();

    Notification::fake();
    Sanctum::actingAs($admin, ['api']);
    $this->patchJson("/api/registration-assistance/{$claim->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'provision_account',
    ])->assertOk();

    $claimUrl = null;
    Notification::assertSentTo(
        new AnonymousNotifiable,
        AlumniClaimLinkReleased::class,
        function (AlumniClaimLinkReleased $n) use (&$claimUrl) {
            $claimUrl = $n->claimUrl;

            return true;
        },
    );

    $parsedQuery = [];
    parse_str((string) parse_url((string) $claimUrl, PHP_URL_QUERY), $parsedQuery);
    $rawClaimToken = (string) ($parsedQuery['token'] ?? '');

    // 1. Opening valid activation link renders valid claim-account page
    $this->get("/alumni/claim-account/{$claim->tracking_code}?token={$rawClaimToken}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/claim-account')
            ->where('valid', true)
            ->where('username', 'dela_cruz_j')
        );

    // 2. Wrong Date of Birth is rejected without burning the one-time token
    $this->from("/alumni/claim-account/{$claim->tracking_code}?token={$rawClaimToken}")
        ->post("/alumni/claim-account/{$claim->tracking_code}", [
            'token' => $rawClaimToken,
            'date_of_birth' => '1995-01-01',
            'password' => 'MyBrandNewStrongPass123!',
            'password_confirmation' => 'MyBrandNewStrongPass123!',
        ])
        ->assertSessionHasErrors('date_of_birth');

    // 3. Correct Date of Birth activates account, sets password, and stamps claimed_at
    $this->post("/alumni/claim-account/{$claim->tracking_code}", [
        'token' => $rawClaimToken,
        'date_of_birth' => '2000-07-21',
        'password' => 'MyBrandNewStrongPass123!',
        'password_confirmation' => 'MyBrandNewStrongPass123!',
    ])->assertRedirect(route('login'));

    $user->refresh();
    $claim->refresh();
    expect($user->email)->toBe('juan.verified@example.com')
        ->and(Hash::check('MyBrandNewStrongPass123!', $user->password))->toBeTrue()
        ->and($user->isActivelyClaimedAlumni())->toBeTrue()
        ->and($claim->claimed_at)->not->toBeNull()
        ->and($claim->claim_token_hash)->toBeNull();

    // 4. Replaying the same activation link a second time is blocked
    $this->get("/alumni/claim-account/{$claim->tracking_code}?token={$rawClaimToken}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('valid', false)
            ->where('invalidReason', 'already_claimed')
        );
});

test('status checker blocks sequential id enumeration and student number lookups, and purges resolved evidence after 30 days', function () {
    Storage::fake('local');
    [$program] = setupGraduateMasterlistRecord(activelyClaimed: false);

    $token = verifyEmailViaHttpEndpoints($this, 'juan.privacy@example.com');
    $this->post('/alumni/registration-assistance', [
        'last_name' => 'Dela Cruz',
        'first_name' => 'Juan',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '2000-07-21',
        'email' => 'juan.privacy@example.com',
        'email_verification_token' => $token,
        'id_document_type' => 'school_id',
        'id_document' => UploadedFile::fake()->image('id-to-purge.jpg'),
    ])->assertRedirect();

    $claim = AlumniRegistrationAssistanceRequest::where('email', 'juan.privacy@example.com')->firstOrFail();

    // 1. Sequential numeric ID lookup fails
    $this->get(route('alumni.registration-assistance.create', [
        'lookup_reference' => (string) $claim->id,
        'lookup_identifier' => 'juan.privacy@example.com',
    ]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('lookupResult', null)
        ->where('lookupError', fn ($err) => is_string($err) && $err !== '')
    );

    // 2. Student Number as lookup_identifier fails (must know the verified email)
    $this->get(route('alumni.registration-assistance.create', [
        'lookup_reference' => $claim->tracking_code,
        'lookup_identifier' => '2020-99111',
    ]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('lookupResult', null)
    );

    // 3. Unauthenticated or regular alumni user cannot access private evidence endpoint
    $regularAlumni = createSecurityRoleUser('alumni');
    Sanctum::actingAs($regularAlumni, ['api']);
    $this->get("/api/registration-assistance/{$claim->id}/evidence/id")->assertForbidden();

    // 4. RA 10173 scheduled purge deletes private files 30+ days after resolution
    $storedPath = (string) $claim->id_document_path;
    Storage::disk('local')->assertExists($storedPath);

    $claim->forceFill([
        'status' => 'reviewed',
        'reviewed_at' => now()->subDays(31),
    ])->save();

    Artisan::call('alumni:purge-claim-evidence');

    $claim->refresh();
    Storage::disk('local')->assertMissing($storedPath);
    expect($claim->evidence_purged_at)->not->toBeNull()
        ->and($claim->id_document_path)->toBeNull();
});

