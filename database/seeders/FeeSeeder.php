<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\FeeStructure;
use App\Models\FeeStructureVersion;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Activity\ActivityContext;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * A school's fees, part way through the year (M08).
 *
 * The point of this seeder is that **every screen in the module has something
 * real to show**: the dues list has aging buckets with people in all of them,
 * the defaulter list is not empty, the collect screen finds a student who owes
 * two quarters, the concession register has a total, and the activity log has
 * a day's work in it.
 *
 * So the money is not spread evenly. Out of every ten students:
 *
 *   - four have paid everything due so far,
 *   - three have paid the first quarter and not the second,
 *   - two have paid nothing at all (these are the 90-day defaulters),
 *   - one has paid part of a quarter, which is what makes the part-payment
 *     allocation visible on a receipt.
 *
 * Concessions go to roughly one student in twelve, which is about what a real
 * school gives, and one of them is left waiting for approval so the register
 * has something in its pending column.
 *
 * Everything goes through the services, never straight into the tables: the
 * seeded data then obeys exactly the same rules as anything a person does, and
 * a bug in the rules shows up here rather than in front of a client.
 *
 * **It is additive, and safe to run again.** Every step creates only what is
 * missing: a band whose structure already exists is left alone, a student who
 * already has an assignment is not billed twice, and money is only collected
 * the first time. That matters because the setup has to follow the school -
 * the first run of this seeder priced `HKG` while the school's class is
 * `UKG`, and twenty children went unbilled until `fees:check` said so. Fixing
 * that should be re-running this, not rebuilding the database.
 *
 * **What the student record asks for is honoured**: `needs_transport` puts a
 * child on the bus fee, `is_rte` and the concession recorded at admission
 * become real concession grants. Those three columns are filled in on the
 * admission form expecting them to mean something.
 */
class FeeSeeder extends Seeder
{
    /** A year's fee per class band. */
    private const BANDS = [
        ['code' => 'PRE', 'name' => 'Pre-primary (Nur–UKG)', 'classes' => ['NUR', 'LKG', 'UKG'], 'tuition' => 43076, 'admission' => 15000],
        ['code' => 'JUNIOR', 'name' => 'Junior (I–V)', 'classes' => ['I', 'II', 'III', 'IV', 'V'], 'tuition' => 45496, 'admission' => 20000],
        ['code' => 'MIDDLE', 'name' => 'Middle (VI–VIII)', 'classes' => ['VI', 'VII', 'VIII'], 'tuition' => 49200, 'admission' => 20000],
        ['code' => 'SENIOR', 'name' => 'Senior (IX–X)', 'classes' => ['IX', 'X'], 'tuition' => 54800, 'admission' => 22000],
        ['code' => 'HIGHER', 'name' => 'Higher secondary (XI–XII)', 'classes' => ['XI', 'XII'], 'tuition' => 62400, 'admission' => 25000],
    ];

    public function run(): void
    {
        $school = School::query()->first();
        $session = AcademicSession::query()->where('is_current', true)->first()
            ?? AcademicSession::query()->latest('starts_on')->first();

        if ($school === null || $session === null) {
            $this->command?->warn('No school or session yet — skipping fees.');

            return;
        }

        app(SchoolContext::class)->useSession($session);
        app(LookupCatalogue::class)->forget();

        // So the demo's activity log says where this came from rather than
        // pretending a person did it on a screen.
        app(ActivityContext::class)->on('demo seed');

        // The office does the setting up; the counter takes the money. Signed
        // in as the admin where there is one, so the activity log and the
        // receipts carry a name - but the seeder still runs without it, which
        // is how a test that only needs the fee data can call it on its own.
        $admin = User::query()->where('email', 'admin@school.test')->first()
            ?? User::query()->first();

        if ($admin !== null) {
            auth()->setUser($admin);
        }

        $fees = app(FeeStructureService::class);

        [$tuition, $admission, $transport] = $this->heads($fees);
        $plan = $this->plan($fees, $session);

        $this->structures($fees, $session, $plan, $tuition, $admission);
        $this->transport($fees, $session, $plan, $transport);

        $this->bill($session);
        $this->transportRiders($session);
        $this->concessions($session);

        // Only the first time: re-running must not collect a term's fees twice.
        if (FeeReceipt::query()->where('academic_session_id', $session->id)->doesntExist()) {
            $this->collect($session);
        } else {
            $this->command?->warn('Receipts already exist — leaving the collection alone.');
        }

        $this->command?->info(sprintf(
            'Fees: %s billed across %d students, %s still outstanding.',
            Money::rupees($this->totalCharged()),
            Enrollment::where('academic_session_id', $session->id)->count(),
            Money::rupees($this->totalOutstanding()),
        ));
    }

