<?php

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\AdmissionFileController;
use App\Livewire\Admissions\AdmissionSettings;
use App\Livewire\Admissions\ApplicationList;
use App\Livewire\Admissions\ApplicationReview;
use App\Livewire\Admissions\ScanUpload;
use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentDocument;
use App\Models\User;
use App\Services\ApplicationConversionService;
use App\Services\OnlineAdmissionService;
use App\Services\ScanExtractionService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Admissions\AdmissionFormCatalogue;
use App\Support\Admissions\Reading\AdmissionFormReader;
use App\Support\Admissions\Reading\ClaudeAdmissionFormReader;
use App\Support\Admissions\Reading\FakeAdmissionFormReader;
use App\Support\Admissions\Reading\ScanFile;
use App\Support\Admissions\Reading\ScanReadFailed;
use App\Support\Context\SchoolContext;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => admissionSetup($this));

/**
 * What a scan of a filled-in Class VI form reads as: clear except the
 * father's mobile (medium), the child's Aadhaar (eleven digits - fails a
 * rule) and a smudged place of birth.
 *
 * @return array<string, array{value: string, confidence: string, note?: string}>
 */
function scanReading(): array
{
    $high = fn (string $value) => ['value' => $value, 'confidence' => 'high'];

    $fields = [];

    foreach (app(AdmissionFormCatalogue::class)->readerFields() as $key) {
        $fields[$key] = ['value' => '', 'confidence' => 'high'];
    }

    return array_merge($fields, [
        'school_class_id' => $high((string) test()->six->id),
        'first_name' => $high('Meera'),
        'last_name' => $high('Iyer'),
        'dob' => $high('2014-02-03'),
        'gender' => $high('F'),
        'contact_mobile' => $high('9876500001'),
        'nationality' => $high('IN'),
        'category_code' => $high('GEN'),
        'aadhaar' => ['value' => '12341234123', 'confidence' => 'high'],
        'is_rte' => $high('no'),
        'is_single_parent' => $high('no'),
        'is_cwsn' => $high('no'),
        'father_name' => $high('Ravi Iyer'),
        'father_mobile' => ['value' => '9876500001', 'confidence' => 'medium', 'note' => 'last digit could be 7'],
        'mother_name' => $high('Lakshmi Iyer'),
        'permanent_address' => $high('5 MG Road'),
        'permanent_state_code' => $high('KA'),
        'permanent_district' => $high('Bengaluru Urban'),
        'permanent_city' => $high('Bengaluru'),
        'permanent_pin' => $high('560001'),
        'emergency_source' => $high('FATHER'),
        'admission_type_code' => $high('TRANSFER'),
        'prev_school_name' => $high('City Public School'),
        'tc_number' => $high('TC-99'),
        'place_of_birth' => ['value' => '', 'confidence' => 'low', 'note' => 'smudged'],
        'needs_transport' => $high('no'),
    ]);
}

function uploadScanDocuments(AdmissionApplication $application): void
{
    $online = app(OnlineAdmissionService::class);

    foreach (['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'] as $code) {
        $online->attachDocument($application, $code, admissionImage(), test()->admin->id, byStaff: true);
    }

    foreach (['BIRTH_CERTIFICATE', 'AADHAAR', 'ADDRESS_PROOF', 'TC', 'LAST_MARKSHEET'] as $code) {
        $online->attachDocument($application, $code, admissionPdf(), test()->admin->id, byStaff: true);
    }
}

// ------------------------------------------------------------ approve and reject

