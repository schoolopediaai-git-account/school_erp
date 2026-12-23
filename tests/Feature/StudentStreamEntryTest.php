<?php

use App\Livewire\Settings\QuickLookup;
use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| A student's stream is entered, kept and shown by the id of its row in
| Settings -> Lists (owner, 2026-11-10): the form sends stream_id, the
| enrollment keeps stream_id, and a code from the API or the import sheet is
| turned into that id.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->eleven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'XI', 'name' => 'Class XI', 'sequence' => 110]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->eleven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $lookups = app(LookupCatalogue::class);
    $codes = array_keys($lookups->options('stream'));
    expect(count($codes))->toBeGreaterThanOrEqual(2);
    $this->firstId = $lookups->id('stream', $codes[0]);
    $this->secondCode = $codes[1];
    $this->secondId = $lookups->id('stream', $codes[1]);

    $this->data = fn (array $o = []) => array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->eleven->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2010-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o);
});

it('saves the stream by its id, and opens the form on that id', function () {
    $student = app(StudentService::class)->admit(($this->data)(['stream_id' => $this->firstId]), $this->admin->id);

    expect($student->fresh()->currentEnrollment->stream_id)->toBe($this->firstId);

    $form = Livewire::actingAs($this->admin)->test(StudentForm::class, ['student' => $student])
        ->assertSet('form.stream_id', $this->firstId);

    // The dropdown is keyed by id, in the list's order.
    expect(array_keys($form->instance()->options()['streams']))->toContain($this->firstId, $this->secondId);
});

it('changes the stream by id on edit', function () {
    $service = app(StudentService::class);
    $student = $service->admit(($this->data)(['stream_id' => $this->firstId]), $this->admin->id);

    $service->update($student, array_merge($service->formData($student->fresh()), ['stream_id' => $this->secondId]), $this->admin->id);

    expect($student->fresh()->currentEnrollment->stream_id)->toBe($this->secondId);
});

it('still takes a stream code from the API or the import, and keeps its id', function () {
    $student = app(StudentService::class)->admit(($this->data)(['stream_code' => $this->secondCode]), $this->admin->id);

    expect($student->fresh()->currentEnrollment->stream_id)->toBe($this->secondId);
});

it('refuses a stream id that is not a stream', function () {
    $notAStream = Lookup::query()->where('type', 'religion')->value('id');

    $rules = App\Http\Requests\StudentRequest::rulesFor(null);
    $validator = validator(['stream_id' => $notAStream], ['stream_id' => $rules['stream_id']]);

    expect($validator->fails())->toBeTrue();
});

it('tells an id-keyed dropdown the new row’s id after a quick add', function () {
    Livewire::actingAs($this->admin)->test(QuickLookup::class)
        ->dispatch('quick-lookup', type: 'stream', origin: 'form-stream_id')
        ->set('name', 'Vocational')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('lookup-added', fn (string $name, array $params) => $params['type'] === 'stream'
            && Lookup::whereKey($params['id'])->where('type', 'stream')->where('name', 'Vocational')->exists());
});
