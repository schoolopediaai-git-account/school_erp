<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Admissions\ApplyForm;
use App\Models\AdmissionApplication;
use App\Models\AdmissionDocument;
use App\Services\AdmissionSettingsService;
use App\Services\OnlineAdmissionService;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Admissions\TurnstileVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => admissionSetup($this));

// ------------------------------------------------------------ the public flow

it('shows the public admission page open, with its classes and documents', function () {
    $this->get(route('admission.landing'))
        ->assertOk()
        ->assertSee('Open')
        ->assertSee('Nursery')
        ->assertSee('Class VI')
        ->assertSee('Birth certificate')
        ->assertSee('Bring the originals.');
});

it('starts, autosaves, resumes by link and by number + date of birth, blocks a submit without documents, then submits', function () {
    $form = Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers())
        ->call('next')
        ->assertHasNoErrors();

    $application = AdmissionApplication::query()->firstOrFail();

    expect($application->status)->toBe('DRAFT')
        ->and($application->source)->toBe('ONLINE')
        ->and($application->application_no)->toBe('APP-2026-00001')
        ->and($application->first_name)->toBe('Aarav')
        ->and($application->dob->toDateString())->toBe('2014-06-11')
        ->and(session(OnlineAdmissionService::SESSION_KEY))->toBe($application->id);

    $form->assertSet('step', 2)->assertSet('applicationNo', 'APP-2026-00001');
    $resumeUrl = $form->get('resumeUrl');
    expect($resumeUrl)->toContain('/admission/resume/');

    // Autosave: typed, not yet continued - on the server already.
    $form->set('form.place_of_birth', 'Jaipur')->call('autosave');
    expect($application->fresh()->data['place_of_birth'])->toBe('Jaipur');

    // Resume by the link, in a fresh browser.
    session()->forget(OnlineAdmissionService::SESSION_KEY);
    $this->get($resumeUrl)->assertRedirect(route('admission.apply'));
    expect(session(OnlineAdmissionService::SESSION_KEY))->toBe($application->id);

    // Resume by number + date of birth.
    session()->forget(OnlineAdmissionService::SESSION_KEY);
    $this->post(route('admission.resume.lookup'), ['application_no' => 'app-2026-00001', 'dob' => '2014-06-11'])
        ->assertRedirect(route('admission.apply'));
    expect(session(OnlineAdmissionService::SESSION_KEY))->toBe($application->id);

    // The resumed form carries on where it was.
    $form = Livewire::test(ApplyForm::class)
        ->assertSet('applicationId', $application->id)
        ->assertSet('form.place_of_birth', 'Jaipur');

    // Through every step to the last.
    foreach (range(2, 7) as $ignored) {
        $form->call('next')->assertHasNoErrors();
    }
    $form->assertSet('step', 8);

    // No documents yet: refused, sent to the Documents step.
    $form->call('submit')->assertHasErrors('documents')->assertSet('step', 7);
    expect($application->fresh()->status)->toBe('DRAFT');

    foreach (['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'] as $code) {
        $form->set("files.{$code}", admissionImage())->assertHasNoErrors();
    }
    foreach (['BIRTH_CERTIFICATE', 'AADHAAR', 'ADDRESS_PROOF', 'TC', 'LAST_MARKSHEET'] as $code) {
        $form->set("files.{$code}", admissionPdf())->assertHasNoErrors();
    }

    $form->call('submit')->assertHasNoErrors()->assertRedirect(route('admission.status'));

    $application->refresh();
    expect($application->status)->toBe('SUBMITTED')
        ->and($application->submitted_at)->not->toBeNull()
        ->and($application->documents()->count())->toBe(9);

    // Locked: the form no longer changes it.
    expect(fn () => app(OnlineAdmissionService::class)->save($application, ['first_name' => 'X']))
        ->toThrow(DomainRefusal::class);

    // The status page and the acknowledgement.
    $this->get(route('admission.status'))->assertOk()->assertSee('APP-2026-00001')->assertSee('Submitted');
    $this->get(route('admission.acknowledgement'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('validates each step with the student form’s own rules', function () {
    Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers(['dob' => now()->addDay()->toDateString(), 'contact_mobile' => '1234567890']))
        ->call('next')
        ->assertHasErrors(['form.dob', 'form.contact_mobile']);

    expect(AdmissionApplication::count())->toBe(0);
});

it('offers only the classes the school has opened', function () {
    app(AdmissionSettingsService::class)->save([
        'is_open' => true, 'academic_session_id' => $this->session->id, 'last_date' => null,
        'instructions' => null, 'class_ids' => [$this->nursery->id],
    ]);

    Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers())
        ->call('next')
        ->assertHasErrors(['form.school_class_id']);
});

it('asks for a previous school above the entry class, not for the entry class', function () {
    Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers())
        ->set('step', 5)
        ->set('form.prev_school_name', null)
        ->set('form.admission_type_code', 'NEW')
        ->call('next')
        ->assertHasErrors(['form.prev_school_name']);

    Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers(['school_class_id' => $this->nursery->id, 'prev_school_name' => null, 'admission_type_code' => 'NEW', 'tc_number' => null]))
        ->set('step', 5)
        ->call('next')
        ->assertHasNoErrors();
});

