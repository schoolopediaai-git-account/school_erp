<?php

use App\Livewire\Communication\NoticeBoard;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\NoticeService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
| The notice form's "Chosen people": roles, single members of staff and
| single students (whose parents read it), in any mix - picked on the board
| screen and handed to NoticeService as `recipients`.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $principalRole = Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal']);

    $this->principal = User::factory()->create(['email' => 'head@test', 'role_id' => $principalRole->id]);
    Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $this->principal->id,
        'status' => 'ACTIVE', 'is_teaching' => true, 'role_id' => $principalRole->id,
        'first_name' => 'Meera', 'last_name' => 'Iyer',
    ]);

    $teacherUser = User::factory()->create(['email' => 'teacher@test', 'role_id' => $this->teacherRole->id]);
    $this->asha = Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $teacherUser->id,
        'status' => 'ACTIVE', 'is_teaching' => true, 'role_id' => $this->teacherRole->id,
        'first_name' => 'Asha', 'last_name' => 'Rao',
    ]);

    // Class V, sections A (three students) and B (one).
    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);

    $enrol = function (string $first, string $last, Section $section): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => $last,
            'category_code' => 'GEN', 'status' => 'ACTIVE',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->tushar = $enrol('Tushar', 'Das', $this->a);
    $this->yashvi = $enrol('Yashvi', 'Lalwani', $this->a);
    $this->kabir = $enrol('Kabir', 'Mehta', $this->a);
    $this->zoya = $enrol('Zoya', 'Khan', $this->b);
});

/** The board with a new notice open, addressed to chosen people. */
function chooser()
{
    return Livewire::actingAs(test()->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->set('form.title', 'Parent-teacher meeting on Saturday')
        ->set('form.publish_on', '2026-09-09')
        ->set('form.audience', Notice::CUSTOM);
}

it('shows the pickers only once Chosen people is picked', function () {
    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('compose')
        ->assertSee('Who is it for')
        ->assertSee('Chosen people')
        ->assertDontSee('Will reach')
        ->set('form.audience', Notice::CUSTOM)
        ->assertSee('Will reach')
        ->assertSee('Roles')
        ->assertSee('Teacher')
        ->assertSee('Search Staff')
        ->assertSee('Search Students');
});

it('adds a member of staff found by the search as a chip, and offers them no more', function () {
    chooser()
        ->set('staffSearch', 'as')
        ->assertSee('Asha Rao')
        ->call('addStaff', $this->asha->id)
        ->assertSet('chosenStaff.0.id', $this->asha->id)
        ->assertSee('Remove Asha Rao')
        ->assertSee('1 staff')
        ->assertDontSee('Add Asha Rao');
});

it('adds nobody for an id the search did not find', function () {
    chooser()
        ->set('staffSearch', 'zz')
        ->call('addStaff', $this->asha->id)
        ->assertSet('chosenStaff', []);
});

it('adds a student found by name, then removes them', function () {
    chooser()
        ->set('studentSearch', 'tush')
        ->assertSee('Tushar Das')
        ->assertDontSee('Zoya Khan')
        ->call('addStudent', $this->tushar->id)
        ->assertSet('chosenStudents.0.id', $this->tushar->id)
        ->assertSee('1 student (their parents)')
        ->call('removeStudent', $this->tushar->id)
        ->assertSet('chosenStudents', []);
});

it('lists a section on its own and adds all of it in one press', function () {
    $screen = chooser()
        ->set('studentClass', $this->five->id)
        ->set('studentSection', $this->a->id)
        ->assertSee('Add all 3')
        ->assertDontSee('Zoya Khan')
        ->call('addAllStudents');

    expect(collect($screen->get('chosenStudents'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->tushar->id, $this->yashvi->id, $this->kabir->id])->sort()->values()->all());

    $screen->assertSee('3 students (their parents)')
        ->assertSee('Nobody left to add here.');
});

it('adds a whole class past the service’s page of 50', function () {
    foreach (range(1, 55) as $n) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => 'Kid'.$n, 'last_name' => 'B', 'category_code' => 'GEN', 'status' => 'ACTIVE',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'section_id' => $this->b->id, 'status' => 'ACTIVE',
        ]);
    }

    $screen = chooser()
        ->set('studentClass', $this->five->id)
        ->assertSee('Add all 50+')
        ->call('addAllStudents');

    // 4 from the set-up and 55 more; nobody twice.
    $ids = collect($screen->get('chosenStudents'))->pluck('id');
    expect($ids)->toHaveCount(59)
        ->and($ids->unique())->toHaveCount(59);
});

it('forgets the section when the class changes', function () {
    chooser()
        ->set('studentClass', $this->five->id)
        ->set('studentSection', $this->a->id)
        ->set('studentClass', null)
        ->assertSet('studentSection', null);
});

it('saves the chosen roles, staff and students, and the board names them', function () {
    chooser()
        ->set('chosenRoles', [(string) $this->teacherRole->id])
        ->set('staffSearch', 'asha')
        ->call('addStaff', $this->asha->id)
        ->set('studentSearch', 'tushar')
        ->call('addStudent', $this->tushar->id)
        ->set('studentSearch', 'zoya')
        ->call('addStudent', $this->zoya->id)
        ->assertSee('1 role · 1 staff · 2 students (their parents)')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null);

    $notice = Notice::where('title', 'Parent-teacher meeting on Saturday')->firstOrFail();
    $chosen = app(NoticeService::class)->recipientsOf($notice);

    expect($notice->audience)->toBe(Notice::CUSTOM)
        ->and(array_column($chosen['roles'], 'id'))->toBe([$this->teacherRole->id])
        ->and(array_column($chosen['staff'], 'id'))->toBe([$this->asha->id])
        ->and(collect($chosen['students'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->tushar->id, $this->zoya->id])->sort()->values()->all());

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->assertSee($notice->fresh()->audienceLabel());
});

