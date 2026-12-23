<?php

/**
 * The smaller modules: class and subject teachers, optional subject choices,
 * the bell schedule, homework, the library, notices and events, transfer
 * certificates and the one gallery video.
 *
 * Left out on purpose (see the log at the end of the run):
 *   - sm_leave_*, sm_visitors, sm_admission_queries(+followups),
 *     sm_phone_call_logs, sm_postal_*, sm_items / sm_item_* / sm_suppliers,
 *     sm_routes / sm_vehicles / sm_assign_vehicles: only the vendor's demo
 *     rows of 2021-22 (Kolkata addresses, "test" text), no school data.
 *   - sm_timetables: a dated period log of Nov-Dec 2025 with its own subject
 *     list (sm_timetable_subjects), not a weekly timetable; and
 *     sm_class_routine_updates is 25 demo rows of 2021. Only the bell times
 *     (sm_class_periods) come across.
 *   - sm_new_admissions before 2027-28: admitted or turned down in Infix;
 *     only the pending 2027-28 forms come across (admission_applications).
 *   - files of any kind (homework / notice attachments, TC scans in
 *     sm_tc_files, gallery photos): the dump holds paths only.
 *   - website notices (sm_notice_boards with notice_type = 1 or no
 *     audience): the public site's copies of the board notices, or PDFs.
 */

use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

