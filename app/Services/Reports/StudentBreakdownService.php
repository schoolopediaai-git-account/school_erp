<?php

namespace App\Services\Reports;

use App\Models\Student;
use App\Models\User;
use App\Services\IncompleteDataService;
use App\Services\Reports\Breakdowns\Breakdowns;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reports -> Students · class-wise: the students on this session's roll split
 * by one detail - gender, category, religion and the other lists a school
 * sorts a class by - class by class or section by section, and the students
 * behind every count (ADR-002 - the screen holds filters and calls this).
 *
 * Only details that split a class into groups are offered (owner,
 * 2026-10-31): never a photograph, a date of birth, an Aadhaar number or RTE
 * - whether those are filled in is Students -> Incomplete data's question.
 *
 * Who is counted is IncompleteDataService::roll(): live students with an
 * ACTIVE enrolment this session, narrowed by TeachingScope for a teacher. So
 * every total here is the "On roll" figure of Incomplete data.
 *
 * A value is a string key: the lookup id, or 'blank' for nobody picked yet.
 */
class StudentBreakdownService
{
    public const BLANK = 'blank';

    /**
     * The details a class is split by: key => [lookup type, column]. The
     * column is the student's own, or this session's enrolment (stream,
     * house). Their labels are in details().
     */
    private const DETAILS = [
        'gender' => ['gender', 'students.gender_id'],
        'category' => ['category', 'students.category_id'],
        'religion' => ['religion', 'students.religion_id'],
        'mother_tongue' => ['mother_tongue', 'students.mother_tongue_id'],
        'admission_type' => ['admission_type', 'students.admission_type_id'],
        'stream' => ['stream', 'enrollments.stream_id'],
        'house' => ['house', 'enrollments.house_id'],
        'board' => ['board', 'students.board_id'],
        'blood_group' => ['blood_group', 'students.blood_group_id'],
    ];

    public function __construct(
        private readonly IncompleteDataService $incomplete,
        private readonly LookupCatalogue $catalogue,
        private readonly SchoolContext $context,
    ) {}

    /** @return array<string, string> detail key => label, for the Detail dropdown */
    public static function details(): array
    {
        return [
            'gender' => __('Gender'),
            'category' => __('Category'),
            'religion' => __('Religion'),
            'mother_tongue' => __('Mother tongue'),
            'admission_type' => __('Admission type'),
            'stream' => __('Stream'),
            'house' => __('House'),
            'blood_group' => __('Blood group'),
        ];
    }

    public static function exists(?string $detail): bool
    {
        return $detail !== null && isset(self::DETAILS[$detail]);
    }

    /**
     * The values a detail splits into, in the school's order, "Not filled"
     * last.
     *
     * @return array<string, string> value key => label
     */
    public function values(string $detail): array
    {
        [$lookup] = self::DETAILS[$detail];
        $values = [];

        // The board list is the school's own boards, as on the form.
        $options = $detail === 'board'
            ? ($this->context->school()?->offeredBoards() ?: $this->catalogue->options('board'))
            : $this->catalogue->options($lookup);

        foreach ($options as $code => $label) {
            $id = $this->catalogue->find($lookup, (string) $code);

            if ($id !== null) {
                $values[(string) $id] = $label;
            }
        }

        return $values + [self::BLANK => __('Not filled')];
    }

    /**
     * The values to show for these counts: values(), plus any value a
     * student holds that the list no longer offers (a retired blood group,
     * a board the school stopped) - a count must never vanish because its
     * label was switched off. "Not filled" stays last.
     *
     * @param  array<int, array<string, int>>  $counts
     * @return array<string, string>
     */
    public function columns(string $detail, array $counts): array
    {
        $values = $this->values($detail);
        $blank = [self::BLANK => $values[self::BLANK]];
        unset($values[self::BLANK]);

        foreach ($counts as $byValue) {
            foreach (array_keys($byValue) as $key) {
                $key = (string) $key;

                if (! isset($values[$key]) && $key !== self::BLANK) {
                    $values[$key] = $this->catalogue->label((int) $key) ?? __('Other');
                }
            }
        }

        return $values + $blank;
    }

    /**
     * How many students hold each value, group by group: one grouped query,
     * never one per cell.
     *
     * @param  'class'|'section'  $by
     * @return array<int, array<string, int>> class or section id (0 = no section) => value key => students
     */
    public function counts(?User $for, string $detail, ?int $classId, ?int $sectionId, string $by = 'class'): array
    {
        $group = $by === 'section' ? 'enrollments.section_id' : 'enrollments.school_class_id';
        [, $column] = self::DETAILS[$detail];
        $counts = [];

        $rows = $this->incomplete->roll($for, $classId, $sectionId)
            ->toBase()
            ->selectRaw("{$group} as grp, {$column} as val, count(*) as students")
            ->groupBy($group, $column)
            ->get();

        foreach ($rows as $row) {
            $key = $row->val === null ? self::BLANK : (string) (int) $row->val;
            $counts[(int) $row->grp][$key] = ($counts[(int) $row->grp][$key] ?? 0) + (int) $row->students;
        }

        return $counts;
    }

    /**
     * The students holding one value, in class, section and roll order (as
     * Incomplete data lists them).
     *
     * @return Builder<Student>
     */
    public function students(?User $for, string $detail, string $value, ?int $classId, ?int $sectionId): Builder
    {
        [, $column] = self::DETAILS[$detail];
        $query = $this->incomplete->roll($for, $classId, $sectionId);

        if ($value === self::BLANK) {
            $query->whereNull($column);
        } elseif (ctype_digit($value)) {
            $query->where($column, (int) $value);
        } else {
            $query->whereRaw('1 = 0');
        }

        return Breakdowns::inListOrder($query);
    }
}
