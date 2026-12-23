<?php

use App\Livewire\Communication\NoticeBoard;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\NoticeService;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/* Notice board -> Classes (several at once) and Filter students. */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    foreach (['A', 'B'] as $name) {
        $this->{$name} = Section::create(['school_id' => $this->school->id, 'name' => $name]);
    }
    foreach (['V' => 50, 'VI' => 60, 'VII' => 70] as $code => $sequence) {
        $this->{$code} = SchoolClass::create(['school_id' => $this->school->id, 'code' => $code, 'name' => 'Class '.$code, 'sequence' => $sequence]);
        $this->{$code}->sections()->attach([$this->A->id => ['school_id' => $this->school->id, 'is_active' => true], $this->B->id => ['school_id' => $this->school->id, 'is_active' => true]]);
    }

    $parentRole = Role::where('code', 'parent')->value('id');
    $this->parents = [];
    $child = function (string $first, string $class, string $section, array $more = []) use ($parentRole) {
        $family = Family::create(['school_id' => $this->school->id, 'code' => 'F-'.$first]);
        $student = Student::factory()->create(['school_id' => $this->school->id, 'family_id' => $family->id, 'first_name' => $first, 'last_name' => 'Das', 'category_code' => 'GEN', 'gender' => 'M', 'status' => 'ACTIVE', ...$more]);
        Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id, 'school_class_id' => $this->{$class}->id, 'section_id' => $this->{$section}->id, 'status' => 'ACTIVE']);
        $this->parents[$first] = User::factory()->create(['role_id' => $parentRole]);
        Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'P '.$first, 'user_id' => $this->parents[$first]->id]);

        return $student;
    };
    $this->amit = $child('Amit', 'V', 'A');
    $this->bina = $child('Bina', 'VI', 'A', ['gender' => 'F', 'is_rte' => true]);
    $this->chand = $child('Chand', 'VI', 'B', ['category_code' => 'SC']);
    $this->dev = $child('Dev', 'VII', 'A');

    $this->principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
    $this->actingAs($this->principal);

    $this->readers = function (Notice $notice): array {
        app(TeachingScope::class)->forget();
        app(ParentScope::class)->forget();

        return collect($this->parents)->filter(fn (User $u) => app(NoticeService::class)->forUser($u->fresh(), null)->contains('id', $notice->id))->keys()->all();
    };
});

it('sends one notice to several classes and sections, read and rung for exactly their parents', function () {
    Livewire::test(NoticeBoard::class)->call('compose')->set('form.title', 'Trip')->set('form.audience', 'CLASSES')
        ->assertSee('Tick all classes')
        ->call('saveAndPublish')->assertHasErrors('form.recipients')
        ->set('chosenClasses', [(string) $this->V->id, $this->VI->id.':'.$this->A->id])
        ->assertSee('Classes: 2 students (their parents)')
        ->call('saveAndPublish')->assertHasNoErrors()->assertSet('editingId', null);

    $notice = Notice::sole();

    expect($notice->audience)->toBe(Notice::CUSTOM)
        ->and($notice->audienceLabel(false))->toBe('Class V, Class VI (A)')
        ->and(($this->readers)($notice))->toBe(['Amit', 'Bina'])
        ->and(collect($this->parents)->map(fn (User $u) => $u->notifications()->count())->all())->toBe(['Amit' => 1, 'Bina' => 1, 'Chand' => 0, 'Dev' => 0]);

    // Follows the class: who leaves it stops reading, who joins starts.
    Enrollment::where('student_id', $this->amit->id)->update(['school_class_id' => $this->VII->id]);
    Enrollment::where('student_id', $this->dev->id)->update(['school_class_id' => $this->V->id]);
    expect(($this->readers)($notice))->toBe(['Bina', 'Dev']);

    // Opens again as Classes, and keeps its ticks.
    Livewire::test(NoticeBoard::class)->call('edit', $notice->id)->assertSet('form.audience', 'CLASSES')
        ->assertSet('chosenClasses', [(string) $this->V->id, $this->VI->id.':'.$this->A->id])
        ->set('form.audience', 'ALL')->call('save');
    expect($notice->recipients()->count())->toBe(0);
});

it('takes a whole class over its sections, ticks all, and refuses a class that is not there', function () {
    Livewire::test(NoticeBoard::class)->call('compose')->set('form.audience', 'CLASSES')
        ->set('chosenClasses', [$this->VI->id.':'.$this->A->id, (string) $this->VI->id])->assertSet('chosenClasses', [(string) $this->VI->id])
        ->call('tickAllClasses')->assertCount('chosenClasses', 3)->call('tickAllClasses')->assertSet('chosenClasses', [])
        // Ticks left behind on Classes are not sent from Chosen people.
        ->set('form.title', 'x')->set('chosenClasses', [(string) $this->V->id])->set('form.audience', Notice::CUSTOM)->call('save')->assertHasErrors('form.recipients')
        ->set('form.audience', 'CLASSES')->set('chosenClasses', ['99999999'])->call('save')->assertHasErrors('form.recipients');

    expect(Notice::count())->toBe(0);
});

it('finds students by several classes and sections and by RTE, adds them, and sends to their parents only', function () {
    Livewire::test(NoticeBoard::class)->call('compose')->set('form.title', 'For some')->set('form.audience', 'STUDENTS')
        ->assertSee('Tick every class')->assertDontSee('Gender')->assertDontSee('Category')
        ->set('studentRte', 'YES')->assertSee('Bina Das')->assertDontSee('Chand Das')
        ->set('studentRte', 'NO')->assertSee('Chand Das')->assertDontSee('Bina Das')->set('studentRte', '')
        // Two classes at once.
        ->set('filterClasses', [(string) $this->V->id, (string) $this->VI->id])
        ->assertSee('Amit Das')->assertSee('Bina Das')->assertSee('Chand Das')->assertDontSee('Dev Das')
        // Two sections, then one: B has nobody of V.
        ->set('filterSections', [(string) $this->A->id, (string) $this->B->id])->assertSee('Amit Das')->assertSee('Chand Das')
        ->set('filterSections', [(string) $this->B->id])->assertSee('Chand Das')->assertDontSee('Amit Das')->assertDontSee('Bina Das')
        ->call('addStudent', $this->chand->id)
        // Another class empties the sections.
        ->set('filterClasses', [(string) $this->VII->id])->assertSet('filterSections', [])->call('addAllStudents')
        ->assertSee('2 students (their parents)')
        ->set('studentLate', true)->assertSee('Nobody left to add here.')
        ->call('saveAndPublish')->assertHasNoErrors();

    expect(($this->readers)(Notice::sole()))->toBe(['Chand', 'Dev']);
});
