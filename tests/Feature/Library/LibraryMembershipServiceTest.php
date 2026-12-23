<?php

use App\Exceptions\DomainRefusal;
use App\Models\Library\LibraryMember;
use App\Services\Library\LibraryMembershipService;
use Tests\Concerns\SetsUpLibrary;

/*
| Membership (L-05): students of a library's classes are members by
| themselves (auto membership); the row is made when first needed; staff
| borrow where the library allows them.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->members = app(LibraryMembershipService::class);
    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V']);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII'], [], ['auto_membership' => false, 'staff_allowed' => false]);
    $this->riya = $this->libraryStudent('V', 'Riya');
    $this->aman = $this->libraryStudent('VII', 'Aman');
});

it('finds a student’s library from their class this session', function () {
    expect($this->members->libraryFor($this->riya)?->id)->toBe($this->primary->id)
        ->and($this->members->libraryFor($this->aman)?->id)->toBe($this->senior->id);
});

it('counts students of an auto-membership library as members without a row', function () {
    expect($this->members->isMember($this->primary, $this->riya))->toBeTrue()
        ->and(LibraryMember::query()->count())->toBe(0)
        // Not the other library's member, and not a member where membership is by hand.
        ->and($this->members->isMember($this->senior, $this->riya))->toBeFalse()
        ->and($this->members->isMember($this->senior, $this->aman))->toBeFalse();
});

it('makes the member row once, when it is first needed', function () {
    $first = $this->members->memberFor($this->primary, $this->riya);
    $again = $this->members->memberFor($this->primary, $this->riya);

    expect($first->id)->toBe($again->id)
        ->and($first->member_type)->toBe(LibraryMember::TYPE_STUDENT)
        ->and($first->memberId())->toBe($this->riya->admission_no)
        ->and(LibraryMember::query()->count())->toBe(1);

    // By hand: making the row is what makes them a member.
    $this->members->memberFor($this->senior, $this->aman);
    expect($this->members->isMember($this->senior, $this->aman))->toBeTrue();
});

it('refuses a student whose class another library serves', function () {
    expect(fn () => $this->members->memberFor($this->senior, $this->riya))
        ->toThrow(DomainRefusal::class, 'class belongs to Primary Library');
});

it('lets staff borrow only where the library allows them', function () {
    $asha = $this->libraryStaff('Asha');

    expect($this->members->isMember($this->primary, $asha))->toBeTrue()
        ->and($this->members->isMember($this->senior, $asha))->toBeFalse()
        ->and($this->members->memberFor($this->primary, $asha)->member_type)->toBe(LibraryMember::TYPE_STAFF);

    expect(fn () => $this->members->memberFor($this->senior, $asha))->toThrow(DomainRefusal::class, 'Staff cannot take books');
});

it('enrols a class at a time, leaving out other libraries’ students and existing members', function () {
    $neha = $this->libraryStudent('VI', 'Neha');
    $this->members->memberFor($this->senior, $this->aman);

    $made = $this->members->enrol($this->senior, [$this->aman, $neha, $this->riya]);

    expect($made)->toBe(1)
        ->and(LibraryMember::query()->where('library_id', $this->senior->id)->pluck('student_id')->sort()->values()->all())
        ->toBe(collect([$this->aman->id, $neha->id])->sort()->values()->all());
});

it('blocks with a reason and unblocks', function () {
    $member = $this->members->memberFor($this->primary, $this->riya);

    expect(fn () => $this->members->block($member, '  '))->toThrow(DomainRefusal::class);

    $this->members->block($member, 'Lost two books');
    expect($member->fresh()->isBlocked())->toBeTrue()
        ->and($member->fresh()->block_reason)->toBe('Lost two books')
        ->and($member->fresh()->blocked_by)->toBe($this->admin->id);

    $this->members->unblock($member);
    expect($member->fresh()->isBlocked())->toBeFalse()->and($member->fresh()->block_reason)->toBeNull();
});

it('finds borrowers by name, admission number and employee code', function () {
    $this->libraryStudent('V', 'Riyansh');
    $asha = $this->libraryStaff('Asha', ['employee_code' => 'EMP-77']);

    $byName = $this->members->findBorrower($this->primary, 'Riy');
    expect($byName->map->name()->all())->each->toStartWith('Riy')
        ->and($byName)->toHaveCount(2);

    $byNumber = $this->members->findBorrower($this->primary, $this->riya->admission_no);
    expect($byNumber->first()->person->id)->toBe($this->riya->id)
        ->and($byNumber->first()->isMember)->toBeTrue()
        ->and($byNumber->first()->detail())->toBe('V / A');

    $staff = $this->members->findBorrower($this->primary, 'EMP-77');
    expect($staff)->toHaveCount(1)
        ->and($staff->first()->person->id)->toBe($asha->id)
        ->and($staff->first()->type())->toBe(LibraryMember::TYPE_STAFF);

    // The senior library lends to no staff, and Riya's class is not its own:
    // her exact number still finds her, with the reason she cannot borrow.
    expect($this->members->findBorrower($this->senior, 'EMP-77'))->toHaveCount(0);
    $wrong = $this->members->findBorrower($this->senior, $this->riya->admission_no);
    expect($wrong)->toHaveCount(1)
        ->and($wrong->first()->isMember)->toBeFalse()
        ->and($wrong->first()->note)->toContain('class belongs to Primary Library');

    expect($this->members->findBorrower($this->primary, '   '))->toHaveCount(0);
});