it('approves an application into a student, parents, family, enrolment and documents - all at once', function () {
    $application = submittedApplication();

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->set('form.section_id', $this->section->id)
        ->call('askApprove')
        ->call('approve')
        ->assertHasNoErrors();

    $application->refresh();
    $student = Student::query()->with(['currentEnrollment', 'father', 'mother', 'documents', 'photo'])->findOrFail($application->student_id);

    expect($application->status)->toBe('APPROVED')
        ->and($application->reviewed_by)->toBe($this->admin->id)
        ->and($student->fullName())->toBe('Aarav Sharma')
        ->and($student->admission_no)->not->toBeEmpty()
        ->and($student->aadhaar)->toBe('123412341234')
        ->and($student->admission_type_code)->toBe('TRANSFER')
        ->and($student->prev_school_name)->toBe('Green Valley School')
        ->and($student->admission_date->toDateString())->toBe(now()->toDateString())
        ->and($student->status)->toBe('ACTIVE');

    // Enrolment: the class and section chosen, in the application's session.
    $enrolment = Enrollment::query()->where('student_id', $student->id)->firstOrFail();
    expect($enrolment->school_class_id)->toBe($this->six->id)
        ->and($enrolment->section_id)->toBe($this->section->id)
        ->and($enrolment->academic_session_id)->toBe($application->academic_session_id);

    // Parents on the family, with their photographs where the Parents page reads them.
    expect($student->family_id)->not->toBeNull()
        ->and($student->father->name)->toBe('Rakesh Sharma')
        ->and($student->father->photo_path)->not->toBeNull()
        ->and($student->mother->photo_path)->not->toBeNull();
    Storage::disk('local')->assertExists($student->father->photo_path);

    // The child's photograph is the student photo; the rest are documents -
    // the family photograph included. Copies: the application keeps its own.
    $codes = $student->documents->map(fn ($d) => $d->type)->sort()->values()->all();
    expect($codes)->toEqual(collect(['AADHAAR', 'ADDRESS_PROOF', 'BIRTH_CERTIFICATE', 'FAMILY_PHOTO', 'LAST_MARKSHEET', 'STUDENT_PHOTO', 'TC'])->sort()->values()->all())
        ->and($student->photo)->not->toBeNull()
        ->and($student->photo->type)->toBe('STUDENT_PHOTO');
    Storage::disk('local')->assertExists($student->photo->path);
    expect($student->photo->path)->toStartWith("students/{$student->id}/documents/");

    // The screen links to the student now.
    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('Open student record')
        ->assertSee($student->admission_no);
});

it('makes the same student record the admission form would', function () {
    $application = submittedApplication();
    $student = app(ApplicationConversionService::class)->approve($application, ['section_id' => $this->section->id], $this->admin->id);

    $typed = app(StudentService::class)->admit(array_merge(admissionAnswers([
        'first_name' => 'Aarav', 'admission_date' => now()->toDateString(), 'section_id' => $this->section->id,
        'emergency_name' => 'Rakesh Sharma', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345',
        'status_code' => 'ACTIVE',
    ])), $this->admin->id);

    $compare = fn (Student $s) => collect($s->fresh()->getAttributes())
        ->except(['id', 'admission_no', 'family_id', 'created_at', 'updated_at', 'created_by', 'updated_by'])->all();

    expect($compare($student))->toEqual($compare($typed));
});

