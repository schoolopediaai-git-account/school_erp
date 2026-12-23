<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Library\Reports;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryStockCheck;
use App\Models\Library\LibraryStockCheckScan;
use App\Models\Role;
use App\Services\FeeCollectionService;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibraryReportService;
use App\Services\Library\LibraryStockCheckService;
use App\Services\PermissionService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Library → Reports, wave 3: the Fines tab (L-21) - charged, paid, waived
| and owed between two dates, each fine or by student, Excel - and the
| Stock check tab (L-22): start, scan, progress, the not-found list (lent
| books left out), finishing with or without marking lost, kept across days.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->ashaLogin = $this->libraryUser('librarian', $this->asha);
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], [
        'fine_enabled' => true, 'fine_per_day' => '1.00', 'fine_max' => '50.00',
    ]);
    $this->riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']);
    $this->karan = $this->libraryStudent('V', 'Karan', ['admission_no' => 'ADM-102']);
    app(LibraryScope::class)->forget();
    $this->actingAs($this->ashaLogin);
});

function returnedLate($test, $person, int $daysLate, string $title): LibraryFine
{
    $books = app(LibraryBookService::class);
    $copy = $books->addCopies($books->save(null, ['library_id' => $test->library->id, 'title' => $title, 'price' => '100.00']), 1)->first();
    $member = app(LibraryMembershipService::class)->memberFor($test->library, $person);
    $issue = app(LibraryCirculationService::class)->issue($member, [$copy])->first();
    LibraryIssue::query()->whereKey($issue->id)->update(['due_on' => today()->subDays($daysLate)->toDateString()]);

    return app(LibraryCirculationService::class)->return($copy->fresh())->getRelation('fines')->first();
}

// ---------------------------------------------------------------- fines

it('adds the fines up - charged, paid, waived, outstanding - each fine and by student', function () {
    $a = returnedLate($this, $this->riya, 10, 'Godan');
    returnedLate($this, $this->riya, 5, 'Gitanjali');
    $c = returnedLate($this, $this->karan, 7, 'Kabir');
    returnedLate($this, $this->asha, 3, 'Premchand');

    app(LibraryFineService::class)->waive($a, 'First time');
    app(FeeCollectionService::class)->collect($this->karan, 7.0, ['mode_code' => 'CASH']);

    $reports = app(LibraryReportService::class);
    $filters = ['from' => today()->subDay()->toDateString(), 'to' => today()->toDateString()];

    expect($reports->finesSummary($this->library, $filters))->toMatchArray([
        'fines' => 4, 'charged' => 25.0, 'paid' => 7.0, 'waived' => 10.0, 'outstanding' => 8.0, 'borrowers' => 3,
    ]);

    $byBorrower = collect($reports->fineBorrowerRows($this->library, $filters))->keyBy('borrower');
    expect($byBorrower->count())->toBe(3)
        ->and($byBorrower->first()['outstanding'])->toBe(5.0); // the most owed first

    $screen = Livewire::test(Reports::class)
        ->call('showReport', 'fines')
        ->assertSee('Still to pay')
        ->assertSee('₹25')
        ->assertSee('Fine removed')
        ->assertSee('Cash at library')
        ->assertSee('Library fine');

    $screen->set('fineGroup', 'borrower')->assertSee('Fines by student')->assertSee('Karan');

    // Class filter leaves the staff fine out.
    $screen->set('fineGroup', 'each')->set('class', $this->classes['V']->id)->assertDontSee('Cash at library');

    $screen->call('export')->assertFileDownloaded('library-p-fines-'.now(LibraryReportService::TZ)->startOfMonth()->toDateString().'-to-'.now(LibraryReportService::TZ)->toDateString().'.xlsx');

    expect($c->fresh()->waived_at)->toBeNull();
});

it('says plainly when nothing was charged, and when the library charges no fines', function () {
    $this->library->update(['fine_enabled' => false]);

    Livewire::test(Reports::class)
        ->call('showReport', 'fines')
        ->assertSee('No fines in these dates')
        ->assertSee('Fines are turned off for this library');
});

it('lets Library setup rename the fee head from the Fines tab, and nobody else', function () {
    Livewire::test(Reports::class)
        ->call('showReport', 'fines')
        ->call('editHeadName')
        ->assertSet('headName', null)
        ->assertDispatched('toast', variant: 'error');

    $this->actingAs($this->admin);

    Livewire::test(Reports::class)
        ->call('showReport', 'fines')
        ->call('editHeadName')
        ->assertSet('headName', 'Library fine')
        ->set('headName', 'Library dues')
        ->call('saveHeadName')
        ->assertHasNoErrors()
        ->assertSee('Library dues');
});

// ---------------------------------------------------------- stock check

