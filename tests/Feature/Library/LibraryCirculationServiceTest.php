<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMembershipService;
use App\Services\Library\LibrarySetupService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpLibrary;

/*
| Issue, return, renew, cancel (L-05). The clock is pinned to Thursday
| 8 October 2026. Primary lends for 15 days, two books a student, two
| renewals.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-08 10:00'));
    $this->setUpLibrary();

    $this->circulation = app(LibraryCirculationService::class);
    $this->members = app(LibraryMembershipService::class);

    $this->primary = $this->makeLibrary('Primary Library', 'P', ['V']);
    $this->senior = $this->makeLibrary('Senior Library', 'S', ['VI', 'VII']);

    $this->riya = $this->members->memberFor($this->primary, $this->libraryStudent('V', 'Riya'));
    $this->kabir = $this->members->memberFor($this->primary, $this->libraryStudent('V', 'Kabir'));

    $this->copies = $this->bookWithCopies($this->primary, 'Panchatantra', 3)->values();
    $this->seniorCopy = $this->bookWithCopies($this->senior, 'Wings of Fire', 1)->first();
});

it('lends several copies at once, due after the loan days, and logs each', function () {
    $issues = $this->circulation->issue($this->riya, [$this->copies[0], $this->copies[1]]);

    expect($issues)->toHaveCount(2)
        ->and($issues->first()->due_on->toDateString())->toBe('2026-10-23')
        ->and($issues->first()->academic_session_id)->toBe($this->session->id)
        ->and($issues->first()->issued_by)->toBe($this->admin->id)
        ->and($this->copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_ISSUED)
        ->and(LibraryIssueEvent::query()->where('action', 'issued')->count())->toBe(2)
        ->and($this->circulation->openIssueFor($this->copies[0])?->library_member_id)->toBe($this->riya->id);
});

it('takes a return date, but not one in the past', function () {
    $issue = $this->circulation->issue($this->riya, [$this->copies[0]], Carbon::parse('2026-10-12'))->first();
    expect($issue->due_on->toDateString())->toBe('2026-10-12');

    expect(fn () => $this->circulation->issue($this->riya, [$this->copies[1]], Carbon::parse('2026-10-01')))
        ->toThrow(DomainRefusal::class, 'past');
});

it('says who has a copy that is already out', function () {
    $this->circulation->issue($this->riya, [$this->copies[0]]);

    $verdict = $this->circulation->check($this->kabir, $this->copies[0]->fresh());

    expect($verdict['blocks'])->toHaveCount(1)
        ->and($verdict['blocks'][0])->toContain('P-0001 is with '.$this->riya->name().' (V / A) since 08/10/2026');

    expect(fn () => $this->circulation->issue($this->kabir, [$this->copies[0]]))->toThrow(DomainRefusal::class, 'is with');
    expect(LibraryIssue::query()->count())->toBe(1);
});

it('blocks the other library’s book, a lost copy and a blocked member', function () {
    expect($this->circulation->check($this->riya, $this->seniorCopy)['blocks'][0])->toContain('belongs to Senior Library');

    app(LibraryBookService::class)->setCopyStatus($this->copies[2], LibraryCopy::STATUS_LOST);
    expect($this->circulation->check($this->riya, $this->copies[2]->fresh())['blocks'][0])->toContain('is marked lost');

    $this->members->block($this->riya, 'Torn pages');
    expect($this->circulation->check($this->riya, $this->copies[0])['blocks'])->toContain($this->riya->name().' is stopped from taking books: Torn pages');
    expect(fn () => $this->circulation->issue($this->riya, [$this->copies[0]]))->toThrow(DomainRefusal::class);
});

it('warns at the limit, and lends past it only with a reason', function () {
    $this->circulation->issue($this->riya, [$this->copies[0], $this->copies[1]]);

    $verdict = $this->circulation->check($this->riya, $this->copies[2]);
    expect($verdict['blocks'])->toBe([])
        ->and($verdict['over_limit'])->toBeTrue()
        ->and($verdict['warnings'][0])->toContain('already has 2 books. The limit is 2.');

    try {
        $this->circulation->issue($this->riya, [$this->copies[2]]);
        $this->fail('Expected a refusal');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe('override_reason');
    }

    $issue = $this->circulation->issue($this->riya, [$this->copies[2]], null, 'Project work')->first();
    expect($issue->override_reason)->toBe('Project work')
        ->and(LibraryIssueEvent::query()->where('library_issue_id', $issue->id)->value('note'))->toBe('Project work');
});

it('counts every copy of one issue against the limit', function () {
    expect(fn () => $this->circulation->issue($this->riya, $this->copies->all()))
        ->toThrow(DomainRefusal::class, 'can take only 2 books');
    expect(LibraryIssue::query()->count())->toBe(0);
});

it('warns about a late book, or blocks when the library says so', function () {
    $this->circulation->issue($this->riya, [$this->copies[0]], Carbon::parse('2026-10-10'));
    $this->travelTo(Carbon::parse('2026-10-20 10:00'));

    $verdict = $this->circulation->check($this->riya, $this->copies[1]);
    expect($verdict['blocks'])->toBe([])
        ->and($verdict['warnings'][0])->toContain('has a late book: “Panchatantra” (return by 10/10/2026)');

    $this->primary->update(['block_when_overdue' => true]);
    $verdict = $this->circulation->check($this->riya->fresh(), $this->copies[1]);
    expect($verdict['blocks'][0])->toContain('No more books can be given until it comes back');
});

it('takes a book back by the copy alone, and marks lost or damaged', function () {
    $this->circulation->issue($this->riya, [$this->copies[0], $this->copies[1]]);
    $this->circulation->issue($this->kabir, [$this->copies[2]]);
    $this->travelTo(Carbon::parse('2026-10-26 10:00'));

    $back = $this->circulation->return($this->copies[0]);
    expect($back->returned_at)->not->toBeNull()
        ->and($back->return_condition)->toBe('ok')
        ->and($this->copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE)
        ->and(LibraryIssueEvent::query()->where('library_issue_id', $back->id)->where('action', 'returned')->value('note'))->toBe('3 days late');

    $this->circulation->return($this->copies[1], 'damaged');
    $this->circulation->return($this->copies[2], 'lost');
    expect($this->copies[1]->fresh()->status)->toBe(LibraryCopy::STATUS_DAMAGED)
        ->and($this->copies[2]->fresh()->status)->toBe(LibraryCopy::STATUS_LOST)
        ->and(LibraryIssueEvent::query()->pluck('action')->countBy()->all())->toMatchArray(['issued' => 3, 'returned' => 1, 'damaged' => 1, 'lost' => 1]);

    expect(fn () => $this->circulation->return($this->copies[0]))->toThrow(DomainRefusal::class, 'was not given out');
    expect(fn () => $this->circulation->return($this->copies[0], 'wet'))->toThrow(DomainRefusal::class);
});

it('renews from today up to the library’s renewals', function () {
    $issue = $this->circulation->issue($this->riya, [$this->copies[0]])->first();
    $this->travelTo(Carbon::parse('2026-10-20 10:00'));

    $this->circulation->renew($issue);
    expect($issue->due_on->toDateString())->toBe('2026-11-04')->and($issue->renew_count)->toBe(1);

    $this->circulation->renew($issue);
    expect(fn () => $this->circulation->renew($issue))->toThrow(DomainRefusal::class, 'More days were already given 2 times');
    expect(LibraryIssueEvent::query()->where('action', 'renewed')->count())->toBe(2);
});

it('cancels a wrong entry with a reason, within a day for a librarian', function () {
    $asha = $this->libraryStaff('Asha');
    $this->primary = app(LibrarySetupService::class)->save($this->primary, [...$this->primary->only(array_keys(LibrarySetupService::rules()))], [$this->classes['V']->id], [$asha->id]);
    $librarian = $this->libraryUser('librarian', $asha);

    $issue = $this->circulation->issue($this->riya, [$this->copies[0]])->first();

    expect(fn () => $this->circulation->cancel($issue, ''))->toThrow(DomainRefusal::class);

    $this->actingAs($librarian);
    $this->travelTo(Carbon::parse('2026-10-09 11:00'));
    expect(fn () => $this->circulation->cancel($issue, 'Wrong student'))->toThrow(DomainRefusal::class, 'more than a day old');

    $this->actingAs($this->admin);
    $this->circulation->cancel($issue, 'Wrong student');

    expect($issue->fresh()->cancelled_at)->not->toBeNull()
        ->and($issue->fresh()->cancel_reason)->toBe('Wrong student')
        ->and($this->copies[0]->fresh()->status)->toBe(LibraryCopy::STATUS_AVAILABLE)
        ->and($this->circulation->openIssueFor($this->copies[0]))->toBeNull();

    // The copy can go out again at once.
    expect($this->circulation->issue($this->kabir, [$this->copies[0]]))->toHaveCount(1);
});

it('lets a librarian cancel their own entry the same day', function () {
    $asha = $this->libraryStaff('Asha');
    $this->actingAs($this->libraryUser('librarian', $asha));

    $issue = $this->circulation->issue($this->riya, [$this->copies[0]])->first();
    $this->circulation->cancel($issue, 'Wrong book');

    expect($issue->fresh()->cancelled_at)->not->toBeNull();
});

it('keeps the history append-only', function () {
    $this->circulation->issue($this->riya, [$this->copies[0]]);
    $event = LibraryIssueEvent::query()->firstOrFail();

    expect(fn () => $event->update(['note' => 'x']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $event->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('cannot have one copy out twice, even past the service', function () {
    $issue = $this->circulation->issue($this->riya, [$this->copies[0]])->first();

    // A second open row for the same copy, straight to the table: the
    // database's own key refuses it.
    expect(fn () => DB::table('library_issues')->insert([
        'school_id' => $this->school->id,
        'library_id' => $this->primary->id,
        'academic_session_id' => $this->session->id,
        'library_copy_id' => $this->copies[0]->id,
        'library_member_id' => $this->kabir->id,
        'issued_at' => now(),
        'due_on' => '2026-10-23',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect($issue->fresh()->open_copy_id)->toBe($this->copies[0]->id);
    $this->circulation->return($this->copies[0]);
    expect($issue->fresh()->open_copy_id)->toBeNull();
});
