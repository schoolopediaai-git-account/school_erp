<?php

/**
 * Exams and marks.
 *
 * How Infix kept them (docs/reference/sophia-marks-register.md):
 *   sm_exam_types            "Term I", "All" ... one set per year         -> exams (name only)
 *   sm_exams                 exam type x class (no data of its own)       -> exam_classes
 *   sm_exam_setups           the "exam titles" of an exam in a class:     -> exam_components (the parts)
 *                            Periodic Test 1 (10), Notebook (5), Term 1 (80);
 *                            subject_marks = a subject's own maximum      -> exam_subjects.marks
 *   sm_exam_marks_registers  one box: student x subject x title           -> exam_marks / exam_grades
 *
 * Mapping decisions:
 *   - An exam is the exam type of a year (exams keep no dates, no publish).
 *     Infix classes XI-Arts / XI-Commerce / XI-Science are one class here, so
 *     their titles merge into one set of parts.
 *   - Theory / practical / IA subjects (ACC-TH + ACC-PR, English Core + English
 *     IA) stay separate subjects, as 10_core made them and as the school's
 *     report cards printed them. Each paper keeps only the parts it was
 *     marked in: ACC-PR is "Practical/IA 20" (Theory set to 0 on its paper),
 *     ACC-TH is "Theory 80". Infix's subject_marks (Physics 70 / 30) become
 *     the paper's own numbers.
 *   - Classes IX-X: the PT title held three tests in marks_data (pt1 out of
 *     10, pt2 out of 80, pt3 out of 10, best two scaled to 5, halved). As this
 *     ERP models it, the tests become their own exams PT-1, PT-2, PT-3 and
 *     All's PT part takes from them (source CARRIED, best of 2). The result is
 *     worked out when read and, by the owner's rule, not rounded up.
 *   - Information Technology's Annual Exam was theory 50 + practical 50 in
 *     marks_data; the total is stored and the paper's own maximum is 100.
 *   - A subject whose boxes are mostly letters is graded: subjects.result_as
 *     = GRADE (category CO_SCHOLASTIC) and its letters go to exam_grades on a
 *     DIRECT grade scale (A-C; A1-B2 in XI-XII). A letter in a subject that is
 *     mostly marks (PED, Value Education in IX-XII) is kept in exam_grades too,
 *     though screens read grades only for graded subjects.
 *   - AB -> absent (never 0). ML (medical leave) -> absent as well: this ERP
 *     has no medical-leave mark. Blank, "-" and "--" were never entered.
 *     Anything else ("10/AB", "1o", "ML/20") is dropped and listed.
 *
 * Left out, with the reason in the log: session 2021-22 (Infix stock trial
 * data on one class, no marks register rows), rows of the marks register
 * whose title no longer exists (exam_id 0), sm_exam_schedules (this ERP
 * keeps no exam dates), sm_exam_attendances / sm_mark_stores /
 * sm_result_stores / custom_result_settings / sm_marks_grades /
 * sm_custom_temporary_results / sm_temporary_meritlists (Infix's stock
 * result flow, used only in the 2021-22 trial or generated caches),
 * sm_marks_registers(+children) (empty), sm_exam_marks_register_logs
 * (every save of a box; exam_mark_changes holds changes, not first entries).
 */

use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

