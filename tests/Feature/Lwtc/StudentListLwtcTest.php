<?php

use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\LwtcStudent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\LwtcService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Students list: "Mark as LWTC" (left without a TC) for one row and for the
| ticked rows. Marked students leave the default view and the Active view,
| and are found again by picking LWTC under Status (owner, 2026-10-24).
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-24 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $permissions = app(PermissionService::class);

    // A clerk who may mark LWTC but not erase.
    $clerkRole = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions->setMany($clerkRole, ['students.view', 'students.lwtc'], true);
    $permissions->setMany($clerkRole, ['students.erase'], false);
    $this->clerk = User::factory()->create(['role_id' => $clerkRole->id]);

    // Somebody who sees the students and nothing about LWTC.
    $viewerRole = Role::where('code', 'librarian')->firstOrFail();
    $permissions->setMany($viewerRole, ['students.view'], true);
    $permissions->setMany($viewerRole, ['students.lwtc', 'students.erase'], false);
    $this->viewer = User::factory()->create(['role_id' => $viewerRole->id]);
    app(RoleAbilities::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $structure->assignSection($this->six, $this->a);

    $mobile = 9804349060;
    $admit = function (string $first, string $last) use (&$mobile) {
        $mobile++;

        return app(StudentService::class)->admit([
            'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
            'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
            'first_name' => $first, 'last_name' => $last, 'dob' => '2016-06-11', 'gender' => 'M',
            'category_code' => 'GEN', 'nationality' => 'IN',
            'father_name' => 'Father '.$last, 'father_mobile' => (string) $mobile,
            'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
            'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
            'emergency_name' => 'Father '.$last, 'emergency_relationship' => 'FATHER', 'emergency_mobile' => (string) $mobile,
            'status' => 'ACTIVE',
        ], $this->admin->id);
    };

    $this->tushar = $admit('Tushar', 'Das');
    $this->kabir = $admit('Kabir', 'Rao');
    $this->meera = $admit('Meera', 'Sen');
});

it('marks one student LWTC from the row menu', function () {
    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->assertSee('askLwtc('.$this->tushar->id.')', false)
        ->call('askLwtc', $this->tushar->id)
        ->assertSet('markingLwtc', $this->tushar->id)
        ->assertSet('lwtc.marked_on', '2026-10-24')
        ->assertSee('Mark this student as LWTC?')
        ->assertSee('They will leave the Students list and the Active list, and go to Student fees → LWTC students')
        ->assertSee('Date marked')
        ->set('lwtc.note', 'Has not come since July.')
        ->call('markLwtc')
        ->assertHasNoErrors()
        ->assertSet('markingLwtc', null)
        ->assertDispatched('toast', message: '1 student marked LWTC. Find them on Student fees → LWTC students.', variant: 'success')
        ->assertDontSee('Mark this student as LWTC?');

    $tushar = $this->tushar->fresh();
    expect($tushar->status)->toBe('LWTC')
        ->and($this->kabir->fresh()->status)->toBe('ACTIVE');
});

it('marks the ticked students LWTC in one go', function () {
    Livewire::actingAs($this->clerk)->test(StudentList::class)
        // The clerk cannot erase, but still ticks rows for LWTC.
        ->assertSee('Select every student on this page')
        ->set('selected', [$this->tushar->id, $this->kabir->id])
        ->assertSee('2 students selected')
        ->assertSee('Mark selected as LWTC')
        ->assertDontSee('Erase selected forever')
        ->call('askLwtc')
        ->assertSet('markingLwtc', 'selected')
        ->assertSee('Mark 2 students as LWTC?')
        ->call('markLwtc')
        ->assertHasNoErrors()
        ->assertSet('selected', [])
        ->assertDispatched('toast', message: '2 students marked LWTC. Find them on Student fees → LWTC students.', variant: 'success');

    expect($this->tushar->fresh()->status)->toBe('LWTC')
        ->and($this->kabir->fresh()->status)->toBe('LWTC')
        ->and($this->meera->fresh()->status)->toBe('ACTIVE');
});

it('asks for a date that has come and a short note', function () {
    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->call('askLwtc', $this->tushar->id)
        ->set('lwtc.marked_on', '')
        ->call('markLwtc')
        ->assertHasErrors(['lwtc.marked_on' => 'required'])
        ->set('lwtc.marked_on', '2026-10-25')
        ->call('markLwtc')
        ->assertHasErrors(['lwtc.marked_on' => 'before_or_equal'])
        ->assertSee('The date cannot be after today.')
        ->set('lwtc.marked_on', '24/10/2026')
        ->call('markLwtc')
        ->assertHasErrors(['lwtc.marked_on'])
        ->set('lwtc.marked_on', '2026-10-20')
        ->set('lwtc.note', str_repeat('x', 501))
        ->call('markLwtc')
        ->assertHasErrors(['lwtc.note' => 'max']);

    expect($this->tushar->fresh()->status)->toBe('ACTIVE');
});

it('changes nothing when the box is cancelled', function () {
    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->call('askLwtc', $this->tushar->id)
        ->assertSee('Cancel')
        ->call('cancelLwtc')
        ->assertSet('markingLwtc', null)
        ->assertDontSee('Mark this student as LWTC?');

    expect($this->tushar->fresh()->status)->toBe('ACTIVE');
});

