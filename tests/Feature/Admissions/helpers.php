<?php

/*
| Shared set-up for the Online Admission tests: a school with a session,
| two classes (the entry class and one above it), a section, an admin, and
| admissions open for both classes.
*/

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\AdmissionSettingsService;
use App\Services\OnlineAdmissionService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

function admissionSetup(object $test): void
{
    Storage::fake('local');
    RateLimiter::clear('admission-start:ip:127.0.0.1');

    $test->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $test->session = AcademicSession::create([
        'school_id' => $test->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $test->nursery = SchoolClass::create(['school_id' => $test->school->id, 'code' => 'NUR', 'name' => 'Nursery', 'sequence' => 10]);
    $test->six = SchoolClass::create(['school_id' => $test->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $test->section = Section::create(['school_id' => $test->school->id, 'name' => 'A']);
    $test->six->sections()->attach($test->section->id, ['school_id' => $test->school->id, 'is_active' => true]);
    $test->nursery->sections()->attach($test->section->id, ['school_id' => $test->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $test->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    app(AdmissionSettingsService::class)->save([
        'is_open' => true,
        'academic_session_id' => $test->session->id,
        'last_date' => null,
        'instructions' => 'Bring the originals.',
        'class_ids' => [$test->nursery->id, $test->six->id],
    ]);
}

/**
 * A complete, valid application for Class VI - above the entry class, so
 * a previous school is given.
 *
 * @return array<string, mixed>
 */
function admissionAnswers(array $overrides = []): array
{
    return array_merge([
        'school_class_id' => test()->six->id,
        'first_name' => 'Aarav',
        'last_name' => 'Sharma',
        'dob' => '2014-06-11',
        'gender' => 'M',
        'contact_mobile' => '9810012345',
        'nationality' => 'IN',
        'category_code' => 'GEN',
        'aadhaar' => '123412341234',
        'is_rte' => false,
        'is_single_girl_child' => false,
        'is_single_parent' => false,
        'is_cwsn' => false,
        'father_name' => 'Rakesh Sharma',
        'father_mobile' => '9810012345',
        'mother_name' => 'Sunita Sharma',
        'permanent_address' => '14 Rajouri Garden',
        'permanent_state_code' => 'DL',
        'permanent_district' => 'West Delhi',
        'permanent_city' => 'New Delhi',
        'permanent_pin' => '110027',
        'emergency_source' => 'FATHER',
        'admission_type_code' => 'TRANSFER',
        'prev_school_name' => 'Green Valley School',
        'tc_number' => 'TC/2026/11',
        'needs_transport' => false,
        'declaration' => true,
    ], $overrides);
}

/** A tiny real PDF - finfo reads it as application/pdf. */
function admissionPdf(string $name = 'doc.pdf', int $padBytes = 0): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << >> endobj\n".str_repeat('0', $padBytes)."\n%%EOF\n");
}

function admissionImage(string $name = 'photo.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 900, 1200);
}

/**
 * A submitted online application with every required document, made
 * through the service the form uses.
 */
function submittedApplication(array $overrides = []): AdmissionApplication
{
    $online = app(OnlineAdmissionService::class);
    [$application] = $online->start(admissionAnswers($overrides), null, '10.0.0.'.random_int(1, 250));
    $online->save($application, admissionAnswers($overrides));

    foreach (['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'] as $code) {
        $online->attachDocument($application, $code, admissionImage(strtolower($code).'.jpg'));
    }

    foreach (['BIRTH_CERTIFICATE', 'AADHAAR', 'ADDRESS_PROOF', 'TC', 'LAST_MARKSHEET'] as $code) {
        $online->attachDocument($application, $code, admissionPdf(strtolower($code).'.pdf'));
    }

    return $online->submit($application->fresh(), null, '127.0.0.1');
}