it('scans the shelves, counts what is found, leaves lent books out of the missing list, and carries on the next day', function () {
    $books = app(LibraryBookService::class);
    $copies = $books->addCopies($books->save(null, ['library_id' => $this->library->id, 'title' => 'Panchatantra', 'rack' => 'A1']), 4);
    $lent = $copies[3];
    app(LibraryCirculationService::class)->issue(app(LibraryMembershipService::class)->memberFor($this->library, $this->riya), [$lent]);
    $lost = $books->addCopies($books->save(null, ['library_id' => $this->library->id, 'title' => 'Godan']), 1)->first();
    $books->setCopyStatus($lost, LibraryCopy::STATUS_LOST);

    $stock = app(LibraryStockCheckService::class);
    $check = $stock->start($this->library);

    expect($stock->start($this->library)->id)->toBe($check->id)
        ->and($stock->scan($check, $copies[0]->accession_no)['result'])->toBe('found')
        ->and($stock->scan($check, $copies[0]->accession_no)['result'])->toBe('again')
        ->and($stock->scan($check, $lent->accession_no)['result'])->toBe('out')
        ->and($stock->scan($check, $lost->accession_no)['result'])->toBe('was_lost')
        ->and($stock->scan($check, 'NOPE-1')['result'])->toBe('unknown');

    expect($stock->progress($check))->toMatchArray(['expected' => 3, 'found' => 1, 'missing' => 2, 'out' => 1, 'scans' => 3]);

    // The next day, a fresh screen: the same check, the same scans.
    $screen = Livewire::test(Reports::class)->call('showReport', 'stock')
        ->assertSee('1 of 3 found')
        ->assertSee($copies[1]->accession_no)
        ->assertDontSee($lent->accession_no.' ·');

    $screen->call('scan', $copies[1]->accession_no)
        ->assertSee($copies[1]->accession_no.' is on the shelf')
        ->call('scan', 'XX-9')
        ->assertSee('There is no book with number “XX-9” in this school.')
        ->assertSee('2 of 3 found')
        ->call('export')
        ->assertFileDownloaded('library-p-stock-check-not-found.xlsx');

    $screen->call('askFinish', 'lost')
        ->assertSee('Mark the books not found as lost?')
        ->call('finishCheck')
        ->assertDispatched('toast', variant: 'success')
        ->assertSee('Start counting the books')
        ->assertSee('1 book not found on the shelf was marked lost.');

    expect($copies[2]->fresh()->status)->toBe(LibraryCopy::STATUS_LOST)
        ->and($copies[1]->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE)
        ->and($lent->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED)
        ->and($check->fresh()->marked_lost)->toBe(1)
        ->and(fn () => $stock->scan($check->fresh(), $copies[0]->accession_no))->toThrow(DomainRefusal::class);
});

it('finishes without marking anything when asked so', function () {
    $books = app(LibraryBookService::class);
    $copies = $books->addCopies($books->save(null, ['library_id' => $this->library->id, 'title' => 'Panchatantra']), 2);

    Livewire::test(Reports::class)->call('showReport', 'stock')
        ->call('startCheck')
        ->assertSee('0 of 2 found')
        ->call('askFinish', 'keep')
        ->call('finishCheck');

    expect($copies->map(fn ($c) => $c->fresh()->status)->unique()->all())->toBe([LibraryCopy::STATUS_AVAILABLE])
        ->and(LibraryStockCheck::query()->whereNull('finished_at')->count())->toBe(0);
});

it('does not count another library’s book, and keeps one check open per library', function () {
    $ravi = $this->libraryStaff('Ravi');
    $senior = $this->makeLibrary('Senior Library', 'S', ['VI'], [$ravi]);
    $books = app(LibraryBookService::class);
    $theirs = $books->addCopies($books->save(null, ['library_id' => $senior->id, 'title' => 'Wings of Fire']), 1)->first();

    $stock = app(LibraryStockCheckService::class);
    $check = $stock->start($this->library);

    expect($stock->scan($check, $theirs->accession_no)['result'])->toBe('other_library')
        ->and(LibraryStockCheckScan::query()->count())->toBe(0)
        ->and(fn () => LibraryStockCheck::create(['library_id' => $this->library->id, 'started_at' => now()]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('shows the stock check to a reader without Books edit, but will not let them scan', function () {
    $role = Role::query()->where('code', 'librarian')->first();
    app(PermissionService::class)->set($role, 'library.books:edit', false);
    app(RoleAbilities::class)->forget();

    Livewire::test(Reports::class)->call('showReport', 'stock')
        ->assertSee('Only the librarian can count the books. They need the Books → Edit permission.')
        ->assertDontSee('Start counting the books')
        ->call('startCheck')
        ->assertDispatched('toast', variant: 'error');

    expect(LibraryStockCheck::query()->count())->toBe(0);
});

it('keeps a large not-found list to pages', function () {
    $books = app(LibraryBookService::class);
    $books->addCopies($books->save(null, ['library_id' => $this->library->id, 'title' => 'Big book']), 120);

    app(LibraryStockCheckService::class)->start($this->library);

    Livewire::test(Reports::class)->call('showReport', 'stock')
        ->assertSee('0 of 120 found')
        ->assertViewHas('paged', fn ($paged) => $paged->count() === Reports::PER_PAGE && $paged->total() === 120);
});
