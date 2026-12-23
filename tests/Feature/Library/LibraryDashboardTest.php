<?php

use App\Livewire\Dashboard;
use App\Models\Library\LibraryCopy;
use App\Models\UserAbility;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryDashboardService;
use App\Services\Library\LibraryMembershipService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The library on the dashboard (L-16): today's figures, the month, due back
| today, the top five, the librarian's full view of their own library and
| the admin's compact box per library. Clock: Thursday 8 October 2026.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-20 10:00'));
    $this->setUpLibrary();

    $this->asha = $this->libraryStaff('Asha');
    $this->librarian = $this->libraryUser('librarian', $this->asha);
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V', 'VI'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VII'], [], ['staff_allowed' => false]);

    $members = app(LibraryMembershipService::class);
    $this->circulation = app(LibraryCirculationService::class);

    $this->riya = $members->memberFor($this->primary, $this->libraryStudent('V', 'Riya'));
    $this->kabir = $members->memberFor($this->primary, $this->libraryStudent('VI', 'Kabir'));
    $this->meera = $members->memberFor($this->primary, $this->libraryStudent('VI', 'Meera'));
    $this->zoya = $members->memberFor($this->senior, $this->libraryStudent('VII', 'Zoya'));

    $this->pancha = $this->bookWithCopies($this->primary, 'Panchatantra', 3)->values();
    $this->malgudi = $this->bookWithCopies($this->primary, 'Malgudi Days', 2)->values();
    $this->bookWithCopies($this->primary, 'Gitanjali', 1);
    $this->wings = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();
    app(LibraryBookService::class)->setCopyStatus($this->pancha[2], LibraryCopy::STATUS_WITHDRAWN);

    // 20 Aug: Riya takes Panchatantra - 34 days late on 8 Oct (red).
    $this->circulation->issue($this->riya, [$this->pancha[0]]);
    $this->circulation->issue($this->zoya, [$this->wings]);

    // 1 Oct: Kabir takes Malgudi; Meera takes Panchatantra and returns it on 3 Oct.
    $this->travelTo(Carbon::parse('2026-10-01 11:00'));
    $this->circulation->issue($this->kabir, [$this->malgudi[0]]);
    $this->circulation->issue($this->meera, [$this->pancha[1]]);
    $this->travelTo(Carbon::parse('2026-10-03 11:00'));
    $this->circulation->return($this->pancha[1]);

    // 8 Oct: Meera takes Malgudi, due back today (a date chosen at the desk);
    // Kabir returns his.
    $this->travelTo(Carbon::parse('2026-10-08 09:00'));
    $this->circulation->issue($this->meera, [$this->malgudi[1]], Carbon::parse('2026-10-08'));
    $this->circulation->return($this->malgudi[0]);

    $this->travelTo(Carbon::parse('2026-10-08 12:00'));
    app(LibraryScope::class)->forget();
});

it('counts today, books out, late, books, copies and members', function () {
    $f = app(LibraryDashboardService::class)->figures($this->primary);

    expect($f)->toMatchArray([
        'issued_today' => 1,
        'returned_today' => 1,
        'out_now' => 2,
        'past_due' => 1,
        'late' => 1,
        'alert_days' => 30,
        'books' => 3,
        'copies' => 5,   // the withdrawn copy has left the shelves
        'students' => 3, // auto-membership: everyone enrolled in V and VI
    ])->and($f['staff'])->toBeGreaterThanOrEqual(1);

    $senior = app(LibraryDashboardService::class)->figures($this->senior);
    expect($senior['staff'])->toBe(0)->and($senior['students'])->toBe(1)->and($senior['late'])->toBe(1);
});

it('leaves a cancelled issue out of every figure', function () {
    $issue = $this->circulation->openIssueFor($this->malgudi[1]);
    $this->circulation->cancel($issue, 'Wrong book scanned');

    $f = app(LibraryDashboardService::class)->figures($this->primary);
    expect($f['issued_today'])->toBe(0)->and($f['out_now'])->toBe(1);
});

it('reads the month day by day, and the top books and classes of the session', function () {
    $service = app(LibraryDashboardService::class);
    $month = collect($service->month($this->primary))->keyBy('date');

    expect($month)->toHaveCount(8)
        ->and($month['2026-10-01'])->toMatchArray(['issued' => 2, 'returned' => 0])
        ->and($month['2026-10-03'])->toMatchArray(['issued' => 0, 'returned' => 1])
        ->and($month['2026-10-08'])->toMatchArray(['issued' => 1, 'returned' => 1]);

    expect($service->topBooks($this->primary))->toBe([
        ['title' => 'Panchatantra', 'author' => null, 'count' => 2],
        ['title' => 'Malgudi Days', 'author' => null, 'count' => 2],
    ])->and($service->topClasses($this->primary))->toBe([
        ['class' => 'Class VI', 'count' => 3],
        ['class' => 'Class V', 'count' => 1],
    ]);
});

it('gives the librarian their library in full, with the late figure linking to the list', function () {
    $this->actingAs($this->librarian);

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-section="dashboard.library"')
        ->assertSee('Primary Library')
        ->assertDontSee('Senior Library')
        ->assertSee('Very late (30+ days)')
        ->assertSeeHtml('href="'.e(route('library.overdue', ['band' => 'alert', 'library' => $this->primary->id])).'"')
        ->assertSee('Given and returned, October 2026')
        ->assertSee('To be returned today')
        ->assertSee('Most read books, this session')
        ->assertSee('Malgudi Days')
        ->assertSee('Classes that read most, this session')
        ->assertSeeHtml('data-library-buttons')
        ->assertSee('Give / take back books')
        ->assertSee('Add book');
});

it('gives an admin with two libraries a compact box for each', function () {
    $this->actingAs($this->libraryUser('principal'));

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-library-box')
        ->assertSee('Primary Library')
        ->assertSee('Senior Library')
        ->assertDontSee('Given and returned')
        ->assertSeeHtml('href="'.e(route('library.overdue', ['band' => 'alert', 'library' => $this->senior->id])).'"');
});

it('shows nothing of the library to somebody without a library page, or with the section off', function () {
    $this->actingAs($this->libraryUser('teacher', $this->libraryStaff('Neha')));
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.library"');

    UserAbility::create(['user_id' => $this->librarian->id, 'ability' => 'dashboard.library', 'granted' => false]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($this->librarian);
    Livewire::test(Dashboard::class)->assertDontSeeHtml('data-section="dashboard.library"');
});

it('says so to a librarian of no library', function () {
    $this->actingAs($this->libraryUser('librarian', $this->libraryStaff('Omi')));

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-section="dashboard.library"')
        ->assertSee('No library is set up for you yet.');
});

it('keeps the library section to a handful of queries', function () {
    $this->actingAs($this->librarian);
    Livewire::test(Dashboard::class); // warm the caches

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(LibraryScope::class)->forget();
    Livewire::test(Dashboard::class);
    $library = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'library_'))->count();
    DB::disableQueryLog();

    expect($library)->toBeLessThan(20);
});
