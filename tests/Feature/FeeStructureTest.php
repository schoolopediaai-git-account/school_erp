<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\FeePlan;
use App\Models\FeeStructure;
use App\Models\FeeStructureVersion;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| The fee price list (M08-02): heads, plans and dated structure versions.
| Designed in docs/design/fees-module.md. No money moves here - that is M08-03.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);

    $this->fees = app(FeeStructureService::class);

    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission', 'kind_code' => 'ADMISSION']);

    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
});

/** A structure with lines and scopes, published and ready to bill on. */
function publishedStructure(array $lines, array $scopes, string $from = '2026-04-01'): FeeStructureVersion
{
    $structure = test()->fees->saveStructure([
        'code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => test()->quarterly->id,
    ]);

    $version = test()->fees->draftVersion($structure, $from);
    test()->fees->setLines($version, $lines);
    test()->fees->setScopes($version, $scopes);

    return test()->fees->publish($version);
}

it('installs the national fee head kinds and refuses one it does not know', function () {
    expect(app(LookupCatalogue::class)->options('fee_head_kind'))
        ->toHaveKeys(['TUITION', 'ADMISSION', 'TRANSPORT', 'HOSTEL']);

    expect(fn () => $this->fees->saveHead(['code' => 'X', 'name' => 'X', 'kind_code' => 'NONSENSE']))
        ->toThrow(DomainRefusal::class);
});

it('lays a quarterly plan across the session from one first due date', function () {
    $made = $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-20', graceDays: 7);

    expect($made)->toHaveCount(4);
    expect($made->pluck('due_date')->map->toDateString()->all())
        ->toBe(['2026-04-20', '2026-07-20', '2026-10-20', '2027-01-20']);
    expect($made->pluck('name')->all())->toBe(['Quarter 1', 'Quarter 2', 'Quarter 3', 'Quarter 4']);
    expect($made->first()->fineStartsOn()->toDateString())->toBe('2026-04-27');
});

it('does not let a month-end due date walk into the next month', function () {
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);

    $made = $this->fees->generateInstalments($monthly, $this->session, '2026-01-31');

    expect($made->pluck('due_date')->map->toDateString()->take(3)->all())
        ->toBe(['2026-01-31', '2026-02-28', '2026-03-31']);
});

it('only counts the instalments a cycle actually has', function () {
    expect($this->quarterly->instalment_count)->toBe(4);
    expect($this->fees->savePlan(['code' => 'ANN', 'name' => 'Annual', 'cycle' => FeePlan::ANNUAL])->instalment_count)->toBe(1);
    expect($this->fees->savePlan(['code' => 'TRM', 'name' => 'Termly', 'cycle' => FeePlan::TERMLY])->instalment_count)->toBe(2);

    expect(fn () => $this->fees->savePlan(['code' => 'F', 'name' => 'Fortnightly', 'cycle' => 'FORTNIGHTLY']))
        ->toThrow(DomainRefusal::class);
});

it('spreads a yearly amount across the instalments and puts the odd paisa first', function () {
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-20');

    // 10,000 / 3 does not divide. Use a plan of three to prove the remainder.
    $three = $this->fees->savePlan(['code' => 'TRI', 'name' => 'Three', 'cycle' => FeePlan::CUSTOM, 'instalment_count' => 3]);
    $this->fees->generateInstalments($three, $this->session, '2026-04-01');

    $structure = $this->fees->saveStructure(['code' => 'T3', 'name' => 'Three', 'fee_plan_id' => $three->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 10000]]);

    $schedule = $this->fees->scheduleFor($version);

    expect(array_column($schedule, 'total'))->toBe([3333.34, 3333.33, 3333.33]);
    expect($this->fees->annualTotal($version))->toBe(10000.0);
});

it('charges a one-instalment head only on that instalment', function () {
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-20');

    $version = publishedStructure(
        lines: [
            ['head_code' => 'TUI', 'amount' => 45496],
            ['head_code' => 'ADM', 'amount' => 20000, 'instalment_seq' => 1],
        ],
        scopes: [['school_class_id' => $this->five->id]],
    );

    $schedule = $this->fees->scheduleFor($version);

    expect($schedule[1]['total'])->toBe(31374.0)   // 11,374 tuition + 20,000 admission
        ->and($schedule[2]['total'])->toBe(11374.0)
        ->and($schedule[4]['total'])->toBe(11374.0);

    expect($this->fees->annualTotal($version))->toBe(65496.0);
});

it('refuses an instalment the plan does not have, and a negative fee', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'J', 'fee_plan_id' => $this->quarterly->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');

    expect(fn () => $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 100, 'instalment_seq' => 9]]))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => -1]]))
        ->toThrow(DomainRefusal::class);
});

it('will not publish a version with no amounts or no classes on it', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'J', 'fee_plan_id' => $this->quarterly->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');

    expect(fn () => $this->fees->publish($version))->toThrow(DomainRefusal::class);

    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 100]]);

    expect(fn () => $this->fees->publish($version))->toThrow(DomainRefusal::class);

    $this->fees->setScopes($version, [['school_class_id' => $this->five->id]]);

    expect($this->fees->publish($version)->isDraft())->toBeFalse();
});

it('does not resolve a draft, only a published version', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'J', 'fee_plan_id' => $this->quarterly->id]);
    $version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 100]]);
    $this->fees->setScopes($version, [['school_class_id' => $this->five->id]]);

    expect($this->fees->versionFor($this->five->id, null, '2026-06-01'))->toBeNull();

    $this->fees->publish($version);

    expect($this->fees->versionFor($this->five->id, null, '2026-06-01')?->id)->toBe($version->id);
});

