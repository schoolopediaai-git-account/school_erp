<?php

use App\Livewire\Exams\ExamList;
use App\Livewire\Exams\MarkDistribution;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Exams page: the tests a part takes its marks from (PT from PT-1 and PT-2)
| are listed inside that exam's card, and a test added there goes straight
| into the part. Which exam feeds which is the marks distribution's.
|
| Class IX and X. PT-1 (10) and PT-2 (80); "All" has PT (5) from both, best
| 1, then Annual Exam (80). Term is an exam of its own.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $exams = app(ExamService::class);
    $this->marks = $marks = app(MarkDistributionService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'IX', 'sequence' => 90]);
    $this->ten = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'X', 'name' => 'X', 'sequence' => 100]);
    $classes = [$this->nine->id, $this->ten->id];

    $test = function (string $name, string $outOf) use ($exams, $marks, $classes) {
        $exam = $exams->saveExam(['name' => $name, 'classes' => $classes]);
        $marks->save($exam, $classes, [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => $outOf]]);

        return $exam;
    };

    $this->pt1 = $test('PT-1', '10');
    $this->pt2 = $test('PT-2', '80');
    $this->term = $test('Term', '100');

    $this->all = $exams->saveExam(['name' => 'All', 'classes' => $classes]);
    $marks->save($this->all, $classes, [
        ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => [$this->pt1->id, $this->pt2->id], 'best_of' => '1'],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ]);

    $this->part = $marks->takenFrom(collect([$this->all]))[$this->all->id][0];
});

it('says which exams a part takes its marks from, across its classes', function () {
    expect($this->part)->toMatchArray([
        'title' => 'PT', 'marks' => 5, 'best_of' => 1,
        'classes' => [$this->nine->id, $this->ten->id],
        'from' => [$this->pt1->id, $this->pt2->id],
    ]);
});

it('lists the tests inside the part’s card, not as cards of their own', function () {
    $screen = Livewire::actingAs($this->admin)->test(ExamList::class)
        ->assertSee('PT is made from')
        ->assertSee('best 1 of 2, averaged')
        ->assertSee('out of 80');

    // PT-1 and PT-2 are inside All's card.
    expect($screen->viewData('exams')->pluck('name')->all())->toBe(['Term', 'All']);
});

it('adds a test to the part, named after the others and ticked into it', function () {
    Livewire::actingAs($this->admin)->test(ExamList::class)
        ->call('composeFor', $this->all->id, $this->part['key'])
        ->assertSet('form.name', 'PT-3')
        ->assertSet('form.classes', [(string) $this->nine->id, (string) $this->ten->id])
        ->assertSee('Add a test to PT of All')
        ->call('save')
        ->assertHasNoErrors();

    $pt3 = Exam::where('name', 'PT-3')->firstOrFail();

    expect($this->marks->takenFrom(collect([$this->all]))[$this->all->id][0]['from'])
        ->toBe([$this->pt1->id, $this->pt2->id, $pt3->id]);
});

it('says on the edit form which part a test feeds', function () {
    Livewire::actingAs($this->admin)->test(ExamList::class)
        ->call('edit', $this->pt2->id)
        ->assertSee('This test feeds PT of All.');

    Livewire::actingAs($this->admin)->test(ExamList::class)
        ->call('edit', $this->term->id)
        ->assertDontSee('This test feeds');
});

it('does not tick a test into a class that does not sit it', function () {
    $nineOnly = app(ExamService::class)->saveExam(['name' => 'PT-9', 'classes' => [$this->nine->id]]);

    expect($this->marks->addSource($this->all, $this->part['key'], $nineOnly))->toBe(1);

    $ten = $this->marks->components($this->all, $this->ten)->firstWhere('title', 'PT');
    expect($ten->carried_from)->not->toContain($nineOnly->id);
});

/*
| "Tests' marks are typed in this part" (typed_in_part, owner 2026-12-05):
| the tests are then not listed on their own for that class.
*/

function ptRows(array $from, bool $typedInPart): array
{
    return [
        ['title' => 'PT', 'source' => 'CARRIED', 'marks' => '5', 'from' => $from, 'best_of' => '1', 'typed_in_part' => $typedInPart],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ];
}

