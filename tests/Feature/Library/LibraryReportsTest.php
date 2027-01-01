<?php

use App\Livewire\Library\Reports;
use App\Models\AcademicSession;
use App\Models\Library\LibraryCopy;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryReportService;
use App\Support\Access\LibraryScope;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Library → Reports (L-17): the book list, the register, a borrower's and a
| book's history, lost and damaged - on screen and in Excel, always the
| library the switcher chose, never another one's rows.
|
| Riya (V) borrowed Panchatantra on 1 October, due the 16th, and returned it
| on the 20th (4 days late). Kabir (V) took Malgudi Days on 5 October and
| lost it on the 7th. Riya took a second copy of Panchatantra on the 8th,
| still out. Senior has its own book, lent to Aman (VI).
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-01 05:00'));
    $this->setUpLibrary();

    $this->circulation = app(LibraryCirculationService::class);
    $members = app(LibraryMembershipService::class);

    $this->librarianStaff = $this->libraryStaff('Bhavna');
    $this->librarian = $this->libraryUser('librarian', $this->librarianStaff);
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->librarianStaff]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII']);

    $this->riya = $members->memberFor($this->primary, $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']));
    $this->kabir = $members->memberFor($this->primary, $this->libraryStudent('V', 'Kabir', ['admission_no' => 'ADM-102']));
    $this->aman = $members->memberFor($this->senior, $this->libraryStudent('VI', 'Aman', ['admission_no' => 'ADM-201']));

    $this->panch = $this->bookWithCopies($this->primary, 'Panchatantra', 2, ['author' => 'Vishnu Sharma', 'rack' => 'A-1', 'price' => '120.00'])->values();
    $this->malgudi = $this->bookWithCopies($this->primary, 'Malgudi Days', 1, ['author' => 'R. K. Narayan', 'price' => '250.50'])->first();
    $this->wings = $this->bookWithCopies($this->senior, 'Wings of Fire', 1, ['price' => '300.00'])->first();

    $this->circulation->issue($this->riya, [$this->panch[0]]);
    $this->circulation->issue($this->aman, [$this->wings]);

    $this->travelTo(Carbon::parse('2026-10-05 05:00'));
    $this->circulation->issue($this->kabir, [$this->malgudi]);

    $this->travelTo(Carbon::parse('2026-10-07 05:00'));
    $this->circulation->return($this->malgudi, 'lost');

    $this->travelTo(Carbon::parse('2026-10-08 05:00'));
    $this->circulation->issue($this->riya, [$this->panch[1]]);

    $this->travelTo(Carbon::parse('2026-10-20 05:00'));
    $this->circulation->return($this->panch[0]);

    $this->travelTo(Carbon::parse('2026-10-25 05:00'));
    app(LibraryScope::class)->forget();
    $this->actingAs($this->librarian);
});

it('lists the books with their copies in each state, and the totals over the whole list', function () {
    Livewire::test(Reports::class)
        ->assertSet('report', 'books')
        ->assertSee('Panchatantra')
        ->assertSee('Malgudi Days')
        ->assertDontSee('Wings of Fire')
        ->assertSee('1 on the shelf')
        ->assertSee('1 given out')
        ->assertSee('1 lost')
        ->assertSee('P-0001, P-0002')
        ->assertViewHas('summary', fn ($s) => $s === ['books' => 2, 'copies' => 3, 'available' => 1, 'issued' => 1, 'lost_damaged' => 1])
        ->set('status', 'lost')
        ->assertSee('Malgudi Days')
        ->assertDontSee('Panchatantra')
        ->set('status', '')
        ->set('search', 'narayan')
        ->assertSee('Malgudi Days')
        ->assertDontSee('Panchatantra');
});

