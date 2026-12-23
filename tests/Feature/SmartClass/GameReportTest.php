<?php

use App\Livewire\Reports\GameReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use App\Models\Student;
use App\Models\User;
use App\Services\SmartClass\GameReport as GameReportService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Reports -> Game report (docs/design/smart-class-games-plan.md 7 Q6, 8,
| 9.4): the students of a class (and section) on this session's roll, plays,
| best and last score, best stars, last played, "Not played"; a student's
| whole history in the drawer, newest first; a removed game "(removed)";
| Excel; games.report only.
|
| Class V: section A has Asha (roll 1) and Bina (roll 2); section B has
| Chan (roll 1). Class VI has Zoya. Asha played Fractions three times and
| the Story quiz (removed since) once; Bina never played; Chan once, no score.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 11:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $pivot = ['is_active' => true, 'school_id' => $this->school->id];
    $this->five->sections()->attach([$this->a->id => $pivot, $this->b->id => $pivot]);
    $this->six->sections()->attach([$this->a->id => $pivot]);

    $this->asha = grEnrol('Asha', $this->five, $this->a, '1');
    $this->bina = grEnrol('Bina', $this->five, $this->a, '2');
    $this->chan = grEnrol('Chan', $this->five, $this->b, '1');
    $this->zoya = grEnrol('Zoya', $this->six, $this->a, '1');

    $this->fractions = Game::factory()->create(['title' => 'Fractions']);
    $this->story = Game::factory()->create(['title' => 'Story quiz']);

    $play = fn (Game $g, Student $s, ?float $score, ?float $max, ?int $stars, string $at) => GamePlay::factory()->create([
        'game_id' => $g->id, 'student_id' => $s->id, 'user_id' => 1,
        'score' => $score, 'max_score' => $max, 'stars' => $stars, 'finished_at' => Carbon::parse($at),
    ]);
    $play($this->fractions, $this->asha, 6, 10, 2, '2026-11-01 09:00');
    $play($this->fractions, $this->asha, 9, 10, 4, '2026-11-10 09:30');
    $play($this->fractions, $this->asha, 7.5, 10, 3, '2026-11-15 14:05');
    $play($this->story, $this->asha, 15, 20, 5, '2026-11-12 10:00');
    $play($this->fractions, $this->chan, null, null, null, '2026-11-18 16:45');
    $play($this->fractions, $this->zoya, 10, 10, 5, '2026-11-18 16:45');

    $this->story->delete();
});

function grEnrol(string $first, SchoolClass $class, Section $section, string $roll): Student
{
    $student = Student::factory()->create(['school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test']);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section->id,
        'roll_no' => $roll, 'status' => 'ACTIVE',
    ]);

    return $student;
}

it('is only for games.report, on the screen and the action', function () {
    $this->actingAs($this->principal)->get(route('reports.games'))->assertOk()->assertSee('Game report');
    $this->actingAs($this->clerk)->get(route('reports.games'))->assertForbidden();
    $this->actingAs($this->clerk);
    Livewire::test(GameReport::class)->assertForbidden();
});

it('asks for a class first, then lists its students with plays, best and last score, stars and last played', function () {
    $this->actingAs($this->principal);

    Livewire::test(GameReport::class)
        ->assertSee('Pick a class to see its students')
        ->assertDontSee('Asha Test')
        ->set('class', $this->five->id)
        ->assertSeeHtmlInOrder(['Asha Test', 'Chan Test', 'Bina Test'])
        ->assertDontSee('Zoya Test')
        // Asha: 4 plays, best 9/10 (beats 15/20), last 7.5/10, stars 5, last played 15 Nov.
        ->assertSeeHtmlInOrder(['Asha Test', '>4</td>', '>9/10</td>', '>7.5/10</td>', '>5</td>', '>15 Nov 2026 02:05 PM</td>'])
        ->assertSee('Not played')
        ->assertSee('No score from this game')
        ->assertSee('2 students played');
});

it('narrows by section, game and dates; a new class empties the section', function () {
    $this->actingAs($this->principal);

    $page = Livewire::test(GameReport::class)
        ->set('class', $this->five->id)
        ->set('section', $this->a->id)
        ->assertSee('Asha Test')->assertDontSee('Chan Test');

    // Only Fractions: three plays, last 7.5/10, best stars 4.
    $page->set('game', $this->fractions->id)
        ->assertViewHas('stats', fn ($stats) => $stats[$this->asha->id]['plays'] === 3
            && $stats[$this->asha->id]['best'] === '9/10'
            && $stats[$this->asha->id]['stars'] === 4);

    // Up to 5 Nov: one play.
    $page->set('to', '2026-11-05')
        ->assertViewHas('stats', fn ($stats) => $stats[$this->asha->id]['plays'] === 1 && $stats[$this->asha->id]['last'] === '6/10');

    // From after the last play: Not played.
    $page->set('to', '2026-11-20')->set('from', '2026-11-16')
        ->assertViewHas('stats', fn ($stats) => $stats[$this->asha->id]['plays'] === 0)
        ->assertSee('Not played');

    $page->set('class', $this->six->id)->assertSet('section', null)->assertSee('Zoya Test');
});