it('creates nothing when approval fails half way', function () {
    $application = submittedApplication();

    // A document's file has gone from storage: the copy fails after the
    // student row would have been written.
    Storage::disk('local')->delete($application->documents()->get()->last()->path);

    expect(fn () => app(ApplicationConversionService::class)->approve($application, [], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'could not be found');

    expect(Student::withTrashed()->count())->toBe(0)
        ->and(Guardian::count())->toBe(0)
        ->and(Family::count())->toBe(0)
        ->and(Enrollment::count())->toBe(0)
        ->and(StudentDocument::count())->toBe(0)
        ->and($application->fresh()->status)->toBe('SUBMITTED')
        ->and($application->fresh()->student_id)->toBeNull();
});

it('refuses to approve with a required document missing, or twice', function () {
    $application = submittedApplication();
    $application->documents()->get()->firstWhere('type', 'BIRTH_CERTIFICATE')->delete();

    expect(fn () => app(ApplicationConversionService::class)->approve($application, [], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'Birth certificate');

    app(OnlineAdmissionService::class)->attachDocument($application, 'BIRTH_CERTIFICATE', admissionPdf(), $this->admin->id, byStaff: true);
    app(ApplicationConversionService::class)->approve($application, [], $this->admin->id);

    expect(fn () => app(ApplicationConversionService::class)->approve($application->fresh(), [], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'already been approved');
    expect(Student::count())->toBe(1);
});

it('rejects with a reason the applicant sees', function () {
    $application = submittedApplication();

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->call('askReject')
        ->set('rejectReason', 'no')
        ->call('reject')
        ->assertHasErrors('rejectReason')
        ->set('rejectReason', 'All seats in Class VI are filled.')
        ->call('reject')
        ->assertHasNoErrors();

    expect($application->fresh()->status)->toBe('REJECTED')
        ->and($application->fresh()->rejection_reason)->toBe('All seats in Class VI are filled.');

    // The applicant, back with their application, reads why.
    app(OnlineAdmissionService::class)->remember($application);
    $this->get(route('admission.status'))->assertOk()->assertSee('All seats in Class VI are filled.');
});

it('warns when the child may already be on the register', function () {
    app(StudentService::class)->admit(array_merge(admissionAnswers(), [
        'admission_date' => now()->toDateString(), 'emergency_name' => 'Rakesh Sharma',
        'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345', 'aadhaar' => '999988887777',
    ]), $this->admin->id);

    $application = submittedApplication();

    expect(app(ApplicationConversionService::class)->duplicates($application))->toHaveCount(1);

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('Possibly already on the register');

    // By Aadhaar alone, too.
    $other = submittedApplication(['first_name' => 'Kabir', 'contact_mobile' => '9810077777', 'aadhaar' => '999988887777']);
    expect(app(ApplicationConversionService::class)->duplicates($other))->toHaveCount(1);
});

it('links a brother already in the school the way the admission form does', function () {
    $brother = app(StudentService::class)->admit(array_merge(admissionAnswers(['first_name' => 'Vihaan', 'dob' => '2012-01-01', 'aadhaar' => null]), [
        'admission_date' => now()->toDateString(), 'emergency_name' => 'Rakesh Sharma',
        'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345',
    ]), $this->admin->id);

    $application = submittedApplication(['sibling_admission_no' => $brother->admission_no]);

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSet('siblingSearch', $brother->admission_no)
        ->call('searchSiblings')
        ->call('linkFamily', $brother->family_id)
        ->call('askApprove')
        ->call('approve')
        ->assertHasNoErrors();

    $student = Student::query()->findOrFail($application->fresh()->student_id);
    expect($student->family_id)->toBe($brother->fresh()->family_id);
});

// ------------------------------------------------------------ scanned paper forms

it('turns a scan into an application with the uncertain fields flagged, and holds Approve until each is checked', function () {
    $reader = new FakeAdmissionFormReader(fields: scanReading());
    app()->instance(AdmissionFormReader::class, $reader);

    Livewire::actingAs($this->admin)
        ->test(ScanUpload::class)
        ->set('scans', [admissionPdf('form.pdf')])
        ->call('storeScan')
        ->assertHasNoErrors();

    $application = AdmissionApplication::query()->firstOrFail();

    expect($application->source)->toBe('OFFLINE')
        ->and($application->status)->toBe('NEEDS_REVIEW')
        ->and($application->scan_status)->toBe('DONE')
        ->and($application->data['first_name'])->toBe('Meera')
        ->and($application->data['school_class_id'])->toBe($this->six->id)
        ->and($application->data['is_rte'])->toBeFalse()
        ->and($application->ai_input_tokens)->toBe(1000)
        ->and($application->ai_raw)->toContain('Meera')
        ->and($application->scanPages()->count())->toBe(1)
        ->and($reader->calls)->toHaveCount(1)
        ->and($reader->calls[0][0])->toBeInstanceOf(ScanFile::class);

    // The eleven-digit Aadhaar is kept, flagged - not dropped.
    expect($application->data['aadhaar'])->toBe('12341234123')
        ->and(array_keys($application->flags))->toEqualCanonicalizing(['aadhaar', 'father_mobile', 'place_of_birth'])
        ->and($application->flags['aadhaar']['reason'])->toBe('invalid')
        ->and($application->flags['father_mobile']['reason'])->toBe('medium');

    uploadScanDocuments($application);

    $review = Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('3 fields to check')
        ->assertSee('last digit could be 7');

    // Approve refuses while any flag is open.
    expect(fn () => app(ApplicationConversionService::class)->approve($application->fresh(), [], $this->admin->id))
        ->toThrow(DomainRefusal::class, '3 fields read from the scan still need checking');

    // Correcting a field counts as checking it; the others are confirmed.
    $review->set('form.aadhaar', '123412341234')
        ->call('save')
        ->call('confirmField', 'father_mobile')
        ->assertSee('1 field to check')
        ->call('confirmField', 'place_of_birth');

    expect($application->fresh()->openFlags())->toBe([]);

    $review->call('askApprove')->call('approve')->assertHasNoErrors();

    expect($application->fresh()->status)->toBe('APPROVED')
        ->and(Student::query()->where('first_name', 'Meera')->exists())->toBeTrue();
});

it('flags rather than drops a confirmed value that still fails a rule', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(fields: scanReading()));
    $application = app(ScanExtractionService::class)->createFromScan([admissionPdf()], $this->admin->id);
    uploadScanDocuments($application);

    foreach (['aadhaar', 'father_mobile', 'place_of_birth'] as $field) {
        app(ApplicationConversionService::class)->confirmField($application->fresh(), $field);
    }

    // "Looks right" on an eleven-digit Aadhaar: the rules still say no.
    expect(fn () => app(ApplicationConversionService::class)->approve($application->fresh(), [], $this->admin->id))
        ->toThrow(ValidationException::class);
    expect(Student::count())->toBe(0);
});

it('keeps the scan and marks a failed read retryable', function () {
    $reader = new FakeAdmissionFormReader(fields: scanReading(), fail: 'The AI service is busy. It will be tried again.', retryable: true);
    app()->instance(AdmissionFormReader::class, $reader);

    $application = app(ScanExtractionService::class)->createFromScan([admissionImage('page1.jpg'), admissionImage('page2.jpg')], $this->admin->id);

    expect($application->scan_status)->toBe('FAILED')
        ->and($application->scan_error)->toContain('busy')
        ->and($application->status)->toBe('NEEDS_REVIEW')
        ->and($application->scanPages()->count())->toBe(2);

    foreach ($application->scanPages as $page) {
        Storage::disk('local')->assertExists($page->path);
        expect($page->mime)->toBe('image/webp');
    }

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('The scan could not be read')
        ->assertSee('Try again');

    // It recovers; "Try again" reads the same scan.
    $reader->recover();

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->call('retryScan');

    expect($application->fresh()->scan_status)->toBe('DONE')
        ->and($application->fresh()->data['first_name'])->toBe('Meera')
        ->and($reader->calls)->toHaveCount(2);
});

it('still makes an application from the scan with no AI key, for typing in by hand', function () {
    $reader = new FakeAdmissionFormReader(configured: false);
    app()->instance(AdmissionFormReader::class, $reader);

    Livewire::actingAs($this->admin)
        ->test(ScanUpload::class)
        ->assertSee('AI reading is not set up')
        ->set('scans', [admissionPdf('form.pdf')])
        ->call('storeScan')
        ->assertHasNoErrors();

    $application = AdmissionApplication::query()->firstOrFail();

    expect($application->scan_status)->toBe('NOT_CONFIGURED')
        ->and($application->status)->toBe('NEEDS_REVIEW')
        ->and($application->scanPages()->count())->toBe(1)
        ->and($reader->calls)->toBe([]);

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertSee('AI reading is not set up on this server');

    // With no key the real reader says so rather than calling anything.
    expect(app(ClaudeAdmissionFormReader::class)->isConfigured())->toBeFalse();
});

it('accepts a 10 MB scan PDF, far over the 1 MB applicant limit, and refuses more', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(configured: false));

    $application = app(ScanExtractionService::class)->createFromScan([admissionPdf('form.pdf', 3 * 1024 * 1024)], $this->admin->id);
    expect($application->scanPages()->first()->mime)->toBe('application/pdf');

    expect(fn () => app(ScanExtractionService::class)->createFromScan([admissionPdf('huge.pdf', 11 * 1024 * 1024)], $this->admin->id))
        ->toThrow(DomainRefusal::class, 'at most 10 MB');
});