it('keeps the register to the dates, and reads late and lost right', function () {
    $rows = fn ($component) => $component->viewData('issueRows')->values();

    $c = Livewire::test(Reports::class)
        ->call('showReport', 'register')
        ->set('from', '2026-10-01')
        ->set('to', '2026-10-31');

    $all = $rows($c);
    expect($all)->toHaveCount(3)
        ->and($all->pluck('title')->all())->toBe(['Panchatantra', 'Malgudi Days', 'Panchatantra'])
        ->and($all[0]['state'])->toBe('late')
        ->and($all[0]['days_late'])->toBe(2)   // due 23 Oct, today 25 Oct
        ->and($all[1]['state'])->toBe('lost')
        ->and($all[2]['state'])->toBe('returned_late')
        ->and($all[2]['days_late'])->toBe(4)
        ->and($all[2]['class'])->toBe('V / A')
        ->and($c->viewData('summary'))->toBe(['issued' => 3, 'returned' => 2, 'out' => 1, 'late' => 1]);

    // Returned on the 20th, lent on the 1st: a range holding only the return still lists it.
    $c->set('from', '2026-10-19')->set('to', '2026-10-21');
    expect($rows($c)->pluck('state')->all())->toBe(['returned_late']);

    // The borrower filter, by admission number.
    $c->set('from', '2026-10-01')->set('to', '2026-10-31')->set('borrower', 'ADM-102');
    expect($rows($c)->pluck('borrower')->unique()->all())->toHaveCount(1)
        ->and($rows($c)->first()['title'])->toBe('Malgudi Days');
});

it('filters the register by class and then section, and drops a section the class does not run', function () {
    $this->classes['V']->sections()->syncWithoutDetaching([$this->sectionA->id => ['school_id' => $this->school->id, 'is_active' => true]]);

    $c = Livewire::test(Reports::class)
        ->call('showReport', 'register')
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->set('class', $this->classes['V']->id)
        ->set('section', $this->sectionA->id);

    expect($c->viewData('issueRows'))->toHaveCount(3);

    // VI is not Primary's class: nothing, and the dropdown does not even offer it.
    expect($c->viewData('classes'))->toHaveKey($this->classes['V']->id)
        ->not->toHaveKey($this->classes['VI']->id);

    $c->set('section', 999999)->set('class', $this->classes['VI']->id)->assertSet('section', null);
    expect($c->viewData('issueRows'))->toHaveCount(0);
});

it('finds a student and shows everything they borrowed', function () {
    Livewire::test(Reports::class)
        ->call('showReport', 'borrower')
        ->set('memberSearch', 'Riy')
        ->assertSee('Riya')
        ->assertDontSee('Kabir')
        ->call('pickMember', $this->riya->id)
        ->assertSet('member', $this->riya->id)
        ->assertSee('2 books taken')
        ->assertSee('1 not back yet')
        ->assertViewHas('issueRows', fn ($rows) => $rows->count() === 2);
});

it('never shows a member of another library, even from the address', function () {
    Livewire::withQueryParams(['report' => 'borrower', 'member' => $this->aman->id])
        ->test(Reports::class)
        ->assertSet('member', null)
        ->assertDontSee('Aman');

    Livewire::test(Reports::class)
        ->call('showReport', 'borrower')
        ->set('memberSearch', 'Aman')
        ->assertSee('Nobody with that name');
});

it('shows who had a book, copy by copy, and finds it by its book number', function () {
    $c = Livewire::test(Reports::class)
        ->call('showReport', 'book')
        ->set('bookSearch', 'P-0002')
        ->assertSee('Panchatantra')
        ->call('pickBook', $this->panch[0]->library_book_id)
        ->assertSee('given out 2 times');

    expect($c->viewData('issueRows'))->toHaveCount(2);

    $c->set('copy', $this->panch[1]->id);
    expect($c->viewData('issueRows'))->toHaveCount(1)
        ->and($c->viewData('issueRows')->first()['book_no'])->toBe('P-0002');

    // Senior's book is not Primary's to show.
    Livewire::withQueryParams(['report' => 'book', 'book' => $this->wings->library_book_id])
        ->test(Reports::class)
        ->assertSet('book', null)
        ->assertDontSee('Wings of Fire');
});

