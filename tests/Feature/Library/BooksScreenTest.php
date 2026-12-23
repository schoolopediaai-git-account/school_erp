<?php

use App\Livewire\Library\Books;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Role;
use App\Models\User;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| The Books screen (L-09): the list of the current library only, search and
| filters, the add / edit drawer, a book's copies and their status, removing
| with the app's own confirm - and nobody reaching another library's books.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->ravi = $this->libraryStaff('Ravi');
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII'], [$this->ravi]);
    $this->librarian = $this->libraryUser('librarian', $this->asha);
    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();
});

it('guides an empty library to the Excel import', function () {
    Livewire::test(Books::class)
        ->assertSee('No books yet')
        ->assertSee('Add books from Excel')
        ->assertSee('Add one book');
});

it('lists only the current library’s books, with copies on the shelf over all copies', function () {
    $this->bookWithCopies($this->primary, 'Panchatantra', 3, ['author' => 'Vishnu Sharma', 'rack' => 'R-1']);
    $this->bookWithCopies($this->senior, 'Godan', 2);

    Livewire::test(Books::class)
        ->assertSee('Panchatantra')
        ->assertSee('Vishnu Sharma')
        ->assertSee('R-1')
        ->assertDontSee('Godan')
        ->assertViewHas('books', fn ($books) => $books->total() === 1
            && $books->first()->copies_count === 3
            && $books->first()->available_count === 3);
});

it('searches title, author, ISBN and book number, and filters by category and status', function () {
    $books = app(LibraryBookService::class);
    $this->bookWithCopies($this->primary, 'The Jungle Book', 1, ['author' => 'Rudyard Kipling', 'category_code' => 'STORY', 'isbn' => '978-0141325293']);
    $this->bookWithCopies($this->primary, 'Godan', 2, ['author' => 'Premchand', 'category_code' => 'NOVEL', 'language_code' => 'HINDI']);
    $science = $this->bookWithCopies($this->primary, 'Science for Class 5', 1, ['category_code' => 'SCIENCE']);
    $books->setCopyStatus($science->first(), LibraryCopy::STATUS_LOST);

    $titles = fn ($component) => $component->viewData('books')->pluck('title')->all();

    $c = Livewire::test(Books::class);
    expect($titles($c->set('search', 'jung')))->toBe(['The Jungle Book'])
        ->and($titles($c->set('search', 'premchand')))->toBe(['Godan'])
        ->and($titles($c->set('search', '978-0141325293')))->toBe(['The Jungle Book'])
        ->and($titles($c->set('search', 'P-0002')))->toBe(['Godan'])
        ->and($titles($c->set('search', '')->set('category', 'NOVEL')))->toBe(['Godan'])
        ->and($titles($c->set('category', '')->set('language', 'HINDI')))->toBe(['Godan'])
        ->and($titles($c->set('language', '')->set('status', 'lost')))->toBe(['Science for Class 5']);

    $c->call('clearFilters')->assertSet('status', '');
    expect($titles($c))->toHaveCount(3);
});

it('adds a book with its copies and the school’s own numbers, then opens it', function () {
    $c = Livewire::test(Books::class)
        ->call('startAdding')
        ->assertSet('showForm', true)
        ->set('form.title', 'Malgudi Days')
        ->set('form.author', 'R. K. Narayan')
        ->set('form.category_code', 'STORY')
        ->set('form.price', '250')
        ->set('copies', '3')
        ->set('bookNumbers', 'OLD-17')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showForm', false);

    $book = LibraryBook::query()->where('title', 'Malgudi Days')->firstOrFail();
    expect($book->library_id)->toBe($this->primary->id)
        ->and($book->category_code)->toBe('STORY')
        ->and($book->copies()->orderBy('id')->pluck('accession_no')->all())->toBe(['OLD-17', 'P-0001', 'P-0002']);

    $c->assertSet('viewingId', $book->id)->assertSee('OLD-17')->assertSee('P-0002');
});

it('refuses a book without a title, and a copies count that is not a number', function () {
    Livewire::test(Books::class)
        ->call('startAdding')
        ->set('copies', 'two')
        ->call('save')
        ->assertHasErrors(['copies']);

    Livewire::test(Books::class)
        ->call('startAdding')
        ->call('save')
        ->assertHasErrors(['form.title']);

    expect(LibraryBook::query()->count())->toBe(0);
});

it('edits a book', function () {
    $book = $this->bookWithCopies($this->primary, 'Panchatantra', 1)->first()->book;

    Livewire::test(Books::class)
        ->call('edit', $book->id)
        ->assertSet('form.title', 'Panchatantra')
        ->set('form.rack', 'R-9')
        ->call('save')
        ->assertHasNoErrors();

    expect($book->fresh()->rack)->toBe('R-9');
});