// ------------------------------------------------------------ documents

it('requires the documents the answers call for', function () {
    $rules = app(AdmissionDocumentRules::class);
    $required = fn (array $data) => collect($rules->forApplication($data))->where('required', true)->keys()->all();

    $base = admissionAnswers(['school_class_id' => $this->nursery->id, 'prev_school_name' => null]);

    // Every application.
    expect($required($base))->toEqualCanonicalizing([
        'STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO', 'BIRTH_CERTIFICATE', 'AADHAAR', 'ADDRESS_PROOF',
    ]);

    // A single mother: no father's photograph.
    expect($required(array_merge($base, ['is_single_parent' => true, 'absent_parent' => 'FATHER'])))->not->toContain('FATHER_PHOTO')->toContain('MOTHER_PHOTO');
    expect($required(array_merge($base, ['is_single_parent' => true, 'absent_parent' => 'MOTHER'])))->not->toContain('MOTHER_PHOTO')->toContain('FATHER_PHOTO');

    // TC and last report card are optional, even from another school above
    // the entry class - offered, never required.
    expect($required(admissionAnswers()))->not->toContain('TC')->not->toContain('LAST_MARKSHEET');

    // A reserved category: caste certificate. EWS and RTE: income certificate.
    expect($required(array_merge($base, ['category_code' => 'OBC'])))->toContain('CASTE_CERTIFICATE')->not->toContain('INCOME_CERTIFICATE');
    expect($required(array_merge($base, ['category_code' => 'EWS'])))->toContain('INCOME_CERTIFICATE')->not->toContain('CASTE_CERTIFICATE');
    expect($required(array_merge($base, ['is_rte' => true])))->toContain('INCOME_CERTIFICATE');

    // CWSN: the disability certificate.
    expect($required(array_merge($base, ['is_cwsn' => true, 'udid' => 'UDID123'])))->toContain('DISABILITY_CERT');

    // Parent Aadhaar is never required.
    expect($required(admissionAnswers(['is_rte' => true, 'category_code' => 'SC', 'is_cwsn' => true])))->not->toContain('FATHER_AADHAAR', 'MOTHER_AADHAAR');
});

it('refuses a PDF over 1 MB with a clear message, and turns an image into WebP', function () {
    $online = app(OnlineAdmissionService::class);
    [$application] = $online->start(admissionAnswers(), null, '127.0.0.1');

    try {
        $online->attachDocument($application, 'BIRTH_CERTIFICATE', admissionPdf('big.pdf', 1100 * 1024));
        $this->fail('A PDF over 1 MB was accepted.');
    } catch (DomainRefusal $refusal) {
        expect($refusal->getMessage())->toContain('at most 1 MB')->and($refusal->field)->toBe('documents.BIRTH_CERTIFICATE');
    }

    expect(AdmissionDocument::count())->toBe(0);

    // A PDF for a photograph is refused too.
    expect(fn () => $online->attachDocument($application, 'STUDENT_PHOTO', admissionPdf()))->toThrow(DomainRefusal::class, 'photograph');

    $photo = $online->attachDocument($application, 'STUDENT_PHOTO', admissionImage('child.jpg'));

    expect($photo->mime)->toBe('image/webp')
        ->and($photo->extension)->toBe('webp')
        ->and($photo->original_name)->toBe('child.jpg')
        ->and($photo->path)->toStartWith("admissions/{$application->id}/documents/");
    Storage::disk('local')->assertExists($photo->path);

    // A second upload of a type replaces the first; the old file stays.
    $again = $online->attachDocument($application, 'STUDENT_PHOTO', admissionImage('child2.jpg'));
    expect($application->documents()->count())->toBe(1)->and($application->documents()->first()->id)->toBe($again->id);
    Storage::disk('local')->assertExists($photo->path);
});

it('shows a refused upload against its document on the form', function () {
    $form = Livewire::test(ApplyForm::class)->set('form', admissionAnswers())->call('next');

    $form->set('files.BIRTH_CERTIFICATE', admissionPdf('big.pdf', 1100 * 1024))
        ->assertHasErrors(['documents.BIRTH_CERTIFICATE']);
});

// ------------------------------------------------------------ closed, limits, Turnstile

