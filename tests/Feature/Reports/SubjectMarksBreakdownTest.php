<?php

use App\Models\AcademicSession;
use App\Services\Reports\Breakdowns\SubjectMarksBreakdown;
use App\Support\Context\SchoolContext;

require_once __DIR__.'/ResultBreakdownFixture.php';

/*
| Reports -> Students · class-wise, "Subject marks": the roll split by one
| subject's line on the stored result of one result setup. The fixture is
| described in ResultBreakdownFixture.php.
*/

function subjectFilters(object $t, $subject): array
{
    return ['exam' => (string) $t->setup->id, 'subject' => (string) $subject->id];
}

function subjectIds(object $t, string $value, array $filters, ?int $class = null, ?int $section = null): array
{
    return app(SubjectMarksBreakdown::class)
        ->students($t->admin, $filters, $value, $class, $section)
        ->pluck('id')->map(fn ($id) => (int) $id)->all();
}

describe('with grade scales', function () {
    beforeEach(function () {
        buildResultBreakdownFixture($this);
        $this->breakdown = app(SubjectMarksBreakdown::class);
    });

    it('offers the subjects of the results’ exams and starts on the first with marks', function () {
        $filters = $this->breakdown->filters();

        expect($this->breakdown->key())->toBe('subject')
            ->and(array_keys($filters))->toBe(['exam', 'subject'])
            ->and($filters['subject']['options'])->toEqualCanonicalizing([
                (string) $this->english->id => 'English',
                (string) $this->maths->id => 'Maths',
                (string) $this->art->id => 'Art',
            ])
            ->and($this->breakdown->defaults()['exam'])->toBe((string) $this->setup->id)
            ->and($this->breakdown->defaults()['subject'])->toBe((string) array_key_first($filters['subject']['options']));
    });

    it('lists the subject’s grades in the scale’s order, then Absent and "No marks yet"', function () {
        expect($this->breakdown->values(subjectFilters($this, $this->english)))->toBe([
            'A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D', 'E' => 'E',
            'absent' => 'Absent', 'none' => 'No marks yet',
        ])
            // Art is given directly on the co-scholastic scale.
            ->and($this->breakdown->values(subjectFilters($this, $this->art)))->toBe([
                'A' => 'A', 'B' => 'B', 'C' => 'C', 'absent' => 'Absent', 'none' => 'No marks yet',
            ])
            ->and($this->breakdown->mutedValues())->toBe(['none']);
    });

    it('counts a subject’s grades class by class and section by section, absent apart', function () {
        $english = subjectFilters($this, $this->english);

        // Aarav 90 A, Bela 50 C, Chirag absent, Dev 65 B; Esha has no result.
        $counts = $this->breakdown->counts($this->admin, $english, null, null, 'class');
        expect($counts[$this->eight->id])->toEqualCanonicalizing(['A' => 1, 'C' => 1, 'absent' => 1, 'B' => 1])
            ->and($counts[$this->seven->id])->toBe(['none' => 1]);

        $bySection = $this->breakdown->counts($this->admin, $english, $this->eight->id, null, 'section');
        expect($bySection[$this->a->id])->toEqualCanonicalizing(['A' => 1, 'C' => 1])
            ->and($bySection[$this->b->id])->toEqualCanonicalizing(['absent' => 1, 'B' => 1]);

        // Maths: Dev's mark is missing - "No marks yet", not a grade.
        $maths = $this->breakdown->counts($this->admin, subjectFilters($this, $this->maths), $this->eight->id, null, 'section');
        expect($maths[$this->a->id])->toEqualCanonicalizing(['A' => 1, 'E' => 1])
            ->and($maths[$this->b->id])->toEqualCanonicalizing(['B' => 1, 'none' => 1]);

        $art = $this->breakdown->counts($this->admin, subjectFilters($this, $this->art), null, null, 'class');
        expect($art[$this->eight->id])->toEqualCanonicalizing(['A' => 1, 'B' => 2, 'C' => 1]);
    });

    it('lists the students in a value', function () {
        $english = subjectFilters($this, $this->english);

        expect(subjectIds($this, 'absent', $english))->toBe([$this->chirag->id])
            ->and(subjectIds($this, 'C', $english))->toBe([$this->bela->id])
            ->and(subjectIds($this, 'none', $english))->toBe([$this->esha->id])
            ->and(subjectIds($this, 'none', subjectFilters($this, $this->maths)))->toBe([$this->dev->id, $this->esha->id])
            ->and(subjectIds($this, 'B', subjectFilters($this, $this->art), $this->eight->id, $this->b->id))->toBe([$this->dev->id])
            ->and(subjectIds($this, 'X', $english))->toBe([]);
    });

    it('gives the marks, out of and grade for a page of students', function () {
        $english = subjectFilters($this, $this->english);
        $students = collect([$this->aarav, $this->chirag, $this->esha]);

        $columns = $this->breakdown->listColumns($english, $students);

        expect(array_keys($columns))->toBe(['Marks', 'Out of', 'Grade'])
            ->and($columns['Marks'][$this->aarav->id])->toBe('90')
            ->and($columns['Out of'][$this->aarav->id])->toBe('100')
            ->and($columns['Grade'][$this->aarav->id])->toBe('A')
            ->and($columns['Marks'][$this->chirag->id])->toBe('Absent')
            ->and($columns['Marks'][$this->esha->id])->toBe('—')
            ->and($columns['Grade'][$this->esha->id])->toBe('—');

        $art = $this->breakdown->listColumns(subjectFilters($this, $this->art), collect([$this->aarav]));
        expect($art['Marks'][$this->aarav->id])->toBe('—')->and($art['Grade'][$this->aarav->id])->toBe('A');
    });

    it('puts everybody in "No marks yet" for a result not made yet', function () {
        $filters = ['exam' => (string) unmadeResultSetup($this)->id, 'subject' => (string) $this->english->id];

        expect($this->breakdown->counts($this->admin, $filters, null, null, 'class'))->toBe([
            $this->eight->id => ['none' => 4],
            $this->seven->id => ['none' => 1],
        ]);
    });
});

describe('without a grade scale', function () {
    beforeEach(function () {
        buildResultBreakdownFixture($this, gradeScales: false);
        $this->breakdown = app(SubjectMarksBreakdown::class);
    });

    it('splits into percentage bands', function () {
        $maths = subjectFilters($this, $this->maths);

        expect(array_keys($this->breakdown->values($maths)))->toBe(['p90', 'p75', 'p60', 'p33', 'p0', 'absent', 'none']);

        // Maths: Aarav 80, Bela 20, Chirag 70, Dev missing.
        $counts = $this->breakdown->counts($this->admin, $maths, null, null, 'class');
        expect($counts[$this->eight->id])->toEqualCanonicalizing(['p75' => 1, 'p0' => 1, 'p60' => 1, 'none' => 1])
            ->and(subjectIds($this, 'p0', $maths))->toBe([$this->bela->id]);
    });
});

describe('in another session', function () {
    beforeEach(function () {
        buildResultBreakdownFixture($this);
    });

    it('offers no subjects or exams of a session that has no result setups', function () {
        $old = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2024-25',
            'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false,
        ]);
        $this->admin->forceFill(['academic_session_id' => $old->id])->save();
        $this->actingAs($this->admin);
        app(SchoolContext::class)->forget();

        $filters = app(SubjectMarksBreakdown::class)->filters();

        expect($filters['exam']['options'])->toBe([])
            ->and($filters['subject']['options'])->toBe([]);
    });
});