it('opens a student’s whole history in the drawer, newest first, a removed game marked', function () {
    $this->actingAs($this->principal);

    Livewire::test(GameReport::class)
        ->set('class', $this->five->id)
        ->set('game', $this->fractions->id)
        ->call('open', $this->asha->id)
        ->assertSet('studentId', $this->asha->id)
        ->assertSee('Every play')
        // The whole history, not only the filtered game.
        ->assertSeeHtmlInOrder(['15 Nov 2026 02:05 PM', '12 Nov 2026 10:00 AM', '10 Nov 2026 09:30 AM', '01 Nov 2026 09:00 AM'])
        ->assertSee('Story quiz (removed)')
        ->assertSee('15/20')
        ->assertSee('Cancel')
        ->call('closeHistory')
        ->assertSet('studentId', null)
        ->assertDontSee('Every play of');
});

it('will not open a student outside the chosen class', function () {
    $this->actingAs($this->principal);

    Livewire::test(GameReport::class)
        ->set('class', $this->five->id)
        ->call('open', $this->zoya->id)
        ->assertSet('studentId', null);

    Livewire::withQueryParams(['class' => $this->five->id, 'student' => $this->zoya->id])
        ->test(GameReport::class)
        ->assertSet('studentId', null);
});

it('labels removed games in the Game filter', function () {
    expect(app(GameReportService::class)->gameOptions())->toBe([
        $this->fractions->id => 'Fractions',
        $this->story->id => 'Story quiz (removed)',
    ]);
});

it('downloads the students and every play as Excel', function () {
    $this->actingAs($this->principal);

    $students = app(GameReportService::class)->students($this->principal, $this->five->id, null);
    $file = tempnam(sys_get_temp_dir(), 'gr').'.xlsx';
    app(GameReportService::class)->writeWorkbook($file, $students, ['game_id' => null, 'from' => '2026-04-01', 'to' => '2026-11-20']);

    $rows = iterator_to_array(Sheet::rows($file, 'Students'), false);
    $plays = iterator_to_array(Sheet::rows($file, 'Every play'), false);
    @unlink($file);

    $flat = collect($rows)->map(fn ($r) => array_map(fn ($c) => is_scalar($c) ? (string) $c : '', array_values((array) $r)));
    $asha = $flat->first(fn ($r) => in_array('Asha Test', $r, true));
    $bina = $flat->first(fn ($r) => in_array('Bina Test', $r, true));

    expect($asha)->toContain('9/10')->toContain('7.5/10')
        ->and($bina)->toContain('Not played')
        ->and(count($plays))->toBeGreaterThanOrEqual(5);

    Livewire::test(GameReport::class)->set('class', $this->five->id)->call('export')->assertFileDownloaded();
});

it('writes a title or name that starts with = + - @ as plain text, never a formula', function () {
    $this->actingAs($this->principal);

    Game::query()->update(['title' => '=HYPERLINK("https://evil.example","Win")']);

    expect(GameReportService::plainRow(['=1+1', '+91', '-x', '@SUM(A1)', '	Tab', 'Asha', 5, null]))
        ->toBe(["'=1+1", "'+91", "'-x", "'@SUM(A1)", "'	Tab", 'Asha', 5, null]);

    $students = app(GameReportService::class)->students($this->principal, $this->five->id, null);
    $file = tempnam(sys_get_temp_dir(), 'gr').'.xlsx';
    app(GameReportService::class)->writeWorkbook($file, $students, ['game_id' => null, 'from' => '2026-04-01', 'to' => '2026-11-20']);

    $zip = new ZipArchive;
    $zip->open($file);
    $sheets = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $sheets .= (string) $zip->getFromIndex($i);
    }
    $zip->close();
    @unlink($file);

    expect($sheets)->not->toContain('<f>')
        ->and($sheets)->toContain('&#039;=HYPERLINK');
});

it('keeps a class teacher to the class-sections they teach', function () {
    $this->actingAs($this->principal);

    // The principal sees every class; here, as if class teacher of VI-A only.
    $six = $this->six->id;
    $a = $this->a->id;
    $teaching = Mockery::mock(TeachingScope::class, [app(ParentScope::class)])->makePartial();
    $teaching->shouldReceive('seesEverything')->andReturnFalse();
    $teaching->shouldReceive('isParent')->andReturnFalse();
    $teaching->shouldReceive('sections')->andReturn(collect([['class' => $six, 'section' => $a]]));
    $this->app->instance(TeachingScope::class, $teaching);
    $this->app->forgetInstance(ClassSectionOptions::class);
    $this->app->forgetInstance(GameReportService::class);

    Livewire::withQueryParams(['class' => $this->five->id])
        ->test(GameReport::class)
        ->assertSet('class', null)
        ->assertViewHas('classes', [$six => 'Class VI'])
        ->set('class', $six)
        ->assertSee('Zoya Test')
        ->assertDontSee('Asha Test');
});