it('sends Claude the pages and a schema, and reads its answer - without the network', function () {
    config(['services.anthropic.key' => 'sk-test', 'services.anthropic.model' => 'claude-opus-5']);

    $history = [];
    $answer = ['form_code' => 'ADM-F1 v1', 'fields' => ['first_name' => ['value' => 'Meera', 'confidence' => 'high', 'note' => '']]];
    $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5',
        'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'content' => [['type' => 'text', 'text' => json_encode($answer)]],
        'usage' => ['input_tokens' => 4200, 'output_tokens' => 900],
    ]))]));
    $stack->push(Middleware::history($history));

    $reader = new ClaudeAdmissionFormReader(app(AdmissionFormCatalogue::class), app(SchoolContext::class), new Guzzle(['handler' => $stack]));
    $result = $reader->read([new ScanFile('application/pdf', '%PDF-1.4 test'), new ScanFile('image/webp', 'RIFF....WEBP')]);

    $request = $history[0]['request'];
    $body = json_decode((string) $request->getBody(), true);

    expect($request->getHeaderLine('anthropic-beta'))->toBe('server-side-fallback-2026-07-01')
        ->and($request->getHeaderLine('x-api-key'))->toBe('sk-test')
        ->and($body['model'])->toBe('claude-opus-5')
        ->and($body['max_tokens'])->toBe(16000)
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['output_config']['format']['type'])->toBe('json_schema')
        ->and($body['output_config']['format']['schema']['additionalProperties'])->toBeFalse()
        ->and($body['output_config']['format']['schema']['properties']['fields']['required'])->toContain('first_name', 'aadhaar', 'dob')
        // Pages first, then the instruction.
        ->and($body['messages'][0]['content'][0])->toMatchArray(['type' => 'document'])
        ->and($body['messages'][0]['content'][0]['source'])->toBe(['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode('%PDF-1.4 test')])
        ->and($body['messages'][0]['content'][1]['source']['media_type'])->toBe('image/webp')
        ->and($body['messages'][0]['content'][2]['type'])->toBe('text')
        ->and($body['messages'][0]['content'][2]['text'])->toContain('Do not guess');

    expect($result->fields['first_name'])->toBe(['value' => 'Meera', 'confidence' => 'high', 'note' => ''])
        // A field the answer left out comes back empty and low, never missing.
        ->and($result->fields['aadhaar'])->toBe(['value' => '', 'confidence' => 'low', 'note' => ''])
        ->and($result->inputTokens)->toBe(4200)
        ->and($result->formCode)->toBe('ADM-F1 v1');
});

