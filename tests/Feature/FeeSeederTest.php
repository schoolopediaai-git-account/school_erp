<?php

use App\Models\FeeAssignment;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\FeeStructure;
use App\Models\Student;
use App\Services\FeeReportService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\AcademicStructureSeeder;
use Database\Seeders\FeeSeeder;
use Database\Seeders\SchoolSeeder;
use Database\Seeders\StudentSeeder;

/*
| The demonstration data (M08).
|
| The seeder's job is that every screen has something real to show. These tests
| say what "something real" means, so a change that quietly empties the
| defaulter list fails here rather than in front of a client.
|
| It runs through the services, never straight into the tables, so a rule that
| breaks shows up in this test too.
*/

beforeEach(function () {
    // Fee seeding is not happening for now (owner, 2026-10-22): kept out of
    // every run until the owner turns it back on. Remove this line then.
    $this->markTestSkipped('Fee seeding is off for now (owner, 2026-10-22).');

    $this->seed([SchoolSeeder::class, AcademicStructureSeeder::class, StudentSeeder::class]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->seed(FeeSeeder::class);

    app(SchoolContext::class)->forget();
});

it('sets the price list up for every class band', function () {
    expect(FeePlan::where('code', 'QUARTERLY')->exists())->toBeTrue();
    expect(FeePlan::where('code', 'QUARTERLY')->value('instalment_count'))->toBe(4);

    // Five bands, plus the EWS exception.
    expect(FeeStructure::count())->toBeGreaterThanOrEqual(5);
    expect(FeeStructure::where('code', 'JUNIOR_EWS')->exists())->toBeTrue();
});

it('bills every enrolled student', function () {
    $enrolled = Student::whereHas('enrollments')->count();

    expect($enrolled)->toBeGreaterThan(0);
    expect(FeeDemand::distinct()->count('student_id'))->toBe($enrolled);
});

it('charges the admission fee once, with the first instalment', function () {
    $admission = FeeDemand::whereHas('head', fn ($q) => $q->where('code', 'ADMISSION'))->get();

    expect($admission)->not->toBeEmpty();
    expect($admission->pluck('instalment_seq')->unique()->all())->toBe([1]);
});

it('leaves money outstanding, and money collected', function () {
    expect(FeeReceipt::count())->toBeGreaterThan(0);
    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::PAYMENT)->count())->toBeGreaterThan(0);

    $outstanding = (float) FeeLedgerEntry::sum('amount');

    expect($outstanding)->toBeGreaterThan(0.0);
});

it('leaves somebody in the deep aging buckets, so the defaulter list is worth opening', function () {
    $reports = app(FeeReportService::class);
    $aging = $reports->aging($reports->defaulters());

    expect(array_sum(array_column($aging, 'count')))->toBeGreaterThan(0);
    // The seeder deliberately leaves two in ten having paid nothing.
    expect($aging['90+']['count'])->toBeGreaterThan(0);
});

it('spreads payments so the defaulter list is neither empty nor everybody', function () {
    $reports = app(FeeReportService::class);

    $enrolled = Student::whereHas('enrollments')->count();

    // Everybody still owes the quarters that have not fallen due yet - that is
    // not a defect, so the dues list is expected to hold the whole roll. What
    // proves the spread is the defaulter list: some are late, some are not.
    expect($reports->dues())->toHaveCount($enrolled);
    expect($reports->defaulters()->count())->toBeGreaterThan(0);
    expect($reports->defaulters()->count())->toBeLessThan($enrolled);
});

it('takes money in more than one way, so the day-book has something to split', function () {
    $modes = FeeReceipt::with('mode')->get()->pluck('mode.code')->unique();

    expect($modes->count())->toBeGreaterThan(1);
});

it('grants concessions, and leaves one waiting for approval', function () {
    expect(FeeConcessionGrant::count())->toBeGreaterThan(0);
    expect(FeeConcessionGrant::where('status', FeeConcessionGrant::PENDING)->count())->toBe(1);
    expect(FeeConcessionGrant::where('status', FeeConcessionGrant::ACTIVE)->count())->toBeGreaterThan(0);

    expect(FeeLedgerEntry::ofType(FeeLedgerEntry::CONCESSION)->count())->toBeGreaterThan(0);
});

it('never leaves a student owing a negative amount', function () {
    $negative = FeeLedgerEntry::query()
        ->select('student_id')
        ->groupBy('student_id')
        ->havingRaw('SUM(amount) < -0.01')
        ->pluck('student_id');

    // A credit is legitimate only where somebody over-paid, and this seeder
    // never over-pays - so any negative balance is a bug in the rules.
    expect($negative)->toBeEmpty();
});

it('runs once and then leaves everything alone', function () {
    $receipts = FeeReceipt::count();
    $demands = FeeDemand::count();

    $this->seed(FeeSeeder::class);

    expect(FeeReceipt::count())->toBe($receipts);
    expect(FeeDemand::count())->toBe($demands);
});

it('puts the bus on the children whose record says they need it, and on nobody else', function () {
    $transport = FeeStructure::where('code', 'TRANSPORT')->first();

    // An add-on is reached by being given, never by matching a class, so a
    // child who does not ride the bus cannot pick it up by sitting in the
    // wrong classroom.
    expect($transport)->not->toBeNull();
    expect($transport->is_addon)->toBeTrue();
    expect($transport->versions()->published()->first()->scopes()->count())->toBe(0);

    $riders = FeeAssignment::query()
        ->whereHas('version.structure', fn ($q) => $q->where('code', 'TRANSPORT'))
        ->active()
        ->pluck('student_id');

    $marked = Student::where('needs_transport', true)->whereHas('enrollments')->pluck('id');

    expect($riders->count())->toBeGreaterThan(0);
    expect($riders->sort()->values()->all())->toBe($marked->sort()->values()->all());
});

it('grants the concession the admission form recorded, including RTE', function () {
    $rte = Student::where('is_rte', true)->whereHas('enrollments')->first();

    expect($rte)->not->toBeNull();

    $grant = FeeConcessionGrant::where('student_id', $rte->id)->first();

    expect($grant)->not->toBeNull();
    expect($grant->concession->code)->toBe('RTE');

    // Every child carrying a concession_type at admission is answered for -
    // either granted, or deliberately left pending an approval.
    $recorded = Student::whereNotNull('concession_type_id')->whereHas('enrollments')->pluck('id');
    $granted = FeeConcessionGrant::whereIn('student_id', $recorded)->distinct()->pluck('student_id');

    expect($granted->count())->toBe($recorded->count());
});

it('leaves fees:check with nothing to report', function () {
    // The seeder's real test: run the coverage report over what it built and
    // find no child on the roll who nobody is going to bill.
    $this->artisan('fees:check')
        ->expectsOutputToContain('Nothing outstanding')
        ->assertSuccessful();
});

it('grants nobody a second copy of the same concession when it runs again', function () {
    $grants = FeeConcessionGrant::count();
    $assignments = FeeAssignment::count();

    $this->seed(FeeSeeder::class);

    expect(FeeConcessionGrant::count())->toBe($grants);
    expect(FeeAssignment::count())->toBe($assignments);
});
