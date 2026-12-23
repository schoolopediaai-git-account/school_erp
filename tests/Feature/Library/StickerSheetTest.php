<?php

use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryStickerService;
use App\Support\Access\LibraryScope;
use App\Support\Barcode\Code128;
use Tests\Concerns\SetsUpLibrary;

/*
| Book-number stickers (L-11): the Code 128 barcode drawn here, the copies a
| choice means, and the A4 sheet - for the librarian's own library only.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha]);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI']);
    $this->librarian = $this->libraryUser('librarian', $this->asha);
    $this->actingAs($this->librarian);
    app(LibraryScope::class)->forget();
    $this->stickers = app(LibraryStickerService::class);
});

it('has a sound Code 128 table: 11 modules a symbol, an even bar count, all different', function () {
    $patterns = Code128::PATTERNS;

    expect($patterns)->toHaveCount(107)
        ->and(array_unique($patterns))->toHaveCount(107);

    foreach (array_slice($patterns, 0, 106) as $value => $pattern) {
        $w = array_map('intval', str_split($pattern));
        expect(array_sum($w))->toBe(11, "symbol {$value}")
            ->and(($w[0] + $w[2] + $w[4]) % 2)->toBe(0, "symbol {$value} bar parity");
    }

    expect(array_sum(array_map('intval', str_split($patterns[106]))))->toBe(13);
});

it('encodes a book number with start B, its check value and the stop', function () {
    // "P-0001": P=48, -=13, 0=16, 0=16, 0=16, 1=17.
    $check = (104 + 48 * 1 + 13 * 2 + 16 * 3 + 16 * 4 + 16 * 5 + 17 * 6) % 103;

    expect(Code128::values('P-0001'))->toBe([104, 48, 13, 16, 16, 16, 17, $check, 106])
        ->and(Code128::values('पुस्तक'))->toBeNull()
        ->and(Code128::values(''))->toBeNull()
        ->and(strlen((string) Code128::modules('P-0001')))->toBe(9 * 6 + 1)
        ->and(Code128::png('P-0001'))->toStartWith('data:image/png;base64,');
});

it('writes a number of digits only in set C, two digits a symbol, an odd last digit in set B', function () {
    // "2024": start C, 20, 24, check, stop.
    expect(Code128::values('2024'))->toBe([105, 20, 24, (105 + 20 * 1 + 24 * 2) % 103, 106])
        // "12345": 12, 34, Code B, "5" (=21).
        ->and(Code128::values('12345'))->toBe([105, 12, 34, 100, 21, (105 + 12 + 34 * 2 + 100 * 3 + 21 * 4) % 103, 106])
        // A single digit stays set B.
        ->and(Code128::values('7'))->toBe([104, 23, (104 + 23) % 103, 106])
        // Width in modules: 11 a symbol, 13 for the stop, plus two quiet zones of 10.
        ->and(Code128::width('2024'))->toBe(4 * 11 + 13 + 20);
});

it('chooses copies added today, a range, ticked books - never lost or withdrawn ones in bulk', function () {
    $first = $this->bookWithCopies($this->primary, 'Panchatantra', 3);
    $godan = $this->bookWithCopies($this->primary, 'Godan', 2);
    $this->bookWithCopies($this->senior, 'Elsewhere', 2);
    app(LibraryBookService::class)->setCopyStatus($first[1], 'lost');

    $numbers = fn (array $choice) => $this->stickers->copies($this->primary, $choice)->pluck('accession_no')->all();

    expect($numbers(['mode' => 'today']))->toBe(['P-0001', 'P-0003', 'P-0004', 'P-0005'])
        ->and($numbers(['mode' => 'range', 'from' => 'P-0004', 'to' => 'P-0003']))->toBe(['P-0003', 'P-0004'])
        ->and($numbers(['mode' => 'range', 'from' => 'p-0005']))->toBe(['P-0005'])
        ->and($numbers(['mode' => 'books', 'books' => [$godan->first()->library_book_id]]))->toBe(['P-0004', 'P-0005'])
        ->and($numbers(['mode' => 'copies', 'copies' => [$first[1]->id]]))->toBe(['P-0002']);

    $this->travel(2)->days();
    expect($numbers(['mode' => 'today']))->toBe([]);
});

it('prints the A4 sheet as a PDF for the librarian’s own library', function () {
    $this->bookWithCopies($this->primary, 'Panchatantra', 30);

    $response = $this->get(route('library.stickers', ['library' => $this->primary->id, 'mode' => 'today', 'start' => 5]));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and(substr((string) $response->getContent(), 0, 4))->toBe('%PDF');
});

it('refuses another library’s stickers, nothing to print, and a bad range', function () {
    $this->bookWithCopies($this->senior, 'Elsewhere', 1);

    $this->get(route('library.stickers', ['library' => $this->senior->id, 'mode' => 'today']))->assertForbidden();
    $this->get(route('library.stickers', ['library' => $this->primary->id, 'mode' => 'today']))->assertNotFound();
    $this->get(route('library.stickers', ['library' => $this->primary->id, 'mode' => 'range', 'from' => 'P-1', 'to' => 'Q-9']))->assertStatus(422);
    $this->get(route('library.stickers', ['library' => $this->primary->id, 'mode' => 'nonsense']))->assertSessionHasErrors('mode');
});
