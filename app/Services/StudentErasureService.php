<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Jobs\RefreshExamResults;
use App\Models\Student;
use App\Models\User;
use App\Services\Accounts\FinancialYearService;
use App\Services\Inventory\StockService;
use App\Support\Content\Words;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Erasing a student for good - not Remove, which only hides the record.
 *
 * Meant for a student entered by mistake: a duplicate, a test entry, a
 * wrong admission. So it is refused the moment anything else in the school
 * points at the student - a fee, a day's attendance, a mark, a certificate,
 * a library book - because those are the records a receipt, a TC or an audit
 * may have to find years later (owner, 2026-10-09).
 *
 * What is the student's own goes with them: the enrolment of this session,
 * their documents and photograph, optional subjects, an unused library
 * membership, and - when no other child of the family is left, removed ones
 * included - the family and its parents.
 */
class StudentErasureService
{
    /**
     * Tables that keep a student on file, and what each is called on screen.
     * Read straight from the table, removed rows included: a cancelled
     * receipt is still a receipt.
     */
    #[Words]
    private const HOLDS = [
        'fee_assignments' => 'fees',
        'fee_demands' => 'fees',
        'fee_ledger_entries' => 'fees',
        'fee_receipts' => 'fee receipts',
        'fee_concession_grants' => 'fee discounts',
        'student_rte_demands' => 'RTE claims',
        // Money received from a student who left without a TC.
        'lwtc_receipts' => 'LWTC receipts',
        'student_attendances' => 'attendance',
        'exam_marks' => 'marks',
        'exam_mark_changes' => 'marks',
        'exam_grades' => 'marks',
        'exam_attendances' => 'exams',
        'exam_seats' => 'exams',
        'exam_report_notes' => 'exam reports',
        'results' => 'results',
        'result_remarks' => 'results',
        'homework_completions' => 'homework',
        'transfer_certificates' => 'transfer certificate',
        'character_certificates' => 'character certificate',
        'admission_applications' => 'online admission',
        'session_rollover_students' => 'promotion',
        'stock_entries' => 'store',
        'stock_handover_dues' => 'store',
    ];

    /**
     * What each linked table is called in the erase box, in plain words, so
     * nobody has to read a table name.
     */
    #[Words]
    private const NAMES = [
        'fee_assignments' => 'Fee plan given',
        'fee_demands' => 'Fee instalments',
        'fee_ledger_entries' => 'Fee account entries',
        'fee_receipts' => 'Fee receipts',
        'fee_concession_grants' => 'Fee discounts',
        'student_rte_demands' => 'RTE claims',
        'lwtc_receipts' => 'LWTC receipts',
        'student_attendances' => 'Attendance days',
        'exam_marks' => 'Exam marks',
        'exam_mark_changes' => 'Changes to marks',
        'exam_grades' => 'Exam grades',
        'exam_attendances' => 'Exam attendance',
        'exam_seats' => 'Exam seats',
        'exam_report_notes' => 'Report card notes',
        'results' => 'Results',
        'result_remarks' => 'Result remarks',
        'homework_completions' => 'Homework records',
        'transfer_certificates' => 'Transfer certificate',
        'character_certificates' => 'Character certificate',
        'admission_applications' => 'Online admission form',
        'session_rollover_students' => 'Promotion records',
        'stock_entries' => 'Store entries',
        'stock_handover_dues' => 'Store items to hand over',
        'library_issues' => 'Library books issued',
        'library_fines' => 'Library fines',
        'enrollments' => 'Earlier sessions',
        'guardians' => 'Parent app login',
    ];

    /**
     * Vouchers the fee, LWTC and store side post for a student: source_type
     * => the table its source_id is in. Erasing with linked records takes
     * these out of Accounts too.
     */
    private const VOUCHER_SOURCES = [
        'fee_receipt' => 'fee_receipts',
        'fee_refund' => 'fee_ledger_entries',
        'fee_instalment_refund' => 'fee_refunds',
        'lwtc_receipt' => 'lwtc_receipts',
        'stock_entry' => 'stock_entries',
    ];

    /**
     * Tables erasing with linked records never deletes from. Reaching one
     * means the student's records are tied into other work, so it stops and
     * says where.
     */
    #[Words]
    private const NEVER = [
        'bank_clearances' => 'This money is matched with the bank in Accounts. Take that mark off in Bank reconciliation first.',
        'bank_statement_lines' => 'This money is matched with a bank statement line in Accounts. Take that match off in Bank reconciliation first.',
        'cash_closings' => 'A cash closing in Accounts uses this money. It cannot be erased.',
        'donations' => 'A donation in Accounts is linked to this money. It cannot be erased.',
        'fixed_assets' => 'A fixed asset in Accounts is linked to this money. It cannot be erased.',
        'fixed_asset_depreciations' => 'A fixed asset in Accounts is linked to this money. It cannot be erased.',
        'users' => 'A staff login is linked to these records. It cannot be erased.',
        'schools' => 'The school itself is linked to these records. It cannot be erased.',
    ];