it('lists lost and damaged copies with the price total, and who had them last', function () {
    app(LibraryBookService::class)->setCopyStatus($this->panch[0]->fresh(), LibraryCopy::STATUS_DAMAGED);

    Livewire::test(Reports::class)
        ->call('showReport', 'lost')
        ->assertSee('Malgudi Days')
        ->assertSee('Kabir')
        ->assertSee('Lost')
        ->assertSee('Damaged')
        ->assertViewHas('summary', fn ($s) => $s['copies'] === 2 && $s['lost'] === 1 && $s['damaged'] === 1 && $s['value'] === '370.50')
        ->set('kind', 'lost')
        ->assertViewHas('summary', fn ($s) => $s['copies'] === 1 && $s['value'] === '250.50')
        ->assertDontSee('P-0001');
});

it('writes the same rows to Excel, with a total line', function () {
    $service = app(LibraryReportService::class);
    $file = tempnam(sys_get_temp_dir(), 'lib').'.xlsx';

    [$sheet, $headings, $rows] = $service->workbook('lost', $this->primary, []);
    Sheet::write($file, $sheet, $headings, $rows);
    $read = iterator_to_array(Sheet::rows($file));
    @unlink($file);

    expect($read[0][0])->toBe('Book number')
        ->and($read[1][0])->toBe('P-0003')
        ->and($read[1][1])->toBe('Malgudi Days')
        ->and((float) $read[1][4])->toBe(250.5)
        ->and($read[3][0])->toBe('Total')
        ->and((float) $read[3][4])->toBe(250.5);

    [, $headings, $rows] = $service->workbook('register', $this->primary, ['from' => '2026-10-01', 'to' => '2026-10-31']);
    $lines = iterator_to_array($rows, false);
    expect($headings[0])->toBe('Given on')
        ->and($lines)->toHaveCount(3)
        ->and($lines[2])->toBe(['01/10/2026', 'P-0001', 'Panchatantra', $this->riya->name(), 'ADM-101', 'V / A', '16/10/2026', '20/10/2026', 4, 'Returned late', null]);
});

it('downloads the workbook from the screen', function () {
    Livewire::test(Reports::class)
        ->call('showReport', 'books')
        ->call('export')
        ->assertFileDownloaded('library-p-books.xlsx');
});

it('renders every row to print, then goes back to pages', function () {
    Livewire::test(Reports::class)
        ->call('preparePrint')
        ->assertSet('printing', true)
        ->assertViewHas('paged', fn ($p) => $p->perPage() === Reports::PRINT_LIMIT)
        ->call('donePrinting')
        ->assertViewHas('paged', fn ($p) => $p->perPage() === Reports::PER_PAGE);
});

it('follows the switcher for somebody who runs both libraries', function () {
    $this->actingAs($this->admin);
    app(LibraryScope::class)->forget();
    app(LibraryScope::class)->choose($this->senior);

    Livewire::test(Reports::class)
        ->assertSee('Wings of Fire')
        ->assertDontSee('Panchatantra');
});

it('is closed to a login without library reports', function () {
    $this->actingAs($this->libraryUser('teacher', $this->libraryStaff('Tara')));

    $this->get(route('library.reports'))->assertForbidden();
});

it('tells a librarian with no library what to do', function () {
    $this->actingAs($this->libraryUser('librarian', $this->libraryStaff('Nobody')));

    Livewire::test(Reports::class)->assertSee('There is no library for you yet');
});

it('opens at 200 for the librarian, every report', function () {
    foreach (LibraryReportService::REPORTS as $report) {
        $this->get(route('library.reports', ['report' => $report]))->assertOk();
    }
});

it('opens on dates inside the session picked in the top bar', function () {
    $pick = function (string $name, string $starts, string $ends) {
        $session = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => $name,
            'starts_on' => $starts, 'ends_on' => $ends, 'is_current' => false,
        ]);
        $this->librarian->forceFill(['academic_session_id' => $session->id])->save();
        app(SchoolContext::class)->forget();
    };

    // Last year: its final month.
    $pick('2025-26', '2025-04-01', '2026-03-31');
    Livewire::test(Reports::class)->assertSet('from', '2026-03-01')->assertSet('to', '2026-03-31');

    // A session that began this month: its first day, not the 1st.
    $pick('Short term', '2026-10-10', '2027-03-31');
    Livewire::test(Reports::class)->assertSet('from', '2026-10-10')->assertSet('to', '2026-10-25');
});
