<?php

use App\Livewire\StaffList;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Privacy\Mask;
use Livewire\Livewire;

/*
| The side panel on the student register and the staff directory: a click on a
| row opens the record, the X closes it, and the panel never shows more than a
| shared office screen should.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27',
        'starts_on' => '2026-04-01',
        'ends_on' => '2027-03-31',
        'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->user = User::factory()->create([
        'role_id' => Role::where('code', 'super_admin')->value('id'),
    ]);
});

it('opens a student in the side panel and closes it again', function () {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Ishaan',
        'last_name' => 'Bandyopadhyay',
        'place_of_birth' => 'Kolkata',
    ]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->assertDontSee('Kolkata')
        ->call('view', $student->id)
        ->assertSet('viewingId', $student->id)
        ->assertSee('role="dialog"', false)
        ->assertSee('Kolkata')
        ->assertSee(route('students.edit', $student))
        ->call('closeView')
        ->assertSet('viewingId', null)
        ->assertDontSee('Kolkata');
});

it('reopens the student named in the URL', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id, 'place_of_birth' => 'Pune']);

    Livewire::actingAs($this->user)
        ->withQueryParams(['student' => $student->id])
        ->test(StudentList::class)
        ->assertSee('Pune');
});

it('leaves the panel shut for a student who no longer exists', function () {
    Livewire::actingAs($this->user)
        ->withQueryParams(['student' => 999999])
        ->test(StudentList::class)
        // The drawer's own mark: the page's guide balloon is a dialog too,
        // but never a modal one.
        ->assertDontSee('aria-modal="true"', false);
});

it('masks a student\'s Aadhaar to its last four digits', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id, 'aadhaar' => '123456789012']);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->call('view', $student->id)
        ->assertSee('XXXX XXXX 9012')
        ->assertDontSee('123456789012');
});

it('closes the panel when a student is removed from it', function () {
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    Livewire::actingAs($this->user)
        ->test(StudentList::class)
        ->call('view', $student->id)
        ->call('confirmDelete', $student->id)
        ->assertSet('viewingId', null)
        ->assertSet('confirmingId', $student->id);
});

it('opens a staff member in the side panel, with no pay or bank details', function () {
    $person = Staff::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Arvind',
        'last_name' => 'Deshpande',
        'pan' => 'ABCDE1234F',
        'aadhaar' => '987654321098',
        'bank_account_no' => '001122334455',
        'gross_salary' => 54321,
        'specialisation' => 'Organic chemistry',
    ]);

    Livewire::actingAs($this->user)
        ->test(StaffList::class)
        ->call('view', $person->id)
        ->assertSet('viewingId', $person->id)
        ->assertSee('Organic chemistry')
        ->assertSee('XXXXX1234F')
        ->assertSee('XXXX XXXX 1098')
        ->assertDontSee('ABCDE1234F')
        ->assertDontSee('001122334455')
        ->assertDontSee('54,321')
        ->assertDontSee('54321')
        ->call('closeView')
        ->assertSet('viewingId', null);
});

it('reopens the staff member named in the URL', function () {
    $person = Staff::factory()->create(['school_id' => $this->school->id, 'specialisation' => 'Carnatic music']);

    Livewire::actingAs($this->user)
        ->withQueryParams(['person' => $person->id])
        ->test(StaffList::class)
        ->assertSee('Carnatic music');
});

it('masks only what it can recognise', function () {
    expect(Mask::aadhaar('1234 5678 9012'))->toBe('XXXX XXXX 9012')
        ->and(Mask::aadhaar(null))->toBeNull()
        ->and(Mask::aadhaar('12'))->toBeNull()
        ->and(Mask::pan('abcde1234f'))->toBe('XXXXX1234F')
        ->and(Mask::pan('SHORT'))->toBeNull();
});