it('treats a refusal as final and a rate limit as worth another try', function () {
    config(['services.anthropic.key' => 'sk-test']);

    // A fresh response for each of the SDK's own retries too (it tries twice more).
    $reader = fn (Response $response) => new ClaudeAdmissionFormReader(
        app(AdmissionFormCatalogue::class),
        app(SchoolContext::class),
        new Guzzle(['handler' => HandlerStack::create(new MockHandler(array_map(
            fn () => new Response($response->getStatusCode(), $response->getHeaders(), (string) $response->getBody()),
            range(1, 3),
        )))]),
    );

    $refused = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5',
        'stop_reason' => 'refusal', 'stop_sequence' => null, 'content' => [],
        'usage' => ['input_tokens' => 10, 'output_tokens' => 0],
    ]));

    try {
        $reader($refused)->read([new ScanFile('application/pdf', '%PDF-1.4')]);
        $this->fail('A refusal was read as an answer.');
    } catch (ScanReadFailed $e) {
        expect($e->retryable)->toBeFalse()->and($e->getMessage())->toContain('declined');
    }

    $limited = new Response(429, ['Content-Type' => 'application/json', 'retry-after' => '0'], json_encode([
        'type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Slow down'],
    ]));

    try {
        $reader($limited)->read([new ScanFile('application/pdf', '%PDF-1.4')]);
        $this->fail('A rate limit was read as an answer.');
    } catch (ScanReadFailed $e) {
        expect($e->retryable)->toBeTrue();
    }
});