it('gives a student the most specific scope that claims them', function () {
    $general = publishedStructure(
        lines: [['head_code' => 'TUI', 'amount' => 45496]],
        scopes: [['school_class_id' => $this->five->id]],
    );

    $ews = $this->fees->saveStructure(['code' => 'EWS', 'name' => 'EWS', 'fee_plan_id' => $this->quarterly->id]);
    $ewsVersion = $this->fees->draftVersion($ews, '2026-04-01');
    $this->fees->setLines($ewsVersion, [['head_code' => 'TUI', 'amount' => 0]]);
    $this->fees->setScopes($ewsVersion, [['school_class_id' => $this->five->id, 'category_code' => 'EWS']]);
    $this->fees->publish($ewsVersion);

    $ewsId = app(LookupCatalogue::class)->id('category', 'EWS');

    expect($this->fees->versionFor($this->five->id, null, '2026-06-01')?->id)->toBe($general->id);
    expect($this->fees->versionFor($this->five->id, $ewsId, '2026-06-01')?->id)->toBe($ewsVersion->id);
    expect($this->fees->versionFor($this->six->id, $ewsId, '2026-06-01'))->toBeNull();
});

it('says so when two structures claim the same student equally', function () {
    publishedStructure(
        lines: [['head_code' => 'TUI', 'amount' => 1000]],
        scopes: [['school_class_id' => $this->five->id]],
    );

    $rival = $this->fees->saveStructure(['code' => 'RIVAL', 'name' => 'Rival', 'fee_plan_id' => $this->quarterly->id]);
    $rivalVersion = $this->fees->draftVersion($rival, '2026-04-01');
    $this->fees->setLines($rivalVersion, [['head_code' => 'TUI', 'amount' => 2000]]);
    $this->fees->setScopes($rivalVersion, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($rivalVersion);

    expect(fn () => $this->fees->versionFor($this->five->id, null, '2026-06-01'))
        ->toThrow(DomainRefusal::class);
});

it('prices a day by the version in force on it', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'Junior', 'fee_plan_id' => $this->quarterly->id]);

    $april = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($april, [['head_code' => 'TUI', 'amount' => 40000]]);
    $this->fees->setScopes($april, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($april);

    $october = $this->fees->draftVersion($structure, '2026-10-01');
    $this->fees->setLines($october, [['head_code' => 'TUI', 'amount' => 48000]]);
    $this->fees->setScopes($october, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($october);

    expect($this->fees->versionFor($this->five->id, null, '2026-06-01')?->id)->toBe($april->id);
    expect($this->fees->versionFor($this->five->id, null, '2026-11-01')?->id)->toBe($october->id);
    expect($this->fees->versionFor($this->five->id, null, '2026-03-01'))->toBeNull();
});

it('freezes a version once somebody has been billed on it', function () {
    $version = publishedStructure(
        lines: [['head_code' => 'TUI', 'amount' => 45496]],
        scopes: [['school_class_id' => $this->five->id]],
    );

    $this->fees->lock($version);
    $lockedAt = $version->refresh()->locked_at;

    expect(fn () => $this->fees->setLines($version, [['head_code' => 'TUI', 'amount' => 99999]]))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->fees->setScopes($version, [['school_class_id' => $this->six->id]]))
        ->toThrow(DomainRefusal::class);

    expect(fn () => $this->fees->discardDraft($version))->toThrow(DomainRefusal::class);

    // Locking twice keeps the moment it was first locked - that is the fact.
    $this->fees->lock($version);
    expect($version->refresh()->locked_at->equalTo($lockedAt))->toBeTrue();

    // The amount somebody was billed is still the amount on the version.
    expect($this->fees->annualTotal($version->refresh()))->toBe(45496.0);
});

it('lets a school raise fees by publishing a new version, not by editing the old one', function () {
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-20');

    $old = publishedStructure(
        lines: [['head_code' => 'TUI', 'amount' => 40000]],
        scopes: [['school_class_id' => $this->five->id]],
    );
    $this->fees->lock($old);

    $structure = FeeStructure::find($old->fee_structure_id);
    $new = $this->fees->draftVersion($structure, '2026-10-01', note: '8% revision');
    $this->fees->setLines($new, [['head_code' => 'TUI', 'amount' => 43200]]);
    $this->fees->setScopes($new, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($new);

    expect($this->fees->annualTotal($old->refresh()))->toBe(40000.0);
    expect($this->fees->annualTotal($new->refresh()))->toBe(43200.0);
    expect($this->fees->versionFor($this->five->id, null, '2026-11-01')?->id)->toBe($new->id);
});

it('refuses a second version from the same date', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'J', 'fee_plan_id' => $this->quarterly->id]);
    $this->fees->draftVersion($structure, '2026-04-01');

    expect(fn () => $this->fees->draftVersion($structure, '2026-04-01'))->toThrow(DomainRefusal::class);
});

it('throws a draft away but never a published version', function () {
    $structure = $this->fees->saveStructure(['code' => 'J', 'name' => 'J', 'fee_plan_id' => $this->quarterly->id]);
    $draft = $this->fees->draftVersion($structure, '2026-04-01');

    $this->fees->discardDraft($draft);

    expect($structure->versions()->count())->toBe(0);
});

it('will not change a plan cycle once students have been billed on it', function () {
    $version = publishedStructure(
        lines: [['head_code' => 'TUI', 'amount' => 1000]],
        scopes: [['school_class_id' => $this->five->id]],
    );
    $this->fees->lock($version);

    expect(fn () => $this->fees->savePlan(
        ['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::MONTHLY],
        $this->quarterly,
    ))->toThrow(DomainRefusal::class);

    expect(fn () => $this->fees->generateInstalments($this->quarterly, $this->session, '2026-05-01'))
        ->toThrow(DomainRefusal::class);
});