return function (Importer $im): void {
    $now = now()->format('Y-m-d H:i:s');
    $school = $im->schoolId;

    $im->wipe([
        'class_teachers', 'subject_teachers', 'class_subject_sections', 'staff_subject', 'student_subjects',
        'bell_slots', 'bell_schedules',
        'homework_completions', 'homeworks',
        'library_issue_events', 'library_fines', 'library_issues', 'library_copies', 'library_books',
        'library_members', 'library_classes', 'library_staff', 'libraries',
        'notice_recipients', 'notices',
        'transfer_certificates',
    ]);
    DB::table('document_sequences')->where('series', 'TC')->delete();

    $mapClass = $im->map('class');
    $mapSection = $im->map('section');
    $mapSubject = $im->map('subject');
    $mapRole = $im->map('role');

    $ids = fn (string $sql) => array_flip(array_map(fn ($r) => (int) $r->id, $im->rows($sql)));
    $users = $ids('SELECT id FROM users');
    $staff = $ids('SELECT id FROM staff');
    $students = $ids('SELECT id FROM students');
    $sessions = $ids('SELECT id FROM academic_sessions');
    $user = fn ($id) => $id !== null && isset($users[(int) $id]) ? (int) $id : null;
    $count = fn (string $table) => (int) $im->value("SELECT COUNT(*) FROM `{$table}`");
    $current = (int) DB::table('academic_sessions')->where('is_current', 1)->value('id');

    $classMap = [];
    foreach ($im->rows("SELECT old_id, new_id FROM {$mapClass}") as $m) {
        $classMap[(int) $m->old_id] = (int) $m->new_id;
    }
    $sectionMap = [];
    foreach ($im->rows("SELECT old_id, new_id FROM {$mapSection}") as $m) {
        $sectionMap[(int) $m->old_id] = (int) $m->new_id;
    }
    $subjectMap = [];
    foreach ($im->rows("SELECT old_id, new_id FROM {$mapSubject}") as $m) {
        $subjectMap[(int) $m->old_id] = (int) $m->new_id;
    }

    // ----------------------------------------------------- class teachers ---
    // Newest row first: where two Infix classes fall on one class + section
    // here (XII Science A and XII Commerce A in 2022-23), the latest wins.
    $rows = $im->rows('SELECT a.academic_id, a.class_id, a.section_id, c.teacher_id, c.created_at
        FROM '.$im->s('sm_assign_class_teachers').' a
        JOIN '.$im->s('sm_class_teachers').' c ON c.assign_class_teacher_id = a.id
        WHERE a.active_status = 1 AND c.active_status = 1
        ORDER BY c.id DESC');
    $out = [];
    $dropped = 0;

    foreach ($rows as $r) {
        $class = $classMap[(int) $r->class_id] ?? null;
        $section = $sectionMap[(int) $r->section_id] ?? null;
        $key = $r->academic_id.'|'.$class.'|'.$section;

        if (! $class || ! $section || ! isset($staff[(int) $r->teacher_id]) || ! isset($sessions[(int) $r->academic_id]) || isset($out[$key])) {
            $dropped++;

            continue;
        }

        $out[$key] = [
            'school_id' => $school,
            'academic_session_id' => $r->academic_id,
            'school_class_id' => $class,
            'section_id' => $section,
            'staff_id' => $r->teacher_id,
            'created_at' => $r->created_at ?: $now,
            'updated_at' => $now,
        ];
    }

    $im->insert('class_teachers', array_values($out));
    $im->log('class teachers: '.count($rows).' Infix rows -> '.$count('class_teachers').' ('.$dropped.' dropped: same class+section twice, or no class/staff)');

    // --------------------------------------------------- subject teachers ---
    $rows = $im->rows('SELECT academic_id, class_id, section_id, subject_id, teacher_id, created_at
        FROM '.$im->s('sm_assign_subjects').'
        WHERE active_status = 1
        ORDER BY id DESC');
    $out = [];
    $taught = []; // session|class|subject => [section => true]
    $staffSubjects = [];
    $dropped = 0;
    $noTeacher = 0;

    foreach ($rows as $r) {
        $class = $classMap[(int) $r->class_id] ?? null;
        $section = $sectionMap[(int) $r->section_id] ?? null;
        $subject = $subjectMap[(int) $r->subject_id] ?? null;

        if (! $class || ! $section || ! $subject || ! isset($sessions[(int) $r->academic_id])) {
            $dropped++;

            continue;
        }

        $taught[$r->academic_id.'|'.$class.'|'.$subject][$section] = true;

        if (! isset($staff[(int) $r->teacher_id])) {
            $noTeacher++;

            continue;
        }

        $key = $r->academic_id.'|'.$class.'|'.$section.'|'.$subject;

        if (isset($out[$key])) {
            $dropped++;

            continue;
        }

        $out[$key] = [
            'school_id' => $school,
            'academic_session_id' => $r->academic_id,
            'school_class_id' => $class,
            'section_id' => $section,
            'subject_id' => $subject,
            'staff_id' => $r->teacher_id,
            'created_at' => $r->created_at ?: $now,
            'updated_at' => $now,
        ];
        $staffSubjects[$r->teacher_id.'|'.$subject] = [
            'school_id' => $school,
            'staff_id' => $r->teacher_id,
            'subject_id' => $subject,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    $im->insert('subject_teachers', array_values($out));
    $im->insert('staff_subject', array_values($staffSubjects));
    $im->log('subject teachers: '.count($rows).' Infix rows -> '.$count('subject_teachers').' ('.$noTeacher.' with no teacher, '.$dropped.' repeats or unmapped); staff_subject '.$count('staff_subject'));

    // A subject taught in only some sections of a class that year is limited
    // to those sections; one taught in all of them gets no rows ("no rows"
    // means every section).
    $classSections = [];
    foreach ($im->rows('SELECT c.academic_id, cs.class_id, cs.section_id FROM '.$im->s('sm_class_sections').' cs JOIN '.$im->s('sm_classes').' c ON c.id = cs.class_id') as $r) {
        $class = $classMap[(int) $r->class_id] ?? null;
        $section = $sectionMap[(int) $r->section_id] ?? null;

        if ($class && $section) {
            $classSections[$r->academic_id.'|'.$class][$section] = true;
        }
    }

    $classSubjectIds = [];
    foreach ($im->rows('SELECT id, school_class_id, subject_id FROM class_subject') as $r) {
        $classSubjectIds[$r->school_class_id.'|'.$r->subject_id] = (int) $r->id;
    }

    $limits = [];
    foreach ($taught as $key => $sections) {
        [$session, $class, $subject] = explode('|', $key);
        $all = $classSections[$session.'|'.$class] ?? [];
        $classSubject = $classSubjectIds[$class.'|'.$subject] ?? null;

        if ($classSubject === null || $all === [] || array_diff_key($all, $sections) === []) {
            continue;
        }

        foreach (array_keys($sections) as $section) {
            $limits[] = [
                'school_id' => $school,
                'academic_session_id' => (int) $session,
                'class_subject_id' => $classSubject,
                'section_id' => $section,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }

    $im->insert('class_subject_sections', $limits);
    $im->log('subject limited to some sections: '.$count('class_subject_sections').' rows');
    $im->log('tasks done 2 of 14: class + subject teachers');

    // --------------------------------------------- optional subject choices ---
    // Infix's optional table is for the "additional subject". Applied Maths,
    // Hindi Core and Informatics Practices are true choices in XI-XII (the
    // marks agree); Mathematics is not: Science students take it without a
    // row, so it stays a core subject and its rows are left out.
    $optionalNames = ['Applied Mathematics', 'Hindi Core', 'Informatics Practices'];
    $optionalSubjects = array_map(fn ($r) => (int) $r->id, $im->rows(
        'SELECT id FROM subjects WHERE name IN ('.implode(',', array_fill(0, count($optionalNames), '?')).')',
        $optionalNames,
    ));
    $source = (int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_optional_subject_assigns'));

    if ($optionalSubjects !== []) {
        $in = implode(',', $optionalSubjects);
        $im->run("INSERT IGNORE INTO student_subjects (school_id, academic_session_id, student_id, school_class_id, section_id, subject_id, option_group, chosen_by, created_at, updated_at)
            SELECT {$school}, e.academic_session_id, e.student_id, e.school_class_id, e.section_id, mj.new_id, NULL, NULL, COALESCE(o.created_at, '{$now}'), '{$now}'
            FROM {$im->s('sm_optional_subject_assigns')} o
            JOIN {$mapSubject} mj ON mj.old_id = o.subject_id
            JOIN enrollments e ON e.student_id = o.student_id AND e.academic_session_id = o.academic_id
            WHERE mj.new_id IN ({$in})");

        $marked = $im->run("UPDATE class_subject cs
            SET cs.is_optional = 1
            WHERE cs.subject_id IN ({$in})
              AND cs.school_class_id IN (SELECT DISTINCT school_class_id FROM student_subjects)");
        $im->log("class_subject: {$marked} XI-XII subjects marked optional");
    }

    $im->log("optional subjects: {$source} Infix rows -> ".$count('student_subjects').' (Mathematics rows and students with no enrolment that year left out)');
    $im->log('tasks done 3 of 14: optional subjects');

    // ------------------------------------------------------- bell schedule ---
    // sm_class_periods (2025): P1-P8 with a recess after P4. Monday to
    // Saturday are school days (the period log has Saturdays).
    $periods = $im->rows('SELECT * FROM '.$im->s('sm_class_periods').' ORDER BY STR_TO_DATE(start_time, "%l:%i %p")');

    if ($periods !== []) {
        $bellId = DB::table('bell_schedules')->insertGetId([
            'school_id' => $school,
            'name' => 'Main school',
            'is_default' => 1,
            'days' => json_encode(['1' => 8, '2' => 8, '3' => 8, '4' => 8, '5' => 8, '6' => 8, '7' => 0]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $seq = 0;
        $periodNo = 0;
        $slots = [];

        foreach ($periods as $p) {
            $start = date('H:i:s', strtotime($p->start_time));
            $end = date('H:i:s', strtotime($p->end_time));
            $isBreak = ! preg_match('/^P\d+$/i', trim($p->period_name));

            // "11:00 AM to 12:00 AM" in Infix is noon.
            if ($end <= $start) {
                $end = date('H:i:s', strtotime($p->end_time) + 12 * 3600);
            }

            $slots[] = [
                'school_id' => $school,
                'bell_schedule_id' => $bellId,
                'sequence' => (++$seq) * 10,
                'kind' => $isBreak ? 'BREAK' : 'PERIOD',
                'period_no' => $isBreak ? null : ++$periodNo,
                'label' => $isBreak ? ucfirst(strtolower(trim($p->period_name))) : 'Period '.$periodNo,
                'starts_at' => $start,
                'ends_at' => $end,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $im->insert('bell_slots', $slots);
    }

    $im->log('bell schedule: '.count($periods).' Infix periods -> '.$count('bell_slots').' slots (timetable itself left out)');
    $im->log('tasks done 4 of 14: bell schedule');

    // ------------------------------------------------------------ homework ---
    $rows = $im->rows('SELECT * FROM '.$im->s('sm_homeworks').' WHERE deleted_at IS NULL AND active_status = 1 ORDER BY id');
    $out = [];
    $dropped = 0;

    foreach ($rows as $h) {
        $class = $classMap[(int) $h->class_id] ?? null;
        $section = $sectionMap[(int) $h->section_id] ?? null;
        $assigned = Importer::date($h->homework_date) ?? Importer::date($h->created_at);

        if (! $class || ! $section || ! $assigned || ! isset($sessions[(int) $h->academic_id])) {
            $dropped++;

            continue;
        }

        $text = trim(str_replace("\r", '', (string) $h->description));
        $firstLine = Importer::clean(strtok($text, "\n") ?: '') ?? 'Homework';
        $due = Importer::date($h->submission_date);

        $out[] = [
            'school_id' => $school,
            'academic_session_id' => $h->academic_id,
            'school_class_id' => $class,
            'section_id' => $section,
            'subject_id' => $subjectMap[(int) $h->subject_id] ?? null,
            'title' => mb_substr($firstLine, 0, 160),
            'description' => $text !== '' && $text !== $firstLine ? $text : null,
            'assigned_on' => $assigned,
            'due_on' => $due !== null && $due >= $assigned && $due > '1971-01-01' ? $due : null,
            'created_by' => $user($h->created_by),
            'updated_by' => $user($h->updated_by),
            'created_at' => $h->created_at ?: $now,
            'updated_at' => $h->updated_at ?: $now,
        ];
    }

    $im->insert('homeworks', $out);
    $files = (int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_homeworks')." WHERE file <> '' AND file IS NOT NULL");
    $im->log('homework: '.count($rows).' live Infix rows -> '.$count('homeworks')." ({$dropped} unmapped; {$files} attachments not in the dump, left out)");
    $im->log('tasks done 5 of 14: homework');

    // ------------------------------------------------------------- library ---
    $libraryId = DB::table('libraries')->insertGetId([
        'school_id' => $school,
        'name' => 'School library',
        'code' => 'MAIN',
        'loan_days' => 7,
        'auto_membership' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Members: Infix member_type 2 = student (student_staff_id = student id).
    $members = [];
    $memberMap = [];
    foreach ($im->rows('SELECT * FROM '.$im->s('sm_library_members').' WHERE active_status = 1 ORDER BY id') as $m) {
        if ((int) $m->member_type !== 2 || ! isset($students[(int) $m->student_staff_id]) || isset($members[(int) $m->student_staff_id])) {
            continue;
        }

        $members[(int) $m->student_staff_id] = [
            'school_id' => $school,
            'library_id' => $libraryId,
            'member_type' => 'student',
            'student_id' => $m->student_staff_id,
            'staff_id' => null,
            'status' => 'active',
            'joined_on' => Importer::date($m->created_at),
            'created_at' => $m->created_at ?: $now,
            'updated_at' => $now,
        ];
    }
    $im->insert('library_members', array_values($members));

    $byStudent = [];
    foreach ($im->rows('SELECT id, student_id FROM library_members') as $r) {
        $byStudent[(int) $r->student_id] = (int) $r->id;
    }
    foreach ($im->rows('SELECT id, student_staff_id FROM '.$im->s('sm_library_members').' WHERE member_type = 2') as $m) {
        if (isset($byStudent[(int) $m->student_staff_id])) {
            $memberMap[(int) $m->id] = $byStudent[(int) $m->student_staff_id];
        }
    }

    // Books: one title per Infix row. Infix keeps "quantity" as copies on
    // the shelf (an issue takes one off), so copies = quantity + open issues,
    // at least one. The accession number is book_number; a repeated or empty
    // one gets the Infix id after it, and extra copies get /2, /3 ...
    $categoryNames = [];
    foreach ($im->rows('SELECT id, category_name FROM '.$im->s('sm_book_categories')) as $c) {
        $categoryNames[(int) $c->id] = Importer::clean($c->category_name);
    }
    $openIssues = [];
    foreach ($im->rows('SELECT book_id, COUNT(*) n FROM '.$im->s('sm_book_issues')." WHERE issue_status = 'I' GROUP BY book_id") as $r) {
        $openIssues[(int) $r->book_id] = (int) $r->n;
    }
    $numberUse = [];
    foreach ($im->rows('SELECT TRIM(book_number) n, COUNT(*) c FROM '.$im->s('sm_books').' GROUP BY TRIM(book_number)') as $r) {
        $numberUse[(string) $r->n] = (int) $r->c;
    }

    $books = $im->rows('SELECT * FROM '.$im->s('sm_books').' ORDER BY id');
    $bookRows = [];
    foreach ($books as $b) {
        $category = $categoryNames[(int) $b->book_category_id] ?? null;
        $isbn = substr(preg_replace('/[^0-9Xx\-]/', '', (string) $b->isbn_no), 0, 20);
        $notes = array_filter([
            Importer::clean($b->details),
            Importer::clean($b->shop_name) ? 'Bought from '.Importer::clean($b->shop_name) : null,
            Importer::clean($b->voucher_no) ? 'Voucher '.Importer::clean($b->voucher_no) : null,
        ]);

        $bookRows[] = [
            'id' => $b->id,
            'school_id' => $school,
            'library_id' => $libraryId,
            'title' => mb_substr(Importer::clean($b->book_title) ?? 'Untitled', 0, 255),
            'author' => mb_substr((string) Importer::clean($b->author_name), 0, 191) ?: null,
            'publisher' => mb_substr((string) Importer::clean($b->publisher_name), 0, 191) ?: null,
            'isbn' => $isbn !== '' ? $isbn : null,
            'category_id' => $category ? $im->ensureLookup('library_category', $category) : null,
            'rack' => mb_substr((string) Importer::clean($b->rack_number), 0, 60) ?: null,
            'price' => is_numeric(trim((string) $b->book_price)) && (float) $b->book_price > 0 ? round((float) $b->book_price, 2) : null,
            'notes' => $notes !== [] ? mb_substr(implode('. ', $notes), 0, 500) : null,
            'created_by' => $user($b->created_by),
            'created_at' => $b->created_at ?: $now,
            'updated_at' => $now,
        ];
    }
    $im->insert('library_books', $bookRows);

    $copyRows = [];
    foreach ($books as $b) {
        $number = trim((string) $b->book_number);
        $base = $number === '' ? 'B'.$b->id : (($numberUse[$number] ?? 1) > 1 ? $number.'-'.$b->id : $number);
        $copies = max(1, max(0, (int) $b->quantity) + ($openIssues[(int) $b->id] ?? 0));

        for ($k = 1; $k <= $copies; $k++) {
            $copyRows[] = [
                'school_id' => $school,
                'library_id' => $libraryId,
                'library_book_id' => $b->id,
                'accession_no' => substr($k === 1 ? $base : $base.'/'.$k, 0, 30),
                'number_prefix' => null,
                'number_seq' => $k === 1 && ctype_digit($base) ? (int) $base : null,
                'status' => 'available',
                'acquired_on' => Importer::date($b->date_of_purchase) ?? Importer::date($b->post_date),
                'created_at' => $b->created_at ?: $now,
                'updated_at' => $now,
            ];
        }
    }
    $im->insert('library_copies', $copyRows);

    $copiesOf = [];
    foreach ($im->rows('SELECT id, library_book_id FROM library_copies ORDER BY id') as $c) {
        $copiesOf[(int) $c->library_book_id][] = (int) $c->id;
    }

    // Issues: an open one takes a copy of its own; returned ones sit on the
    // first copy. Infix has no return date: the row's last change is used.
    $issues = $im->rows('SELECT * FROM '.$im->s('sm_book_issues').' ORDER BY id');
    $issueRows = [];
    $nextFree = [];
    $issuedCopies = [];
    $dropped = 0;

    foreach ($issues as $i) {
        $member = $memberMap[(int) $i->member_id] ?? null;
        $copies = $copiesOf[(int) $i->book_id] ?? [];
        $given = Importer::date($i->given_date) ?? Importer::date($i->created_at);

        if (! $member || $copies === [] || ! $given || ! isset($sessions[(int) $i->academic_id])) {
            $dropped++;

            continue;
        }

        $open = $i->issue_status === 'I';

        if ($open) {
            $n = $nextFree[(int) $i->book_id] ?? 0;
            $copy = $copies[$n] ?? null;

            if ($copy === null) {
                $dropped++;

                continue;
            }

            $nextFree[(int) $i->book_id] = $n + 1;
            $issuedCopies[] = $copy;
        } else {
            $copy = $copies[0];
        }

        $returned = $open ? null : (($i->updated_at && $i->updated_at > $given) ? $i->updated_at : $given.' 00:00:00');
        $due = Importer::date($i->due_date) ?? $given;

        $issueRows[] = [
            'id' => $i->id,
            'school_id' => $school,
            'library_id' => $libraryId,
            'academic_session_id' => $i->academic_id,
            'library_copy_id' => $copy,
            'library_member_id' => $member,
            'issued_at' => $given.' 00:00:00',
            'due_on' => $due < $given ? $given : $due,
            'returned_at' => $returned,
            'renew_count' => 0,
            'issued_by' => $user($i->created_by),
            'returned_by' => $open ? null : $user($i->updated_by),
            'return_condition' => $open ? null : 'ok',
            'created_at' => $i->created_at ?: $now,
            'updated_at' => $i->updated_at ?: $now,
        ];
    }
    $im->insert('library_issues', $issueRows);

    if ($issuedCopies !== []) {
        foreach (array_chunk($issuedCopies, 1000) as $chunk) {
            DB::table('library_copies')->whereIn('id', $chunk)->update(['status' => 'issued']);
        }
    }

    $events = [];
    foreach ($issueRows as $r) {
        $events[] = ['school_id' => $school, 'library_issue_id' => $r['id'], 'action' => 'issued', 'user_id' => $r['issued_by'], 'note' => null, 'created_at' => $r['issued_at']];

        if ($r['returned_at'] !== null) {
            $events[] = ['school_id' => $school, 'library_issue_id' => $r['id'], 'action' => 'returned', 'user_id' => $r['returned_by'], 'note' => null, 'created_at' => $r['returned_at']];
        }
    }
    $im->insert('library_issue_events', $events);

    $im->log('library: books '.count($books).' -> '.$count('library_books').', copies '.$count('library_copies').', members '
        .(int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_library_members')).' -> '.$count('library_members')
        .', issues '.count($issues).' -> '.$count('library_issues')." ({$dropped} left out: their member is gone from Infix), open now "
        .(int) $im->value('SELECT COUNT(*) FROM library_issues WHERE returned_at IS NULL'));
    $im->log('tasks done 6 of 14: library');

    // ------------------------------------------------------------- notices ---
    $roleTo = [];
    foreach ($im->rows("SELECT old_id, new_id FROM {$mapRole}") as $m) {
        $roleTo[(int) $m->old_id] = (int) $m->new_id;
    }
    $parentRole = (int) DB::table('roles')->where('code', 'parent')->value('id');
    $roleTo[2] = $parentRole; // a student's notice is read by the parents
    $roleTo[3] = $parentRole;

    $title = function (?string $text): string {
        $text = trim(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", (string) $text)));
        $line = null;

        // The first line that says something: "Dear Parents," is not a title.
        foreach (explode("\n", $text) as $candidate) {
            $candidate = Importer::clean(trim($candidate, " *\t"));

            if ($candidate !== null && ! preg_match('/^(dear|respected)\b/i', $candidate)) {
                $line = $candidate;

                break;
            }
        }

        $line = html_entity_decode($line ?? 'Notice', ENT_QUOTES | ENT_HTML5);

        if (mb_strlen($line) > 120) {
            $cut = mb_substr($line, 0, 120);
            $line = mb_substr($cut, 0, (int) (mb_strrpos($cut, ' ') ?: 120)).' ...';
        }

        return $line;
    };
    $body = function (?string $text): ?string {
        $text = (string) $text;

        // A file name sent as the message ("PT+2+TIME+TABLE"): decode it.
        if ($text !== '' && ! str_contains($text, ' ') && (str_contains($text, '+') || str_contains($text, '%'))) {
            $text = urldecode($text);
        }

        $text = trim(str_replace("\r", '', $text));

        return $text === '' ? null : html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
    };

    $rows = $im->rows('SELECT * FROM '.$im->s('sm_notice_boards').' ORDER BY id');
    $noticeRows = [];
    $recipients = [];
    $left = ['deleted' => 0, 'website' => 0];

    foreach ($rows as $n) {
        if ($n->deleted_at !== null) {
            $left['deleted']++;

            continue;
        }

        if (trim((string) $n->inform_to) === '') {
            $left['website']++;

            continue;
        }

        $message = $body($n->notice_message);
        $heading = Importer::clean($n->notice_title) ?? $title($message);
        $publish = Importer::date($n->publish_on) ?? Importer::date($n->notice_date) ?? Importer::date($n->created_at);
        $expires = Importer::date($n->expire_on);
        $noticeRows[] = [
            'id' => $n->id,
            'school_id' => $school,
            'academic_session_id' => isset($sessions[(int) $n->academic_id]) ? $n->academic_id : $current,
            'title' => mb_substr($heading, 0, 160),
            'body' => $message,
            'kind' => 'NOTICE',
            'audience' => 'CUSTOM',
            'publish_on' => $publish,
            'expires_on' => $expires !== null && $expires >= $publish ? $expires : null,
            'is_pinned' => 0,
            'status' => 'PUBLISHED',
            'published_at' => $n->created_at ?: $now,
            'published_by' => $user($n->created_by),
            'created_by' => $user($n->created_by),
            'created_at' => $n->created_at ?: $now,
            'updated_at' => $n->updated_at ?: $now,
        ];

        $roles = array_filter(array_map('intval', explode(',', (string) $n->inform_to)));
        $chosen = array_filter(array_map('intval', explode(',', (string) $n->inform_to_ids)));
        $seenRole = [];

        foreach ($roles as $r) {
            // Students picked by name: those students (read by their parents).
            if ($r === 2 && $chosen !== []) {
                foreach (array_unique($chosen) as $sid) {
                    if (isset($students[$sid])) {
                        $recipients[] = ['type' => 'STUDENT', 'notice' => $n->id, 'role' => null, 'staff' => null, 'student' => $sid];
                    }
                }

                continue;
            }

            $roleId = $roleTo[$r] ?? null;

            if ($roleId && ! isset($seenRole[$roleId])) {
                $seenRole[$roleId] = true;
                $recipients[] = ['type' => 'ROLE', 'notice' => $n->id, 'role' => $roleId, 'staff' => null, 'student' => null];
            }
        }
    }

    // ------------------------------------------------------------- events ---
    // An event is a notice with a date. Holiday entries of the calendar are
    // events too (the holidays list itself belongs to 30_attendance).
    // 2021-22 (academic 1) holds only the vendor's lorem-ipsum samples of 2019.
    $events = $im->rows('SELECT * FROM '.$im->s('sm_events').' WHERE academic_id <> 1 ORDER BY id');
    $nextId = (int) $im->value('SELECT COALESCE(MAX(id), 0) FROM '.$im->s('sm_notice_boards')) + 1;
    $teacherRole = $roleTo[4] ?? null;
    $staffRoles = array_values(array_unique(array_filter(array_diff_key($roleTo, [2 => 1, 3 => 1]))));

    foreach ($events as $e) {
        $from = Importer::date($e->from_date);

        if ($from === null) {
            continue;
        }

        $to = Importer::date($e->to_date);
        $id = $nextId++;
        $created = Importer::date($e->created_at);
        $heading = mb_substr(Importer::clean($e->event_title) ?? 'Event', 0, 160);
        $text = $body($e->event_des);
        $noticeRows[] = [
            'id' => $id,
            'school_id' => $school,
            'academic_session_id' => isset($sessions[(int) $e->academic_id]) ? $e->academic_id : $current,
            'title' => $heading,
            'body' => $text !== null && strcasecmp(trim($text), $heading) !== 0 ? $text : null,
            'kind' => 'EVENT',
            'audience' => 'CUSTOM',
            'event_on' => $from,
            'venue' => mb_substr((string) Importer::clean($e->event_location), 0, 120) ?: null,
            'publish_on' => $created !== null && $created < $from ? $created : $from,
            'expires_on' => $to !== null && $to >= $from ? $to : $from,
            'is_pinned' => 0,
            'status' => 'PUBLISHED',
            'published_at' => $e->created_at ?: $now,
            'published_by' => $user($e->created_by),
            'created_by' => $user($e->created_by),
            'created_at' => $e->created_at ?: $now,
            'updated_at' => $e->updated_at ?: $now,
        ];

        $for = strtolower(trim((string) $e->for_whom));
        $readers = match ($for) {
            'teacher' => [$teacherRole],
            'student', 'parent' => [$parentRole],
            default => array_merge([$parentRole], $staffRoles),
        };

        foreach (array_unique(array_filter($readers)) as $roleId) {
            $recipients[] = ['type' => 'ROLE', 'notice' => $id, 'role' => $roleId, 'staff' => null, 'student' => null];
        }
    }

    // Every row needs the same keys for one insert.
    $noticeRows = array_map(fn (array $r) => $r + ['event_on' => null, 'venue' => null], $noticeRows);
    $im->insert('notices', $noticeRows);
    $im->insert('notice_recipients', array_map(fn (array $r) => [
        'school_id' => $school,
        'notice_id' => $r['notice'],
        'recipient_type' => $r['type'],
        'role_id' => $r['role'],
        'staff_id' => $r['staff'],
        'student_id' => $r['student'],
        'school_class_id' => null,
        'section_id' => null,
        'created_at' => $now,
        'updated_at' => $now,
    ], $recipients), 2000);

    $im->log('notices: '.count($rows).' Infix rows -> '.(int) $im->value("SELECT COUNT(*) FROM notices WHERE kind = 'NOTICE'")
        ." ({$left['deleted']} deleted in Infix, {$left['website']} website copies / PDF-only left out)");
    $im->log('tasks done 7 of 14: notices');
    $im->log('events: '.(int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_events')).' Infix rows ('.count($events).' real, the rest 2019 demo) -> '.(int) $im->value("SELECT COUNT(*) FROM notices WHERE kind = 'EVENT'")
        .'; notice readers '.$count('notice_recipients'));
    $im->log('tasks done 8 of 14: events');

    // --------------------------------------------- transfer certificates ---
    // One TC per Infix row. A pupil with more than one keeps the newest as
    // ISSUED; the older ones are CANCELLED (only one live TC per pupil).
    // Infix numbers restart every year; this ERP keeps one register, so a
    // number from an earlier year carries its year: "0169/2021-22". The
    // current year's numbers stay as they are and new TCs follow on.
    $service = app(\App\Services\TransferCertificateService::class);
    $printable = new ReflectionMethod($service, 'printable');
    $schoolModel = \App\Models\School::query()->find($school);
    $letterhead = \App\Support\Printing\Letterhead::for($schoolModel);
    $sessionNames = [];
    foreach ($im->rows('SELECT id, name FROM academic_sessions') as $s) {
        $sessionNames[(int) $s->id] = $s->name;
    }
    $activeStatus = $im->lookup('student_status', 'ACTIVE');
    $studentModels = \App\Models\Student::query()->withoutGlobalScopes() // scope-exempt: import, one school
        ->whereIn('id', array_map(fn ($r) => (int) $r->student_id, $im->rows('SELECT DISTINCT student_id FROM '.$im->s('sm_generate_tcs'))))
        ->get()->keyBy('id');
    $enrollments = [];
    foreach ($im->rows('SELECT id, student_id, academic_session_id, school_class_id, section_id, status FROM enrollments ORDER BY academic_session_id') as $e) {
        $enrollments[(int) $e->student_id][(int) $e->academic_session_id] = $e;
    }
    $latest = [];
    foreach ($im->rows('SELECT student_id, MAX(id) id FROM '.$im->s('sm_generate_tcs').' WHERE COALESCE(is_cancel, 0) = 0 GROUP BY student_id') as $r) {
        $latest[(int) $r->student_id] = (int) $r->id;
    }

    $dash = fn ($v) => ($t = Importer::clean($v)) === null || $t === '-' ? '' : $t;
    $tcs = $im->rows('SELECT * FROM '.$im->s('sm_generate_tcs').' ORDER BY id');
    $usedNumbers = [];
    $tcRows = [];
    $dropped = 0;

    foreach ($tcs as $t) {
        $student = $studentModels[(int) $t->student_id] ?? null;
        $session = isset($sessions[(int) $t->academic_id]) ? (int) $t->academic_id : null;

        if (! $student || ! $session) {
            $dropped++;

            continue;
        }

        $byYear = $enrollments[(int) $t->student_id] ?? [];
        $enrollment = $byYear[$session] ?? (end($byYear) ?: null);
        $serial = (int) $t->serial_no;
        $number = str_pad((string) $serial, 4, '0', STR_PAD_LEFT).($session === $current ? '' : '/'.$sessionNames[$session]);

        // Infix gave a few numbers twice in a year (to two pupils): the
        // second one gets "-2" after it.
        $base = $number;
        $n = 2;

        while (isset($usedNumbers[$number])) {
            $number = $base.'-'.$n++;
        }

        $usedNumbers[$number] = true;
        $admitted = Importer::date($t->date_of_admission);
        $applied = Importer::date($t->date_application_certificate) ?? Importer::date($t->created_at);
        $issued = Importer::date($t->date_issue_certificate) ?? $applied;
        $promotion = implode(', ', array_filter([$dash($t->in_the_same_class2nd), $dash($t->in_the_same_class2nd_if_so), $dash($t->in_the_same_class2nd_in_words)]));
        $subjects = array_values(array_filter(array_map(fn ($s) => mb_substr((string) Importer::clean($s), 0, 80), preg_split('/[,\n]/', (string) $t->subjects_studied))));

        $values = [
            'pen' => (string) $student->pen,
            'pupil_name' => (string) Importer::clean($t->student_name),
            'mother_name' => $dash($t->mothers_name),
            'father_name' => $dash($t->fathers_name),
            'nationality' => $dash($t->nationality),
            'category' => $dash($t->caste),
            'first_admission' => trim(($admitted ? date('d/m/Y', strtotime($admitted)) : '').', '.$dash($t->first_admission_class), ', '),
            'dob' => (string) Importer::date($t->date_of_birth),
            'last_class' => $dash($t->class_in_last_studied),
            'last_exam' => $dash($t->last_exam),
            'failed' => $dash($t->in_same_class),
            'subjects' => array_slice($subjects, 0, 40),
            'promotion' => $promotion,
            'dues_paid_upto' => trim($dash($t->last_fee_month_dues_paid).($dash($t->last_fee_month) !== '' ? ' ('.$dash($t->last_fee_month).')' : '')),
            'concession' => $dash($t->fee_concession),
            'working_days' => $dash($t->total_no_working_days),
            'days_present' => $dash($t->total_no_working_days_present),
            'ncc' => $dash($t->ncc_a_certificate),
            'games' => $dash($t->extra_curricular_activitiess),
            'conduct' => $dash($t->general_conduct),
            'reason' => $dash($t->reasons_for_leaving),
            'remarks' => $dash($t->any_other_remarks),
            'application_date' => (string) $applied,
            'issue_date' => (string) $issued,
        ];

        $live = ($latest[(int) $t->student_id] ?? null) === (int) $t->id;
        $cancelledInInfix = (int) $t->is_cancel === 1;
        $status = $live ? 'ISSUED' : 'CANCELLED';
        $issuedAt = $issued ? $issued.' '.date('H:i:s', strtotime((string) ($t->created_at ?: '12:00:00'))) : ($t->created_at ?: $now);

        $tcRows[] = [
            'id' => $t->id,
            'school_id' => $school,
            'academic_session_id' => $session,
            'student_id' => $t->student_id,
            'school_class_id' => $enrollment?->school_class_id,
            'section_id' => $enrollment?->section_id,
            'enrollment_id' => $enrollment?->id,
            'format' => 'standard',
            'serial' => $serial ?: null,
            'number' => substr($number, 0, 30),
            'status' => $status,
            'data' => json_encode([
                'values' => $values,
                'print' => $printable->invoke($service, 'standard', $values, $schoolModel, $student, $number),
            ], JSON_UNESCAPED_UNICODE),
            'letterhead' => json_encode($letterhead, JSON_UNESCAPED_UNICODE),
            'application_date' => $applied,
            'issue_date' => $issued,
            'dues_at_issue' => null,
            'previous_status_id' => $activeStatus,
            'previous_enrollment_status' => 'ACTIVE',
            'prepared_by' => $user($t->created_by),
            'issued_at' => $issuedAt,
            'issued_by' => $user($t->created_by),
            'cancelled_at' => $live ? null : ($cancelledInInfix ? (Importer::date($t->cancel_date) ?? $t->updated_at) : $t->updated_at) ?? $now,
            'cancelled_by' => $live ? null : $user($cancelledInInfix ? $t->cancel_by : $t->updated_by),
            'cancel_reason' => $live ? null : ($cancelledInInfix ? 'Cancelled in the old ERP' : 'A later TC was made for this pupil in the old ERP'),
            'reprint_count' => 0,
            'created_at' => $t->created_at ?: $now,
            'updated_at' => $t->updated_at ?: $now,
        ];
    }

    $im->insert('transfer_certificates', $tcRows, 200);

    // New TCs carry on from this year's last Infix number.
    $last = (int) $im->value('SELECT COALESCE(MAX(CAST(serial_no AS UNSIGNED)), 0) FROM '.$im->s('sm_generate_tcs').' WHERE academic_id = ?', [$current]);
    DB::table('document_sequences')->insert([
        'school_id' => $school, 'series' => 'TC', 'session_key' => 0, 'last_value' => $last, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $im->log('TCs: '.count($tcs).' Infix rows -> '.$count('transfer_certificates').' ('
        .(int) $im->value("SELECT COUNT(*) FROM transfer_certificates WHERE status = 'ISSUED'").' issued, '
        .(int) $im->value("SELECT COUNT(*) FROM transfer_certificates WHERE status = 'CANCELLED'")." replaced/cancelled, {$dropped} unmapped); next TC no. ".($last + 1)
        .'; TC scans (sm_tc_files, '.(int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_tc_files')).') left out: files not in the dump');
    $im->log('tasks done 9 of 14: transfer certificates');

    // ------------------------------------------- admission applications ---
    // Only the forms for 2027-28 (session 9): none of them has become a
    // pupil yet (is_selected = 0). Older years were admitted or turned down
    // in Infix and stay there.
    //
    // Class: the Infix form has no class field. admission_controls opened
    // the 2027-28 form for NURSERY only (ages 3-4 on 2027-04-01) and every
    // child is 3 on that day, so all go to Nursery.
    // Status: SUBMITTED (waiting for the office) for all, whether or not
    // Infix had "approved" the form - this ERP's APPROVED means admitted.
    // Number: APP-2027-<Infix application id>, so the number a parent holds
    // still finds the form; new forms carry on after the highest.
    // Gender: the school is a girls' school (every pupil on roll is F).
    // Parents: mobile_number_1 is taken as the father's and the contact
    // number, mobile_number_2 as the mother's. Documents: files not in the
    // dump, so the office uploads them at review.
    $admSession = (int) DB::table('academic_sessions')->where('name', '2027-28')->value('id');
    $nursery = (int) DB::table('school_classes')->where('code', 'NURSERY')->value('id');
    $forms = $admSession && $nursery
        ? $im->rows('SELECT * FROM '.$im->s('sm_new_admissions')." WHERE cur_session = '2027-2028' AND COALESCE(is_test, 0) = 0 AND COALESCE(is_selected, 0) = 0 ORDER BY application_id")
        : [];
    $documentRules = app(\App\Support\Admissions\AdmissionDocumentRules::class)->snapshot();
    $blank = app(\App\Support\Admissions\AdmissionFormCatalogue::class)->blank();
    $steps = count(app(\App\Support\Admissions\AdmissionFormCatalogue::class)->sections());
    $code = fn (string $type, ?string $c) => $c !== null && $im->lookup($type, $c) !== null ? $c : null;
    $json = fn (?string $text) => is_array($d = json_decode((string) $text, true)) ? $d : [];
    $text = fn ($v) => ($t = Importer::clean(is_scalar($v) ? (string) $v : null)) === null ? null : $t;
    $tongue = function (?string $v) use ($code): ?string {
        $first = strtolower((string) preg_split('/[\s,\/]+/', trim((string) $v))[0]);

        return $code('mother_tongue', match ($first) {
            'hindi', 'hindu' => 'HIN', 'english' => 'ENG', 'sindhi' => 'SND', 'punjabi' => 'PUN',
            'tamil' => 'TAM', 'urdu' => 'URD', 'gujarati' => 'GUJ', 'marathi' => 'MAR', 'bengali' => 'BEN',
            '' => null, default => 'OTH',
        });
    };
    $religion = fn (?string $v) => $code('religion', match (strtolower(trim((string) $v))) {
        'hindu' => 'HIN', 'muslim' => 'MUS', 'christian' => 'CHR', 'sikh' => 'SIK', 'buddhist' => 'BUD',
        'jain' => 'JAI', 'parsi' => 'PAR', '' => null, default => 'OTH',
    });
    $category = fn (?string $v) => $code('category', match (strtolower(trim((string) $v))) {
        'general', 'gen' => 'GEN', 'obc' => 'OBC', 'sc' => 'SC', 'st' => 'ST', 'ews' => 'EWS', default => null,
    });
    // A sibling named on the form, found when exactly one pupil on roll has that name.
    $onRoll = [];
    foreach ($im->rows("SELECT id, admission_no, TRIM(CONCAT(first_name, ' ', COALESCE(last_name, ''))) name FROM students WHERE status = 'ACTIVE'") as $s) {
        $onRoll[strtolower((string) Importer::clean($s->name))][] = $s->admission_no;
    }
    $knownAadhaar = array_flip(array_filter(array_map(fn ($r) => (string) $r->aadhaar, $im->rows('SELECT aadhaar FROM students WHERE aadhaar IS NOT NULL'))));

    $appRows = [];
    $siblingsFound = 0;
    $alreadyPupils = [];

    foreach ($forms as $f) {
        $name = Importer::clean($f->candidate_name) ?? 'Applicant';
        $parts = explode(' ', $name);
        $last = count($parts) > 1 ? array_pop($parts) : null;
        $first = implode(' ', $parts);
        $father = $json($f->fathers_details);
        $mother = $json($f->mothers_details);
        $home = $json($f->residential_address);
        $sibling = $json($f->siblings);
        $address = $text($home['permanent_address'] ?? null) ?? $text($home['current_address'] ?? null);
        $isKota = $address !== null && stripos($address, 'kota') !== false;
        $pin = $address !== null && preg_match('/\b(3[0-4]\d{4})\b/', $address, $pm) ? $pm[1] : null;
        $mobile1 = Importer::mobile($f->mobile_number_1);
        $mobile2 = Importer::mobile($f->mobile_number_2);
        $occupation = fn (array $p) => $text(implode(', ', array_filter([
            $text($p['occupation']['name'] ?? null),
            $text($p['occupation']['designation'] ?? null),
        ])));
        $income = preg_replace('/\D+/', '', (string) ($father['occupation']['annual_income'] ?? ''));
        $siblingNo = null;

        if (strtolower((string) ($sibling['is_sibling'] ?? '')) === 'yes') {
            $match = $onRoll[strtolower((string) Importer::clean($sibling['name'] ?? ''))] ?? [];

            if (count($match) === 1) {
                $siblingNo = $match[0];
                $siblingsFound++;
            }
        }

        $aadhaar = preg_replace('/\D+/', '', (string) $f->aadhar_no);

        if (isset($knownAadhaar[$aadhaar])) {
            $alreadyPupils[] = $f->application_id;
        }

        $data = array_merge($blank, [
            'school_class_id' => $nursery,
            'first_name' => mb_substr($first, 0, 60),
            'last_name' => $last !== null ? mb_substr($last, 0, 60) : null,
            'dob' => Importer::date($f->candidate_dob),
            'gender' => $code('gender', 'F'),
            'contact_mobile' => $mobile1 ?? $mobile2,
            'nationality' => strtolower(trim((string) $f->nationality)) === 'indian' || trim((string) $f->nationality) === '' ? 'IN' : $code('nationality', 'OTH'),
            'religion_code' => $religion($f->religion),
            'category_code' => $category($f->category),
            'mother_tongue_code' => $tongue($f->mother_tongue),
            'aadhaar' => strlen($aadhaar) === 12 ? $aadhaar : null,
            'is_single_parent' => false,
            'father_name' => $text($father['name'] ?? null),
            'father_mobile' => $mobile1,
            'father_email' => $text(strtolower((string) ($f->father_email_id ?: $f->email_id))),
            'father_occupation' => $occupation($father),
            'father_annual_income' => $income !== '' ? (int) $income : null,
            'mother_name' => $text($mother['name'] ?? null),
            'mother_mobile' => $mobile2 !== $mobile1 ? $mobile2 : null,
            'mother_email' => $text(strtolower((string) $f->mother_email_id)),
            'mother_occupation' => $occupation($mother),
            'sibling_admission_no' => $siblingNo,
            'permanent_address' => $address,
            'permanent_state_code' => $isKota || $pin !== null || ($address !== null && stripos($address, 'rajasthan') !== false) ? $code('state', 'RJ') : null,
            'permanent_district' => $isKota ? 'Kota' : null,
            'permanent_city' => $isKota ? 'Kota' : null,
            'permanent_pin' => $pin,
            'admission_type_code' => $code('admission_type', 'NEW'),
            'emergency_source' => 'FATHER',
            'declaration' => true,
        ]);
        $data = \App\Http\Requests\StudentRequest::withEmergencyFromParent($data);
        $serial = (int) $f->application_id;

        $appRows[] = [
            'school_id' => $school,
            'academic_session_id' => $admSession,
            'serial' => $serial,
            'application_no' => 'APP-2027-'.str_pad((string) $serial, 5, '0', STR_PAD_LEFT),
            'source' => 'ONLINE',
            'status' => 'SUBMITTED',
            'resume_token_hash' => null,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'document_rules' => json_encode($documentRules, JSON_UNESCAPED_UNICODE),
            'step' => $steps,
            'school_class_id' => $nursery,
            'section_id' => null,
            'first_name' => mb_substr($first, 0, 60),
            'last_name' => $last !== null ? mb_substr($last, 0, 60) : null,
            'dob' => Importer::date($f->candidate_dob),
            'contact_mobile' => $mobile1 ?? $mobile2,
            'submitted_at' => $f->created_at,
            'created_at' => $f->created_at ?: $now,
            'updated_at' => $f->updated_at ?: $now,
        ];
    }

    DB::table('admission_documents')->delete();
    DB::table('admission_applications')->delete();
    DB::statement('ALTER TABLE admission_applications AUTO_INCREMENT = 1');
    $im->insert('admission_applications', $appRows);

    DB::table('document_sequences')->where('series', \App\Services\OnlineAdmissionService::SERIES)->delete();

    if ($appRows !== []) {
        DB::table('document_sequences')->insert([
            'school_id' => $school, 'series' => \App\Services\OnlineAdmissionService::SERIES, 'session_key' => $admSession,
            'last_value' => max(array_column($appRows, 'serial')), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $all = (int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_new_admissions')." WHERE cur_session = '2027-2028'");
    $im->log("admission applications 2027-28: {$all} Infix forms -> ".$count('admission_applications')
        .' (class Nursery, SUBMITTED; '.count(array_filter($appRows, fn ($r) => $r['last_name'] === null)).' with a one-word name, '
        ."{$siblingsFound} siblings linked by admission no.; already pupils by Aadhaar: ".($alreadyPupils === [] ? 'none' : implode(', ', $alreadyPupils)).')');
    $im->log('tasks done 10 of 14: admission applications 2027-28');

    // ------------------------------------------------------------- gallery ---
    // Only the YouTube video: photos are files the dump does not hold.
    $gallery = DB::connection('gallery');
    $gallery->statement('SET FOREIGN_KEY_CHECKS = 0');
    $gallery->table('gallery_media')->delete();
    $gallery->table('gallery_posts')->delete();
    $gallery->statement('ALTER TABLE gallery_media AUTO_INCREMENT = 1');
    $gallery->statement('ALTER TABLE gallery_posts AUTO_INCREMENT = 1');
    $position = 0;

    foreach ($im->rows('SELECT * FROM '.$im->s('sm_photo_videos')." WHERE type = 'video' ORDER BY id") as $v) {
        $url = trim((string) ($v->video_link ?: $v->embed_link));

        if (! preg_match('~(?:v=|embed/|youtu\.be/|shorts/)([A-Za-z0-9_-]{6,20})~', $url, $m)) {
            continue;
        }

        $postId = $gallery->table('gallery_posts')->insertGetId([
            'kind' => 'video',
            'title' => mb_substr((string) Importer::clean($v->video_name), 0, 150) ?: null,
            'caption' => null,
            'posted_by' => isset($users[1]) ? 1 : null,
            'posted_at' => Importer::date($v->created_at) ?? date('Y-m-d'),
            'position' => ++$position,
            'created_at' => $v->created_at ?: $now,
            'updated_at' => $now,
        ]);
        $gallery->table('gallery_media')->insert([
            'post_id' => $postId,
            'sort' => 0,
            'type' => 'youtube',
            'youtube_id' => $m[1],
            'youtube_url' => $url,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $gallery->statement('SET FOREIGN_KEY_CHECKS = 1');
    $im->log('gallery: '.(int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_photo_videos'))." Infix rows -> {$position} video post(s); "
        .(int) $im->value('SELECT COUNT(*) FROM '.$im->s('sm_photo_videos')." WHERE type = 'photo'").' photos in '
        .(int) $im->value('SELECT COUNT(DISTINCT album_name) FROM '.$im->s('sm_photo_videos')." WHERE type = 'photo'").' albums left out (files not in the dump)');
    $im->log('tasks done 14 of 14: gallery (leave, transport, front desk, inventory and pre-2027 online admissions left out)');
};