    // ---------------------------------------------------------------- setup

    /** @return array{0: FeeHead, 1: FeeHead, 2: FeeHead} */
    private function heads(FeeStructureService $fees): array
    {
        // Found by code first: this seeder is meant to be run again, and a
        // second insert would hit uq_fee_heads_code.
        $make = fn (array $data) => $fees->saveHead(
            $data,
            FeeHead::where('code', $data['code'])->first(),
        );

        return [
            $make(['code' => 'TUITION', 'name' => 'Tuition fee', 'kind_code' => 'TUITION', 'sort_order' => 10]),
            // Charged once, with the first instalment.
            $make(['code' => 'ADMISSION', 'name' => 'Admission fee', 'kind_code' => 'ADMISSION', 'charge_once' => true, 'sort_order' => 20]),
            $make(['code' => 'TRANSPORT', 'name' => 'Bus fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 30]),
        ];
    }

    private function plan(FeeStructureService $fees, AcademicSession $session): FeePlan
    {
        $existing = FeePlan::where('code', 'QUARTERLY')->first();

        // A re-run leaves the plan as it is: once fees are collected on it
        // the service refuses any save, even one that changes nothing.
        $plan = $existing ?? $fees->savePlan([
            'code' => 'QUARTERLY',
            'name' => 'Quarterly',
            'cycle' => FeePlan::QUARTERLY,
        ], $existing);

        // Laid out once. Re-running must not move a due date somebody has
        // already been billed against - the service refuses that anyway.
        if ($plan->instalments()->where('academic_session_id', $session->id)->exists()) {
            return $plan;
        }

        // 20 April, then every three months - the dates a Rajasthan school
        // actually uses, and seven days' grace before a fine starts.
        $fees->generateInstalments(
            $plan,
            $session,
            $session->starts_on->copy()->day(20),
            graceDays: 7,
        );

        return $plan;
    }

    /** @return array<string, FeeStructureVersion> class code => version */
    private function structures(FeeStructureService $fees, AcademicSession $session, FeePlan $plan, $tuition, $admission): array
    {
        $classes = SchoolClass::query()->get()->keyBy('code');
        $ewsId = app(LookupCatalogue::class)->id('category', 'EWS');

        foreach (self::BANDS as $band) {
            $ids = collect($band['classes'])
                ->map(fn (string $code) => $classes->get($code)?->id)
                ->filter()
                ->values()
                ->all();

            if ($ids === []) {
                continue;
            }

            $structure = $fees->saveStructure([
                'code' => $band['code'],
                'name' => $band['name'],
                'fee_plan_id' => $plan->id,
            ], FeeStructure::where('code', $band['code'])->first());

            $live = $structure->versions()->published()
                ->where('academic_session_id', $session->id)
                ->with('scopes')
                ->latest('effective_from')
                ->first();

            $from = $session->starts_on;

            if ($live !== null) {
                $covered = $live->scopes->pluck('school_class_id')->filter()->all();

                // Already covers the whole band: nothing to do.
                if (array_diff($ids, $covered) === []) {
                    continue;
                }

                // It does not. The live version is frozen the moment anybody
                // was billed on it (ADR-011), so the missing classes are added
                // by publishing a **new** version rather than by editing the
                // old one - which is also the truth: the price list changed on
                // the day the school noticed. Students already billed keep the
                // version their assignment names.
                $from = $live->effective_from->copy()->addDay();

                $this->command?->warn(sprintf(
                    '%s did not cover %s — publishing a new version from %s.',
                    $band['name'],
                    implode(', ', array_map(
                        fn (int $id) => $classes->firstWhere('id', $id)?->name ?? $id,
                        array_values(array_diff($ids, $covered)),
                    )),
                    $from->toDateString(),
                ));
            }

            $version = $fees->draftVersion($structure, $from, $session);

            $fees->setLines($version, [
                ['fee_head_id' => $tuition->id, 'amount' => $band['tuition']],
                ['fee_head_id' => $admission->id, 'amount' => $band['admission'], 'instalment_seq' => 1],
            ]);

            $fees->setScopes($version, array_map(
                fn (int $id) => ['school_class_id' => $id],
                $ids,
            ));

            $fees->publish($version);
        }

        // One exception, so the demo has a more specific scope to show: EWS
        // students in the junior school pay tuition only, at a quarter.
        $juniorIds = collect(self::BANDS[1]['classes'])
            ->map(fn (string $code) => $classes->get($code)?->id)
            ->filter()->values()->all();

        $alreadyEws = FeeStructure::where('code', 'JUNIOR_EWS')->first();

        if ($juniorIds !== [] && $ewsId !== null
            && ! ($alreadyEws?->versions()->published()->where('academic_session_id', $session->id)->exists() ?? false)) {
            $ews = $fees->saveStructure([
                'code' => 'JUNIOR_EWS', 'name' => 'Junior (I–V) · EWS', 'fee_plan_id' => $plan->id,
            ], $alreadyEws);

            $version = $fees->draftVersion($ews, $session->starts_on, $session);
            $fees->setLines($version, [['fee_head_id' => $tuition->id, 'amount' => 11376]]);
            $fees->setScopes($version, array_map(
                fn (int $id) => ['school_class_id' => $id, 'category_code' => 'EWS'],
                $juniorIds,
            ));
            $fees->publish($version);
        }

        return [];
    }

    /**
     * The bus fee, as a price list of its own.
     *
     * Transport cannot be a scope. A scope answers "which class, which
     * category", and `needs_transport` is neither - it is a fact about one
     * child. So the bus is its own structure, scoped to nobody, and assigned
     * by hand to the students whose record asks for it. A student then carries
     * two assignments, which the model allows on purpose.
     */
    private function transport(FeeStructureService $fees, AcademicSession $session, FeePlan $plan, FeeHead $bus): void
    {
        $structure = $fees->saveStructure([
            'code' => 'TRANSPORT',
            'name' => 'Bus fee',
            'fee_plan_id' => $plan->id,
            'is_addon' => true,
        ], FeeStructure::where('code', 'TRANSPORT')->first());

        if ($structure->versions()->published()->where('academic_session_id', $session->id)->exists()) {
            return;
        }

        $version = $fees->draftVersion($structure, $session->starts_on, $session);
        $fees->setLines($version, [['fee_head_id' => $bus->id, 'amount' => 14400]]);

        // No scope at all: an add-on is only ever reached by being assigned.
        $fees->publish($version);
    }

    /** Put the bus fee on the students whose record says they ride. */
    private function transportRiders(AcademicSession $session): void
    {
        $version = FeeStructureVersion::query()
            ->published()
            ->where('academic_session_id', $session->id)
            ->whereHas('structure', fn ($q) => $q->where('code', 'TRANSPORT'))
            ->latest('effective_from')
            ->first();

        if ($version === null) {
            return;
        }

        $ledger = app(FeeLedgerService::class);

        $riders = Student::query()
            ->where('needs_transport', true)
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id))
            ->get();

        foreach ($riders as $student) {
            $assignment = $ledger->assign(
                $student,
                $version,
                FeeAssignment::MANUAL,
                note: 'Bus fee — the student record says they need transport',
            );

            $ledger->raiseDemands($assignment, $session->starts_on);
        }

        if ($riders->isNotEmpty()) {
            $this->command?->info($riders->count().' student(s) put on the bus fee.');
        }
    }

