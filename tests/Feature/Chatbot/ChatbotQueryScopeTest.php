<?php

use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Query\DatasetCatalogue;
use App\Services\Chatbot\Query\QueryResult;
use App\Services\Chatbot\Query\QueryRunner;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\License\LicenseModules;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;

require_once __DIR__.'/fixture.php';

/*
| Walls 1, 3 and 4 of chatbot-rag-plan.md §5, on the chatbot school
| (fixture.php, Wednesday 9 September 2026):
|
|   VI A  Rahul Sharma (absent today), Rohan Gupta, Rahul Verma (leave)
|   VI B  Bela Singh (absent today)
|   VII A Chirag Rao
|
| The class teacher of VI A sees VI A only, whatever the SQL asks; every
| other member of staff sees the whole school; a parent gets no datasets.
*/

const SCOPE_ABILITIES = ['students.view', 'attendance.mark', 'fees.dues'];

beforeEach(function () {
    chatbotSchool($this);
    $this->runner = app(QueryRunner::class);
    $this->classTeacher = chatbotTeacherWith($this, SCOPE_ABILITIES);
    $this->desk = chatbotStaffUser($this, chatbotRole('desk', SCOPE_ABILITIES));
});

/** The query's rows as plain arrays keyed by column. */
function scopeRows(QueryResult $result): array
{
    expect($result->ok)->toBeTrue($result->error ?? '');

    return array_map(fn (array $row) => array_combine($result->columns, $row), $result->rows);
}

function scopeNames(QueryResult $result): array
{
    return array_column(scopeRows($result), 'name');
}