return function (Importer $im): void {
    $now = now()->format('Y-m-d H:i:s');
    $school = $im->schoolId;

    $im->wipe([
        'exam_marks', 'exam_grades', 'exam_mark_sheets', 'exam_mark_changes', 'exam_attendances', 'exam_attendance_days',
        'exam_subjects', 'exam_components', 'exam_classes', 'exam_class_subjects', 'exams',
        'grade_scale_uses', 'grade_bands', 'grade_scale_versions', 'grade_scales',
    ]);

    $mapClass = $im->map('class');
    $mapSubject = $im->map('subject');
    $reg = $im->s('sm_exam_marks_registers');

    // ------------------------------------------------- value classification --
    // One staging row per register box, with the year from its title.
    $rows = $im->s('zz_ex_rows');
    DB::statement("DROP TABLE IF EXISTS {$rows}");
    DB::statement("CREATE TABLE {$rows} (
        id BIGINT PRIMARY KEY, setup_id BIGINT, session_id BIGINT NULL, student_id BIGINT, old_subject BIGINT, subject_id BIGINT NULL,
        v VARCHAR(200) NULL, cls VARCHAR(8), is_pt TINYINT DEFAULT 0, is_tp TINYINT DEFAULT 0, marks_data TEXT NULL,
        created_by BIGINT NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
        KEY (setup_id), KEY (student_id, session_id), KEY (subject_id))");

    $im->run("INSERT INTO {$rows} (id, setup_id, session_id, student_id, old_subject, subject_id, v, cls, is_pt, is_tp, marks_data, created_by, created_at, updated_at)
        SELECT r.id, r.exam_id, st.academic_id, r.student_id, r.subject_id, ms.new_id, TRIM(r.obtained_marks),
            CASE
                WHEN r.obtained_marks IS NULL OR TRIM(r.obtained_marks) IN ('', '-', '--') THEN 'blank'
                WHEN TRIM(r.obtained_marks) REGEXP '^[0-9]+(\\\\.[0-9]+)?$' THEN 'num'
                WHEN UPPER(TRIM(r.obtained_marks)) IN ('AB', 'A.B', 'ABS', 'ABSENT', 'A B') THEN 'ab'
                WHEN UPPER(TRIM(r.obtained_marks)) IN ('ML', '.ML', 'M.L') THEN 'ml'
                WHEN UPPER(TRIM(r.obtained_marks)) IN ('A', 'B', 'C', 'D', 'E', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2') THEN 'grade'
                ELSE 'junk'
            END,
            COALESCE(r.marks_data LIKE '{\"pt1%', 0),
            COALESCE(r.marks_data LIKE '{\"theory%', 0),
            r.marks_data, r.created_by, r.created_at, r.updated_at
        FROM {$reg} r
        LEFT JOIN {$im->s('sm_exam_setups')} st ON st.id = r.exam_id
        LEFT JOIN {$mapSubject} ms ON ms.old_id = r.subject_id");

    // ------------------------------------------------------ graded subjects --
    // Mostly letters across every year -> graded (co-scholastic).
    $graded = array_map(fn ($r) => (int) $r->subject_id, $im->rows("SELECT subject_id FROM {$rows}
        WHERE subject_id IS NOT NULL GROUP BY subject_id HAVING SUM(cls = 'grade') > SUM(cls = 'num')"));
    $coScholastic = $im->lookup('subject_kind', 'CO_SCHOLASTIC');

    if ($graded !== []) {
        DB::table('subjects')->whereIn('id', $graded)->update([
            'result_as' => 'GRADE', 'category' => 'CO_SCHOLASTIC', 'kind_id' => $coScholastic, 'updated_at' => $now,
        ]);
    }
    $gradedSet = array_flip($graded);
    $im->log(count($graded).' subjects are graded (letters in Infix): '.implode(', ', DB::table('subjects')->whereIn('id', $graded)->orderBy('id')->pluck('short_name')->all()));

    // --------------------------------------------------------------- exams ---
    $setups = $im->rows('SELECT st.id, st.academic_id, st.exam_term_id, st.class_id, TRIM(st.exam_title) title, st.exam_mark, st.order_by_exam, st.subject_marks,
            t.title type_title, mc.new_id class_new
        FROM '.$im->s('sm_exam_setups').' st
        JOIN '.$im->s('sm_exam_types')." t ON t.id = st.exam_term_id
        JOIN {$mapClass} mc ON mc.old_id = st.class_id
        WHERE st.academic_id <> 1 AND st.active_status = 1
        ORDER BY st.academic_id, st.exam_term_id, mc.new_id, st.order_by_exam, st.id");
    $skipped = (int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_exam_setups').' WHERE academic_id = 1');
    $im->log("{$skipped} exam titles of 2021-22 left out (Infix trial data, no marks register rows)");

    $ptSetups = array_flip(array_map(fn ($r) => (int) $r->setup_id, $im->rows("SELECT DISTINCT setup_id FROM {$rows} WHERE is_pt = 1")));

    $kind = fn (string $code) => $im->lookup('exam_kind', $code);
    $examIds = [];      // "session|type id" => exam id
    $codesUsed = [];    // session => [code => true]
    $makeExam = function (int $session, string $name, string $code, string $kindCode) use (&$codesUsed, $school, $now, $kind): int {
        $base = $code;
        $n = 2;

        while (isset($codesUsed[$session][$code])) {
            $code = substr($base, 0, 17).'-'.$n++;
        }

        $codesUsed[$session][$code] = true;

        return (int) DB::table('exams')->insertGetId([
            'school_id' => $school,
            'academic_session_id' => $session,
            'name' => $name,
            'code' => $code,
            'kind' => $kindCode,
            'kind_id' => $kind($kindCode),
            'status' => 'DRAFT',
            'created_at' => $now,
            'updated_at' => $now,
            'alive' => 1,
        ]);
    };

    // PT-1, PT-2, PT-3 first in a year that has the IX-X periodic test table.
    $ptSessions = [];
    foreach ($setups as $s) {
        if (isset($ptSetups[(int) $s->id])) {
            $ptSessions[(int) $s->academic_id][(int) $s->class_new] = true;
        }
    }

    $ptExams = [];      // session => [pt1 => id, pt2 => id, pt3 => id]
    $ptMax = ['pt1' => 10, 'pt2' => 80, 'pt3' => 10];
    ksort($ptSessions);

    foreach ($ptSessions as $session => $classes) {
        foreach (['pt1' => 'PT-1', 'pt2' => 'PT-2', 'pt3' => 'PT-3'] as $k => $name) {
            $ptExams[$session][$k] = $makeExam($session, $name, str_replace('-', '', $name), 'PERIODIC_TEST');
        }
    }

    $examCode = fn (string $title) => match (strtoupper($title)) {
        'TERM I' => 'T1',
        'TERM II' => 'T2',
        'HALF YEARLY EXAMINATION' => 'HY',
        'ANNUAL EXAMINATION' => 'AE',
        'PRE-BOARD' => 'PB',
        'ALL' => 'ALL',
        default => substr(preg_replace('/[^A-Z0-9]+/', '', strtoupper($title)), 0, 10) ?: 'EX',
    };
    $examKind = fn (string $title) => str_contains(strtoupper($title), 'PRE') ? 'PRE_BOARD' : 'TERM';

    foreach ($setups as $s) {
        $key = $s->academic_id.'|'.$s->exam_term_id;

        if (! isset($examIds[$key])) {
            $name = trim(preg_replace('/\(\s*\d+\s*\)\s*$/', '', $s->type_title));
            $examIds[$key] = $makeExam((int) $s->academic_id, substr($name, 0, 80), $examCode($name), $examKind($name));
        }
    }

    // ---------------------------------------------------- parts (components) --
    $partFor = function (string $title) use ($im): int {
        $t = strtoupper(preg_replace('/[^A-Za-z]+/', '', $title));
        $code = match (true) {
            str_starts_with($t, 'PERIODICTEST') || $t === 'PT' => 'PERIODIC_TEST',
            str_starts_with($t, 'SUBJECTENRICH') || $t === 'SE' => 'SUBJECT_ENRICH',
            str_starts_with($t, 'NOTEBOOK') => 'NOTEBOOK',
            $t === 'MULTIPLEASSESSMENT' || $t === 'MA' => 'MULTI_ASSESS',
            str_starts_with($t, 'PORT') => 'PORTFOLIO',
            $t === 'THEORY' => 'THEORY',
            str_starts_with($t, 'PRACTICAL') => 'PRACTICAL',
            in_array($t, ['TERM', 'HALFYEARLY', 'ANNUALEXAM', 'PREBOARD'], true) => 'TERM_EXAM',
            default => 'WRITTEN',
        };

        return (int) $im->lookup('mark_part', $code);
    };
    $sourceOf = [];
    foreach ($im->rows("SELECT id, maps_to FROM lookups WHERE type = 'mark_part'") as $l) {
        $sourceOf[(int) $l->id] = $l->maps_to ?: 'INTERNAL';
    }

    $mapPart = $im->makeMap('exam_part', 'exam_id BIGINT, class_id BIGINT, session_id BIGINT, title VARCHAR(60), seq INT, is_pt TINYINT');
    $parts = [];        // "exam|class|TITLE" => component id
    $partMarks = [];    // component id => marks
    $seq = [];          // "exam|class" => last sequence
    $classesOf = [];    // exam id => [class id => true]
    $ownMarks = [];     // component id => [new subject id => marks]  (Infix subject_marks)
    $subjectMap = [];

    foreach ($im->rows("SELECT old_id, new_id FROM {$mapSubject}") as $m) {
        $subjectMap[(int) $m->old_id] = (int) $m->new_id;
    }

    foreach ($setups as $s) {
        $exam = $examIds[$s->academic_id.'|'.$s->exam_term_id];
        $class = (int) $s->class_new;
        $isPt = isset($ptSetups[(int) $s->id]);
        $key = $exam.'|'.$class.'|'.strtoupper($s->title);
        $classesOf[$exam][$class] = true;

        if (! isset($parts[$key])) {
            $partId = $partFor($s->title);
            $seqKey = $exam.'|'.$class;
            $seq[$seqKey] = ($seq[$seqKey] ?? 0) + 1;
            $marks = (int) round((float) $s->exam_mark);

            $parts[$key] = (int) DB::table('exam_components')->insertGetId([
                'school_id' => $school,
                'exam_id' => $exam,
                'school_class_id' => $class,
                'sequence' => $seq[$seqKey],
                'part_id' => $partId,
                'title' => substr($s->title, 0, 60),
                'source' => $isPt ? 'CARRIED' : ($sourceOf[$partId] ?? 'INTERNAL'),
                'marks' => $marks,
                'carried_from' => $isPt ? json_encode(array_values($ptExams[(int) $s->academic_id])) : null,
                'best_of' => $isPt ? 2 : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $partMarks[$parts[$key]] = $marks;
        }

        $component = $parts[$key];
        DB::statement("INSERT INTO {$mapPart} (old_id, new_id, exam_id, class_id, session_id, title, seq, is_pt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$s->id, $component, $exam, $class, $s->academic_id, substr($s->title, 0, 60), $seq[$exam.'|'.$class], $isPt ? 1 : 0]);

        foreach ((array) json_decode((string) $s->subject_marks, true) as $oldSubject => $value) {
            if (isset($subjectMap[(int) $oldSubject]) && is_numeric($value)) {
                $ownMarks[$component][$subjectMap[(int) $oldSubject]] = (int) round((float) $value);
            }
        }
    }

    // The PT tests' own part, one per class that sits them.
    $mapPt = $im->s('zz_map_pt_part');
    DB::statement("DROP TABLE IF EXISTS {$mapPt}");
    DB::statement("CREATE TABLE {$mapPt} (session_id BIGINT, k VARCHAR(4), class_id BIGINT, exam_id BIGINT, component_id BIGINT, PRIMARY KEY (session_id, k, class_id))");
    $periodic = (int) $im->lookup('mark_part', 'PERIODIC_TEST');

    foreach ($ptSessions as $session => $classes) {
        foreach ($ptExams[$session] as $k => $exam) {
            foreach (array_keys($classes) as $class) {
                $classesOf[$exam][$class] = true;
                $component = (int) DB::table('exam_components')->insertGetId([
                    'school_id' => $school, 'exam_id' => $exam, 'school_class_id' => $class, 'sequence' => 1,
                    'part_id' => $periodic, 'title' => 'Periodic Test', 'source' => 'INTERNAL', 'marks' => $ptMax[$k],
                    'carried_from' => null, 'best_of' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $partMarks[$component] = $ptMax[$k];
                DB::statement("INSERT INTO {$mapPt} VALUES (?, ?, ?, ?, ?)", [$session, $k, $class, $exam, $component]);
            }
        }
    }

    $classRows = [];
    foreach ($classesOf as $exam => $classes) {
        foreach (array_keys($classes) as $class) {
            $classRows[] = ['school_id' => $school, 'exam_id' => $exam, 'school_class_id' => $class, 'own_subjects' => 0, 'created_at' => $now, 'updated_at' => $now];
        }
    }
    $im->insert('exam_classes', $classRows);

    $im->log(DB::table('exams')->count().' exams, '.count($classRows).' exam classes, '.DB::table('exam_components')->count().' parts');

    // ------------------------------------------------------------ marks -----
    // Section and class of the year from the student's enrollment.
    $marksIn = $im->run("INSERT INTO exam_marks (school_id, exam_id, school_class_id, section_id, subject_id, student_id, exam_component_id, marks, is_absent, entered_by, created_at, updated_at)
        SELECT {$school}, p.exam_id, p.class_id, e.section_id, z.subject_id, z.student_id, p.new_id,
            CASE WHEN z.cls = 'num' THEN ROUND(z.v, 2) END,
            z.cls IN ('ab', 'ml'),
            u.id, COALESCE(z.created_at, '{$now}'), COALESCE(z.updated_at, z.created_at, '{$now}')
        FROM (
            SELECT x.*, ROW_NUMBER() OVER (PARTITION BY x.setup_id, x.subject_id, x.student_id ORDER BY (x.cls = 'blank'), x.id DESC) rn
            FROM {$rows} x
            WHERE x.is_pt = 0 AND x.cls IN ('num', 'ab', 'ml') AND x.subject_id IS NOT NULL
                AND NOT (x.cls = 'num' AND x.v + 0 > 999.99)
        ) z
        JOIN {$mapPart} p ON p.old_id = z.setup_id
        JOIN students s ON s.id = z.student_id
        JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = p.session_id
        LEFT JOIN users u ON u.id = z.created_by
        WHERE z.rn = 1 AND z.subject_id NOT IN (".($graded === [] ? '0' : implode(',', $graded)).')
        ON DUPLICATE KEY UPDATE exam_marks.id = exam_marks.id');

    $im->log("{$marksIn} marks written from the register");

    // IX-X periodic tests: each test's typed mark into its own exam.
    $ptRows = $im->s('zz_ex_pt');
    DB::statement("DROP TABLE IF EXISTS {$ptRows}");
    DB::statement("CREATE TABLE {$ptRows} (id BIGINT, k VARCHAR(4), session_id BIGINT, setup_id BIGINT, student_id BIGINT, subject_id BIGINT NULL,
        v VARCHAR(50) NULL, cls VARCHAR(8), created_by BIGINT NULL, created_at DATETIME NULL, updated_at DATETIME NULL, KEY (id))");

    foreach (['pt1', 'pt2', 'pt3'] as $k) {
        // A JSON number 0 is a box never typed (Infix wrote 0 for it); a typed mark is a string.
        $im->run("INSERT INTO {$ptRows}
            SELECT z.id, '{$k}', z.session_id, z.setup_id, z.student_id, z.subject_id, TRIM(JSON_VALUE(z.marks_data, '$.{$k}.actual')),
                CASE
                    WHEN JSON_TYPE(JSON_EXTRACT(z.marks_data, '$.{$k}.actual')) <> 'STRING' OR TRIM(JSON_VALUE(z.marks_data, '$.{$k}.actual')) IN ('', '-', '--') THEN 'blank'
                    WHEN TRIM(JSON_VALUE(z.marks_data, '$.{$k}.actual')) REGEXP '^[0-9]+(\\\\.[0-9]+)?$' THEN 'num'
                    WHEN UPPER(TRIM(JSON_VALUE(z.marks_data, '$.{$k}.actual'))) IN ('AB', 'ABS', 'ABSENT') THEN 'ab'
                    WHEN UPPER(TRIM(JSON_VALUE(z.marks_data, '$.{$k}.actual'))) = 'ML' THEN 'ml'
                    ELSE 'junk'
                END,
                z.created_by, z.created_at, z.updated_at
            FROM {$rows} z WHERE z.is_pt = 1 AND JSON_VALID(z.marks_data)");
    }

    $ptIn = $im->run("INSERT INTO exam_marks (school_id, exam_id, school_class_id, section_id, subject_id, student_id, exam_component_id, marks, is_absent, entered_by, created_at, updated_at)
        SELECT {$school}, m.exam_id, m.class_id, e.section_id, z.subject_id, z.student_id, m.component_id,
            CASE WHEN z.cls = 'num' THEN ROUND(z.v, 2) END, z.cls IN ('ab', 'ml'),
            u.id, COALESCE(z.created_at, '{$now}'), COALESCE(z.updated_at, z.created_at, '{$now}')
        FROM (
            SELECT x.*, ROW_NUMBER() OVER (PARTITION BY x.session_id, x.k, x.subject_id, x.student_id ORDER BY x.id DESC) rn
            FROM {$ptRows} x WHERE x.cls IN ('num', 'ab', 'ml') AND x.subject_id IS NOT NULL
        ) z
        JOIN {$mapPart} p ON p.old_id = z.setup_id
        JOIN {$mapPt} m ON m.session_id = z.session_id AND m.k = z.k AND m.class_id = p.class_id
        JOIN students s ON s.id = z.student_id
        JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.session_id
        LEFT JOIN users u ON u.id = z.created_by
        WHERE z.rn = 1");

    $im->log("{$ptIn} periodic test marks written into PT-1 / PT-2 / PT-3");

    // ------------------------------------------------------------ grades ----
    $scaleRows = [
        ['Co-scholastic (A-C)', ['A', 'B', 'C'], null],
        ['Co-scholastic XI-XII (A1-B2)', ['A1', 'A2', 'B1', 'B2'], ['XI', 'XII']],
    ];
    $bandId = [];

    foreach ($scaleRows as $i => [$name, $grades, $classCodes]) {
        $scale = (int) DB::table('grade_scales')->insertGetId([
            'school_id' => $school, 'name' => $name, 'kind' => 'DIRECT', 'pattern' => null, 'is_active' => 1,
            'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $version = (int) DB::table('grade_scale_versions')->insertGetId([
            'school_id' => $school, 'grade_scale_id' => $scale, 'effective_from' => '2021-04-01',
            'reference' => 'Grades given in the old ERP (Infix import)', 'locked_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ($grades as $j => $grade) {
            $bandId[$grade] = (int) DB::table('grade_bands')->insertGetId([
                'school_id' => $school, 'grade_scale_version_id' => $version, 'grade' => $grade,
                'min_percent' => null, 'grade_point' => null, 'remark' => null, 'is_fail' => 0,
                'sort_order' => $j + 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ($classCodes ?? [null] as $code) {
            DB::table('grade_scale_uses')->insert([
                'school_id' => $school, 'grade_scale_id' => $scale, 'report_card_part_id' => $coScholastic,
                'school_class_id' => $code === null ? null : DB::table('school_classes')->where('code', $code)->value('id'),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    // Marks read as A1-E on every class: Infix worked it out in code
    // (getExmGrade, getPTExmGrade: 91+ A1 ... below 33 E), so the scale is
    // made here, on the scholastic part, for all classes.
    $marksScale = (int) DB::table('grade_scales')->insertGetId([
        'school_id' => $school, 'name' => 'A1 – E (8 grades)', 'kind' => 'BOTH', 'pattern' => 'cbse-scholastic-8', 'is_active' => 1,
        'sort_order' => count($scaleRows) + 1, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $marksVersion = (int) DB::table('grade_scale_versions')->insertGetId([
        'school_id' => $school, 'grade_scale_id' => $marksScale, 'effective_from' => '2021-04-01',
        'reference' => 'Grades worked out in the old ERP (Infix import)', 'created_at' => $now, 'updated_at' => $now,
    ]);

    // The same bands as Grades -> Add a scale -> "A1 - E (8 grades)".
    foreach ((require base_path('database/data/grade-scales.php'))['cbse-scholastic-8']['bands'] as $j => $band) {
        DB::table('grade_bands')->insert([
            'school_id' => $school, 'grade_scale_version_id' => $marksVersion, 'grade' => $band['grade'],
            'min_percent' => $band['min'], 'grade_point' => $band['point'] ?? null, 'remark' => $band['remark'] ?? null, 'is_fail' => ($band['fail'] ?? false) ? 1 : 0,
            'sort_order' => $j + 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    DB::table('grade_scale_uses')->insert([
        'school_id' => $school, 'grade_scale_id' => $marksScale, 'report_card_part_id' => $im->lookup('subject_kind', 'SCHOLASTIC'),
        'school_class_id' => null, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $bandCase = 'CASE UPPER(z.v) '.implode(' ', array_map(fn ($g, $id) => "WHEN '{$g}' THEN {$id}", array_keys($bandId), $bandId)).' END';

    // One grade a student a subject an exam: the box of the exam's last
    // (main) title wins, as the report card printed it.
    $gradesIn = $im->run("INSERT INTO exam_grades (school_id, exam_id, school_class_id, section_id, subject_id, student_id, grade_band_id, is_absent, entered_by, created_at, updated_at)
        SELECT {$school}, z.exam_id, z.class_id, e.section_id, z.subject_id, z.student_id,
            CASE WHEN z.cls = 'grade' THEN {$bandCase} END, z.cls IN ('ab', 'ml'),
            u.id, COALESCE(z.created_at, '{$now}'), COALESCE(z.updated_at, z.created_at, '{$now}')
        FROM (
            SELECT x.*, p.exam_id, p.class_id, p.session_id p_session,
                ROW_NUMBER() OVER (PARTITION BY p.exam_id, x.subject_id, x.student_id ORDER BY (x.cls = 'grade') DESC, p.seq DESC, x.id DESC) rn
            FROM {$rows} x JOIN {$mapPart} p ON p.old_id = x.setup_id
            WHERE x.is_pt = 0 AND x.subject_id IS NOT NULL
                AND (x.cls = 'grade' OR (x.cls IN ('ab', 'ml') AND x.subject_id IN (".($graded === [] ? '0' : implode(',', $graded)).')))
        ) z
        JOIN students s ON s.id = z.student_id
        JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.p_session
        LEFT JOIN users u ON u.id = z.created_by
        WHERE z.rn = 1');

    $im->log("{$gradesIn} grades written");

    // ------------------------------------------------- subjects of a class ---
    // A class's exam subjects in a year: every subject it has a mark or a
    // grade in, plus the subjects Infix assigned the class that year.
    $im->run("INSERT IGNORE INTO exam_class_subjects (school_id, academic_session_id, school_class_id, subject_id, sort_order, created_at, updated_at)
        SELECT DISTINCT {$school}, ex.academic_session_id, m.school_class_id, m.subject_id, NULL, '{$now}', '{$now}'
        FROM exam_marks m JOIN exams ex ON ex.id = m.exam_id");
    $im->run("INSERT IGNORE INTO exam_class_subjects (school_id, academic_session_id, school_class_id, subject_id, sort_order, created_at, updated_at)
        SELECT DISTINCT {$school}, ex.academic_session_id, g.school_class_id, g.subject_id, NULL, '{$now}', '{$now}'
        FROM exam_grades g JOIN exams ex ON ex.id = g.exam_id");
    $im->run("INSERT IGNORE INTO exam_class_subjects (school_id, academic_session_id, school_class_id, subject_id, sort_order, created_at, updated_at)
        SELECT DISTINCT {$school}, a.academic_id, mc.new_id, ms.new_id, NULL, '{$now}', '{$now}'
        FROM {$im->s('sm_assign_subjects')} a
        JOIN {$mapClass} mc ON mc.old_id = a.class_id
        JOIN {$mapSubject} ms ON ms.old_id = a.subject_id
        WHERE a.academic_id <> 1
            AND EXISTS (SELECT 1 FROM exams ex JOIN exam_classes ec ON ec.exam_id = ex.id
                WHERE ex.academic_session_id = a.academic_id AND ec.school_class_id = mc.new_id)");
    $im->run('UPDATE exam_class_subjects ecs JOIN (
            SELECT x.id, ROW_NUMBER() OVER (PARTITION BY x.academic_session_id, x.school_class_id ORDER BY s.sort_order, s.id) n
            FROM exam_class_subjects x JOIN subjects s ON s.id = x.subject_id
        ) o ON o.id = ecs.id SET ecs.sort_order = o.n');

    // ------------------------------------------------------ papers (subjects) --
    // Which parts a subject was marked in, in a class, in any year: a paper
    // keeps those and sets the others to 0 ("not in this subject's paper").
    $evidence = [];
    foreach ($im->rows("SELECT p.class_id, z.subject_id, UPPER(p.title) title FROM {$rows} z JOIN {$mapPart} p ON p.old_id = z.setup_id
            WHERE z.cls <> 'blank' AND z.subject_id IS NOT NULL GROUP BY 1, 2, 3") as $r) {
        $evidence[$r->class_id.'|'.$r->subject_id][$r->title] = true;
    }
    $tp = [];
    foreach ($im->rows("SELECT DISTINCT p.new_id component, z.subject_id FROM {$rows} z JOIN {$mapPart} p ON p.old_id = z.setup_id WHERE z.is_tp = 1 AND z.subject_id IS NOT NULL") as $r) {
        $tp[(int) $r->component][(int) $r->subject_id] = true;
    }

    $partsOf = [];
    foreach ($im->rows('SELECT id, exam_id, school_class_id, UPPER(title) title, source FROM exam_components ORDER BY sequence, id') as $c) {
        $partsOf[$c->exam_id.'|'.$c->school_class_id][] = $c;
    }
    $ptExamIds = [];
    foreach ($ptExams as $set) {
        foreach ($set as $id) {
            $ptExamIds[$id] = true;
        }
    }
    $ptEvidence = [];
    foreach ($im->rows("SELECT DISTINCT p.class_id, z.subject_id FROM {$rows} z JOIN {$mapPart} p ON p.old_id = z.setup_id WHERE z.is_pt = 1 AND z.subject_id IS NOT NULL") as $r) {
        $ptEvidence[$r->class_id.'|'.$r->subject_id] = true;
    }

    $classSubjects = [];
    foreach ($im->rows('SELECT academic_session_id s, school_class_id c, subject_id, sort_order FROM exam_class_subjects ORDER BY sort_order') as $r) {
        $classSubjects[$r->s.'|'.$r->c][] = (int) $r->subject_id;
    }

    $paperRows = [];
    $ownSubjects = [];

    foreach ($im->rows('SELECT ex.id exam_id, ex.academic_session_id s, ec.school_class_id c FROM exam_classes ec JOIN exams ex ON ex.id = ec.exam_id') as $ec) {
        $isPtExam = isset($ptExamIds[(int) $ec->exam_id]);
        $list = $classSubjects[$ec->s.'|'.$ec->c] ?? [];

        if ($isPtExam) {
            $list = array_values(array_filter($list, fn ($id) => isset($ptEvidence[$ec->c.'|'.$id])));
            $ownSubjects[] = (int) $ec->exam_id.'|'.$ec->c;
        }

        foreach ($list as $order => $subjectId) {
            $own = [];

            if (! isset($gradedSet[$subjectId]) && ! $isPtExam) {
                $seen = $evidence[$ec->c.'|'.$subjectId] ?? [];
                $hasPt = isset($ptEvidence[$ec->c.'|'.$subjectId]);
                $parts = $partsOf[$ec->exam_id.'|'.$ec->c] ?? [];
                $any = false;

                foreach ($parts as $p) {
                    $any = $any || ($p->source === 'CARRIED' ? $hasPt : isset($seen[$p->title]));
                }

                foreach ($parts as $p) {
                    if (isset($ownMarks[$p->id][$subjectId])) {
                        $own[$p->id] = $ownMarks[$p->id][$subjectId];
                    } elseif (isset($tp[$p->id][$subjectId])) {
                        $own[$p->id] = 100;
                    } elseif ($any && ! ($p->source === 'CARRIED' ? $hasPt : isset($seen[$p->title]))) {
                        $own[$p->id] = 0;
                    }
                }

                // Numbers the same as the class's are not the paper's own.
                $own = array_filter($own, fn ($m, $id) => $m !== ($partMarks[$id] ?? null), ARRAY_FILTER_USE_BOTH);
            }

            $paperRows[] = [
                'school_id' => $school,
                'exam_id' => $ec->exam_id,
                'school_class_id' => $ec->c,
                'subject_id' => $subjectId,
                'sort_order' => $order + 1,
                'marks' => $own === [] ? null : json_encode((object) $own),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }

    $im->insert('exam_subjects', $paperRows);

    foreach ($ownSubjects as $key) {
        [$exam, $class] = explode('|', $key);
        DB::table('exam_classes')->where(['exam_id' => $exam, 'school_class_id' => $class])->update(['own_subjects' => 1]);
    }

    // Practicals out of 30 (Physics, Chemistry, Geography, IP) that Infix
    // recorded as 20 on most years' titles - subject_marks names 30 only in
    // 2022-23. Where a paper's practical marks go above the part's maximum
    // but not above 30, the paper's own maximum is 30.
    $raised = 0;
    foreach ($im->rows("SELECT es.id paper, es.marks own, c.id part, c.marks part_max, MAX(m.marks) top FROM exam_marks m
            JOIN exam_components c ON c.id = m.exam_component_id
            JOIN exam_subjects es ON es.exam_id = m.exam_id AND es.school_class_id = m.school_class_id AND es.subject_id = m.subject_id
            WHERE c.source = 'PRACTICAL' AND c.marks < 30
            GROUP BY es.id, es.marks, c.id, c.marks
            HAVING top <= 30") as $r) {
        $own = (array) json_decode((string) $r->own, true);

        if ((float) $r->top <= (float) ($own[(string) $r->part] ?? $r->part_max)) {
            continue;
        }

        $own[(string) $r->part] = 30;
        DB::table('exam_subjects')->where('id', $r->paper)->update(['marks' => json_encode((object) $own)]);
        $raised++;
    }
    $im->log("{$raised} practical papers marked above 20 given their own maximum of 30");

    $im->log(count($paperRows).' exam papers, '.DB::table('exam_class_subjects')->count().' class exam subjects');

    // ------------------------------------------------------------- report ---
    $im->log('Register boxes by year and kind (Infix):');
    foreach ($im->rows("SELECT COALESCE(session_id, 0) s, cls, COUNT(*) n FROM {$rows} GROUP BY 1, 2 ORDER BY 1, 2") as $r) {
        $im->log("  src session {$r->s} {$r->cls}: {$r->n}");
    }

    $im->log('Left out:');
    foreach ($im->rows("SELECT COALESCE(z.session_id, 0) s, COUNT(*) n FROM {$rows} z LEFT JOIN {$mapPart} p ON p.old_id = z.setup_id WHERE p.old_id IS NULL GROUP BY 1") as $r) {
        $im->log("  session {$r->s}: {$r->n} boxes whose exam title no longer exists in Infix (or 2021-22)");
    }
    foreach ($im->rows("SELECT z.session_id s, COUNT(*) n FROM {$rows} z JOIN {$mapPart} p ON p.old_id = z.setup_id
            LEFT JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = p.session_id
            WHERE z.cls <> 'blank' AND e.id IS NULL GROUP BY 1") as $r) {
        $im->log("  session {$r->s}: {$r->n} boxes of students with no enrollment that year");
    }
    $junk = $im->rows("SELECT z.v, COUNT(*) n FROM {$rows} z WHERE z.cls = 'junk' GROUP BY z.v ORDER BY n DESC");
    $im->log('  '.array_sum(array_map(fn ($r) => (int) $r->n, $junk)).' boxes not a mark, AB, ML or grade: '.implode(', ', array_map(fn ($r) => "\"{$r->v}\" x{$r->n}", $junk)));
    $im->log('  '.$im->value("SELECT COUNT(*) FROM {$rows} WHERE cls = 'num' AND subject_id IN (".($graded === [] ? '0' : implode(',', $graded)).')').' numbers in graded subjects');
    $im->log('  '.$im->value("SELECT COUNT(*) FROM {$rows} WHERE cls = 'grade' AND subject_id NOT IN (".($graded === [] ? '0' : implode(',', $graded)).')').' letters in marked subjects (kept in exam_grades)');
    $im->log('  '.$im->value("SELECT COUNT(*) FROM {$rows} WHERE cls IN ('ab', 'ml') AND subject_id IS NOT NULL AND subject_id NOT IN (".($graded === [] ? '0' : implode(',', $graded)).") AND is_pt = 1").' AB/ML on the PT summary box (the tests carry their own)');
    $im->log('  '.$im->value("SELECT COUNT(*) FROM {$ptRows} WHERE cls = 'junk'").' periodic test boxes not a mark');
    $im->log('  ML (medical leave) stored as absent: '.$im->value("SELECT COUNT(*) FROM {$rows} WHERE cls = 'ml'"));

    // Per year: Infix boxes that should land against what did.
    $im->log('Per session: exams | parts | marks (register: expected / written) | PT test marks (expected / written) | grades (expected / written) | students with marks');
    foreach ($im->rows('SELECT id FROM academic_sessions ORDER BY starts_on') as $ses) {
        $s = (int) $ses->id;
        $exams = (int) $im->value('SELECT COUNT(*) FROM exams WHERE academic_session_id = ?', [$s]);

        if ($exams === 0 && ! $im->value("SELECT COUNT(*) FROM {$rows} WHERE session_id = ?", [$s])) {
            continue;
        }

        $partsN = $im->value('SELECT COUNT(*) FROM exam_components c JOIN exams e ON e.id = c.exam_id WHERE e.academic_session_id = ?', [$s]);
        $wantMarks = $im->value("SELECT COUNT(*) FROM (SELECT DISTINCT z.setup_id, z.subject_id, z.student_id FROM {$rows} z
                JOIN {$mapPart} p ON p.old_id = z.setup_id JOIN students st ON st.id = z.student_id
                JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = p.session_id
                WHERE z.session_id = ? AND z.is_pt = 0 AND z.cls IN ('num', 'ab', 'ml') AND NOT (z.cls = 'num' AND z.v + 0 > 999.99)
                    AND z.subject_id IS NOT NULL AND z.subject_id NOT IN (".($graded === [] ? '0' : implode(',', $graded)).')) d', [$s]);
        $gotMarks = $im->value('SELECT COUNT(*) FROM exam_marks m JOIN exams e ON e.id = m.exam_id WHERE e.academic_session_id = ? AND e.kind <> ?', [$s, 'PERIODIC_TEST']);
        $wantPt = $im->value("SELECT COUNT(*) FROM (SELECT DISTINCT z.k, z.subject_id, z.student_id FROM {$ptRows} z
                JOIN students st ON st.id = z.student_id JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.session_id
                WHERE z.session_id = ? AND z.cls IN ('num', 'ab', 'ml') AND z.subject_id IS NOT NULL) d", [$s]);
        $gotPt = $im->value('SELECT COUNT(*) FROM exam_marks m JOIN exams e ON e.id = m.exam_id WHERE e.academic_session_id = ? AND e.kind = ?', [$s, 'PERIODIC_TEST']);
        $wantGrades = $im->value("SELECT COUNT(*) FROM (SELECT DISTINCT p.exam_id, z.subject_id, z.student_id FROM {$rows} z
                JOIN {$mapPart} p ON p.old_id = z.setup_id JOIN students st ON st.id = z.student_id
                JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = p.session_id
                WHERE z.session_id = ? AND z.is_pt = 0 AND z.subject_id IS NOT NULL
                    AND (z.cls = 'grade' OR (z.cls IN ('ab', 'ml') AND z.subject_id IN (".($graded === [] ? '0' : implode(',', $graded)).')))) d', [$s]);
        $gotGrades = $im->value('SELECT COUNT(*) FROM exam_grades g JOIN exams e ON e.id = g.exam_id WHERE e.academic_session_id = ?', [$s]);
        $students = $im->value('SELECT COUNT(DISTINCT student_id) FROM (SELECT m.student_id FROM exam_marks m JOIN exams e ON e.id = m.exam_id WHERE e.academic_session_id = ?
                UNION SELECT g.student_id FROM exam_grades g JOIN exams e ON e.id = g.exam_id WHERE e.academic_session_id = ?) x', [$s, $s]);
        $srcStudents = $im->value("SELECT COUNT(DISTINCT student_id) FROM {$rows} WHERE session_id = ? AND cls <> 'blank'", [$s]);

        $ok = ($wantMarks == $gotMarks && $wantPt == $gotPt && $wantGrades == $gotGrades) ? 'ok' : 'MISMATCH';
        $im->log(sprintf('  session %d: %d exams | %d parts | marks %d / %d | PT %d / %d | grades %d / %d | students %d (Infix %d) %s',
            $s, $exams, $partsN, $wantMarks, $gotMarks, $wantPt, $gotPt, $wantGrades, $gotGrades, $students, $srcStudents, $ok));
    }

    foreach ($im->rows('SELECT ex.academic_session_id s, ex.name, COUNT(m.id) marks, SUM(m.is_absent) absent FROM exams ex LEFT JOIN exam_marks m ON m.exam_id = ex.id GROUP BY ex.id, ex.academic_session_id, ex.name ORDER BY ex.academic_session_id, ex.id') as $r) {
        $im->log("    {$r->s} {$r->name}: {$r->marks} marks ({$r->absent} absent)");
    }

    $over = $im->rows('SELECT ex.academic_session_id s, COUNT(*) n FROM exam_marks m
        JOIN exams ex ON ex.id = m.exam_id
        JOIN exam_components c ON c.id = m.exam_component_id
        JOIN exam_subjects es ON es.exam_id = m.exam_id AND es.school_class_id = m.school_class_id AND es.subject_id = m.subject_id
        WHERE m.marks > COALESCE(JSON_VALUE(es.marks, CONCAT(\'$."\', c.id, \'"\')), c.marks)
        GROUP BY 1');
    foreach ($over as $r) {
        $im->log("  session {$r->s}: {$r->n} marks above their part's maximum (kept as typed in Infix)");
    }
};