    // -------------------------------------------------------------- billing

    private function bill(AcademicSession $session): void
    {
        $ledger = app(FeeLedgerService::class);
        $billedOn = $session->starts_on->copy();

        $students = Student::query()
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id))
            ->get();

        $this->command?->getOutput()?->progressStart($students->count());

        foreach ($students as $student) {
            $assignment = $ledger->assignByScope($student, $billedOn, $session->id);

            if ($assignment !== null) {
                $ledger->raiseDemands($assignment, $billedOn);
            }

            $this->command?->getOutput()?->progressAdvance();
        }

        $this->command?->getOutput()?->progressFinish();
    }

    // ---------------------------------------------------------- concessions

    /**
     * Concessions, from what the admission form already recorded.
     *
     * The first version of this handed one out to every sixth student, which
     * demonstrates a screen and teaches the school nothing. The student record
     * already says who should get what - `is_rte` and the concession type
     * chosen at admission - and those two columns are filled in expecting the
     * fee module to act on them.
     *
     * A student whose recorded type has no matching rule is left alone rather
     * than guessed at; `fees:check` lists them.
     */
    private function concessions(AcademicSession $session): void
    {
        $service = app(FeeConcessionService::class);

        // Keyed on the school's own `concession_type` vocabulary, so what the
        // admission form recorded maps onto a real rule. A type the school
        // adds later with no rule behind it is reported, never guessed at.
        $rules = [
            'SIBLING' => ['code' => 'SIBLING', 'name' => 'Second child', 'amount' => 6000, 'reason_code' => 'SIBLING', 'requires_approval' => false],
            'STAFF_WARD' => ['code' => 'STAFF', 'name' => 'Staff ward', 'amount' => 20000, 'reason_code' => 'STAFF_WARD', 'requires_approval' => true],
            'SCHOLARSHIP' => ['code' => 'MERIT', 'name' => 'Merit scholarship', 'amount' => 12000, 'reason_code' => 'MERIT', 'requires_approval' => true],
            // RTE is free by law, so the amount covers a junior year in full.
            'RTE' => ['code' => 'RTE', 'name' => 'RTE — free admission', 'amount' => 45496, 'reason_code' => 'EWS', 'requires_approval' => false],
        ];

        $made = [];

        foreach ($rules as $key => $rule) {
            $made[$key] = $service->save($rule, FeeConcession::where('code', $rule['code'])->first());
        }

        $students = Student::query()
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id))
            ->get();

        $granted = 0;
        $unmatched = [];
        $leftPending = false;

        foreach ($students as $student) {
            // An RTE admission is free whatever else the record says.
            $key = $student->is_rte ? 'RTE' : $student->concession_type_code;

            if ($key === null || $key === '') {
                continue;
            }

            $rule = $made[strtoupper($key)] ?? null;

            if ($rule === null) {
                $unmatched[$key] = ($unmatched[$key] ?? 0) + 1;

                continue;
            }

            // Already given. The service refuses a second grant, and rightly -
            // that refusal is for a person clicking twice, not for a seeder
            // that is meant to be run again.
            $already = FeeConcessionGrant::where('student_id', $student->id)
                ->where('academic_session_id', $session->id)
                ->where('fee_concession_id', $rule->id)
                ->exists();

            if ($already) {
                continue;
            }

            $grant = $service->grant($student, $rule, $session->starts_on,
                reason: $student->is_rte ? 'RTE admission' : 'Recorded at admission');

            $granted++;

            if ($grant->status !== FeeConcessionGrant::PENDING) {
                continue;
            }

            // Exactly one is left waiting, so the register's pending column has
            // something in it and the approve button has something to do.
            if ($leftPending) {
                $service->approve($grant);
            }

            $leftPending = true;
        }

        // A school whose roll happens to carry no staff ward and no scholarship
        // gets no pending grant from the records, and the register's approve
        // button has nothing to do. Give one, so the screen demonstrates.
        if (! $leftPending && ! FeeConcessionGrant::where('academic_session_id', $session->id)
            ->where('status', FeeConcessionGrant::PENDING)->exists()) {
            $candidate = $students->first(fn (Student $s) => ! FeeConcessionGrant::where('student_id', $s->id)
                ->where('academic_session_id', $session->id)->exists());

            if ($candidate !== null) {
                $service->grant($candidate, $made['STAFF_WARD'], $session->starts_on, reason: 'Staff ward');
                $granted++;
            }
        }

        if ($granted > 0) {
            $this->command?->info($granted.' concession(s) granted from the student records.');
        }

        foreach ($unmatched as $type => $n) {
            $this->command?->warn("No concession rule matches \"{$type}\" — {$n} student(s) left without one.");
        }
    }

    // ----------------------------------------------------------- collection

    /**
     * Take the money, unevenly.
     *
     * The spread is what makes the dues screen worth looking at: pay everybody
     * in full and the defaulter list is empty, pay nobody and the aging buckets
     * all say the same thing.
     */
    private function collect(AcademicSession $session): void
    {
        $counter = app(FeeCollectionService::class);
        $calculator = app(FeeCalculationService::class);

        $q1 = $session->starts_on->copy()->day(20);
        $q2 = $q1->copy()->addMonthsNoOverflow(3);
        $today = Carbon::parse(now());

        $students = Student::query()
            ->whereHas('enrollments', fn ($q) => $q->where('academic_session_id', $session->id))
            ->get();

        $modes = ['CASH', 'UPI', 'BANK', 'CHEQUE', 'CASH', 'UPI'];

        $this->command?->getOutput()?->progressStart($students->count());

        foreach ($students as $i => $student) {
            $mode = $modes[$i % count($modes)];

            // Fines first, so a part payment clears them the way it would at
            // a real counter.
            $calculator->refresh($student, $today, $session->id);

            match ($i % 10) {
                // Four in ten: everything that has fallen due.
                0, 1, 2, 3 => $this->payDue($counter, $calculator, $student, $q2->isPast() ? $q2 : $q1, $mode),
                // Three in ten: the first quarter only.
                4, 5, 6 => $this->payDue($counter, $calculator, $student, $q1, $mode),
                // One in ten: a part payment, so allocation is visible.
                7 => $this->payPart($counter, $calculator, $student, $q1, $mode),
                // Two in ten: nothing at all. These are the deep defaulters.
                default => null,
            };

            $this->command?->getOutput()?->progressAdvance();
        }

        $this->command?->getOutput()?->progressFinish();
    }

    /** Pay everything that had fallen due by a date. */
    private function payDue($counter, $calculator, Student $student, Carbon $on, string $mode): void
    {
        $owed = collect($calculator->quote($student, $on)['lines'])
            ->filter(fn (array $line) => $line['due_date']->lte($on))
            ->sum('balance');

        if ($owed > 0.004) {
            $counter->collect($student, Money::paise($owed), ['mode_code' => $mode, 'on' => $on->toDateString()]);
        }
    }

    /** Pay roughly half of what is due, so the rest ages. */
    private function payPart($counter, $calculator, Student $student, Carbon $on, string $mode): void
    {
        $owed = collect($calculator->quote($student, $on)['lines'])
            ->filter(fn (array $line) => $line['due_date']->lte($on))
            ->sum('balance');

        if ($owed > 1000) {
            $counter->collect($student, Money::round($owed / 2), ['mode_code' => $mode, 'on' => $on->toDateString()]);
        }
    }

    // --------------------------------------------------------------- totals

    private function totalCharged(): float
    {
        return (float) FeeLedgerEntry::query()
            ->whereIn('type', [FeeLedgerEntry::CHARGE, FeeLedgerEntry::FINE])
            ->sum('amount');
    }

    private function totalOutstanding(): float
    {
        return (float) FeeLedgerEntry::query()->sum('amount');
    }
}