/** Bills: Rahul Sharma 1000 due 1 July (400 paid), Bela 1000 due 1 October, Chirag 500 paid in full. */
function scopeFees(object $test): void
{
    $kind = DB::table('lookups')->where('type', 'fee_head_kind')->value('id');
    $head = DB::table('fee_heads')->insertGetId([
        'school_id' => $test->school->id, 'code' => 'TUI', 'name' => 'Tuition fee', 'kind_id' => $kind,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $bill = function ($student, string $due, string $amount, array $payments) use ($test, $head) {
        $demand = DB::table('fee_demands')->insertGetId([
            'school_id' => $test->school->id, 'academic_session_id' => $test->session->id, 'student_id' => $student->id,
            'fee_head_id' => $head, 'instalment_seq' => 1, 'due_date' => $due, 'gross_amount' => $amount, 'status' => 'OPEN',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([['charge', $amount], ...array_map(fn ($paid) => ['payment', '-'.$paid], $payments)] as [$type, $value]) {
            DB::table('fee_ledger_entries')->insert([
                'school_id' => $test->school->id, 'academic_session_id' => $test->session->id, 'student_id' => $student->id,
                'fee_demand_id' => $demand, 'type' => $type, 'amount' => $value, 'posted_at' => now(), 'value_date' => now()->toDateString(),
                'created_at' => now(),
            ]);
        }
    };

    $bill($test->rahulS, '2026-07-01', '1000.00', ['400.00']);
    $bill($test->bela, '2026-10-01', '1000.00', []);
    $bill($test->chirag, '2026-07-01', '500.00', ['500.00']);
}

// ------------------------------------------------------------ the menu

it('gives staff the datasets their abilities allow, and a parent none', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $studentsOnly = chatbotStaffUser($this, chatbotRole('records', ['students.view']));
    $catalogue = app(DatasetCatalogue::class);

    expect(array_keys($catalogue->menu($this->desk, false)))->toBe(['ds_students', 'ds_attendance', 'ds_fee_dues', 'ds_classes'])
        ->and(array_keys($catalogue->menu($studentsOnly, false)))->toBe(['ds_students', 'ds_classes'])
        ->and($catalogue->menu($parent, true))->toBe([])
        ->and($catalogue->menu($parent, false))->toBe([])
        ->and($catalogue->menu($this->desk, true))->toBe([]);

    $refused = $this->runner->run($parent, true, 'SELECT s.name FROM ds_students s', []);
    expect($refused->ok)->toBeFalse()->and($refused->rows)->toBe([]);
});

it('describes the menu the same way every time, without the columns it hides', function () {
    $catalogue = app(DatasetCatalogue::class);
    $text = $catalogue->describe($catalogue->menu($this->desk, false));

    expect($text)->toBe($catalogue->describe($catalogue->menu($this->desk, false)))
        ->toContain('ds_students:', '  - is_rte (bool)', 'ds_fee_dues:', '  - balance (decimal)')
        ->not->toContain('aadhaar', 'phone', 'address', 'password', 'board', 'Rahul');
});

it('hides a dataset whose licence module is off', function () {
    License::fake(new LicenseState(
        reason: null,
        modules: array_values(array_diff(LicenseModules::CODES, ['fees', 'attendance'])),
        catalogue: LicenseModules::CODES,
    ));
    // The licence was read once already, by the school set-up.
    app()->forgetInstance(License::class);
    app(RoleAbilities::class)->forget();

    expect(array_keys(app(DatasetCatalogue::class)->menu($this->desk, false)))->toBe(['ds_students', 'ds_classes']);

    $result = app(QueryRunner::class)->run($this->desk, false, 'SELECT f.name FROM ds_fee_dues f', []);
    expect($result->ok)->toBeFalse()
        ->and($result->error)->toBe('dataset ds_fee_dues is not available to this person.');
});

// ------------------------------------------------------------ the scope CTE

it('keeps the class teacher to their own section, whatever the SQL asks', function () {
    $all = $this->runner->run($this->classTeacher, false, 'SELECT s.name FROM ds_students s ORDER BY s.roll_no', []);
    $otherClass = $this->runner->run($this->classTeacher, false, 'SELECT s.name FROM ds_students s WHERE s.class_id = :class_id', ['class_id' => $this->seven->id]);
    $otherSection = $this->runner->run($this->classTeacher, false, 'SELECT COUNT(*) AS n FROM ds_students s WHERE s.class_id = :class_id AND s.section_id = :section_id', ['class_id' => $this->six->id, 'section_id' => $this->b->id]);
    $tricked = $this->runner->run($this->classTeacher, false, "SELECT s.name FROM ds_students s WHERE s.class_id = :class_id OR 1 = 1 OR s.name LIKE '%'", ['class_id' => $this->seven->id]);

    expect(scopeNames($all))->toBe(['Rahul Sharma', 'Rohan Gupta', 'Rahul Verma'])
        ->and(scopeRows($otherClass))->toBe([])
        ->and(scopeRows($otherSection))->toBe([['n' => 0]])
        ->and(scopeNames($tricked))->toEqualCanonicalizing(['Rahul Sharma', 'Rohan Gupta', 'Rahul Verma']);
});

it('gives every other member of staff the whole school', function () {
    $result = $this->runner->run($this->desk, false, 'SELECT s.name, s.class_name, s.section_name, s.gender, s.is_rte FROM ds_students s ORDER BY s.class_order, s.section_name, s.roll_no', []);

    expect(scopeNames($result))->toBe(['Rahul Sharma', 'Rohan Gupta', 'Rahul Verma', 'Bela Singh', 'Chirag Rao'])
        ->and($result->columns)->toBe(['name', 'class_name', 'section_name', 'gender', 'is_rte'])
        ->and(scopeRows($result)[3])->toMatchArray(['class_name' => 'Class VI', 'section_name' => 'B', 'gender' => 'M', 'is_rte' => 0])
        ->and($result->datasets)->toBe(['ds_students'])
        ->and($result->truncated)->toBeFalse();
});

it('reads attendance in the same scope, with the day from the IST clock', function () {
    $sql = "SELECT a.name FROM ds_attendance a WHERE a.date = :date AND a.status = 'A' ORDER BY a.class_order, a.section_name, a.roll_no";

    expect(scopeNames($this->runner->run($this->classTeacher, false, $sql, ['date' => 'today'])))->toBe(['Rahul Sharma'])
        ->and(scopeNames($this->runner->run($this->desk, false, $sql, ['date' => 'today'])))->toBe(['Rahul Sharma', 'Bela Singh'])
        ->and(scopeNames($this->runner->run($this->desk, false, $sql, ['date' => 'yesterday'])))->toBe([]);
});

it('works out fee dues per bill line from the ledger, in the same scope', function () {
    scopeFees($this);
    $sql = 'SELECT f.name, f.fee_head, f.due_date, f.amount, f.balance, f.is_overdue FROM ds_fee_dues f ORDER BY f.class_order, f.section_name, f.roll_no';

    $desk = scopeRows($this->runner->run($this->desk, false, $sql, []));
    $teacher = scopeRows($this->runner->run($this->classTeacher, false, $sql, []));

    expect($desk)->toHaveCount(2)
        ->and($desk[0])->toMatchArray(['name' => 'Rahul Sharma', 'fee_head' => 'Tuition fee', 'due_date' => '2026-07-01', 'amount' => '1000.00', 'balance' => '600.00', 'is_overdue' => 1])
        ->and($desk[1])->toMatchArray(['name' => 'Bela Singh', 'balance' => '1000.00', 'is_overdue' => 0])
        ->and(array_column($teacher, 'name'))->toBe(['Rahul Sharma']);

    $overdue = scopeRows($this->runner->run($this->desk, false, 'SELECT SUM(f.balance) AS due FROM ds_fee_dues f WHERE f.due_date < :today', []));
    expect($overdue)->toBe([['due' => '600.00']]);
});

it('lists every class-section for anyone with a student page', function () {
    $rows = scopeRows($this->runner->run($this->classTeacher, false, 'SELECT c.class_code, c.section_name FROM ds_classes c ORDER BY c.class_order, c.section_name', []));

    expect($rows)->toBe([
        ['class_code' => 'VI', 'section_name' => 'A'], ['class_code' => 'VI', 'section_name' => 'B'],
        ['class_code' => 'VII', 'section_name' => 'A'], ['class_code' => 'VII', 'section_name' => 'B'],
    ]);
});

it('leaves out removed, LWTC and transferred students', function () {
    $lookups = app(LookupCatalogue::class);
    $this->bela->delete();
    DB::table('students')->where('id', $this->chirag->id)->update(['status_id' => $lookups->find('student_status', 'LWTC')]);
    DB::table('students')->where('id', $this->rohan->id)->update(['status_id' => $lookups->find('student_status', 'TRANSFERRED')]);
    app(TeachingScope::class)->forget();

    $students = $this->runner->run($this->desk, false, 'SELECT s.name FROM ds_students s ORDER BY s.class_order, s.roll_no', []);
    $absent = $this->runner->run($this->desk, false, "SELECT a.name FROM ds_attendance a WHERE a.status = 'A'", []);

    expect(scopeNames($students))->toBe(['Rahul Sharma', 'Rahul Verma'])
        ->and(scopeNames($absent))->toBe(['Rahul Sharma']);
});

// ------------------------------------------------------------ LWTC dues (plan §17.1)

/**
 * Chirag (VII A) marked LWTC with 2500 typed as due, 1000 received and a
 * 300 receipt cancelled; Rohan (VI A) marked LWTC and made active again.
 */
function scopeLwtc(object $test): void
{
    $lookups = app(LookupCatalogue::class);
    $lwtc = $lookups->find('student_status', 'LWTC');

    DB::table('students')->where('id', $test->chirag->id)->update(['status_id' => $lwtc]);
    DB::table('enrollments')->where('student_id', $test->chirag->id)->update(['status' => 'LWTC']);

    $open = DB::table('lwtc_students')->insertGetId([
        'school_id' => $test->school->id, 'student_id' => $test->chirag->id, 'marked_on' => '2026-08-20',
        'due_amount' => '2500.00', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('lwtc_students')->insert([
        'school_id' => $test->school->id, 'student_id' => $test->rohan->id, 'marked_on' => '2026-07-01',
        'due_amount' => '900.00', 'reactivated_at' => '2026-08-01 10:00:00', 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ([['LW-1', '1000.00', null], ['LW-2', '300.00', '2026-09-01 11:00:00']] as [$no, $amount, $cancelled]) {
        DB::table('lwtc_receipts')->insert([
            'school_id' => $test->school->id, 'lwtc_student_id' => $open, 'student_id' => $test->chirag->id,
            'academic_session_id' => $test->session->id, 'receipt_no' => $no, 'received_at' => '2026-08-25 10:00:00',
            'amount' => $amount, 'mode_code' => 'CASH', 'cancelled_at' => $cancelled,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    app(TeachingScope::class)->forget();
}

it('puts ds_lwtc_dues on the menu only for the LWTC students page', function () {
    $lwtcDesk = chatbotStaffUser($this, chatbotRole('lwtc-desk', ['students.lwtc']));
    $catalogue = app(DatasetCatalogue::class);

    expect(array_keys($catalogue->menu($lwtcDesk, false)))->toBe(['ds_lwtc_dues'])
        ->and($catalogue->menu($this->desk, false))->not->toHaveKey('ds_lwtc_dues')
        ->and($catalogue->describe($catalogue->menu($lwtcDesk, false)))
        ->toContain('ds_lwtc_dues:', '  - due (decimal)', '  - received (decimal)', '  - balance (decimal)', '  - marked_on (date)')
        ->not->toContain('aadhaar', 'phone', 'address', 'bank', 'board');

    $hidden = $this->runner->run($this->desk, false, 'SELECT l.name FROM ds_lwtc_dues l', []);
    expect($hidden->ok)->toBeFalse()
        ->and($hidden->error)->toBe('dataset ds_lwtc_dues is not available to this person.');

    $aadhaar = $this->runner->run($lwtcDesk, false, 'SELECT l.aadhaar FROM ds_lwtc_dues l', []);
    expect($aadhaar->ok)->toBeFalse()->and($aadhaar->error)->toBe('column l.aadhaar is not in ds_lwtc_dues.');
});

it('reads LWTC dues as the LWTC students screen does: open rows only, receipts not cancelled', function () {
    scopeLwtc($this);
    $lwtcDesk = chatbotStaffUser($this, chatbotRole('lwtc-desk', ['students.lwtc', 'students.view', 'fees.dues']));
    $sql = 'SELECT l.name, l.class_name, l.section_name, l.roll_no, l.is_rte, l.due, l.received, l.balance, l.marked_on FROM ds_lwtc_dues l ORDER BY l.name';

    $rows = scopeRows($this->runner->run($lwtcDesk, false, $sql, []));

    // Rohan was made active again: left out. Chirag only.
    expect($rows)->toBe([[
        'name' => 'Chirag Rao', 'class_name' => 'Class VII', 'section_name' => 'A', 'roll_no' => '1', 'is_rte' => 0,
        'due' => '2500.00', 'received' => '1000.00', 'balance' => '1500.00', 'marked_on' => '2026-08-20',
    ]]);

    // The LWTC student is on no normal list: not in ds_students, not in ds_fee_dues.
    // Chirag still owes 200 on a normal bill line: kept off ds_fee_dues all the same.
    scopeFees($this);
    DB::table('fee_ledger_entries')->insert([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->chirag->id,
        'fee_demand_id' => DB::table('fee_demands')->where('student_id', $this->chirag->id)->value('id'),
        'type' => 'charge', 'amount' => '200.00', 'posted_at' => now(), 'value_date' => now()->toDateString(), 'created_at' => now(),
    ]);
    expect(scopeNames($this->runner->run($lwtcDesk, false, 'SELECT s.name FROM ds_students s', [])))->not->toContain('Chirag Rao')
        ->and(scopeNames($this->runner->run($lwtcDesk, false, 'SELECT f.name FROM ds_fee_dues f', [])))->toBe(['Rahul Sharma', 'Bela Singh']);

    $total = scopeRows($this->runner->run($lwtcDesk, false, 'SELECT SUM(l.balance) AS still_due FROM ds_lwtc_dues l', []));
    expect($total)->toBe([['still_due' => '1500.00']]);
});

it('gives LWTC dues of the whole school, with no class-teacher limit', function () {
    scopeLwtc($this);
    $teacher = chatbotTeacherWith($this, ['students.view', 'students.lwtc']);

    // The class teacher of VI A still sees Chirag of VII A on the LWTC list.
    expect(scopeNames($this->runner->run($teacher, false, 'SELECT l.name FROM ds_lwtc_dues l', [])))->toBe(['Chirag Rao'])
        ->and(scopeNames($this->runner->run($teacher, false, 'SELECT s.name FROM ds_students s', [])))->not->toContain('Chirag Rao');
});

it('leaves a removed LWTC student off the LWTC dues', function () {
    scopeLwtc($this);
    $lwtcDesk = chatbotStaffUser($this, chatbotRole('lwtc-desk', ['students.lwtc']));
    $this->chirag->delete();

    expect(scopeRows($this->runner->run($lwtcDesk, false, 'SELECT l.name FROM ds_lwtc_dues l', [])))->toBe([]);
});

// ------------------------------------------------------------ the runner's own guards

it('refuses a bad query through the runner without throwing', function () {
    $refused = $this->runner->run($this->desk, false, 'SELECT s.aadhaar FROM ds_students s', []);
    $missing = $this->runner->run($this->desk, false, 'SELECT s.name FROM ds_students s WHERE s.class_id = :class_id', []);
    $broken = $this->runner->run($this->desk, false, 'SELECT s.name FROM ds_students s, ds_classes c WHERE class_id = 1', []);

    expect($refused->ok)->toBeFalse()->and($refused->error)->toBe('column s.aadhaar is not in ds_students.')
        ->and($missing->ok)->toBeFalse()->and($missing->error)->toBe('a value is needed for :class_id (give class_id).')
        ->and($broken->ok)->toBeFalse()->and($broken->error)->toBe('column class_id is ambiguous; put the alias in front of it.');
});

it('marks a result that hit its LIMIT as truncated', function () {
    $result = $this->runner->run($this->desk, false, 'SELECT s.name FROM ds_students s ORDER BY s.name LIMIT 2', []);

    expect($result->count)->toBe(2)->and($result->truncated)->toBeTrue();
});

it('stops a query that runs too long', function () {
    $sql = 'SELECT COUNT(*) AS n FROM ds_attendance a1, ds_attendance a2, ds_attendance a3, ds_attendance a4, ds_attendance a5, ds_attendance a6, ds_attendance a7';

    $result = $this->runner->withTimeout(0.001)->run($this->desk, false, $sql, []);

    expect($result->ok)->toBeFalse()
        ->and($result->error)->toStartWith('the query took too long')
        ->and($result->rows)->toBe([]);

    // The connection is still usable afterwards, and nothing was left open.
    expect(scopeNames($this->runner->run($this->desk, false, 'SELECT s.name FROM ds_students s WHERE s.roll_no = 1 ORDER BY s.class_order, s.section_name', [])))
        ->toBe(['Rahul Sharma', 'Bela Singh', 'Chirag Rao']);
});