it('adds copies, marks one lost and back, and removes one after the app’s own confirm', function () {
    $copy = $this->bookWithCopies($this->primary, 'Panchatantra', 1)->first();
    $book = $copy->book;

    $c = Livewire::test(Books::class)
        ->call('view', $book->id)
        ->set('addCount', '2')
        ->call('addCopies')
        ->assertHasNoErrors();
    expect($book->copies()->count())->toBe(3);

    $c->call('setCopyStatus', $copy->id, 'lost');
    expect($copy->fresh()->status)->toBe('lost');
    $c->call('setCopyStatus', $copy->id, 'available');
    expect($copy->fresh()->status)->toBe('available');

    $c->call('confirmRemoveCopy', $copy->id)
        ->assertSet('confirmingCopy', $copy->id)
        ->assertSee('Remove book P-0001?')
        ->call('removeCopy')
        ->assertSet('confirmingCopy', null);

    expect(LibraryCopy::query()->find($copy->id))->toBeNull()
        ->and($book->copies()->count())->toBe(2);
});

it('refuses to remove or re-mark a copy that is out, and says why', function () {
    $student = $this->libraryStudent('V', 'Riya');
    $copy = $this->bookWithCopies($this->primary, 'Panchatantra', 1)->first();
    $member = app(LibraryMembershipService::class)->memberFor($this->primary, $student);
    app(LibraryCirculationService::class)->issue($member, [$copy], null, null);

    Livewire::test(Books::class)
        ->call('view', $copy->library_book_id)
        ->assertSee('With Riya')
        ->assertSee('Take it back at the Counter first')
        ->call('setCopyStatus', $copy->id, 'lost')
        ->assertDispatched('toast', variant: 'error')
        ->call('confirmRemoveBook', $copy->library_book_id)
        ->call('removeBook')
        ->assertDispatched('toast', variant: 'error');

    expect($copy->fresh()->status)->toBe('issued')
        ->and(LibraryBook::query()->find($copy->library_book_id))->not->toBeNull();
});

it('never opens or changes another library’s book', function () {
    $godan = $this->bookWithCopies($this->senior, 'Godan', 1)->first();

    Livewire::test(Books::class)
        ->call('view', $godan->library_book_id)
        ->assertSet('viewingId', null)
        ->call('setCopyStatus', $godan->id, 'lost')
        ->call('confirmRemoveCopy', $godan->id)
        ->assertSet('confirmingCopy', null);

    expect($godan->fresh()->status)->toBe('available');

    Livewire::withQueryParams(['book' => $godan->library_book_id])->test(Books::class)->assertSet('viewingId', null);
});

it('is a 403 without the Books ability, on the screen and its sticker sheet', function () {
    $teacher = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher);

    $this->get(route('library.books'))->assertForbidden();
    $this->get(route('library.stickers', ['library' => $this->primary->id, 'mode' => 'today']))->assertForbidden();
});

it('keeps the add and remove buttons from somebody who may only look', function () {
    $this->bookWithCopies($this->primary, 'Panchatantra', 1);
    $role = Role::query()->where('code', 'librarian')->firstOrFail();
    $role->forceFill(['abilities_configured_at' => now()])->save();
    DB::table('role_abilities')->where('role_id', $role->id)->delete();
    DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => 'library.books', 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();

    Livewire::test(Books::class)
        ->assertSee('Panchatantra')
        ->assertDontSee('Add books from Excel')
        ->call('startAdding')
        ->assertSet('showForm', false)
        ->assertDispatched('toast', variant: 'error')
        ->call('confirmRemoveBook', LibraryBook::query()->value('id'))
        ->assertSet('confirmingBook', null);
});

it('counts the stickers for what is chosen and links the sheet', function () {
    $this->bookWithCopies($this->primary, 'Panchatantra', 3);
    $godan = $this->bookWithCopies($this->primary, 'Godan', 2)->first()->book;

    $c = Livewire::test(Books::class)->call('openStickers');
    expect($c->instance()->stickerSheet()['count'])->toBe(5);

    $c->set('stickerMode', 'range')->set('stickerFrom', 'P-0002')->set('stickerTo', 'P-0004');
    expect($c->instance()->stickerSheet())->toMatchArray(['count' => 3])
        ->and($c->instance()->stickerSheet()['url'])->toContain('mode=range');

    $c->set('stickerFrom', 'X-1')->set('stickerTo', 'P-0004');
    expect($c->instance()->stickerSheet()['error'])->toContain('start the same way');

    $c->set('picked', [$godan->id])->set('stickerMode', 'books');
    expect($c->instance()->stickerSheet()['count'])->toBe(2);
});
