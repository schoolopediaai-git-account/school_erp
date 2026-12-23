<?php

namespace App\Services\Inventory;

use App\Models\Enrollment;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Student;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/**
 * What the Sell to a student screen reads (M19-26, inventory-module.md
 * §5.3) - finding the student and listing today's sales. Read only: the
 * sale itself is StockService::sell().
 *
 *   classOptions()                   the classes, id => name (ClassSectionOptions)
 *   sectionOptions(classId)          the sections that class runs, id => name
 *   students(classId?, sectionId?, term)  the students to choose from: a class
 *                                    (and section) lists them; two letters of a
 *                                    name or the admission number find them
 *   card(studentId)                  the chosen student: name, admission no,
 *                                    class and section this session
 *   todaysSales(date)                the sales of the day, newest first
 *
 * Class and section are always two separate choices (the app's rule), and
 * only this session's enrolment says which class a student is in.
 */
class SaleCounterService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly StockService $stock,
        private readonly LookupCatalogue $lookups,
    ) {}

    /** @return array<int, string> */
    public function classOptions(): array
    {
        return app(ClassSectionOptions::class)->classes();
    }

    /** @return array<int, string> */
    public function sectionOptions(?int $classId): array
    {
        return app(ClassSectionOptions::class)->sections($classId);
    }

    /**
     * Students enrolled this session: those of the class (and section)
     * chosen, or those whose name or admission number holds what was typed.
     * Nothing until there is a class or two letters to go on.
     *
     * @return list<array{id: int, name: string, admission_no: string, class: string, section: string, rte: bool}>
     */
    public function students(?int $classId, ?int $sectionId, string $term = ''): array
    {
        $term = trim($term);
        $typed = mb_strlen($term) >= 2;

        if (! $typed && $classId === null) {
            return [];
        }

        $sessionId = $this->context->sessionId();
        $like = '%'.$term.'%';

        return Student::query()
            ->whereHas('enrollments', fn ($e) => $e->where('academic_session_id', $sessionId)
                ->when($classId !== null, fn ($e) => $e->where('school_class_id', $classId))
                ->when($sectionId !== null, fn ($e) => $e->where('section_id', $sectionId)))
            ->when($typed, fn ($q) => $q->where(fn ($q) => $q->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('admission_no', 'like', $like)))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass:id,name', 'section:id,name'])])
            ->orderBy('first_name')->orderBy('last_name')
            // A whole section fits on the screen; a typed search is read at a glance.
            ->limit($typed ? 12 : 80)
            ->get()
            ->map(function (Student $s) {
                $enrollment = $s->enrollments->first();

                return [
                    'id' => (int) $s->id,
                    'name' => $s->fullName(),
                    'admission_no' => (string) $s->admission_no,
                    'class' => (string) ($enrollment?->schoolClass?->name ?? ''),
                    'section' => (string) ($enrollment?->section?->name ?? ''),
                    // The RTE badge beside the name (owner, 2026-10-15).
                    'rte' => $s->isRte(),
                ];
            })->values()->all();
    }

    /**
     * The chosen student, with this session's class - null when there is no
     * such student, or they are not enrolled this session.
     *
     * @return array{student: Student, name: string, admission_no: string, class_id: int, class: string, section: string}|null
     */
    public function card(int $studentId): ?array
    {
        $student = Student::query()->find($studentId);
        if ($student === null) {
            return null;
        }

        $enrollment = Enrollment::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $this->context->sessionId())
            ->with(['schoolClass:id,name', 'section:id,name'])
            ->first();

        if ($enrollment === null) {
            return null;
        }

        return [
            'student' => $student,
            'name' => $student->fullName(),
            'admission_no' => (string) $student->admission_no,
            'class_id' => (int) $enrollment->school_class_id,
            'class' => (string) ($enrollment->schoolClass?->name ?? ''),
            'section' => (string) ($enrollment->section?->name ?? ''),
        ];
    }

    /**
     * The day's sales - paid now, added to the fees, handed over against a
     * paid kit, size exchanges - newest first.
     *
     * @return list<array{id: int, number: string, student: string, admission_no: string, items: string, total: string, payment: string, how: string, by: string, reversed: bool, receipt: bool, slip: bool}>
     */
    public function todaysSales(?string $date = null): array
    {
        $entries = $this->stock->entriesOn($date ?? Carbon::today()->toDateString(), [StockEntry::SALE]);
        $entries->load('student');

        return $entries->map(function (StockEntry $e) {
            $items = $e->lines->map(fn (StockEntryLine $l) => $l->variant->label().' × '.self::trim((string) $l->qty));

            return [
                'id' => (int) $e->id,
                'number' => $e->number,
                'student' => (string) ($e->student?->fullName() ?? ''),
                'admission_no' => (string) ($e->student?->admission_no ?? ''),
                'items' => $items->take(3)->implode(', ').($items->count() > 3 ? ' '.__('+:n more', ['n' => $items->count() - 3]) : ''),
                'total' => (string) $e->total_amount,
                'payment' => (string) $e->payment,
                'how' => match ($e->payment) {
                    StockEntry::PAY_NOW => __('Paid · :mode', ['mode' => $this->lookups->label($e->payment_mode_id) ?? __('now')]),
                    StockEntry::PAY_FEE_DUES => __('Added to fees'),
                    StockEntry::PAY_FEES_PAID => __('Paid through fees'),
                    StockEntry::PAY_EXCHANGE => __('Size exchange'),
                    default => '',
                },
                'by' => (string) ($e->creator?->name ?? ''),
                'reversed' => $e->isReversed(),
                'receipt' => $e->payment === StockEntry::PAY_NOW,
                // A handover or an exchange prints a slip with no money.
                'slip' => in_array($e->payment, [StockEntry::PAY_FEES_PAID, StockEntry::PAY_EXCHANGE], true),
            ];
        })->values()->all();
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