it('refuses chosen people with nobody chosen, and says so under the pickers', function () {
    chooser()
        ->call('saveAndPublish')
        ->assertHasErrors('form.recipients')
        ->assertDispatched('toast', variant: 'error');

    expect(Notice::count())->toBe(0);
});

it('fills the pickers when a chosen-people notice is opened again', function () {
    $notice = app(NoticeService::class)->save([
        'title' => 'Bring the permission slip',
        'audience' => Notice::CUSTOM,
        'publish_on' => '2026-09-09',
        'recipients' => ['roles' => [$this->teacherRole->id], 'staff' => [$this->asha->id], 'students' => [$this->kabir->id]],
    ], null, $this->principal->id);

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('edit', $notice->id)
        ->assertSet('form.audience', Notice::CUSTOM)
        ->assertSet('chosenRoles', [(string) $this->teacherRole->id])
        ->assertSet('chosenStaff.0.id', $this->asha->id)
        ->assertSet('chosenStudents.0.id', $this->kabir->id)
        ->assertSee('Remove Kabir Mehta')
        ->assertSee('1 role · 1 staff · 1 student (their parents)');
});

it('drops the chosen people when the notice is switched back to All staff', function () {
    $notice = app(NoticeService::class)->save([
        'title' => 'Bring the permission slip',
        'audience' => Notice::CUSTOM,
        'publish_on' => '2026-09-09',
        'recipients' => ['roles' => [], 'staff' => [$this->asha->id], 'students' => [$this->kabir->id]],
    ], null, $this->principal->id);

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('edit', $notice->id)
        ->set('form.audience', 'ALL')
        ->call('save')
        ->assertHasNoErrors();

    $notice->refresh();

    expect($notice->audience)->toBe('ALL')
        ->and($notice->recipients()->count())->toBe(0)
        ->and($notice->audienceLabel())->toBe('All staff');
});

it('keeps the chosen people on screen while the audience is switched about', function () {
    chooser()
        ->set('studentSearch', 'tushar')
        ->call('addStudent', $this->tushar->id)
        ->set('form.audience', 'ALL')
        ->set('form.audience', Notice::CUSTOM)
        ->assertSet('chosenStudents.0.id', $this->tushar->id);
});

it('does not let the browser write the chosen lists directly', function () {
    chooser()->set('chosenStaff', [['id' => 999, 'name' => 'Nobody', 'label' => '']]);
})->throws(CannotUpdateLockedPropertyException::class);

// ------------------------------------------------------------- sent to

it('lists who a chosen-people notice went to: staff with designation, students with class, section and admission number', function () {
    $service = app(NoticeService::class);
    $notice = $service->save(['title' => 'Bring a raincoat', 'audience' => Notice::CUSTOM, 'publish_on' => '2026-09-09', 'recipients' => [
        'staff' => [$this->asha->id],
        'students' => [$this->zoya->id],
        'classes' => [$this->five->id.':'.$this->a->id],
    ]]);

    $sent = $service->sentTo($notice);

    expect(collect($sent['staff'])->pluck('name')->all())->toBe(['Asha Rao'])
        ->and(collect($sent['students'])->pluck('name')->all())->toBe(['Kabir Mehta', 'Tushar Das', 'Yashvi Lalwani', 'Zoya Khan'])
        ->and($sent['students'][3])->toMatchArray([
            'class' => 'Class V', 'section' => 'B', 'admission_no' => $this->zoya->admission_no,
        ]);

    Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('showSentTo', $notice->id)
        ->assertSee('Sent to')
        ->assertSee('Asha Rao')
        ->assertSee('Zoya Khan')
        ->assertSee($this->zoya->admission_no)
        ->assertSee('Admission no.')
        ->call('closeSentTo')
        ->assertSet('sentToId', null)
        ->assertDontSee('Admission no.');
});

it('lists the staff now in the group for a group notice', function () {
    $service = app(NoticeService::class);
    $notice = $service->save(['title' => 'Staff meeting', 'audience' => 'TEACHING', 'publish_on' => '2026-09-09']);

    $sent = $service->sentTo($notice);

    expect(collect($sent['staff'])->pluck('name')->all())->toBe(['Asha Rao', 'Meera Iyer'])
        ->and($sent['students'])->toBe([]);
});

it('pages the Sent to list with Rows a page, as every list does', function () {
    foreach (range(1, 48) as $n) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => 'Pupil', 'last_name' => str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'category_code' => 'GEN', 'status' => 'ACTIVE',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
        ]);
    }

    $notice = app(NoticeService::class)->save(['title' => 'Picnic', 'audience' => Notice::CUSTOM, 'publish_on' => '2026-09-09',
        'recipients' => ['classes' => [(string) $this->five->id]]]);

    $page = Livewire::actingAs($this->principal)->test(NoticeBoard::class)
        ->call('showSentTo', $notice->id)
        ->assertSee('Students (52)')
        ->assertSee('Rows a page');

    expect($page->viewData('sentStudents')->count())->toBe(10);

    $page->set('sentPerPage', 50);
    expect($page->viewData('sentStudents')->count())->toBe(50);

    $page->call('nextPage', 'studentsPage');
    expect($page->viewData('sentStudents')->count())->toBe(2)
        ->and($page->viewData('sentStudents')->firstItem())->toBe(51);

    // Another notice opens on its first page.
    $page->call('showSentTo', $notice->id);
    expect($page->viewData('sentStudents')->currentPage())->toBe(1);
});