// ------------------------------------------------------------ the register

it('lists applications with status tabs, separate class and section filters, and sortable headings', function () {
    $a = submittedApplication(['first_name' => 'Zoya', 'contact_mobile' => '9810000011', 'dob' => '2014-01-10']);
    $b = submittedApplication(['first_name' => 'Aditi', 'contact_mobile' => '9810000012', 'dob' => '2019-05-05',
        'school_class_id' => $this->nursery->id, 'prev_school_name' => null, 'admission_type_code' => 'NEW', 'tc_number' => null]);
    app(ApplicationConversionService::class)->reject($b, 'Too young for Nursery this year.', $this->admin->id);

    $list = Livewire::actingAs($this->admin)->test(ApplicationList::class)
        ->assertSee('Zoya')->assertSee('Aditi')->assertSee('Rejected');

    $list->set('status', 'REJECTED')->assertSee('Aditi')->assertDontSee('Zoya');
    $list->set('status', '')->set('class', $this->six->id)->assertSee('Zoya')->assertDontSee('Aditi');
    $list->set('section', $this->section->id)->assertDontSee('Zoya');
    $list->set('class', null)->set('section', null)->set('search', 'adit')->assertSee('Aditi')->assertDontSee('Zoya');

    // Numbers as numbers: APP-...-00002 before APP-...-00010.
    foreach (range(3, 10) as $n) {
        submittedApplication(['first_name' => "Kid{$n}", 'contact_mobile' => '98100001'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)]);
    }

    $order = fn ($component) => $component->viewData('applications')->pluck('application_no')->all();

    $sorted = Livewire::actingAs($this->admin)->test(ApplicationList::class)->call('sortOn', 'number');
    expect(array_slice($order($sorted), 0, 3))->toBe(['APP-2026-00001', 'APP-2026-00002', 'APP-2026-00003']);
    $sorted->call('sortOn', 'number');
    expect($order($sorted)[0])->toBe('APP-2026-00010');

    // Class in teaching order, blanks last either way.
    $byClass = Livewire::actingAs($this->admin)->test(ApplicationList::class)->call('sortOn', 'class');
    expect($byClass->viewData('applications')->first()->school_class_id)->toBe($this->nursery->id);
    $byClass->call('sortOn', 'class');
    expect($byClass->viewData('applications')->first()->school_class_id)->toBe($this->six->id);

    // Date of birth, oldest first.
    $byDob = Livewire::actingAs($this->admin)->test(ApplicationList::class)->call('sortOn', 'dob');
    expect($byDob->viewData('applications')->first()->first_name)->toBe('Zoya');
});

// ------------------------------------------------------------ who may

