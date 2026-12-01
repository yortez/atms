<?php

use App\Models\AcademicProgram;
use App\Models\AlumniProfile;
use App\Models\AlumniRegistrationAssistanceRequest;
use App\Models\AlumniStudentNumber;
use App\Models\Degree;
use App\Models\Department;
use App\Models\ProgramDegree;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AlumniClaimLinkReleased;
use App\Services\RegistrationAssistanceOtpService;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

function createClaimRoleUser(string $roleName): User
{
    $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->roles()->syncWithoutDetaching([$role->id]);

    return $user;
}

function createClaimProgram(string $code, string $name): AcademicProgram
{
    $dept = Department::firstOrCreate(
        ['code' => 'SOC'],
        ['name' => 'School of Computing', 'is_active' => true],
    );

    return AcademicProgram::create([
        'department_id' => $dept->id,
        'code' => $code,
        'name' => $name,
        'is_active' => true,
    ]);
}

function attachFakeVerificationFiles(AlumniRegistrationAssistanceRequest $req, bool $withSelfie = true): void
{
    Storage::fake('local');
    $idPath = UploadedFile::fake()->image('id.jpg')->store("claim-evidence/{$req->tracking_code}", 'local');
    $selfiePath = $withSelfie
        ? UploadedFile::fake()->image('selfie.jpg')->store("claim-evidence/{$req->tracking_code}", 'local')
        : null;

    $req->forceFill([
        'email_verified_at' => now(),
        'id_document_type' => 'school_id',
        'id_document_disk' => 'local',
        'id_document_path' => $idPath,
        'id_document_original_name' => 'id.jpg',
        'id_document_mime_type' => 'image/jpeg',
        'selfie_document_path' => $selfiePath,
        'selfie_document_original_name' => $withSelfie ? 'selfie.jpg' : null,
        'selfie_document_mime_type' => $withSelfie ? 'image/jpeg' : null,
    ])->save();
}

function issueVerifiedEmailToken(string $email, string $purpose = 'submit_claim'): string
{
    Notification::fake();
    $otpService = app(RegistrationAssistanceOtpService::class);
    $code = $otpService->issueOtp($email, $purpose, '127.0.0.1');

    return (string) $otpService->verifyOtp($email, $code, $purpose);
}

