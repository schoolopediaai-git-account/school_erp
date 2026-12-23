<?php

/**
 * Attendance: student days, staff days and holidays.
 *
 * Infix codes (sm_student_attendances.attendance_type, sm_staff_attendences.attendence_type):
 *   P present -> P, A absent -> A, L late -> L,
 *   F half day -> H (this ERP's half-day code; App\Support\Attendance\AttendanceStatus),
 *   H holiday -> no attendance row. Infix's "mark holiday" button writes an H
 *     row (note "Holiday") for every student of a class. A day on which every
 *     marked row is H (and it is not a Sunday) becomes a students' holiday in
 *     `holidays`; on a day other classes were marked normally the H rows are
 *     dropped (this ERP keeps holidays school-wide, not per class).
 *   NULL (never marked) -> dropped.
 *
 * The session comes from the date (sessions run 1 April - 31 March), not from
 * Infix's academic_id, which is wrong on a few rows (April 2026 days filed
 * under 2025-26). Class and section come from the student's enrollment for
 * that session. One row per student per day: on a repeated day the newest
 * Infix row wins.
 *
 * sm_holidays -> holidays (applies to both), except "School ReOpen", which is
 * a notice, not a closed day. sm_weekends has no place: this ERP's weekly off
 * is Sunday, fixed in code. sm_subject_attendances is empty.
 */

use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