    /** @var array<string, list<array{table: string, column: string, rule: string}>>|null referenced table => foreign keys pointing at it */
    private ?array $foreignKeys = null;

    public function __construct(private ActivityLogger $activity) {}

    /** Only the super admin may erase a student together with everything linked to them. */
    public function mayEraseWithLinks(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    /**
     * Erase a student together with every record linked to them: fees,
     * receipts and their Accounts vouchers, attendance, marks, results,
     * certificates, store and library entries - everything that points at
     * the student, followed down the database's own foreign keys. For the
     * super admin only (owner, 2026-12-16).
     *
     * Refused, and nothing changed, when a voucher sits in a closed financial
     * year or the records reach something that is not the student's own
     * (NEVER).
     *
     * @return array<string, int> table => rows deleted
     */
    public function eraseWithLinks(Student $student, User $by): array
    {
        if (! $this->mayEraseWithLinks($by)) {
            throw new DomainRefusal(__('Only the super admin can erase a student with all linked records.'));
        }

        $name = $student->fullName();
        $admission = $student->admission_no;
        $schoolId = (int) $student->school_id;
        $files = [];
        $rows = [];

        DB::transaction(function () use ($student, &$files, &$rows): void {
            DB::table('students')->where('id', $student->id)->lockForUpdate()->first();

            $roots = [['students', [(int) $student->id], false]];

            // The family goes with its last child, and with it any parent
            // login no other family uses.
            $familyId = $student->family_id;
            $lastOfFamily = $familyId && ! DB::table('students')->where('family_id', $familyId)->where('id', '!=', $student->id)->exists();

            if ($lastOfFamily) {
                $guardians = DB::table('guardians')->where('family_id', $familyId)->get(['id', 'user_id', 'photo_disk', 'photo_path']);

                foreach ($guardians as $guardian) {
                    if ($guardian->photo_path) {
                        $files[] = (object) ['disk' => $guardian->photo_disk, 'path' => $guardian->photo_path];
                    }
                }

                $roots[] = ['guardians', $guardians->pluck('id')->map(fn ($id) => (int) $id)->all(), false];
                $roots[] = ['families', [(int) $familyId], false];

                $logins = DB::table('users')
                    ->join('roles', 'roles.id', '=', 'users.role_id')
                    ->where('roles.code', 'parent')
                    ->whereIn('users.id', $guardians->pluck('user_id')->filter()->all())
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('guardians as other')
                        ->whereColumn('other.user_id', 'users.id')
                        ->where(fn ($w) => $w->whereNull('other.family_id')->orWhere('other.family_id', '!=', $familyId)))
                    ->pluck('users.id')->map(fn ($id) => (int) $id)->all();

                if ($logins !== []) {
                    $roots[] = ['users', $logins, true];
                }
            }

            $rows = $this->linkedRows($roots);
            $this->assertBooksOpen($rows['vouchers'] ?? []);

            $files = array_merge($files, DB::table('student_documents')->where('student_id', $student->id)->get(['disk', 'path'])->all());

            $this->deleteRows($rows);
        });

        foreach ($files as $file) {
            if ($file->disk && $file->path) {
                rescue(fn () => Storage::disk($file->disk)->delete($file->path), report: false);
            }
        }

        // What was worked out from the rows that went: stock in hand, and
        // the class results and ranks.
        if (isset($rows['stock_entries'])) {
            rescue(fn () => app(StockService::class)->rebuildBalances($schoolId), report: true);
        }

        if (isset($rows['exam_marks']) || isset($rows['exam_grades']) || isset($rows['results'])) {
            rescue(fn () => RefreshExamResults::dispatch(), report: true);
        }

        $counts = array_map('count', $rows);
        $this->activity->log('student.erased_with_links', sprintf(
            'Erased %s (%s) for good with all linked records (%d rows)',
            $name,
            $admission,
            array_sum($counts),
        ), subjectLabel: "{$name} ({$admission})");

        return $counts;
    }

