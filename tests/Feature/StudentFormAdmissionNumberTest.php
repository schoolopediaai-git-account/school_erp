<?php

use App\Livewire\StudentForm;
use App\Models\AcademicSession;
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
| Edit student: the admission number can be corrected (owner, 2026-10-10).
| A new admission still only previews the next number - it is given at save,
| never typed.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $this->tushar = $admit([]);
    $this->kabir = $admit([
        'first_name' => 'Kabir', 'last_name' => 'Rao',
        'father_name' => 'Ajay Rao', 'father_mobile' => '9804349070', 'mother_name' => 'Rina Rao', 'mother_mobile' => '9804349071',
        'emergency_name' => 'Ajay Rao', 'emergency_mobile' => '9804349070',
    ]);
});

it('shows the admission number as a field on Edit, holding the current number', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $this->tushar])
        ->assertSet('form.admission_no', $this->tushar->admission_no)
        ->assertSeeHtml('wire:model="form.admission_no"')
        ->assertDontSeeHtml('id="admission_no_display"')
        ->assertSee('Change it only to correct a mistake. It must not belong to another student.')
        ->assertDontSee('Given at admission. It never changes');
});

it('changes the student’s number when it is saved with the form', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $this->tushar])
        ->set('form.admission_no', 'SPH-0999')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('students.index'));

    expect($this->tushar->fresh()->admission_no)->toBe('SPH-0999');
});

it('saves the form unchanged without touching the number', function () {
    $number = $this->tushar->admission_no;

    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $this->tushar])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->tushar->fresh()->admission_no)->toBe($number);
});

it('shows a number another student holds under the field, on the Admission step', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $this->tushar])
        ->call('goToStep', 3)
        ->set('form.admission_no', $this->kabir->admission_no)
        ->call('save')
        ->assertHasErrors(['form.admission_no'])
        ->assertSet('step', 1)
        ->assertSee('Another student already has admission number '.$this->kabir->admission_no.'.');

    expect($this->tushar->fresh()->admission_no)->not->toBe($this->kabir->admission_no);
});

it('needs a number on Edit', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class, ['student' => $this->tushar])
        ->set('form.admission_no', '')
        ->call('next')
        ->assertHasErrors(['form.admission_no' => 'required'])
        ->assertSet('step', 1);
});

it('keeps the read-only preview on a new admission', function () {
    $preview = app(StudentService::class)->previewNextAdmissionNumber();

    Livewire::actingAs($this->admin)
        ->test(StudentForm::class)
        ->assertSeeHtml('id="admission_no_display"')
        ->assertSee($preview)
        ->assertSee('The next number — given when you save')
        ->assertDontSeeHtml('wire:model="form.admission_no"')
        ->assertSet('form.admission_no', null);
});

it('lets no browser draft carry a number into a new admission', function () {
    Livewire::actingAs($this->admin)
        ->test(StudentForm::class)
        ->call('restoreDraft', ['admission_no' => 'SPH-7777', 'first_name' => 'Diya'])
        ->assertSet('form.first_name', 'Diya')
        ->assertSet('form.admission_no', null);
});