return function (Importer $im): void {
    $now = now()->format('Y-m-d H:i:s');
    $school = $im->schoolId;

    $im->wipe(['student_attendances', 'staff_attendances', 'holidays']);

    // ------------------------------------------------- student attendance ---
    $stage = $im->s('zz_att');
    DB::statement("DROP TABLE IF EXISTS {$stage}");
    DB::statement("CREATE TABLE {$stage} (
        id BIGINT PRIMARY KEY, student_id BIGINT, d DATE, raw VARCHAR(10) NULL, code VARCHAR(4) NULL,
        session_id BIGINT NULL, notes VARCHAR(500) NULL, created_by BIGINT NULL,
        created_at DATETIME NULL, updated_at DATETIME NULL, keep_row TINYINT DEFAULT 0,
        KEY (student_id, d), KEY (d), KEY (session_id), KEY (student_id, session_id))");

    $im->run("INSERT INTO {$stage} (id, student_id, d, raw, code, session_id, notes, created_by, created_at, updated_at)
        SELECT a.id, a.student_id, a.attendance_date, a.attendance_type,
            CASE UPPER(TRIM(a.attendance_type)) WHEN 'P' THEN 'P' WHEN 'A' THEN 'A' WHEN 'L' THEN 'L' WHEN 'F' THEN 'H' ELSE NULL END,
            (SELECT ses.id FROM academic_sessions ses WHERE a.attendance_date BETWEEN ses.starts_on AND ses.ends_on LIMIT 1),
            NULLIF(TRIM(a.notes), ''), a.created_by, a.created_at, a.updated_at
        FROM {$im->s('sm_student_attendances')} a");

    // One row per student per day: the newest marked row.
    $keep = $im->s('zz_att_keep');
    DB::statement("DROP TABLE IF EXISTS {$keep}");
    DB::statement("CREATE TABLE {$keep} (id BIGINT PRIMARY KEY) AS
        SELECT id FROM (
            SELECT id, ROW_NUMBER() OVER (PARTITION BY student_id, d ORDER BY COALESCE(updated_at, created_at) DESC, id DESC) rn
            FROM {$stage} WHERE code IS NOT NULL
        ) r WHERE r.rn = 1");
    $im->run("UPDATE {$stage} z JOIN {$keep} k ON k.id = z.id SET z.keep_row = 1");
    DB::statement("DROP TABLE {$keep}");

    $im->log('Student attendance, Infix rows by session (from the date) and code:');
    foreach ($im->rows("SELECT COALESCE(session_id, 0) s, COALESCE(raw, 'NULL') raw, COUNT(*) n FROM {$stage} GROUP BY 1, 2 ORDER BY 1, 2") as $r) {
        $im->log("  src session {$r->s} {$r->raw}: {$r->n}");
    }

    // A month at a time, in date order: one 300k-row statement holds its
    // locks and undo for half an hour on a small buffer pool.
    DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $inserted = 0;

    foreach ($im->rows("SELECT DISTINCT DATE_FORMAT(d, '%Y-%m-01') m FROM {$stage} WHERE keep_row = 1 AND session_id IS NOT NULL ORDER BY m") as $month) {
        $inserted += $im->run("INSERT INTO student_attendances
                (school_id, academic_session_id, student_id, enrollment_id, school_class_id, section_id, date, status, remark, marked_by, created_at, updated_at)
            SELECT STRAIGHT_JOIN {$school}, z.session_id, z.student_id, e.id, e.school_class_id, e.section_id, z.d, z.code,
                CASE WHEN z.notes IS NULL OR z.notes = 'Holiday' THEN NULL ELSE LEFT(z.notes, 120) END,
                u.id, COALESCE(z.created_at, '{$now}'), COALESCE(z.updated_at, z.created_at, '{$now}')
            FROM {$stage} z
            JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.session_id
            LEFT JOIN users u ON u.id = z.created_by
            WHERE z.keep_row = 1 AND z.d >= ? AND z.d < ? + INTERVAL 1 MONTH
            ORDER BY z.d, z.student_id", [$month->m, $month->m]);
    }

    $im->log("{$inserted} student attendance rows written");

    // Why the rest did not come across.
    $dropped = $im->rows("SELECT
            SUM(z.raw IS NULL OR TRIM(z.raw) = '') never_marked,
            SUM(UPPER(z.raw) = 'H') holiday_marker,
            SUM(z.code IS NOT NULL AND z.keep_row = 0) repeated_day,
            SUM(z.keep_row = 1 AND z.session_id IS NULL) date_outside_sessions,
            SUM(z.keep_row = 1 AND z.session_id IS NOT NULL AND e.id IS NULL) no_enrollment_that_year
        FROM {$stage} z
        LEFT JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.session_id")[0];
    $im->log('  left out: '.json_encode($dropped));

    foreach ($im->rows("SELECT z.d, COUNT(*) n FROM {$stage} z WHERE z.keep_row = 1 AND z.session_id IS NULL GROUP BY z.d") as $r) {
        $im->log("    date outside every session: {$r->d} ({$r->n} rows)");
    }

    // Source (kept rows, by target code) against target, per session.
    $src = [];
    foreach ($im->rows("SELECT STRAIGHT_JOIN z.session_id s, z.code, COUNT(*) n FROM {$stage} z
            JOIN enrollments e ON e.student_id = z.student_id AND e.academic_session_id = z.session_id
            WHERE z.keep_row = 1 GROUP BY 1, 2") as $r) {
        $src[$r->s.'|'.$r->code] = (int) $r->n;
    }
    $mismatch = 0;
    foreach ($im->rows('SELECT academic_session_id s, status, COUNT(*) n FROM student_attendances GROUP BY 1, 2 ORDER BY 1, 2') as $r) {
        $want = $src[$r->s.'|'.$r->status] ?? 0;
        $mismatch += $want === (int) $r->n ? 0 : 1;
        $im->log(sprintf('  session %s %-2s  infix %7d  target %7d%s', $r->s, $r->status, $want, $r->n, $want === (int) $r->n ? '' : '  MISMATCH'));
    }
    $im->log($mismatch === 0 ? '  student attendance counts match' : "  {$mismatch} student attendance counts differ");

    // ------------------------------------------------------------ holidays ---
    $holidays = 0;

    foreach ($im->rows('SELECT holiday_title, from_date, to_date FROM '.$im->s('sm_holidays').' WHERE active_status = 1 ORDER BY from_date') as $h) {
        if (stripos((string) $h->holiday_title, 'reopen') !== false) {
            $im->log("  holiday \"{$h->holiday_title}\" {$h->from_date} left out: a notice, not a closed day");

            continue;
        }

        $from = Importer::date($h->from_date);
        $to = Importer::date($h->to_date) ?? $from;

        for ($d = $from; $d !== null && $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            if (date('N', strtotime($d)) === '7') {
                continue;
            }

            $holidays += $im->run("INSERT IGNORE INTO holidays (school_id, academic_session_id, date, name, applies_to, created_at, updated_at, alive)
                SELECT {$school}, (SELECT id FROM academic_sessions WHERE ? BETWEEN starts_on AND ends_on LIMIT 1), ?, ?, 'both', '{$now}', '{$now}', 1",
                [$d, $d, substr((string) Importer::clean($h->holiday_title), 0, 80)]);
        }
    }

    // Days Infix's "mark holiday" shut for every class that was marked.
    $fromMarks = $im->run("INSERT IGNORE INTO holidays (school_id, academic_session_id, date, name, applies_to, created_at, updated_at, alive)
        SELECT {$school}, MIN(z.session_id), z.d, 'Holiday', 'students', '{$now}', '{$now}', 1
        FROM {$stage} z
        WHERE z.session_id IS NOT NULL AND DAYOFWEEK(z.d) <> 1
        GROUP BY z.d
        HAVING SUM(UPPER(z.raw) = 'H') > 0 AND SUM(z.code IS NOT NULL) = 0");

    $im->log("{$holidays} holidays from sm_holidays, {$fromMarks} from days marked Holiday for every class");

    foreach ($im->rows("SELECT z.d, SUM(UPPER(z.raw) = 'H') h, SUM(z.code IS NOT NULL) marked FROM {$stage} z
            GROUP BY z.d HAVING h > 0 AND (marked > 0 OR DAYOFWEEK(z.d) = 1) ORDER BY z.d") as $r) {
        $im->log("    {$r->d}: {$r->h} Holiday rows dropped (".($r->marked > 0 ? "{$r->marked} others marked that day" : 'a Sunday').')');
    }

    // --------------------------------------------------- staff attendance ---
    $staffStage = $im->s('zz_staff_att');
    DB::statement("DROP TABLE IF EXISTS {$staffStage}");
    DB::statement("CREATE TABLE {$staffStage} AS
        SELECT a.id, a.staff_id, a.attendence_date d, a.attendence_type raw,
            CASE UPPER(TRIM(a.attendence_type)) WHEN 'P' THEN 'P' WHEN 'A' THEN 'A' WHEN 'L' THEN 'L' WHEN 'F' THEN 'H' ELSE NULL END code,
            (SELECT ses.id FROM academic_sessions ses WHERE a.attendence_date BETWEEN ses.starts_on AND ses.ends_on LIMIT 1) session_id,
            NULLIF(TRIM(a.notes), '') notes, a.created_by, a.created_at, a.updated_at,
            ROW_NUMBER() OVER (PARTITION BY a.staff_id, a.attendence_date ORDER BY a.id DESC) rn
        FROM {$im->s('sm_staff_attendences')} a");

    $staffIn = $im->run("INSERT INTO staff_attendances (school_id, academic_session_id, staff_id, date, status, remark, marked_by, created_at, updated_at)
        SELECT {$school}, z.session_id, z.staff_id, z.d, z.code, LEFT(z.notes, 120), u.id,
            COALESCE(z.created_at, '{$now}'), COALESCE(z.updated_at, z.created_at, '{$now}')
        FROM {$staffStage} z
        JOIN staff st ON st.id = z.staff_id
        LEFT JOIN users u ON u.id = z.created_by
        WHERE z.code IS NOT NULL AND z.rn = 1 AND z.d IS NOT NULL");

    $srcStaff = [];
    foreach ($im->rows("SELECT COALESCE(session_id, 0) s, COALESCE(raw, 'NULL') raw, COUNT(*) n FROM {$staffStage} GROUP BY 1, 2") as $r) {
        $srcStaff[] = "session {$r->s} {$r->raw}: {$r->n}";
    }
    $im->log('Staff attendance, Infix: '.implode(', ', $srcStaff));

    foreach ($im->rows('SELECT academic_session_id s, status, COUNT(*) n FROM staff_attendances GROUP BY 1, 2 ORDER BY 1, 2') as $r) {
        $im->log("  target session {$r->s} {$r->status}: {$r->n}");
    }
    $im->log("{$staffIn} staff attendance rows written");
};