    /**
     * Every row that has to go with the roots: whatever points at them by a
     * foreign key that does not simply empty itself (SET NULL), and on down,
     * plus the Accounts vouchers posted for the fee, LWTC and store rows.
     *
     * @param  list<array{0: string, 1: list<int>, 2: bool}>  $roots  table, ids, whether NEVER is waived for this root
     * @return array<string, list<int>> table => ids
     */
    private function linkedRows(array $roots): array
    {
        $fks = $this->foreignKeys();
        $sources = array_flip(self::VOUCHER_SOURCES);
        $rows = [];
        $queue = $roots;

        while ($queue !== []) {
            [$table, $ids, $waived] = array_shift($queue);
            $new = array_values(array_diff(array_unique($ids), $rows[$table] ?? []));

            if ($new === []) {
                continue;
            }

            if (! $waived && isset(self::NEVER[$table])) {
                throw new DomainRefusal(__(self::NEVER[$table]));
            }

            $rows[$table] = array_merge($rows[$table] ?? [], $new);

            foreach (array_chunk($new, 1000) as $chunk) {
                foreach ($fks[$table] ?? [] as $fk) {
                    if ($fk['rule'] === 'SET NULL') {
                        continue;
                    }

                    $children = DB::table($fk['table'])->whereIn($fk['column'], $chunk)->pluck('id')->map(fn ($id) => (int) $id)->all();

                    if ($children !== []) {
                        $queue[] = [$fk['table'], $children, false];
                    }
                }

                if (isset($sources[$table])) {
                    $vouchers = DB::table('vouchers')->where('source_type', $sources[$table])->whereIn('source_id', $chunk)->pluck('id')->map(fn ($id) => (int) $id)->all();

                    if ($vouchers !== []) {
                        $queue[] = ['vouchers', $vouchers, false];
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * A closed financial year keeps its books as they were.
     *
     * @param  list<int>  $voucherIds
     */
    private function assertBooksOpen(array $voucherIds): void
    {
        if ($voucherIds === []) {
            return;
        }

        $years = app(FinancialYearService::class);
        $companies = app(AccountsContext::class);

        foreach (array_chunk($voucherIds, 1000) as $chunk) {
            foreach (DB::table('vouchers')->whereIn('id', $chunk)->get(['company_id', 'school_id', 'voucher_date']) as $voucher) {
                $check = fn () => $years->assertOpen($voucher->voucher_date, (int) $voucher->school_id);
                $voucher->company_id ? $companies->forCompany((int) $voucher->company_id, $check) : $check();
            }
        }
    }

    /**
     * Delete every collected row. The set holds every row that points at
     * another in it, so the order does not matter: foreign key checks are off
     * for the deleting, and the SET NULL links are emptied by hand, as the
     * database would have.
     *
     * @param  array<string, list<int>>  $rows
     */
    private function deleteRows(array $rows): void
    {
        $fks = $this->foreignKeys();

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        try {
            foreach ($rows as $table => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    foreach ($fks[$table] ?? [] as $fk) {
                        if ($fk['rule'] === 'SET NULL') {
                            DB::table($fk['table'])->whereIn($fk['column'], $chunk)->update([$fk['column'] => null]);
                        }
                    }
                }
            }

            foreach ($rows as $table => $ids) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    DB::table($table)->whereIn('id', $chunk)->delete();
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /** @return array<string, list<array{table: string, column: string, rule: string}>> */
    private function foreignKeys(): array
    {
        if ($this->foreignKeys !== null) {
            return $this->foreignKeys;
        }

        $found = DB::select(
            'select k.table_name as child, k.column_name as col, k.referenced_table_name as parent, r.delete_rule as rule
               from information_schema.key_column_usage k
               join information_schema.referential_constraints r
                 on r.constraint_schema = k.table_schema and r.constraint_name = k.constraint_name and r.table_name = k.table_name
              where k.table_schema = ? and k.referenced_table_name is not null and k.referenced_column_name = ?',
            [DB::getDatabaseName(), 'id'],
        );

        $map = [];
        foreach ($found as $fk) {
            $fk = array_change_key_case((array) $fk);
            $map[$fk['parent']][] = ['table' => $fk['child'], 'column' => $fk['col'], 'rule' => strtoupper($fk['rule'])];
        }

        return $this->foreignKeys = $map;
    }

    /**
     * What stops each of these students being erased. A student missing from
     * the answer has nothing in the way.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>> student id => what holds them, on screen
     */
    public function blockers(array $ids): array
    {
        return array_map(
            fn (array $rows) => array_values(array_unique(array_column($rows, 'label'))),
            $this->holdings($ids),
        );
    }

    /**
     * The same answer as blockers(), in detail: every table that holds each
     * student, how many rows it has for them, and what it is called on
     * screen - so the person erasing can see exactly where the student is
     * still linked.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{label: string, name: string, table: string, count: int}>>
     */
    public function holdings(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return [];
        }

        $held = [];
        $hold = function (iterable $counts, string $table, string $what) use (&$held): void {
            foreach ($counts as $id => $count) {
                if ((int) $count > 0) {
                    $held[(int) $id][] = ['label' => __($what), 'name' => __(self::NAMES[$table] ?? ucfirst($what)), 'table' => $table, 'count' => (int) $count];
                }
            }
        };
        $countBy = fn ($query, string $column = 'student_id') => $query
            ->groupBy($column)->selectRaw("{$column} as sid, count(*) as n")->pluck('n', 'sid');

        foreach (self::HOLDS as $table => $what) {
            $hold($countBy(DB::table($table)->whereIn('student_id', $ids)), $table, $what);
        }

        // A library card is theirs; a book given against it is not.
        foreach (['library_issues' => 'library books', 'library_fines' => 'library fines'] as $table => $what) {
            $hold($countBy(DB::table($table)
                ->join('library_members', 'library_members.id', '=', "{$table}.library_member_id")
                ->whereIn('library_members.student_id', $ids), 'library_members.student_id'), $table, $what);
        }

        // This session's enrolment is the admission itself; one from another
        // session means the student has a past here.
        $hold(DB::table('enrollments')->whereIn('student_id', $ids)
            ->groupBy('student_id')->havingRaw('count(*) > 1')
            ->selectRaw('student_id as sid, count(*) - 1 as n')->pluck('n', 'sid'), 'enrollments', 'an earlier session');

        // The family goes with its last child, and a parent who can sign in
        // to the app is not something to take away in passing.
        $hold(DB::table('students')->whereIn('students.id', $ids)
            ->whereNotNull('students.family_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('students as sibling')
                ->whereColumn('sibling.family_id', 'students.family_id')
                ->whereColumn('sibling.id', '!=', 'students.id'))
            ->join('guardians', 'guardians.family_id', '=', 'students.family_id')
            ->whereNotNull('guardians.user_id')
            ->groupBy('students.id')
            ->selectRaw('students.id as sid, count(*) as n')->pluck('n', 'sid'), 'guardians', 'a parent login');

        return $held;
    }

    /**
     * Erase one student for good. Refused, with what holds them, when
     * anything does - checked again here, inside the transaction, so a fee
     * collected while the dialog was open still wins.
     */
    public function erase(Student $student): void
    {
        $name = $student->fullName();
        $admission = $student->admission_no;
        $files = [];

        DB::transaction(function () use ($student, &$files): void {
            DB::table('students')->where('id', $student->id)->lockForUpdate()->first();

            if ($held = $this->blockers([$student->id])[$student->id] ?? null) {
                throw new DomainRefusal(__(':name cannot be erased: they have :records. Remove them instead.', [
                    'name' => $student->fullName(),
                    'records' => implode(', ', $held),
                ]));
            }

            $files = DB::table('student_documents')->where('student_id', $student->id)->get(['disk', 'path'])->all();

            DB::table('student_subjects')->where('student_id', $student->id)->delete();
            DB::table('student_dropped_subjects')->where('student_id', $student->id)->delete();
            DB::table('student_documents')->where('student_id', $student->id)->delete();
            DB::table('library_members')->where('student_id', $student->id)->delete();
            DB::table('enrollments')->where('student_id', $student->id)->delete();

            $familyId = $student->family_id;
            $lastOfFamily = $familyId && ! DB::table('students')->where('family_id', $familyId)->where('id', '!=', $student->id)->exists();

            if ($lastOfFamily) {
                foreach (DB::table('guardians')->where('family_id', $familyId)->whereNotNull('photo_path')->get(['photo_disk', 'photo_path']) as $photo) {
                    $files[] = (object) ['disk' => $photo->photo_disk, 'path' => $photo->photo_path];
                }
            }

            // Guardians still pointing at the student by the older column.
            DB::table('guardians')->where('student_id', $student->id)->update(['student_id' => null]);

            $student->forceDelete();

            if ($lastOfFamily) {
                DB::table('guardians')->where('family_id', $familyId)->delete();
                DB::table('families')->where('id', $familyId)->delete();
            }
        });

        // Files last, once the rows are surely gone: a failed transaction must
        // not leave a record whose photograph has vanished.
        foreach ($files as $file) {
            if ($file->disk && $file->path) {
                rescue(fn () => Storage::disk($file->disk)->delete($file->path), report: false);
            }
        }

        $this->activity->log('student.erased', "Erased {$name} ({$admission}) for good", subjectLabel: "{$name} ({$admission})");
    }
}
