<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\GradeScale;
use App\Models\School;
use App\Models\SchoolClass;
use App\Services\AcademicStructureService;
use App\Services\GradeScaleService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;

/*
| Simple grades (docs/design/simple-grades-plan.md, owner 2026-12-05): a scale
| is a list of grades with or without percentages, a subject picks its scale,
| one scale grades totals.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->grades = app(GradeScaleService::class);
    $structure = app(AcademicStructureService::class);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->exam = new Exam(['starts_on' => '2026-09-01']);

    $this->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'pass_percent' => 33]);
    $this->art = $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'pass_percent' => 33]);
    $structure->setResultAs($this->art, 'MARKS_OR_GRADE');
    $this->art->refresh();

    $this->scale = function (string $name, array $bands): GradeScale {
        $scale = $this->grades->create($name);
        $this->grades->saveBands($scale->versions()->first(), $bands);

        return $scale->fresh();
    };
});

it('sets how the grades are given from the bands: with percentages or without', function () {
    $marks = ($this->scale)('A - C', [['grade' => 'A', 'min' => '62'], ['grade' => 'B', 'min' => '32'], ['grade' => 'C', 'min' => '0']]);
    $words = ($this->scale)('Words', [['grade' => 'Good'], ['grade' => 'Fair']]);

    expect($marks->kind)->toBe(GradeScale::BOTH)
        ->and($marks->convertsMarks())->toBeTrue()
        ->and($marks->givesDirectly())->toBeTrue()
        ->and($words->kind)->toBe(GradeScale::DIRECT)
        ->and($words->convertsMarks())->toBeFalse();

    // Some grades with a percentage and some without: refused.
    expect(fn () => $this->grades->saveBands($words->versions()->first(), [['grade' => 'Good', 'min' => '50'], ['grade' => 'Fair']]))
        ->toThrow(DomainRefusal::class);
});

it('grades a subject on its own scale, and a Number subject’s percentage on the total scale', function () {
    $nine = ($this->scale)('A1 - E', [['grade' => 'A1', 'min' => '91'], ['grade' => 'B1', 'min' => '71'], ['grade' => 'E', 'min' => '0']]);
    $three = ($this->scale)('A - C', [['grade' => 'A', 'min' => '62'], ['grade' => 'B', 'min' => '32'], ['grade' => 'C', 'min' => '0']]);
    $words = ($this->scale)('Words', [['grade' => 'Good'], ['grade' => 'Fair']]);

    // Nothing set: no scale (no old uses either).
    expect($this->grades->scaleFor($this->maths, $this->six, true))->toBeNull();

    $this->grades->setForTotal($nine);
    $this->grades->setSubjectScale($this->art, $three->id);
    $this->art->refresh();

    expect($this->grades->totalScale()?->id)->toBe($nine->id)
        ->and($this->grades->scaleFor($this->maths, $this->six, true)?->id)->toBe($nine->id)
        ->and($this->grades->scaleFor($this->art, $this->six)?->id)->toBe($three->id)
        ->and($this->grades->marksVersionFor($this->art, $this->six, $this->exam)?->bandFor(62)?->grade)->toBe('A')
        ->and($this->grades->totalVersionFor($this->maths, $this->six, $this->exam)?->bandFor(95)?->grade)->toBe('A1')
        ->and($this->grades->subjectsUsing($three)->pluck('code')->all())->toBe(['ART']);

    // A Grade subject on a scale without percentages: its marks stay marks.
    $this->grades->setSubjectScale($this->art, $words->id);
    $this->art->refresh();
    expect($this->grades->scaleFor($this->art, $this->six)?->id)->toBe($words->id)
        ->and($this->grades->marksVersionFor($this->art, $this->six, $this->exam))->toBeNull();

    // One total scale at a time, and only one with percentages.
    $this->grades->setForTotal($three);
    expect(GradeScale::where('for_total', true)->pluck('name')->all())->toBe(['A - C']);
    expect(fn () => $this->grades->setForTotal($words))->toThrow(DomainRefusal::class);
});
