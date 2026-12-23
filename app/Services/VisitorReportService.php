<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Visitor;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Front desk -> Visitor report (gate visitor, owner 2026-11-11): every visit
 * between two dates, narrowed by who the visitor is, why they came, whom
 * they met, the child's class and section, and whether they are still
 * inside.
 *
 * Read-only. The rows on screen, the totals, and the Excel file
 * all come from here, so they never disagree.
 *
 * A parent's child is shown in the class and section they were in on the
 * day of the visit (the enrolment of the session that day falls in), not
 * today's - a report of last March reads as last March.
 */
class VisitorReportService
{
    public const INSIDE = 'inside';

    public const OUT = 'out';

    private const CHUNK = 500;

    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly VisitorService $visitors,
    ) {}

    /** @return array{0: string, 1: string} this month so far, Y-m-d */
    public function defaultRange(): array
    {
        $today = CarbonImmutable::now(VisitorService::TZ);

        return [$today->startOfMonth()->toDateString(), $today->toDateString()];
    }

    /**
     * The filters made safe: dates checked (from never after to), codes and
     * ids kept only when they name something real.
     *
     * @param  array<string, mixed>  $raw
     * @return array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}
     */
    public function normalise(array $raw): array
    {
        [$defaultFrom, $defaultTo] = $this->defaultRange();
        $from = self::date($raw['from'] ?? null) ?? $defaultFrom;
        $to = self::date($raw['to'] ?? null) ?? $defaultTo;

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $type = (string) ($raw['type'] ?? '');
        $purpose = (string) ($raw['purpose'] ?? '');
        $status = (string) ($raw['status'] ?? '');
        $classId = (int) ($raw['class_id'] ?? 0) ?: null;

        return [
            'from' => $from,
            'to' => $to,
            'type' => $this->lookups->find('visitor_type', $type) !== null ? $type : null,
            'purpose' => $this->lookups->find('visit_purpose', $purpose) !== null ? $purpose : null,
            'staff_id' => (int) ($raw['staff_id'] ?? 0) ?: null,
            'class_id' => $classId,
            'section_id' => $classId ? ((int) ($raw['section_id'] ?? 0) ?: null) : null,
            'status' => in_array($status, [self::INSIDE, self::OUT], true) ? $status : null,
        ];
    }

    /**
     * The visits, oldest first, with what a line shows.
     *
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     * @return Builder<Visitor>
     */
    public function query(array $f): Builder
    {
        return $this->base($f)
            ->with([
                'visitorType:id,code,name',
                'purpose:id,code,name',
                'meetStaff:id,first_name,middle_name,last_name',
                'student:id,first_name,middle_name,last_name,admission_no,is_rte,concession_type_id',
                'student.enrollments:id,student_id,academic_session_id,school_class_id,section_id,roll_no',
                'student.enrollments.academicSession:id,starts_on,ends_on',
                'student.enrollments.schoolClass:id,name',
                'student.enrollments.section:id,name',
                'createdBy:id,name',
            ])
            ->orderBy('visited_on')
            ->orderBy('in_at')
            ->orderBy('id');
    }

    /**
     * The figures on top: visits, people, still inside, and the average
     * time inside of the visits marked out.
     *
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     * @return array{visitors: int, people: int, inside: int, average_minutes: ?int}
     */
    public function summary(array $f): array
    {
        $row = $this->base($f)
            ->toBase()
            ->selectRaw('COUNT(*) AS visits')
            ->selectRaw('COALESCE(SUM(people_count), 0) AS people')
            ->selectRaw('COALESCE(SUM(out_at IS NULL), 0) AS inside')
            ->selectRaw('AVG(CASE WHEN out_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, in_at, out_at) END) AS average')
            ->first();

        return [
            'visitors' => (int) ($row->visits ?? 0),
            'people' => (int) ($row->people ?? 0),
            'inside' => (int) ($row->inside ?? 0),
            'average_minutes' => isset($row->average) ? (int) round((float) $row->average) : null,
        ];
    }

    /**
     * The child of a parent's visit, as they were on the day: the enrolment
     * of the session the day falls in, else their latest.
     *
     * @return array{name: string, admission_no: ?string, class: ?string, section: ?string, roll_no: ?string, is_rte: bool}|null
     */
    public function child(Visitor $visit): ?array
    {
        $student = $visit->student;

        if ($student === null) {
            return null;
        }

        $day = $visit->visited_on->toDateString();
        $enrollments = $student->enrollments;

        $enrollment = $enrollments->first(fn (Enrollment $e) => $e->academicSession !== null
            && $e->academicSession->starts_on->toDateString() <= $day
            && $e->academicSession->ends_on->toDateString() >= $day)
            ?? $enrollments->sortByDesc('academic_session_id')->first();

        return [
            'name' => $student->fullName(),
            'admission_no' => $student->admission_no,
            'class' => $enrollment?->schoolClass?->name,
            'section' => $enrollment?->section?->name,
            'roll_no' => $enrollment?->roll_no !== null && $enrollment->roll_no !== '' ? (string) $enrollment->roll_no : null,
            'is_rte' => $student->isRte(),
        ];
    }

    /** "1 h 5 min" - for the average on top. */
    public static function minutesLabel(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }

        return $minutes < 60
            ? __(':m min', ['m' => $minutes])
            : ($minutes % 60 === 0
                ? __(':h h', ['h' => intdiv($minutes, 60)])
                : __(':h h :m min', ['h' => intdiv($minutes, 60), 'm' => $minutes % 60]));
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Date'), __('Name'), __('Mobile'), __('People'), __('Visitor type'), __('Why they came'),
            __('Staff met'), __('Child'), __('Class'), __('Roll no.'), __('RTE'), __('Note'),
            __('In'), __('Out'), __('Time inside (min)'), __('Entered by'),
        ];
    }

    /**
     * One line a visit, in the order of headings().
     *
     * @return list<string|int|null>
     */
    public function line(Visitor $visit): array
    {
        $child = $this->child($visit);

        return [
            $visit->visited_on->format('d/m/Y'),
            $visit->name,
            $visit->mobile,
            $visit->people_count,
            $visit->visitorType?->name,
            $visit->purpose?->name,
            $visit->meetStaff?->fullName(),
            $child['name'] ?? null,
            $child ? self::classLabel($child) : null,
            $child['roll_no'] ?? null,
            $child === null ? null : ($child['is_rte'] ? __('Yes') : __('No')),
            $visit->note,
            $visit->inLabel(),
            $visit->outLabel(),
            $visit->out_at ? $visit->minutesInside() : null,
            $visit->createdBy?->name,
        ];
    }

    /** @param  array{class: ?string, section: ?string}  $child */
    public static function classLabel(array $child): string
    {
        return trim(($child['class'] ?? '').(($child['section'] ?? null) ? ' - '.$child['section'] : '')) ?: '—';
    }

    /**
     * The workbook: the visits, then the figures.
     *
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     */
    public function download(array $f, string $fileName): StreamedResponse
    {
        return response()->streamDownload(fn () => $this->writeWorkbook('php://output', $f), $fileName, ['Content-Type' => Sheet::MIME]);
    }

    /** @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f */
    public function writeWorkbook(string $target, array $f): void
    {
        $summary = $this->summary($f);

        Sheet::writeBook($target, [
            ['name' => __('Visitors'), 'headings' => $this->headings(), 'rows' => $this->lines($f), 'widths' => [2 => 24, 7 => 22, 8 => 22, 12 => 40]],
            ['name' => __('Summary'), 'headings' => [__('What'), __('Figure')], 'rows' => [
                [__('From'), CarbonImmutable::parse($f['from'])->format('d/m/Y')],
                [__('To'), CarbonImmutable::parse($f['to'])->format('d/m/Y')],
                ...array_map(fn (string $line) => [__('Filter'), $line], $this->describe($f)),
                [__('Visitors'), $summary['visitors']],
                [__('People'), $summary['people']],
                [__('Still inside'), $summary['inside']],
                [__('Average time inside'), self::minutesLabel($summary['average_minutes'])],
            ], 'widths' => [1 => 24, 2 => 40]],
        ], letterhead: true);
    }

    /**
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     * @return \Generator<int, list<string|int|null>>
     */
    public function lines(array $f): \Generator
    {
        foreach ($this->query($f)->lazy(self::CHUNK) as $visit) {
            yield $this->line($visit);
        }
    }

    /**
     * The filters in words, for the workbook ("Visitor type:
     * Parent").
     *
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     * @return list<string>
     */
    public function describe(array $f): array
    {
        $lines = [];

        if ($f['type'] !== null) {
            $lines[] = __('Visitor type').': '.$this->lookups->labelFor('visitor_type', $f['type']);
        }

        if ($f['purpose'] !== null) {
            $lines[] = __('Why they came').': '.$this->lookups->labelFor('visit_purpose', $f['purpose']);
        }

        if ($f['staff_id'] !== null) {
            $lines[] = __('Staff met').': '.(Staff::query()->find($f['staff_id'])?->fullName() ?? '—');
        }

        if ($f['class_id'] !== null) {
            $class = SchoolClass::query()->find($f['class_id'])?->name;
            $section = $f['section_id'] ? Section::query()->find($f['section_id'])?->name : null;
            $lines[] = __('Class').': '.$class.($section ? ' - '.$section : '');
        }

        if ($f['status'] !== null) {
            $lines[] = $f['status'] === self::INSIDE ? __('Still inside only') : __('Marked out only');
        }

        return $lines;
    }

    /** @return array<int, string> every member of staff anybody met in the range, and active staff */
    public function staffOptions(): array
    {
        return $this->visitors->staffOptions();
    }

    /**
     * The visits the filters leave, with nothing loaded.
     *
     * @param  array{from: string, to: string, type: ?string, purpose: ?string, staff_id: ?int, class_id: ?int, section_id: ?int, status: ?string}  $f
     * @return Builder<Visitor>
     */
    private function base(array $f): Builder
    {
        return Visitor::query()
            ->whereBetween('visited_on', [$f['from'], $f['to']])
            ->when($f['type'] !== null, fn (Builder $q) => $q->where('visitor_type_id', $this->lookups->find('visitor_type', $f['type']) ?? 0))
            ->when($f['purpose'] !== null, fn (Builder $q) => $q->where('purpose_id', $this->lookups->find('visit_purpose', $f['purpose']) ?? 0))
            ->when($f['staff_id'] !== null, fn (Builder $q) => $q->where('meet_staff_id', $f['staff_id']))
            ->when($f['status'] === self::INSIDE, fn (Builder $q) => $q->whereNull('out_at'))
            ->when($f['status'] === self::OUT, fn (Builder $q) => $q->whereNotNull('out_at'))
            // The child's class and section on the day of the visit. The
            // visit itself is school-scoped; its student's enrolment follows.
            ->when($f['class_id'] !== null, fn (Builder $q) => $q->whereExists(function (QueryBuilder $sub) use ($f) {
                $sub->selectRaw('1')
                    ->from('enrollments')
                    ->join('academic_sessions', 'academic_sessions.id', '=', 'enrollments.academic_session_id')
                    ->whereColumn('enrollments.student_id', 'visitors.student_id')
                    ->whereColumn('academic_sessions.starts_on', '<=', 'visitors.visited_on')
                    ->whereColumn('academic_sessions.ends_on', '>=', 'visitors.visited_on')
                    ->where('enrollments.school_class_id', $f['class_id'])
                    ->when($f['section_id'] !== null, fn (QueryBuilder $s) => $s->where('enrollments.section_id', $f['section_id']));
            }));
    }

    private static function date(mixed $value): ?string
    {
        $value = (string) $value;

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