it('saves the switch on a part brought in from tests and reads it back', function () {
    expect($this->part['typed_in_part'])->toBeFalse();

    $this->marks->save($this->all, [$this->nine->id, $this->ten->id], ptRows([$this->pt1->id, $this->pt2->id], true));

    $pt = $this->marks->components($this->all, $this->nine)->firstWhere('title', 'PT');
    expect($pt->typed_in_part)->toBeTrue()
        ->and($pt->typesTestsHere())->toBeTrue()
        ->and($this->marks->takenFrom(collect([$this->all]))[$this->all->id][0]['typed_in_part'])->toBeTrue();

    // The screen opens the class with the box ticked, and saves it off again.
    Livewire::actingAs($this->admin)
        ->withQueryParams(['exam' => $this->all->id, 'class' => $this->nine->id])
        ->test(MarkDistribution::class)
        ->assertSet('rows.0.typed_in_part', true)
        ->assertSee('Tests’ marks are typed in this part')
        ->set('rows.0.typed_in_part', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($this->marks->components($this->all, $this->nine)->firstWhere('title', 'PT')->typed_in_part)->toBeFalse()
        // Only the class opened on the form changes.
        ->and($this->marks->components($this->all, $this->ten)->firstWhere('title', 'PT')->typed_in_part)->toBeTrue();
});

it('copies the switch to other classes', function () {
    $this->marks->save($this->all, [$this->nine->id], ptRows([$this->pt1->id, $this->pt2->id], true));
    $this->marks->copyTo($this->all, $this->nine, [$this->ten->id]);

    expect($this->marks->components($this->all, $this->ten)->firstWhere('title', 'PT')->typed_in_part)->toBeTrue();
});

it('clears the switch on any part not brought in from tests', function () {
    $this->marks->save($this->all, [$this->nine->id, $this->ten->id], [
        ['title' => 'PT', 'source' => 'INTERNAL', 'marks' => '5', 'typed_in_part' => true],
        ['title' => 'Annual Exam', 'source' => 'WRITTEN', 'marks' => '80', 'typed_in_part' => '1'],
    ]);

    $parts = $this->marks->components($this->all, $this->nine);
    expect($parts->pluck('typed_in_part')->all())->toBe([false, false]);

    // A part's type changed away from "from earlier tests" on the screen turns it off too.
    Lookup::query()->create([
        'school_id' => $this->school->id, 'type' => 'mark_part', 'code' => 'PT_ONE',
        'name' => 'Periodic Test I', 'maps_to' => 'CARRIED', 'is_active' => true,
    ]);
    app(LookupCatalogue::class)->forget();

    Livewire::actingAs($this->admin)
        ->test(MarkDistribution::class)
        ->set('rows.0.part', 'PT_ONE')
        ->assertSet('rows.0.source', 'CARRIED')
        ->set('rows.0.typed_in_part', true)
        ->set('rows.0.part', 'THEORY')
        ->assertSet('rows.0.typed_in_part', false);
});

it('stops listing a test on its own once every class types it in the part', function () {
    $exams = app(ExamService::class);
    expect($exams->listedExams()->pluck('name')->all())->toBe(['PT-1', 'PT-2', 'Term', 'All']);

    // IX only: X still marks PT-1 and PT-2 on their own.
    $this->marks->save($this->all, [$this->nine->id], ptRows([$this->pt1->id, $this->pt2->id], true));

    expect($exams->isTypedElsewhere($this->pt1, $this->nine->id))->toBeTrue()
        ->and($exams->isTypedElsewhere($this->pt1, $this->ten->id))->toBeFalse()
        ->and($exams->isTypedElsewhere($this->term, $this->nine->id))->toBeFalse()
        ->and($exams->listedExams()->pluck('name')->all())->toBe(['PT-1', 'PT-2', 'Term', 'All']);

    // X too: the tests are typed only in All's PT now.
    $this->marks->save($this->all, [$this->ten->id], ptRows([$this->pt1->id, $this->pt2->id], true));

    expect($exams->isTypedElsewhere($this->pt2, $this->ten->id))->toBeTrue()
        ->and($exams->listedExams()->pluck('name')->all())->toBe(['Term', 'All']);
});
