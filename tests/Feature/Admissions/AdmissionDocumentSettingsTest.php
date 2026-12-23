<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Admissions\AdmissionSettings;
use App\Livewire\Admissions\ApplicationReview;
use App\Livewire\Admissions\ApplyForm;
use App\Models\AdmissionDocumentRule;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\User;
use App\Services\AdmissionPdfService;
use App\Services\AdmissionSettingsService;
use App\Services\ApplicationConversionService;
use App\Services\OnlineAdmissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Admissions\AdmissionDocumentRules;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

require_once __DIR__.'/helpers.php';

beforeEach(fn () => admissionSetup($this));

/** The rules the code held until the list became the school's to edit: code => [when, images_only]. */
function documentRulesBeforeSettings(): array
{
    return [
        'STUDENT_PHOTO' => ['always', true], 'FATHER_PHOTO' => ['father', true], 'MOTHER_PHOTO' => ['mother', true],
        'FAMILY_PHOTO' => ['always', true], 'BIRTH_CERTIFICATE' => ['always', false], 'AADHAAR' => ['always', false],
        'ADDRESS_PROOF' => ['always', false], 'TC' => ['optional', false], 'LAST_MARKSHEET' => ['optional', false],
        'CASTE_CERTIFICATE' => ['category', false], 'INCOME_CERTIFICATE' => ['income', false], 'DISABILITY_CERT' => ['cwsn', false],
        'FATHER_AADHAAR' => ['optional', false], 'MOTHER_AADHAAR' => ['optional', false], 'MEDICAL' => ['optional', false],
    ];
}

/** The seed migration, run again for the school made after migrating. */
function seedDocumentRules(): void
{
    (require database_path('migrations/2026_09_26_160000_create_admission_document_rules_table.php'))->up();
    app(LookupCatalogue::class)->forget();
}

/** The editor's rows with one document changed. */
function withDocument(array $rows, string $code, array $changes): array
{
    return array_map(fn (array $row) => $row['code'] === $code ? array_merge($row, $changes) : $row, $rows);
}

function requiredFor(array $data, ?array $asSent = null): array
{
    return collect(app(AdmissionDocumentRules::class)->forApplication($data, $asSent))->where('required', true)->keys()->all();
}

// ------------------------------------------------------------ the seed

it('seeds every school with exactly the rules the code held, and runs again without changing them', function () {
    seedDocumentRules();

    $rules = app(AdmissionDocumentRules::class);
    $settings = $rules->settings();

    expect(AdmissionDocumentRule::query()->count())->toBe(15)
        ->and(array_keys($settings))->toBe(array_keys(documentRulesBeforeSettings()))
        ->and(collect($settings)->map(fn ($s) => [$s['when'], $s['images_only']])->all())->toBe(documentRulesBeforeSettings())
        ->and(collect($settings)->every(fn ($s) => $s['asked']))->toBeTrue()
        // The notes are the old texts' second half, word for word.
        ->and($rules->catalogue()['STUDENT_PHOTO']['rule'])->toBe('Required. A recent passport-size photograph of the child.')
        ->and($rules->catalogue()['TC']['rule'])->toBe('Optional. If the child comes from another school.')
        ->and($rules->catalogue()['CASTE_CERTIFICATE']['rule'])->toBe('Required when the category is SC, ST, OBC or another reserved category.');

    // A school that never saved gets the same, from the code's defaults.
    AdmissionDocumentRule::query()->delete();
    $fallback = (new AdmissionDocumentRules(app(LookupCatalogue::class)))->settings();
    expect(collect($fallback)->map(fn ($s) => [$s['when'], $s['images_only']])->all())->toBe(documentRulesBeforeSettings());

    // Resumable: a second run leaves an admin's edit alone.
    seedDocumentRules();
    $tc = AdmissionDocumentRule::query()->where('document_type_id', app(LookupCatalogue::class)->id('student_document_type', 'TC'))->firstOrFail();
    $tc->update(['requirement' => 'always']);
    seedDocumentRules();
    expect($tc->fresh()->requirement)->toBe('always')->and(AdmissionDocumentRule::query()->count())->toBe(15);
});

// ------------------------------------------------------------ the editor