it('keeps guests out of the staff pages and turns a parent away', function () {
    $application = submittedApplication();

    auth()->logout();
    foreach ([route('admissions.index'), route('admissions.scan'), route('admissions.settings'), route('admissions.review', $application)] as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }

    // A teacher is not given the admission pages.
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('admissions.index'))->assertForbidden();

    // A parent: never, even on a role the school widened.
    $child = app(StudentService::class)->admit(array_merge(admissionAnswers(['first_name' => 'Ishaan', 'aadhaar' => null]), [
        'admission_date' => now()->toDateString(), 'emergency_name' => 'Rakesh Sharma',
        'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345',
    ]), $this->admin->id);
    $parentRole = Role::where('code', 'parent')->first();
    $parent = User::factory()->create(['role_id' => $parentRole->id]);
    $child->father->update(['user_id' => $parent->id]);

    $this->actingAs($parent)->get(route('admissions.index'))->assertForbidden();
    $this->actingAs($parent)->get(route('admissions.review', $application))->assertForbidden();

    foreach (['admissions.applications', 'admissions.applications:edit'] as $ability) {
        DB::table('role_abilities')->insert(['role_id' => $parentRole->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
    }
    $parentRole->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($parent)->test(ApplicationList::class)->assertForbidden();

    // Staff with the page: in. A signed file link, and only while it lasts.
    $this->actingAs($this->admin)->get(route('admissions.review', $application))->assertOk();
    $document = $application->documents()->first();
    $this->get(AdmissionFileController::documentUrl($document))->assertOk();
    $this->get(route('admissions.files.document', $document))->assertForbidden();
});

it('lets only someone with Edit approve', function () {
    $application = submittedApplication();

    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    Livewire::actingAs($clerk)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertDontSee('Approve & admit')
        ->call('approve')
        ->assertDispatched('toast');

    expect($application->fresh()->status)->toBe('SUBMITTED')->and(Student::count())->toBe(0);
});

it('saves the admission settings', function () {
    Livewire::actingAs($this->admin)
        ->test(AdmissionSettings::class)
        ->set('isOpen', true)
        ->set('classIds', [])
        ->call('save')
        ->assertHasErrors('classIds')
        ->set('classIds', [$this->six->id])
        ->set('lastDate', now()->addMonth()->toDateString())
        ->call('save')
        ->assertHasNoErrors();

    $this->get(route('admission.landing'))->assertSee('Class VI')->assertDontSee('Nursery</');
});

// ------------------------------------------------------------ progress on the busy cover

it('shows the scan upload step by step: the files checked, each page saved, the read started', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(fields: scanReading()));
    $progress = RecordingProgressStream::bind();

    Livewire::actingAs($this->admin)
        ->test(ScanUpload::class)
        ->set('scans', [admissionPdf('page-1.pdf'), admissionPdf('page-2.pdf')])
        ->call('storeScan')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Checking the files', 'Saving the pages', 'Starting to read the form'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('2 of 2 files', '1 of 2 pages', '2 of 2 pages')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and(array_column($messages, 'percent'))->toBe(collect($messages)->pluck('percent')->sort()->values()->all())
        ->and(AdmissionApplication::query()->sole()->scanPages()->count())->toBe(2);
});

it('leaves out the reading step when no AI reader is set up', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(configured: false));
    $progress = RecordingProgressStream::bind();

    Livewire::actingAs($this->admin)
        ->test(ScanUpload::class)
        ->set('scans', [admissionPdf('form.pdf')])
        ->call('storeScan')
        ->assertHasNoErrors();

    expect($progress->messages()[0]['steps'])->toBe(['Checking the files', 'Saving the pages'])
        ->and($progress->stepsSeen())->toBe([1, 2])
        ->and($progress->counts())->toContain('1 of 1 pages')
        ->and(end($progress->sent)['message']['finished'])->toBeTrue();
});

it('shows Approve step by step, down to each document copied onto the record', function () {
    $application = submittedApplication();
    $documents = $application->documents()->count();
    $progress = RecordingProgressStream::bind();

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->set('form.section_id', $this->section->id)
        ->call('askApprove')
        ->call('approve')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Saving the answers', 'Checking the form', 'Admitting the student', 'Copying the documents'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3, 4])
        ->and($progress->counts())->toContain("{$documents} of {$documents} documents")
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and($application->fresh()->status)->toBe('APPROVED');
});

it('never says Approve finished when it was refused', function () {
    $application = submittedApplication();
    $application->documents()->get()->firstWhere('type', 'BIRTH_CERTIFICATE')->delete();
    $progress = RecordingProgressStream::bind();

    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->set('form.section_id', $this->section->id)
        ->call('askApprove')
        ->call('approve')
        ->assertHasErrors('documents');

    expect(collect($progress->messages())->where('finished', true))->toBeEmpty()
        ->and($progress->stepsSeen())->not->toContain(3);
});

