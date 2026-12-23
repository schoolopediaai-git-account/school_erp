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

it('drops down only books that are out on Take back, and opens the one picked', function () {
    $panch = $this->bookWithCopies($this->library, 'Panchatantra', 2);
    $this->bookWithCopies($this->library, 'Malgudi Days', 1);
    $member = app(LibraryMembershipService::class)->memberFor($this->library, $this->riya);
    app(LibraryCirculationService::class)->issue($member, [$panch[0]], null, null);

    $screen = Livewire::test(Counter::class)->call('switchMode', Counter::MODE_RETURN);

    $screen->set('term', 'panch')
        ->assertViewHas('suggestions', fn (array $s) => count($s) === 1
            && $s[0]['type'] === 'issue' && $s[0]['id'] === $panch[0]->id && str_contains($s[0]['detail'], 'Riya'));

    $screen->set('term', 'malgudi')->assertViewHas('suggestions', []);

    $screen->set('term', $panch[0]->accession_no)
        ->assertViewHas('suggestions', fn (array $s) => count($s) === 1 && $s[0]['id'] === $panch[0]->id)
        ->call('showReturn', $panch[0]->id)
        ->assertSet('returning', $panch[0]->id)
        ->assertSet('term', '');
});