it('turns documents on, off, required and optional - and the page, the form and submit follow', function () {
    seedDocumentRules();

    $editor = Livewire::actingAs($this->admin)->test(AdmissionSettings::class);
    $rows = $editor->get('documents');

    $rows = withDocument($rows, 'MEDICAL', ['when' => 'always', 'note' => 'The immunisation card.']);
    $rows = withDocument($rows, 'TC', ['asked' => false]);
    $rows = withDocument($rows, 'BIRTH_CERTIFICATE', ['when' => 'optional']);

    $editor->set('documents', $rows)->call('saveDocuments')->assertHasNoErrors()->assertDispatched('toast');

    // The public page.
    $this->get(route('admission.landing'))
        ->assertOk()
        ->assertSee('Documents to upload online')
        ->assertSee('The immunisation card.')
        ->assertDontSee('Transfer certificate');

    // The Documents step.
    $form = Livewire::test(ApplyForm::class)->set('form', admissionAnswers())->set('step', 7);
    $requirements = $form->viewData('requirements');
    expect($requirements)->not->toHaveKey('TC')
        ->and($requirements['MEDICAL']['required'])->toBeTrue()
        ->and($requirements['BIRTH_CERTIFICATE']['required'])->toBeFalse();

    // Submit: the medical record is now needed, the birth certificate not.
    $online = app(OnlineAdmissionService::class);
    [$application] = $online->start(admissionAnswers(), null, '10.1.1.1');
    $online->save($application, admissionAnswers());
    foreach (['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'] as $code) {
        $online->attachDocument($application, $code, admissionImage());
    }
    foreach (['AADHAAR', 'ADDRESS_PROOF'] as $code) {
        $online->attachDocument($application, $code, admissionPdf());
    }

    expect(fn () => $online->submit($application->fresh(), null, '127.0.0.1'))->toThrow(DomainRefusal::class, 'Medical');

    // A document no longer asked for is refused as an upload.
    expect(fn () => $online->attachDocument($application, 'TC', admissionPdf()))->toThrow(DomainRefusal::class, 'not a document this application asks for');

    $online->attachDocument($application, 'MEDICAL', admissionPdf());
    $sent = $online->submit($application->fresh(), null, '127.0.0.1');

    expect($sent->status)->toBe('SUBMITTED')
        ->and($sent->document_rules)->not->toHaveKey('TC')
        ->and($sent->document_rules['MEDICAL'])->toBe('always');

    // Order: moved up, saved, asked in that order.
    $index = collect($editor->get('documents'))->search(fn ($row) => $row['code'] === 'MEDICAL');
    $editor->call('moveDocument', $index, -1)->call('saveDocuments')->assertHasNoErrors();
    $codes = array_keys(app(AdmissionDocumentRules::class)->catalogue());
    expect(array_search('MEDICAL', $codes, true))->toBeLessThan(array_search('MOTHER_AADHAAR', $codes, true));
});

it('keeps the photographs photo only, whatever is sent', function () {
    $rows = app(AdmissionSettingsService::class)->documentRules();

    foreach (AdmissionDocumentRules::PHOTOS as $code) {
        $rows = withDocument($rows, $code, ['images_only' => false]);
    }
    $rows = withDocument($rows, 'BIRTH_CERTIFICATE', ['images_only' => true]);

    Livewire::actingAs($this->admin)->test(AdmissionSettings::class)
        ->set('documents', $rows)->call('saveDocuments')->assertHasNoErrors();

    $rules = app(AdmissionDocumentRules::class);

    foreach (AdmissionDocumentRules::PHOTOS as $code) {
        expect($rules->isImagesOnly($code))->toBeTrue();
    }

    expect(AdmissionDocumentRule::query()->where('images_only', false)
        ->whereIn('document_type_id', array_map(fn ($c) => app(LookupCatalogue::class)->id('student_document_type', $c), AdmissionDocumentRules::PHOTOS))
        ->exists())->toBeFalse()
        // Any other document may be made photo only - and then a PDF is refused.
        ->and($rules->isImagesOnly('BIRTH_CERTIFICATE'))->toBeTrue();

    [$application] = app(OnlineAdmissionService::class)->start(admissionAnswers(), null, '10.1.1.2');
    expect(fn () => app(OnlineAdmissionService::class)->attachDocument($application, 'BIRTH_CERTIFICATE', admissionPdf()))
        ->toThrow(DomainRefusal::class, 'has to be a photograph');
});

it('never lets the student photograph be switched off or made optional', function () {
    $editor = Livewire::actingAs($this->admin)->test(AdmissionSettings::class);
    $rows = $editor->get('documents');

    $editor->set('documents', withDocument($rows, 'STUDENT_PHOTO', ['asked' => false]))
        ->call('saveDocuments')
        ->assertHasErrors('documents');

    $editor->set('documents', withDocument($rows, 'STUDENT_PHOTO', ['when' => 'optional']))
        ->call('saveDocuments')
        ->assertHasErrors('documents');

    expect(AdmissionDocumentRule::query()->count())->toBe(0)
        ->and(requiredFor(admissionAnswers()))->toContain('STUDENT_PHOTO');

    // The editor says why, beside it.
    $editor->assertSee('approving an application makes the student’s photograph from it');
});