it('covers the scan and review pages while the AI reads the form, and not once it is read or failed', function () {
    app()->instance(AdmissionFormReader::class, new FakeAdmissionFormReader(fields: scanReading(), fail: 'The AI service is busy. It will be tried again.', retryable: true));
    $scans = app(ScanExtractionService::class);

    // Failed: the page shows the error and Try again, no cover.
    $application = $scans->createFromScan([admissionImage('page1.jpg')], $this->admin->id);
    expect($application->scan_status)->toBe('FAILED');
    Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])->assertViewHas('background', null);
    Livewire::actingAs($this->admin)->test(ScanUpload::class)->assertViewHas('background', null);

    // Waiting for the reader: the pages kept, reading about to start; no count, no number on the bar.
    $application->forceFill(['scan_status' => 'QUEUED', 'scan_error' => null])->save();
    $waiting = [
        'steps' => ['Saving the pages', 'Starting to read the form', 'Reading the form'],
        'step' => 2,
        'count' => null,
        'note' => $application->application_no,
        'percent' => null,
        'finished' => false,
    ];
    expect(Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])->viewData('background'))->toBe($waiting)
        ->and(Livewire::actingAs($this->admin)->test(ScanUpload::class)->viewData('background'))->toBe($waiting);

    // Waiting again after a busy AI: the reason is the note.
    $application->forceFill(['scan_error' => 'The AI service is busy. It will be tried again.'])->save();
    expect(Livewire::actingAs($this->admin)->test(ScanUpload::class)->viewData('background')['note'])->toContain('busy');

    // Reading, with a second form waiting: the one being read, and how many.
    $application->forceFill(['scan_status' => 'READING', 'scan_error' => null])->save();
    $second = $scans->createFromScan([admissionImage('other.jpg')], $this->admin->id);
    $second->forceFill(['scan_status' => 'QUEUED', 'scan_error' => null])->save();
    expect(Livewire::actingAs($this->admin)->test(ScanUpload::class)->viewData('background'))->toMatchArray([
        'step' => 3, 'note' => $application->application_no, 'count' => '2 forms are being read',
    ]);

    // Read: the answers show, no cover.
    $application->forceFill(['scan_status' => 'DONE'])->save();
    $second->forceFill(['scan_status' => 'DONE'])->save();
    Livewire::actingAs($this->admin)->test(ApplicationReview::class, ['application' => $application])->assertViewHas('background', null);
    Livewire::actingAs($this->admin)->test(ScanUpload::class)->assertViewHas('background', null);
});

// ------------------------------------------------------------ the session

it('lists and counts only the applications of the session picked in the top bar', function () {
    $zoya = submittedApplication(['first_name' => 'Zoya', 'contact_mobile' => '9810000011']);
    submittedApplication(['first_name' => 'Aditi', 'contact_mobile' => '9810000012']);
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
    ]);
    $zoya->forceFill(['academic_session_id' => $next->id])->save();

    Livewire::actingAs($this->admin)->test(ApplicationList::class)
        ->assertSee('Aditi')->assertDontSee('Zoya')
        ->assertViewHas('counts', fn (array $c) => array_sum($c) === 1);

    $this->admin->forceFill(['academic_session_id' => $next->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(ApplicationList::class)
        ->assertSee('Zoya')->assertDontSee('Aditi')
        ->assertViewHas('counts', fn (array $c) => array_sum($c) === 1);
});

it('offers and checks the sections of the application’s own session, not the top bar’s', function () {
    // Next year Class VI runs section B only; the office is still looking at this year.
    $next = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31',
    ]);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sectionsIn($next->id)->attach($b->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $application = submittedApplication();
    $application->forceFill(['academic_session_id' => $next->id])->save();

    $catalogue = app(AdmissionFormCatalogue::class);
    expect($catalogue->options('section_id', 'staff', ['school_class_id' => $this->six->id, 'academic_session_id' => $next->id]))
        ->toBe([$b->id => 'B'])
        ->and($catalogue->options('section_id', 'staff', ['school_class_id' => $this->six->id]))
        ->toBe([$this->section->id => 'A']);

    // This year's section A is not one the class runs next year.
    expect(fn () => app(ApplicationConversionService::class)->approve($application->fresh(), ['section_id' => $this->section->id], $this->admin->id))
        ->toThrow(ValidationException::class);

    $student = app(ApplicationConversionService::class)->approve($application->fresh(), ['section_id' => $b->id], $this->admin->id);
    $enrolment = Enrollment::query()->where('student_id', $student->id)->sole();

    expect((int) $enrolment->academic_session_id)->toBe($next->id)
        ->and((int) $enrolment->section_id)->toBe($b->id);
});