it('refuses a new application while admissions are closed, but still lets an applicant back in', function () {
    [$application, $token] = app(OnlineAdmissionService::class)->start(admissionAnswers(), null, '127.0.0.1');

    app(AdmissionSettingsService::class)->save([
        'is_open' => false, 'academic_session_id' => $this->session->id, 'last_date' => null,
        'instructions' => null, 'class_ids' => [$this->six->id],
    ]);

    $this->get(route('admission.landing'))->assertOk()->assertSee('Closed');

    session()->forget(OnlineAdmissionService::SESSION_KEY);
    Livewire::test(ApplyForm::class)->assertSee('Not taking applications');

    expect(fn () => app(OnlineAdmissionService::class)->start(admissionAnswers(['contact_mobile' => '9810099999']), null, '127.0.0.9'))
        ->toThrow(DomainRefusal::class, 'closed');

    // The applicant who has one can still open it.
    $this->get(route('admission.resume', ['token' => $token]))->assertRedirect(route('admission.apply'));
    Livewire::test(ApplyForm::class)->assertSet('applicationId', $application->id);

    // ...but not submit it.
    expect(fn () => app(OnlineAdmissionService::class)->submit($application->fresh(), null, '127.0.0.1'))
        ->toThrow(DomainRefusal::class, 'cannot be submitted');
});

it('closes after the last date', function () {
    app(AdmissionSettingsService::class)->save([
        'is_open' => true, 'academic_session_id' => $this->session->id, 'last_date' => now()->subDay()->toDateString(),
        'instructions' => null, 'class_ids' => [$this->six->id],
    ]);

    expect(app(AdmissionSettingsService::class)->isAccepting())->toBeFalse()
        ->and(app(AdmissionSettingsService::class)->closedReason())->toContain('last date');
});

it('rate-limits new applications per mobile and per IP, and look-ups per IP', function () {
    config(['admissions.limits.start_per_mobile_per_day' => 2, 'admissions.limits.start_per_ip_per_hour' => 3, 'admissions.limits.resume_per_ip' => 2]);
    $online = app(OnlineAdmissionService::class);

    $online->start(admissionAnswers(), null, '10.1.1.1');
    $online->start(admissionAnswers(), null, '10.1.1.2');
    expect(fn () => $online->start(admissionAnswers(), null, '10.1.1.3'))->toThrow(DomainRefusal::class, 'Too many');

    $online->start(admissionAnswers(['contact_mobile' => '9810000001']), null, '10.2.2.2');
    $online->start(admissionAnswers(['contact_mobile' => '9810000002']), null, '10.2.2.2');
    $online->start(admissionAnswers(['contact_mobile' => '9810000003']), null, '10.2.2.2');
    expect(fn () => $online->start(admissionAnswers(['contact_mobile' => '9810000004']), null, '10.2.2.2'))->toThrow(DomainRefusal::class, 'Too many');

    $online->findByNumberAndDob('APP-2026-99999', '2014-06-11', '10.3.3.3');
    $online->findByNumberAndDob('APP-2026-99999', '2014-06-11', '10.3.3.3');
    expect(fn () => $online->findByNumberAndDob('APP-2026-00001', '2014-06-11', '10.3.3.3'))->toThrow(DomainRefusal::class, 'Too many tries');
});

it('refuses a start when the honeypot is filled', function () {
    Livewire::test(ApplyForm::class)
        ->set('form', admissionAnswers())
        ->set('website', 'http://spam.example')
        ->call('next')
        ->assertHasErrors('start');

    expect(AdmissionApplication::count())->toBe(0);
});

it('skips Turnstile with no key, and asks Cloudflare when one is configured', function () {
    expect(app(TurnstileVerifier::class)->passes(null))->toBeTrue();

    config(['services.turnstile.secret' => 'secret-x', 'services.turnstile.site_key' => 'site-x']);

    Http::fake([TurnstileVerifier::ENDPOINT => Http::sequence()
        ->push(['success' => false])
        ->push(['success' => true])]);

    // No token: refused without a call.
    expect(fn () => app(OnlineAdmissionService::class)->start(admissionAnswers(), '', '127.0.0.1'))->toThrow(DomainRefusal::class, 'security check');

    // Cloudflare says no.
    expect(fn () => app(OnlineAdmissionService::class)->start(admissionAnswers(), 'token-bad', '127.0.0.1'))->toThrow(DomainRefusal::class, 'security check');

    // Cloudflare says yes.
    [$application] = app(OnlineAdmissionService::class)->start(admissionAnswers(), 'token-good', '127.0.0.1');
    expect($application->exists)->toBeTrue();

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->url() === TurnstileVerifier::ENDPOINT
        && $request['secret'] === 'secret-x'
        && $request['response'] === 'token-good'
        && $request['remoteip'] === '127.0.0.1');
});

it('keeps another applicant’s documents to themselves', function () {
    $mine = submittedApplication();
    $document = $mine->documents()->first();

    // A fresh browser with no application in its session.
    session()->forget(OnlineAdmissionService::SESSION_KEY);
    $this->get(route('admission.document', $document))->assertNotFound();
    $this->get(route('admission.acknowledgement'))->assertNotFound();
});

it('prints the blank paper form', function () {
    $response = $this->get(route('admission.paper-form'))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect(substr($response->getContent(), 0, 5))->toBe('%PDF-');
});