it('shows a document type added to the school’s list as not asked, until switched on', function () {
    seedDocumentRules();

    Lookup::create([
        'school_id' => $this->school->id, 'type' => 'student_document_type', 'code' => 'RATION_CARD',
        'name' => 'Ration card', 'sort_order' => 500, 'is_active' => true,
    ]);
    app(LookupCatalogue::class)->forget();

    $rows = app(AdmissionSettingsService::class)->documentRules();
    $ration = collect($rows)->firstWhere('code', 'RATION_CARD');

    expect($ration['asked'])->toBeFalse()
        ->and(collect($rows)->last()['code'])->toBe('RATION_CARD')
        ->and(app(AdmissionDocumentRules::class)->forApplication(admissionAnswers()))->not->toHaveKey('RATION_CARD');

    Livewire::actingAs($this->admin)->test(AdmissionSettings::class)->assertSee('Ration card')->assertSee('Not asked');

    app(AdmissionSettingsService::class)->saveDocumentRules(withDocument($rows, 'RATION_CARD', ['asked' => true, 'when' => 'income']));

    expect(requiredFor(admissionAnswers(['is_rte' => true])))->toContain('RATION_CARD')
        ->and(requiredFor(admissionAnswers()))->not->toContain('RATION_CARD');
});

// ------------------------------------------------------------ applications already sent

it('does not block an application already submitted with a document made required later', function () {
    seedDocumentRules();
    $application = submittedApplication();

    // After it was sent, the school makes the medical record required and
    // the birth certificate optional.
    $service = app(AdmissionSettingsService::class);
    $rows = withDocument($service->documentRules(), 'MEDICAL', ['when' => 'always']);
    $service->saveDocumentRules(withDocument($rows, 'BIRTH_CERTIFICATE', ['when' => 'optional']));

    // A new application needs it; the one already sent does not.
    expect(requiredFor(admissionAnswers()))->toContain('MEDICAL')
        ->and(requiredFor(admissionAnswers(), $application->fresh()->documentRulesAsSent()))->not->toContain('MEDICAL')
        // A relaxed rule helps the old application at once.
        ->and(requiredFor(admissionAnswers(), $application->fresh()->documentRulesAsSent()))->not->toContain('BIRTH_CERTIFICATE');

    // The review screen's Approve is open, and approval goes through.
    Livewire::actingAs($this->admin)
        ->test(ApplicationReview::class, ['application' => $application])
        ->assertViewHas('missing', [])
        ->assertViewHas('canApprove', true);

    $student = app(ApplicationConversionService::class)->approve($application->fresh(), ['section_id' => $this->section->id], $this->admin->id);
    expect($student->exists)->toBeTrue();

    // The acknowledgement still renders for it.
    expect(app(AdmissionPdfService::class)->acknowledgement($application->fresh()))->toStartWith('%PDF');
});

it('lists the saved rules on the printed paper form', function () {
    seedDocumentRules();
    $service = app(AdmissionSettingsService::class);
    $service->saveDocumentRules(withDocument($service->documentRules(), 'TC', ['asked' => false]));

    $html = view('pdf.admission-form', [
        'letterhead' => Letterhead::for($this->school),
        'session' => '2026-27',
        'sections' => [],
        'documents' => (fn () => $this->documentList())->call(app(AdmissionPdfService::class)),
        'code' => 'ADM v1',
    ])->render();

    expect($html)->toContain('Birth certificate')->toContain('Required. Proves the name and the date of birth.')
        ->not->toContain('Transfer certificate');

    expect(app(AdmissionPdfService::class)->blankForm())->toStartWith('%PDF');
});

// ------------------------------------------------------------ who may

it('lets only someone with Admission settings Edit change the documents', function () {
    $role = Role::create(['code' => 'admission_viewer', 'name' => 'Admission viewer', 'scope' => 'staff']);
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'admissions.settings', 'created_at' => now(), 'updated_at' => now()]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    $editor = Livewire::actingAs($viewer)->test(AdmissionSettings::class);
    $editor->set('documents', withDocument($editor->get('documents'), 'MEDICAL', ['when' => 'always']))
        ->call('saveDocuments')
        ->assertDispatched('toast', variant: 'error');

    expect(AdmissionDocumentRule::query()->count())->toBe(0)
        ->and(requiredFor(admissionAnswers()))->not->toContain('MEDICAL');

    // Without the page at all: refused.
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('admissions.settings'))->assertForbidden();
});
