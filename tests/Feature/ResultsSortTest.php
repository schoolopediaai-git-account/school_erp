<?php

use App\Livewire\Exams\Results;
use App\Models\AcademicSession;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Results: Student, Total, %, Rank and Result sort a class's tabulation. Rank
| by default, as always - read, never recalculated.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $this->setup = ResultSetup::create([
        'school_id' => $this->school->id, 'academic_session_id' => $session->id,
        'name' => 'Term 1', 'report_title' => 'Term 1', 'generated_at' => '2026-09-20 10:00:00',
    ]);
    $this->setup->classes()->attach($this->six->id, ['school_id' => $this->school->id]);

    $result = fn (string $first, float $obtained, float $max, ?float $percent, ?int $rank, string $status) => Result::create([
        'school_id' => $this->school->id, 'result_setup_id' => $this->setup->id,
        'student_id' => Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Kumar'])->id,
        'school_class_id' => $this->six->id, 'section_id' => $a->id,
        'obtained' => $obtained, 'max' => $max, 'percent' => $percent, 'rank' => $rank,
        'status' => $status, 'subjects' => [],
    ]);

    // Made in an order none of the sorts share. As text, a total of "95"
    // would come after "450".
    $result('Chetan', 300, 500, 60, 3, Result::COMPARTMENT);
    $result('Dev', 20, 500, null, null, Result::INCOMPLETE);
    $result('Arya', 450, 500, 90, 2, Result::PASS);
    $result('Bina', 95, 100, 95, 1, Result::PASS);
});

function resultsScreen()
{
    return Livewire::actingAs(test()->admin)
        ->withQueryParams(['result' => test()->setup->id, 'class' => test()->six->id])
        ->test(Results::class);
}

it('sorts by rank by default, the unranked last', function () {
    resultsScreen()
        ->assertSet('sort', 'rank')
        ->assertSeeInOrder(['Bina Kumar', 'Arya Kumar', 'Chetan Kumar', 'Dev Kumar']);
});

it('turns the direction round on a second click, the unranked still last', function () {
    resultsScreen()
        ->call('sortOn', 'rank')
        ->assertSet('dir', 'desc')
        ->assertSeeInOrder(['Chetan Kumar', 'Arya Kumar', 'Bina Kumar', 'Dev Kumar']);
});

it('sorts the total and the percentage as numbers, and the result in its order', function () {
    resultsScreen()
        ->call('sortOn', 'total')
        ->assertSeeInOrder(['Dev Kumar', 'Bina Kumar', 'Chetan Kumar', 'Arya Kumar'])
        ->call('sortOn', 'percent')
        ->call('sortOn', 'percent')
        ->assertSeeInOrder(['Bina Kumar', 'Arya Kumar', 'Chetan Kumar', 'Dev Kumar'])
        ->call('sortOn', 'result')
        ->assertSeeInOrder(['Arya Kumar', 'Bina Kumar', 'Chetan Kumar', 'Dev Kumar'])
        ->call('sortOn', 'name')
        ->assertSeeInOrder(['Arya Kumar', 'Bina Kumar', 'Chetan Kumar', 'Dev Kumar']);

    // Sorting reads the ranks; it never writes them.
    expect(Result::query()->orderBy('rank')->pluck('rank')->all())->toBe([null, 1, 2, 3]);
});

it('ignores a column it does not sort by', function () {
    resultsScreen()
        ->call('sortOn', 'remark')
        ->assertSet('sort', 'rank')
        ->assertSet('dir', 'asc');
});

it('marks RTE students with a badge beside the name in the results list', function () {
    Student::query()->where('first_name', 'Arya')->update(['is_rte' => true]);

    $html = preg_replace('/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '', resultsScreen()->html()); // without Livewire's @if markers

    expect($html)->toMatch('/Arya Kumar\s*<span data-rte/')
        ->and($html)->not->toMatch('/Bina Kumar\s*<span data-rte/')
        ->and(substr_count($html, 'data-rte'))->toBe(1);
});
