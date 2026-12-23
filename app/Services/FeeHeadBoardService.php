<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

/**
 * A fee head kept to one board (owner, 2026-12-08: "cbse registration fees
 * only cbse board wale student ke liye hi applicable hoga") is billed by
 * FeeHead::appliesTo like every other rule. When the board on a head is set
 * or changed, the students billed the wrong way are billed again by those
 * same rules (FeeLedgerService::rebillForAdmissionChange): an unpaid line of
 * a student on another board is taken off, its entries reversed; a line
 * taken off earlier comes back for a student now on the head's board. A
 * line that has taken money is never touched - it is reported.
 *
 * Only the students whose lines disagree with the board are billed again,
 * and for a short while at a time (a live request is cut at 30 seconds):
 * whoever is left is picked up by the next save of the head.
 */
class FeeHeadBoardService
{
    /** How long one save spends billing students again, in seconds. */
    private const BUDGET_SECONDS = 20;

    public function __construct(private readonly FeeLedgerService $ledger) {}

    /**
     * @return array{students: int, removed: float, removed_lines: int, added: float, added_lines: int, kept_paid: list<string>, left: int}
     */
    public function applyBoard(FeeHead $head, bool $boardChanged = true): array
    {
        $result = ['students' => 0, 'removed' => 0.0, 'removed_lines' => 0, 'added' => 0.0, 'added_lines' => 0, 'kept_paid' => [], 'left' => 0];
        $studentIds = $this->studentsToBillAgain($head, $boardChanged);
        $started = microtime(true);
        $reason = $head->board_id === null
            ? sprintf('%s is now for every board', $head->name)
            : sprintf('%s is for %s', $head->name, $head->boardLabel());

        foreach ($studentIds as $i => $studentId) {
            if (microtime(true) - $started > self::BUDGET_SECONDS) {
                $result['left'] = count($studentIds) - $i;

                break;
            }

            $student = Student::query()->find($studentId);

            if ($student === null) {
                continue;
            }

            $one = $this->ledger->rebillForAdmissionChange($student, $reason);
            $result['students']++;
            $result['removed'] += $one['removed'];
            $result['removed_lines'] += $one['removed_lines'];
            $result['added'] += $one['added'];
            $result['added_lines'] += $one['added_lines'];

            foreach ($one['kept_paid'] as $line) {
                $result['kept_paid'][] = $student->fullName().': '.$line;
            }
        }

        $result['removed'] = round($result['removed'], 2);
        $result['added'] = round($result['added'], 2);

        return $result;
    }

    /**
     * Students in a session still open whose lines on $head disagree with
     * its board: a line standing for a student on another board (or none),
     * or - when the board has just changed - a line taken off for one on
     * its board (taken off for another reason, it simply stays off). With
     * the board as it was, only lines still standing on another board: the
     * ones a save cut short left behind.
     *
     * @return list<int>
     */
    public function studentsToBillAgain(FeeHead $head, bool $boardChanged = true): array
    {
        $open = AcademicSession::query()->get()->reject(fn (AcademicSession $s) => $s->isClosed())->pluck('id')->all();

        if ($open === []) {
            return [];
        }

        $rows = DB::table('fee_demands')
            ->join('students', 'students.id', '=', 'fee_demands.student_id')
            ->where('fee_demands.fee_head_id', $head->id)
            ->whereIn('fee_demands.academic_session_id', $open)
            ->whereNull('students.deleted_at')
            ->select('fee_demands.student_id', 'fee_demands.status', 'students.board_id')
            ->get();

        $ids = [];

        foreach ($rows as $row) {
            $onBoard = $head->forBoard($row->board_id === null ? null : (int) $row->board_id);
            $standing = $row->status !== FeeDemand::CANCELLED;

            if (($standing && ! $onBoard) || ($boardChanged && ! $standing && $onBoard)) {
                $ids[(int) $row->student_id] = true;
            }
        }

        return array_keys($ids);
    }
}