it('neither shows nor runs Mark as LWTC for somebody without students.lwtc', function () {
    Livewire::actingAs($this->viewer)->test(StudentList::class)
        ->assertSee('Tushar')
        ->assertDontSee('Mark as LWTC')
        ->assertDontSee('askLwtc(', false)
        ->assertDontSee('Select every student on this page')
        ->call('askLwtc', $this->tushar->id)
        ->assertSet('markingLwtc', null)
        // Even with the box forced open from the browser.
        ->set('markingLwtc', $this->tushar->id)
        ->set('lwtc.marked_on', '2026-10-24')
        ->call('markLwtc')
        ->assertDispatched('toast', variant: 'error');

    expect($this->tushar->fresh()->status)->toBe('ACTIVE');
});

it('takes marked students off the default and the Active views, and finds them under Status', function () {
    app(LwtcService::class)->mark([$this->tushar->id, $this->kabir->id], '2026-10-24', null, $this->admin->id);

    $lwtc = app(LookupCatalogue::class)->firstMappedTo('student_status', 'LWTC');
    expect($lwtc)->not->toBeNull();

    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->assertDontSeeHtml('data-lwtc>')
        // Default view is Active: only Meera.
        ->assertSet('status', 'ACTIVE')
        ->assertSee('Meera')
        ->assertDontSee('Tushar')
        ->assertDontSee('Kabir')
        ->assertSee('1 student')
        ->assertDontSee('not shown here')
        // All: still only Meera, and a line saying two are not shown.
        ->set('status', '')
        ->assertSee('Meera')
        ->assertDontSee('Tushar')
        ->assertSee('2 students marked LWTC (left without a TC) are not shown here.')
        // Clear goes back to Active.
        ->call('clearFilters')
        ->assertSet('status', 'ACTIVE')
        // Picking LWTC under Status shows them, with the LWTC word.
        ->set('status', $lwtc)
        ->assertSee('Tushar')
        ->assertSee('Kabir')
        ->assertDontSee('Meera')
        // Their own LWTC badge, on the row and in the side panel.
        ->assertSeeHtml('data-lwtc')
        ->call('view', $this->tushar->id)
        ->assertSeeHtml('data-lwtc')
        ->call('closeView')
        // Already LWTC: no Mark as LWTC in their row menus.
        ->assertDontSee('askLwtc('.$this->tushar->id.')', false)
        // And the "Show them" button picks it too.
        ->call('clearFilters')
        ->assertDontSee('Tushar')
        ->call('showLwtc')
        ->assertSet('status', $lwtc)
        ->assertSee('Tushar');
});

it('leaves out the ones already LWTC when ticked again', function () {
    app(LwtcService::class)->mark([$this->tushar->id], '2026-10-24', null, $this->admin->id);
    $lwtc = app(LookupCatalogue::class)->firstMappedTo('student_status', 'LWTC');

    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->set('status', $lwtc)
        ->set('selected', [$this->tushar->id])
        ->call('askLwtc')
        ->assertSee('Nobody to mark LWTC')
        ->assertSee('1 selected student is LWTC already, or left with a TC, and stays as it is.')
        ->call('markLwtc')
        ->assertDispatched('toast', variant: 'error');
});

it('ticks every matching student, on every page, for LWTC too', function () {
    Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->set('perPage', 1)
        ->call('selectAllMatching')
        ->assertCount('selected', 3);
});

it('makes an LWTC student active again from the row menu, after asking', function () {
    app(LwtcService::class)->mark([$this->tushar->id], '2026-10-24', null, $this->admin->id);

    $list = Livewire::actingAs($this->clerk)->test(StudentList::class)
        ->set('status', 'LWTC')
        ->assertSee('askReactivateLwtc('.$this->tushar->id.')', false)
        ->assertDontSee('askReactivateLwtc('.$this->kabir->id.')', false)
        ->call('askReactivateLwtc', $this->tushar->id)
        ->assertSet('reactivatingLwtc', $this->tushar->id)
        ->assertSee('Make Tushar Das active again?');

    // Cancel changes nothing.
    $list->call('cancelReactivateLwtc')->assertSet('reactivatingLwtc', null);
    expect($this->tushar->fresh()->status)->toBe('LWTC');

    $list->call('askReactivateLwtc', $this->tushar->id)
        ->call('reactivateLwtc')
        ->assertSet('reactivatingLwtc', null)
        ->assertDispatched('toast', message: 'Tushar Das is active again and is back on the Students list.', variant: 'success');

    expect($this->tushar->fresh()->status)->toBe('ACTIVE')
        ->and(LwtcStudent::query()->where('student_id', $this->tushar->id)->first()->isOpen())->toBeFalse();
});

it('neither shows nor runs Make active again for somebody without students.lwtc', function () {
    app(LwtcService::class)->mark([$this->tushar->id], '2026-10-24', null, $this->admin->id);

    Livewire::actingAs($this->viewer)->test(StudentList::class)
        ->set('status', 'LWTC')
        ->assertDontSee('askReactivateLwtc(', false)
        ->call('askReactivateLwtc', $this->tushar->id)
        ->assertSet('reactivatingLwtc', null);

    expect($this->tushar->fresh()->status)->toBe('LWTC');
});

it('links each student straight to their Collect fees from the row menu (owner 2026-11-18)', function () {
    $url = route('fees.collect', ['search' => $this->tushar->admission_no, 'student' => $this->tushar->id]);

    Livewire::test(StudentList::class)
        ->assertSeeHtml('dusk="collect-fees-'.$this->tushar->id.'"')
        ->assertSee($url, false)
        // In a new tab, so the student list stays where it was.
        ->assertSeeHtml('target="_blank"');

    // Only for someone who may collect fees.
    Livewire::actingAs($this->viewer)->test(StudentList::class)
        ->assertDontSeeHtml('dusk="collect-fees-'.$this->tushar->id.'"');
});