test('registrar match diagnostics identify dob mismatch and missing records', function () {
    $admin = createClaimRoleUser('system-administrator');
    Sanctum::actingAs($admin, ['api']);

    $program = createClaimProgram('BSCS', 'BS Computer Science');

    $profile = AlumniProfile::create([
        'name' => 'Elena Torres',
        'first_name' => 'Elena',
        'last_name' => 'Torres',
        'email' => 'elena.torres@example.com',
        'date_of_birth' => '2001-05-10',
        'profile_status' => 'active',
    ]);

    DB::table('alumni_education_records')->insert([
        'alumni_profile_id' => $profile->id,
        'student_number' => '2020-50001',
        'graduation_year' => 2024,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $mismatchReq = AlumniRegistrationAssistanceRequest::create([
        'name' => 'Elena Torres',
        'email' => 'elena.torres@example.com',
        'date_of_birth' => '2001-05-19',
        'student_number' => '2020-50001',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'status' => 'pending',
    ]);

    $missingReq = AlumniRegistrationAssistanceRequest::create([
        'name' => 'Marco Reyes',
        'email' => 'marco.reyes@example.com',
        'date_of_birth' => '2000-11-22',
        'student_number' => '2019-99999',
        'academic_program_id' => $program->id,
        'graduation_year' => 2023,
        'status' => 'pending',
    ]);

    $response = $this->getJson('/api/registration-assistance?status=pending');

    $response->assertOk();
    $items = collect($response->json('data.data'));

    $mismatchData = $items->firstWhere('id', $mismatchReq->id);
    expect($mismatchData['registrar_match']['found'])->toBeTrue()
        ->and($mismatchData['registrar_match']['match_status'])->toBe('dob_mismatch')
        ->and($mismatchData['registrar_match']['recommended_action'])->toBe('sync_record')
        ->and($mismatchData['registrar_match']['requires_selfie'])->toBeTrue();

    $missingData = $items->firstWhere('id', $missingReq->id);
    expect($missingData['registrar_match']['found'])->toBeFalse()
        ->and($missingData['registrar_match']['match_status'])->toBe('not_found')
        ->and($missingData['registrar_match']['recommended_action'])->toBe('create_record')
        ->and($missingData['registrar_match']['requires_selfie'])->toBeTrue();
});

test('sync_record resolution updates official alumni profile after verified id and selfie attestation', function () {
    Notification::fake();
    $admin = createClaimRoleUser('system-administrator');
    Sanctum::actingAs($admin, ['api']);

    $profile = AlumniProfile::create([
        'name' => 'Carlo Mendoza',
        'first_name' => 'Carlo',
        'last_name' => 'Mendoza',
        'email' => 'old.carlo@example.com',
        'date_of_birth' => '1999-01-01',
        'profile_status' => 'active',
    ]);

    DB::table('alumni_education_records')->insert([
        'alumni_profile_id' => $profile->id,
        'student_number' => '2020-60001',
        'graduation_year' => 2024,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $requestItem = AlumniRegistrationAssistanceRequest::create([
        'name' => 'Carlo Mendoza',
        'email' => 'carlo.mendoza@example.com',
        'date_of_birth' => '1999-08-15',
        'student_number' => '2020-60001',
        'graduation_year' => 2024,
        'status' => 'pending',
    ]);
    attachFakeVerificationFiles($requestItem, withSelfie: true);

    $this->patchJson("/api/registration-assistance/{$requestItem->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'sync_record',
        'graduation_year' => 2024,
        'review_note' => 'Synced birthdate with verified ID and selfie.',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'reviewed')
        ->assertJsonPath('data.resolution_action', 'sync_record')
        ->assertJsonPath('data.resolved_alumni_profile_id', $profile->id);

    $profile->refresh();
    expect($profile->date_of_birth?->format('Y-m-d'))->toBe('1999-08-15')
        ->and($profile->email)->toBe('carlo.mendoza@example.com');
});

test('create_record and provision_account resolutions create profile, user account, and issue 24h claim link', function () {
    Notification::fake();
    $admin = createClaimRoleUser('system-administrator');
    Sanctum::actingAs($admin, ['api']);

    $program = createClaimProgram('BSIT', 'BS Information Technology');

    $requestItem = AlumniRegistrationAssistanceRequest::create([
        'name' => 'Patricia Villanueva',
        'email' => 'patricia.v@example.com',
        'date_of_birth' => '2001-03-12',
        'student_number' => '2021-77777',
        'academic_program_id' => $program->id,
        'graduation_year' => 2025,
        'status' => 'pending',
    ]);
    attachFakeVerificationFiles($requestItem, withSelfie: true);

    $this->patchJson("/api/registration-assistance/{$requestItem->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'provision_account',
        'academic_program_id' => $program->id,
        'graduation_year' => 2025,
        'review_note' => 'Account created and 24h claim link sent.',
    ])
        ->assertOk()
        ->assertJsonPath('data.resolution_action', 'provision_account')
        ->assertJsonPath('data.credential_delivery_method', 'claim_link');

    $edu = AlumniStudentNumber::where('student_number', '2021-77777')->first();
    expect($edu)->not->toBeNull()
        ->and($edu->graduation_year)->toBe(2025);

    $createdProfile = AlumniProfile::find($edu->alumni_profile_id);
    expect($createdProfile)->not->toBeNull()
        ->and($createdProfile->email)->toBe('patricia.v@example.com');

    $createdUser = User::where('alumni_profile_id', $createdProfile->id)->first();
    expect($createdUser)->not->toBeNull()
        ->and($createdUser->email)->toBe('patricia.v@example.com')
        ->and($createdUser->hasRole('alumni'))->toBeTrue();

    Notification::assertSentTo(new AnonymousNotifiable, AlumniClaimLinkReleased::class);
});

test('public claim assistance submission stores private id proof and supports tracking code status lookup without pre-submission otp', function () {
    Storage::fake('local');
    $program = createClaimProgram('BSBA', 'BS Business Administration');

    $this->post('/alumni/registration-assistance', [
        'name' => 'Hannah Lim',
        'student_number' => '2018-88888',
        'academic_program_id' => $program->id,
        'graduation_year' => 2022,
        'date_of_birth' => '1999-12-05',
        'email' => 'hannah.lim@example.com',
        'email_confirmation' => 'hannah.lim@example.com',
        'id_document_type' => 'school_id',
        'id_document' => UploadedFile::fake()->image('school-id.jpg'),
        'selfie_document' => UploadedFile::fake()->image('selfie-id.jpg'),
        'message' => 'Graduated in 2022.',
    ])->assertRedirect(route('alumni.registration-assistance.create'));

    $created = AlumniRegistrationAssistanceRequest::where('student_number', '2018-88888')->firstOrFail();
    expect($created->graduation_year)->toBe(2022)
        ->and($created->academic_program_id)->toBe($program->id)
        ->and($created->tracking_code)->toStartWith('CLM-')
        ->and($created->hasIdEvidence())->toBeTrue();

    $lookupResponse = $this->get(route('alumni.registration-assistance.create', [
        'lookup_reference' => $created->tracking_code,
        'lookup_identifier' => 'hannah.lim@example.com',
    ]));

    $lookupResponse->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('lookupResult.tracking_code', $created->tracking_code)
    );
});

test('structured assistance form matches official record and emails 24h claim link without exposing passwords in status checker', function () {
    Storage::fake('local');
    $admin = createClaimRoleUser('system-administrator');
    $program = createClaimProgram('BSCS-ASSIST', 'BS Computer Science');
    $degree = Degree::create(['code' => 'BS-ASSIST', 'title' => 'BS Computer Science', 'degree_level' => 'bachelor']);
    $offering = ProgramDegree::create(['program_id' => $program->id, 'degree_id' => $degree->id]);

    $profile = AlumniProfile::create([
        'name' => 'Clarisse A. Dela Cruz',
        'first_name' => 'Clarisse',
        'middle_name' => 'A.',
        'last_name' => 'Dela Cruz',
        'email' => '2020-00123@alumni.local',
        'date_of_birth' => '1999-05-14',
        'profile_status' => 'active',
    ]);

    DB::table('alumni_education_records')->insert([
        'alumni_profile_id' => $profile->id,
        'student_number' => '2020-00123',
        'program_degree_id' => $offering->id,
        'graduation_year' => 2024,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 1. Clean low-risk claim only needs Valid ID (no pre-submission OTP or Selfie required upfront)
    $this->post('/alumni/registration-assistance', [
        'last_name' => 'Dela Cruz',
        'first_name' => 'Clarisse',
        'middle_name' => 'A.',
        'academic_program_id' => $program->id,
        'graduation_year' => 2024,
        'date_of_birth' => '1999-05-14',
        'email' => 'clarisse.personal@example.com',
        'email_confirmation' => 'clarisse.personal@example.com',
        'id_document_type' => 'national_id',
        'id_document' => UploadedFile::fake()->image('national-id.jpg'),
        'message' => 'Forgot my student number and need login access.',
    ])->assertRedirect(route('alumni.registration-assistance.create'));

    $requestItem = AlumniRegistrationAssistanceRequest::where('email', 'clarisse.personal@example.com')->firstOrFail();
    expect($requestItem->student_number)->toBe('2020-00123')
        ->and($requestItem->risk_level)->toBe('low');

    // 2. Admin inspects queue and approves with ID attestation
    Notification::fake();
    Sanctum::actingAs($admin, ['api']);
    $this->patchJson("/api/registration-assistance/{$requestItem->id}", [
        'status' => 'reviewed',
        'identity_verified_attestation' => true,
        'resolution_action' => 'provision_account',
        'review_note' => 'Verified National ID! Check your email for the 24h activation link.',
    ])->assertOk()
        ->assertJsonPath('data.credential_delivery_method', 'claim_link')
        ->assertJsonPath('data.released_username', 'dela_cruz_c');

    Notification::assertSentTo(
        new AnonymousNotifiable,
        AlumniClaimLinkReleased::class,
        function (AlumniClaimLinkReleased $notification, array $channels, object $notifiable) use ($requestItem) {
            return in_array('mail', $channels, true)
                && ($notifiable->routes['mail'] ?? null) === 'clarisse.personal@example.com'
                && $notification->username === 'dela_cruz_c'
                && $notification->trackingCode === $requestItem->tracking_code
                && str_contains($notification->claimUrl, $requestItem->tracking_code);
        },
    );

    // 3. Status Checker shows active claim link state and username, NEVER a password
    $this->get(route('alumni.registration-assistance.create', [
        'lookup_reference' => $requestItem->tracking_code,
        'lookup_identifier' => 'clarisse.personal@example.com',
    ]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('lookupResult.tracking_code', $requestItem->tracking_code)
        ->where('lookupResult.username', 'dela_cruz_c')
        ->where('lookupResult.claim_link_state', 'active')
        ->missing('lookupResult.password')
    );
});
