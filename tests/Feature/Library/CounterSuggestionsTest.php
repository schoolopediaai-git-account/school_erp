<?php

use App\Livewire\Library\Counter;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Support\Access\LibraryScope;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The Counter's book box drops down matches while the librarian types: book
| numbers that start with what was typed, then titles and authors. A pick
| puts a copy in the list and empties the box; a scanner's Enter is untouched.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->actingAs($this->libraryUser('librarian', $this->asha));
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $this->riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']);
    $this->other = $this->makeLibrary('Senior Library', 'S', [], []);
    app(LibraryScope::class)->forget();
});

it('drops down titles, authors and book numbers once two letters are typed', function () {
    $panch = $this->bookWithCopies($this->library, 'Panchatantra', 2, ['author' => 'Vishnu Sharma']);
    $this->bookWithCopies($this->library, 'Malgudi Days', 1, ['author' => 'R. K. Narayan']);
    $this->bookWithCopies($this->other, 'Panchatantra Senior', 1);

    $screen = Livewire::test(Counter::class, ['who' => 'student:'.$this->riya->id]);

    $screen->set('term', 'P')->assertViewHas('suggestions', []);

    $screen->set('term', 'panch')
        ->assertViewHas('suggestions', fn (array $s) => count($s) === 1
            && $s[0]['type'] === 'book' && $s[0]['title'] === 'Panchatantra' && str_contains($s[0]['detail'], '2 on the shelf'))
        ->assertSee('Panchatantra')
        ->assertDontSee('Panchatantra Senior');

    $screen->set('term', 'narayan')
        ->assertViewHas('suggestions', fn (array $s) => count($s) === 1 && $s[0]['title'] === 'Malgudi Days');

    $screen->set('term', $panch[0]->accession_no)
        ->assertViewHas('suggestions', fn (array $s) => $s[0]['type'] === 'copy' && $s[0]['id'] === $panch[0]->id);
});

it('puts a picked title or book number in the list and empties the box', function () {
    $panch = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    $malgudi = $this->bookWithCopies($this->library, 'Malgudi Days', 1);

    $screen = Livewire::test(Counter::class, ['who' => 'student:'.$this->riya->id]);

    $screen->set('term', 'panch')
        ->call('addBook', $panch[0]->library_book_id)
        ->assertSet('basket', [$panch[0]->id])
        ->assertSet('term', '')
        ->assertViewHas('suggestions', [])
        ->assertDispatched('counter-focus');

    $screen->set('term', $malgudi[0]->accession_no)
        ->call('addSuggestedCopy', $malgudi[0]->id)
        ->assertSet('basket', [$panch[0]->id, $malgudi[0]->id])
        ->assertSet('term', '');
});

it('leaves out copies already in the list, and ignores a copy of another library', function () {
    $panch = $this->bookWithCopies($this->library, 'Panchatantra', 1);
    $senior = $this->bookWithCopies($this->other, 'Gitanjali', 1);

    $screen = Livewire::test(Counter::class, ['who' => 'student:'.$this->riya->id])
        ->call('addSuggestedCopy', $panch[0]->id)
        ->assertSet('basket', [$panch[0]->id]);

    $screen->set('term', $panch[0]->accession_no)
        ->assertViewHas('suggestions', fn (array $s) => collect($s)->where('type', 'copy')->isEmpty());

    $screen->call('addSuggestedCopy', $senior[0]->id)->assertSet('basket', [$panch[0]->id]);
});

it('shows no suggestions before a borrower is chosen', function () {
    $this->bookWithCopies($this->library, 'Panchatantra', 1);

    Livewire::test(Counter::class)->set('term', 'panch')->assertViewHas('suggestions', []);
});

it('drops down matching students or staff while a name or number is typed, and picks one', function () {
    $this->libraryStudent('V', 'Riyansh', ['admission_no' => 'ADM-102']);
    $staff = $this->libraryStaff('Riyaz', ['employee_code' => 'EMP-55']);

    $screen = Livewire::test(Counter::class);

    $screen->set('term', 'r')->assertViewHas('suggestions', []);
    $screen->set('term', 'riya')
        ->assertViewHas('suggestions', fn (array $s) => array_column($s, 'title') !== [] && count($s) === 2 && collect($s)->every(fn ($x) => str_starts_with($x['id'], 'student:')));
    $screen->set('term', 'ADM-101')
        ->assertViewHas('suggestions', fn (array $s) => array_column($s, 'id') === ['student:'.$this->riya->id])
        ->assertSeeHtml('student:'.$this->riya->id)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSet('who', 'student:'.$this->riya->id)
        ->assertSet('term', '');

    // The whole name, space and all.
    $screen->call('switchPeople', 'students')->call('clearBorrower')->set('term', $this->riya->first_name.' '.$this->riya->last_name)
        ->assertViewHas('suggestions', fn (array $s) => in_array('student:'.$this->riya->id, array_column($s, 'id'), true));

    foreach (['riya', 'EMP-5', $staff->first_name.' '.$staff->last_name] as $typed) {
        $screen->call('switchPeople', 'staff')->set('term', $typed)
            ->assertViewHas('suggestions', fn (array $s) => array_column($s, 'id') === ['staff:'.$staff->id]);
    }
});

it('narrows the books given out by book number, book name, or who has it', function () {
    $panch = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    $malgudi = $this->bookWithCopies($this->library, 'Malgudi Days', 1)[0];
    $aman = $this->libraryStudent('V', 'Aman', ['admission_no' => 'ADM-209']);
    $membership = app(LibraryMembershipService::class);
    $circulation = app(LibraryCirculationService::class);
    $circulation->issue($membership->memberFor($this->library, $this->riya), [$panch[0]], null, null);
    $circulation->issue($membership->memberFor($this->library, $aman), [$malgudi], null, null);

    $screen = Livewire::test(Counter::class)->assertViewHas('booksOut', fn ($rows) => $rows->total() === 2);

    foreach (['panch', $panch[0]->accession_no, 'riya', 'ADM-101'] as $typed) {
        $screen->set('find', $typed)->assertViewHas('booksOut', fn ($rows) => $rows->pluck('library_copy_id')->all() === [$panch[0]->id]);
    }

    // On the shelf, so not in the list.
    $screen->set('find', $panch[1]->accession_no)->assertSee('No book given out matches');

    // Enter with one book left opens it; with both, the list stays to choose from.
    $screen->set('find', 'riya')->call('findOut')->assertSet('returning', $panch[0]->id)->call('closeReturn')
        ->set('find', 'ADM-')->call('findOut')->assertSet('returning', null)
        ->assertViewHas('booksOut', fn ($rows) => $rows->total() === 2);
});
