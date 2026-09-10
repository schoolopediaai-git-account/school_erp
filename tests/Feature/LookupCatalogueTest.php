<?php

use App\Models\Lookup;
use App\Models\School;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Schema;

/*
| One table for every vocabulary, and codes on the way in and out (ADR-017).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
});

it('installs the national catalogue with the schema, not with a seeder', function () {
    // Production runs migrations and skips seeders. A school with no categories
    // cannot admit anybody, so these rows ship with the table.
    $catalogue = app(LookupCatalogue::class);

    expect($catalogue->options('category'))->toHaveKey('EWS')
        ->and($catalogue->options('blood_group'))->toHaveCount(8)
        // The 22 scheduled languages, plus English and an escape hatch.
        ->and($catalogue->options('mother_tongue'))->toHaveCount(24)
        ->and($catalogue->options('religion')['HIN'])->toBe('Hindu');

    expect(Lookup::whereNull('school_id')->count())->toBeGreaterThan(50);
});

it('shows a school its own additions alongside the national ones', function () {
    Lookup::create([
        'school_id' => $this->school->id,
        'type' => 'religion',
        'code' => 'BAH',
        'name' => 'Bahai',
    ]);

    app(LookupCatalogue::class)->forget();

    expect(app(LookupCatalogue::class)->options('religion'))
        ->toHaveKey('BAH')
        ->toHaveKey('HIN');
});

it('keeps a retired value readable but stops offering it', function () {
    Lookup::create([
        'school_id' => $this->school->id,
        'type' => 'religion',
        'code' => 'OLD',
        'name' => 'Retired religion',
        'is_active' => false,
    ]);

    app(LookupCatalogue::class)->forget();
    $catalogue = app(LookupCatalogue::class);

    // Not offered on the form...
    expect($catalogue->options('religion'))->not->toHaveKey('OLD')
        // ...but a student who already holds it still validates and resolves.
        ->and($catalogue->codes('religion'))->toContain('OLD')
        ->and($catalogue->labelFor('religion', 'OLD'))->toBe('Retired religion');
});

it('stores an id but answers in codes', function () {
    $student = Student::factory()->create([
        'school_id' => $this->school->id,
        'religion_code' => 'MUS',
        'category_code' => 'OBC',
        'gender' => 'F',
    ]);

    // The column is an id - that is what makes the vocabulary editable.
    expect($student->getAttributes()['religion_id'])->toBeInt();

    // Everything outside the model still speaks codes, because an id means
    // nothing after a restore and a rule about EWS students has to survive one.
    $student->refresh();

    expect($student->religion_code)->toBe('MUS')
        ->and($student->category_code)->toBe('OBC')
        ->and($student->gender)->toBe('F')
        ->and($student->lookupLabel('religion_code'))->toBe('Muslim');
});

it('refuses a code the catalogue does not have', function () {
    // Silently writing NULL is how a student loses their category between one
    // save and the next.
    expect(fn () => Student::factory()->create([
        'school_id' => $this->school->id,
        'category_code' => 'NOPE',
    ]))->toThrow(RuntimeException::class);
});

it('does not keep a board on the student', function () {
    // The board belongs to the school (ADR-019).
    $student = Student::factory()->create(['school_id' => $this->school->id]);

    expect(Schema::hasColumn('students', 'board_code'))->toBeFalse()
        ->and($student->boardCode())->toBe('CBSE');
});
