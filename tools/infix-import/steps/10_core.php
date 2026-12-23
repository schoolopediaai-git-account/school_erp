<?php

/**
 * Core masters: the school row, sessions, classes, sections, subjects,
 * logins, staff, families + guardians, students and one enrollment per
 * student per session.
 *
 * Kept ids: academic_sessions = sm_academic_years, users = users,
 * staff = sm_staffs, families = sm_parents, students = sm_students.
 * Maps made: zz_map_class (old_id -> new_id, stream_id), zz_map_section,
 * zz_map_subject, zz_map_role (Infix role -> roles.id).
 */

use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

return function (Importer $im): void {
    $now = now()->format('Y-m-d H:i:s');
    $school = $im->schoolId;

    $im->wipe([
        'enrollments', 'students', 'guardians', 'families', 'staff', 'users',
        'school_class_section', 'class_subject', 'subjects', 'sections', 'school_classes',
        'activity_logs',
    ]);

    // ------------------------------------------------------------ school ----
    $settings = $im->rows('SELECT * FROM '.$im->s('sm_general_settings').' LIMIT 1')[0] ?? null;

    if ($settings) {
        DB::table('schools')->where('id', $school)->update([
            'name' => 'Sophia Girls Sr. Sec. School',
            'code' => Importer::clean($settings->school_code),
            'affiliation_no' => Importer::clean($settings->affiliation_no),
            'address' => Importer::clean($settings->address),
            'phone' => substr((string) Importer::clean($settings->phone), 0, 20),
            'city' => 'Kota',
            'district' => 'Kota',
            'board_code' => 'CBSE',
            'updated_at' => $now,
        ]);
    }

    // ---------------------------------------------------------- sessions ----
    $years = $im->rows('SELECT id, year FROM '.$im->s('sm_academic_years').' WHERE school_id = 1 ORDER BY year');
    $currentId = (int) ($settings->academic_id ?? $settings->session_id ?? 0);

    DB::table('academic_sessions')->delete();

    foreach ($years as $y) {
        $start = (int) $y->year;
        DB::table('academic_sessions')->insert([
            'id' => $y->id,
            'school_id' => $school,
            'name' => $start.'-'.substr((string) ($start + 1), -2),
            'starts_on' => "{$start}-04-01",
            'ends_on' => ($start + 1).'-03-31',
            'is_current' => (int) $y->id === $currentId ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $im->log(count($years).' sessions, current id '.$currentId);

    // ------------------------------------------------------------ classes ---
    $order = ['NURSERY', 'LKG', 'HKG', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
    $classIds = [];

    foreach ($order as $i => $code) {
        $classIds[$code] = DB::table('school_classes')->insertGetId([
            'school_id' => $school,
            'code' => $code,
            'name' => $code === 'NURSERY' ? 'Nursery' : $code,
            'sequence' => $i + 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    $streams = [
        'SCIENCE' => $im->lookup('stream', 'SCI'),
        'COMMERCE' => $im->lookup('stream', 'COM'),
        'ARTS' => $im->lookup('stream', 'HUM'),
    ];
    $roman = [1 => 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    $mapClass = $im->makeMap('class', 'stream_id BIGINT NULL, session_id BIGINT NULL');

    foreach ($im->rows('SELECT id, class_name, academic_id FROM '.$im->s('sm_classes')) as $c) {
        $name = strtoupper(trim($c->class_name));
        $stream = null;

        if (preg_match('/(SCIENCE|COMMERCE|ARTS)/', $name, $m)) {
            $stream = $streams[$m[1]];
        }

        $base = trim(preg_replace('/[\(\-\s]*(SCIENCE|COMMERCE|ARTS)\)?/', '', $name));

        if (preg_match('/^CLASS-(\d+)$/', $base, $m)) {
            $base = $roman[(int) $m[1]] ?? $base;
        }

        $code = match ($base) {
            'NURSERY', 'NUR' => 'NURSERY',
            'UKG' => 'HKG',
            default => $base,
        };

        if (! isset($classIds[$code])) {
            throw new RuntimeException("Class \"{$c->class_name}\" (#{$c->id}) does not fit the class list.");
        }

        DB::statement("INSERT INTO {$mapClass} (old_id, new_id, stream_id, session_id) VALUES (?, ?, ?, ?)", [$c->id, $classIds[$code], $stream, $c->academic_id]);
    }

    // ----------------------------------------------------------- sections ---
    $mapSection = $im->makeMap('section');
    $sectionIds = [];

    foreach ($im->rows('SELECT id, section_name FROM '.$im->s('sm_sections')) as $s) {
        $name = trim($s->section_name);
        $key = strtoupper($name);

        if (! isset($sectionIds[$key])) {
            $sectionIds[$key] = DB::table('sections')->insertGetId([
                'school_id' => $school,
                'name' => strlen($name) <= 2 ? strtoupper($name) : ucfirst(strtolower($name)),
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::statement("INSERT INTO {$mapSection} (old_id, new_id) VALUES (?, ?)", [$s->id, $sectionIds[$key]]);
    }

    // Sections are per session here (2026-12-05): Infix's academic year is the
    // session (same id), so each year keeps the sections it ran.
    $im->run("INSERT IGNORE INTO school_class_section (school_id, academic_session_id, school_class_id, section_id, is_active, created_at, updated_at)
        SELECT DISTINCT {$school}, cs.academic_id, mc.new_id, ms.new_id, 1, '{$now}', '{$now}'
        FROM {$im->s('sm_class_sections')} cs
        JOIN academic_sessions a ON a.id = cs.academic_id
        JOIN {$mapClass} mc ON mc.old_id = cs.class_id
        JOIN {$mapSection} ms ON ms.old_id = cs.section_id");

    $im->log(count($classIds).' classes, '.count($sectionIds).' sections');

    // ----------------------------------------------------------- subjects ---
    $mapSubject = $im->makeMap('subject');
    $subjectIds = [];
    $usedCodes = [];
    $scholastic = $im->lookup('subject_kind', 'SCHOLASTIC');
    $coScholastic = $im->lookup('subject_kind', 'CO_SCHOLASTIC');
    $schoolSource = $im->lookup('subject_source', 'SCHOOL');
    $sort = 0;

    // Newest year first, so the name kept is the latest one.
    foreach ($im->rows('SELECT id, subject_name, subject_code, subject_type FROM '.$im->s('sm_subjects').' ORDER BY academic_id DESC, id') as $s) {
        $key = strtoupper(trim((string) $s->subject_code)).'|'.strtoupper(trim((string) $s->subject_name));

        if (! isset($subjectIds[$key])) {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9\-\.]+/', '', (string) $s->subject_code), 0, 12)) ?: 'SUB';
            $base = $code;
            $n = 2;

            while (isset($usedCodes[$code])) {
                $code = substr($base, 0, 9).'-'.$n++;
            }

            $usedCodes[$code] = true;
            $practical = strtoupper((string) $s->subject_type) === 'P';

            $subjectIds[$key] = DB::table('subjects')->insertGetId([
                'school_id' => $school,
                'code' => $code,
                'source' => 'SCHOOL',
                'source_id' => $schoolSource,
                'name' => substr(trim($s->subject_name), 0, 80),
                'short_name' => substr(trim((string) $s->subject_code), 0, 20),
                'type' => $practical ? 'PRACTICAL' : 'THEORY',
                'exam_type_id' => $im->lookup('subject_exam_type', $practical ? 'PRACTICAL' : 'THEORY'),
                'category' => 'SCHOLASTIC',
                'kind_id' => $scholastic,
                'result_as' => 'MARKS',
                'is_active' => 1,
                // NULL here hides the subject everywhere: exams, marks entry,
                // timetable and attendance all filter on this list.
                'modules' => json_encode(Subject::defaultModules('SCHOOL')),
                'sort_order' => ++$sort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::statement("INSERT INTO {$mapSubject} (old_id, new_id) VALUES (?, ?)", [$s->id, $subjectIds[$key]]);
    }

    // Subjects that are taught in a class (any year).
    $im->run("INSERT IGNORE INTO class_subject (school_id, school_class_id, subject_id, is_active, created_at, updated_at)
        SELECT DISTINCT {$school}, mc.new_id, mj.new_id, 1, '{$now}', '{$now}'
        FROM {$im->s('sm_assign_subjects')} a
        JOIN {$mapClass} mc ON mc.old_id = a.class_id
        JOIN {$mapSubject} mj ON mj.old_id = a.subject_id");

    $im->log(count($subjectIds).' subjects');

    // ------------------------------------------------------------- roles ----
    $role = fn (string $code) => (int) DB::table('roles')->where('code', $code)->value('id');
    $roleMap = [
        1 => 'super_admin', 2 => 'student', 3 => 'parent', 4 => 'teacher', 5 => 'admin',
        6 => 'accountant', 7 => 'receptionist', 8 => 'librarian', 9 => 'support_staff',
        10 => 'security', 11 => 'clerk', 12 => 'admin', 13 => 'admin', 14 => 'coordinator',
        15 => 'clerk', 16 => 'vice_principal', 17 => 'admin',
    ];
    $mapRole = $im->makeMap('role');

    foreach ($roleMap as $old => $code) {
        DB::statement("INSERT INTO {$mapRole} (old_id, new_id) VALUES (?, ?)", [$old, $role($code)]);
    }

    // The principal by designation, whatever Infix role they had.
    $principalStaff = $im->rows('SELECT id FROM '.$im->s('sm_staffs').' WHERE designation_id = 1 AND active_status = 1 AND deleted_at IS NULL');
    $principalIds = array_map(fn ($r) => (int) $r->id, $principalStaff);

    // ------------------------------------------------------------- users ----
    // Staff logins (every role but student and parent) and parent logins.
    // Students have no login in this ERP. One email signs in one person: a
    // repeated email keeps the staff login, else the newest.
    $users = $im->rows('SELECT u.*, st.id AS staff_id, st.designation_id
        FROM '.$im->s('users').' u
        LEFT JOIN '.$im->s('sm_staffs').' st ON st.user_id = u.id
        WHERE u.role_id <> 2
        ORDER BY (u.role_id = 3), u.id DESC');

    $seenEmails = [];
    $userRows = [];
    $skipped = 0;

    foreach ($users as $u) {
        $email = strtolower(trim((string) ($u->email ?: $u->username)));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || isset($seenEmails[$email])) {
            $skipped++;

            continue;
        }

        $seenEmails[$email] = true;
        $roleId = $role($roleMap[(int) $u->role_id] ?? 'support_staff');

        if ($u->staff_id && in_array((int) $u->staff_id, $principalIds, true) && (int) $u->role_id !== 1) {
            $roleId = $role('principal');
        }

        $blocked = (int) $u->active_status !== 1 || (int) $u->access_status === 0;

        $userRows[] = [
            'id' => $u->id,
            'name' => substr((string) Importer::clean($u->full_name) ?: $email, 0, 255),
            'email' => $email,
            'role_id' => $roleId,
            'password' => $u->password ?: bcrypt(str()->random(24)),
            'blocked_at' => $blocked ? $now : null,
            'blocked_reason' => $blocked ? 'Inactive in the old ERP' : null,
            'web_access' => 1,
            'app_access' => 1,
            'must_change_password' => 0,
            'academic_session_id' => null,
            'created_at' => $u->created_at ?: $now,
            'updated_at' => $now,
        ];
    }

    $im->insert('users', $userRows);
    $im->log(count($userRows).' logins ('.$skipped.' left out: no email, a bad one or a repeat)');

    // ------------------------------------------------------------- staff ----
    $designation = function (?int $id) use ($im): ?int {
        return match ($id) {
            1 => $im->lookup('designation', 'PRINCIPAL'),
            2 => $im->lookup('designation', 'PRT'),
            3 => $im->lookup('designation', 'PGT'),
            4 => $im->lookup('designation', 'SPORTS'),
            8 => $im->lookup('designation', 'NTT'),
            9 => $im->lookup('designation', 'COUNSELLOR'),
            10 => $im->lookup('designation', 'ACCOUNTANT'),
            11 => $im->lookup('designation', 'TGT'),
            13 => $im->lookup('designation', 'VICE_PRINCIPAL'),
            5 => $im->ensureLookup('designation', 'UDC'),
            12 => $im->ensureLookup('designation', 'LDC'),
            6 => $im->ensureLookup('designation', 'Manager / Primary in-charge'),
            7 => $im->ensureLookup('designation', 'KG in-charge'),
            14 => $im->ensureLookup('designation', 'Manager / KG in-charge'),
            15 => $im->ensureLookup('designation', 'Class IV'),
            16 => $im->ensureLookup('designation', 'Treasurer'),
            default => null,
        };
    };
    $department = function (?int $id) use ($im): ?int {
        return match ($id) {
            1, 7 => $im->lookup('department', 'ADMIN'),
            3 => $im->lookup('department', 'ACCOUNTS'),
            2 => $im->ensureLookup('department', 'Teachers'),
            4 => $im->ensureLookup('department', 'Internal management'),
            5 => $im->ensureLookup('department', 'Non-teaching staff'),
            6 => $im->ensureLookup('department', 'Class IV staff'),
            default => null,
        };
    };
    $gender = fn ($id) => match ((int) $id) {
        1 => $im->lookup('gender', 'M'),
        2 => $im->lookup('gender', 'F'),
        3 => $im->lookup('gender', 'O'),
        default => null,
    };
    $loginIds = array_flip(array_column($userRows, 'id'));
    $staffRows = [];
    $codes = [];

    foreach ($im->rows('SELECT * FROM '.$im->s('sm_staffs').' ORDER BY id') as $s) {
        $code = trim((string) $s->staff_no) ?: 'S'.$s->id;

        if (isset($codes[$code])) {
            $code .= '-'.$s->id;
        }

        $codes[$code] = true;
        $left = (int) $s->active_status !== 1 || $s->deleted_at !== null;
        $first = Importer::clean($s->first_name) ?? Importer::clean($s->full_name) ?? 'Staff';
        $isTeacher = in_array((int) $s->role_id, [4], true) || in_array((int) $s->designation_id, [2, 3, 4, 8, 11], true);
        $roleId = in_array((int) $s->id, $principalIds, true) ? $role('principal') : $role($roleMap[(int) $s->role_id] ?? 'support_staff');
        $marital = strtolower(trim((string) $s->marital_status));

        $staffRows[] = [
            'id' => $s->id,
            'school_id' => $school,
            'user_id' => isset($loginIds[$s->user_id]) ? $s->user_id : null,
            'role_id' => $roleId,
            'employee_code' => substr($code, 0, 30),
            'designation_id' => $designation($s->designation_id ? (int) $s->designation_id : null),
            'department_id' => $department($s->department_id ? (int) $s->department_id : null),
            'joined_on' => Importer::date($s->date_of_joining) ?? Importer::date($s->created_at) ?? '2021-04-01',
            'left_on' => $left ? (Importer::date($s->resigned_retired_date) ?? Importer::date($s->deleted_at) ?? Importer::date($s->updated_at)) : null,
            'status' => $left ? 'RESIGNED' : 'ACTIVE',
            'status_id' => $im->lookup('staff_status', $left ? 'RESIGNED' : 'ACTIVE'),
            'is_teaching' => $isTeacher ? 1 : 0,
            'first_name' => substr($first, 0, 60),
            'last_name' => substr((string) Importer::clean($s->last_name), 0, 60),
            'dob' => Importer::date($s->date_of_birth),
            'gender_id' => $gender($s->gender_id),
            'marital_status_id' => match ($marital) {
                'married' => $im->lookup('marital_status', 'MARRIED'),
                'unmarried', 'single' => $im->lookup('marital_status', 'SINGLE'),
                default => null,
            },
            'father_name' => substr((string) Importer::clean($s->fathers_name), 0, 120) ?: null,
            'mobile' => Importer::mobile($s->mobile) ?? '',
            'alternate_mobile' => Importer::mobile($s->emergency_mobile),
            'email' => Importer::clean($s->email),
            'current_address' => Importer::clean($s->current_address),
            'permanent_address' => Importer::clean($s->permanent_address),
            'professional_qualification' => substr((string) Importer::clean($s->qualification), 0, 120) ?: null,
            'experience_years' => is_numeric(trim((string) $s->experience)) ? min(99, (float) $s->experience) : null,
            'pf_uan' => substr((string) Importer::clean($s->epf_no), 0, 20) ?: null,
            'bank_name' => substr((string) Importer::clean($s->bank_name), 0, 80) ?: null,
            'bank_account_no' => substr((string) Importer::clean($s->bank_account_no), 0, 30) ?: null,
            'gross_salary' => (float) $s->basic_salary > 0 ? (float) $s->basic_salary : null,
            'notes' => Importer::clean($s->notes),
            'created_at' => $s->created_at ?: $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];
    }

    $im->insert('staff', $staffRows);
    $im->log(count($staffRows).' staff');

    // -------------------------------------------- families and guardians ----
    $im->run("INSERT INTO families (id, school_id, code, created_at, updated_at)
        SELECT p.id, {$school}, NULL, COALESCE(p.created_at, '{$now}'), '{$now}' FROM {$im->s('sm_parents')} p");

    $father = $im->lookup('relationship', 'FATHER');
    $mother = $im->lookup('relationship', 'MOTHER');
    $other = fn (?string $text) => match (strtolower(trim((string) $text))) {
        'father', 'f' => $father,
        'mother', 'm' => $mother,
        'grandfather', 'grandmother', 'grand father', 'grand mother' => $im->lookup('relationship', 'GRANDPARENT'),
        'uncle', 'aunt', 'aunty' => $im->lookup('relationship', 'UNCLE'),
        'brother', 'sister' => $im->lookup('relationship', 'SIBLING'),
        default => $im->lookup('relationship', 'GUARDIAN'),
    };

    $guardianRows = [];

    foreach ($im->rows('SELECT * FROM '.$im->s('sm_parents').' ORDER BY id') as $p) {
        $relation = strtoupper(trim((string) $p->relation));
        $guardianRelation = strtolower(trim((string) $p->guardians_relation));
        // Who holds the login: the guardian the old ERP named.
        $loginOn = match (true) {
            $relation === 'F' || $guardianRelation === 'father' => 'father',
            $relation === 'M' || $guardianRelation === 'mother' => 'mother',
            default => 'other',
        };
        $user = isset($loginIds[$p->user_id]) ? (int) $p->user_id : null;
        $email = Importer::clean($p->guardians_email);
        $people = [];

        if (Importer::clean($p->fathers_name)) {
            $people['father'] = [$father, $p->fathers_name, $p->fathers_mobile, $p->fathers_occupation];
        }

        if (Importer::clean($p->mothers_name)) {
            $people['mother'] = [$mother, $p->mothers_name, $p->mothers_mobile, $p->mothers_occupation];
        }

        if ($loginOn === 'other' && Importer::clean($p->guardians_name)) {
            $people['other'] = [$other($p->guardians_relation), $p->guardians_name, $p->guardians_mobile, $p->guardians_occupation];
        }

        if (! isset($people[$loginOn])) {
            $loginOn = array_key_first($people);
        }

        foreach ($people as $who => [$relId, $name, $mobile, $job]) {
            $primary = $who === $loginOn;
            $guardianRows[] = [
                'school_id' => $school,
                'family_id' => $p->id,
                'user_id' => $primary ? $user : null,
                'student_id' => null,
                'relationship_id' => $relId,
                'name' => substr((string) Importer::clean($name), 0, 120),
                'mobile' => Importer::mobile($mobile) ?? ($primary ? Importer::mobile($p->guardians_mobile) : null),
                'email' => $primary ? $email : null,
                'occupation' => substr((string) Importer::clean($job), 0, 80) ?: null,
                'is_primary_contact' => $primary ? 1 : 0,
                'created_at' => $p->created_at ?: $now,
                'updated_at' => $now,
            ];
        }
    }

    $im->insert('guardians', $guardianRows);
    $im->log(count($guardianRows).' guardians');

    // ----------------------------------------------------------- students ---
    $statusActive = $im->lookup('student_status', 'ACTIVE');
    $statusInactive = $im->lookup('student_status', 'INACTIVE');
    $statusGone = $im->lookup('student_status', 'TRANSFERRED');
    $admissionNew = $im->lookup('admission_type', 'NEW');
    $categories = [
        'general' => 'GEN', 'gen' => 'GEN', 'obc' => 'OBC', 'sc' => 'SC', 'st' => 'ST', 'ews' => 'EWS',
    ];
    $rteCategoryIds = array_map(fn ($r) => (int) $r->id, $im->rows('SELECT id FROM '.$im->s('sm_student_categories')." WHERE category_name LIKE '%RTE%'"));
    $religions = [];

    foreach ($im->rows('SELECT id, base_setup_name FROM '.$im->s('sm_base_setups').' WHERE base_group_id IN (2, 3)') as $b) {
        $religions[(int) $b->id] = $b->base_setup_name;
    }

    $studentRows = [];
    $admissionNos = [];
    $parentIds = array_flip(array_map(fn ($r) => (int) $r->id, $im->rows('SELECT id FROM '.$im->s('sm_parents'))));

    foreach ($im->rows('SELECT * FROM '.$im->s('sm_students').' ORDER BY id') as $s) {
        // The school's own number is admission_id (7871): Infix shows it as
        // the Admission ID / Reg No everywhere. Its admission_no is mostly
        // the row id (888) and repeats across students.
        $no = trim((string) $s->admission_id) ?: trim((string) $s->admission_no) ?: 'INFIX-'.$s->id;

        if (isset($admissionNos[$no])) {
            $no .= '-'.$s->id;
        }

        $admissionNos[$no] = true;
        $state = (int) $s->active_status;
        [$status, $statusId] = match ($state) {
            1 => ['ACTIVE', $statusActive],
            4 => ['TRANSFERRED', $statusGone],
            default => ['INACTIVE', $statusInactive],
        };
        $first = Importer::clean($s->first_name) ?? Importer::clean($s->full_name) ?? 'Student';
        $aadhaar = preg_replace('/\D+/', '', (string) ($s->national_id_no ?: $s->aadhar_no));
        $permanent = Importer::clean($s->permanent_address);
        $current = Importer::clean($s->current_address);
        $category = $categories[strtolower(trim((string) $s->caste))] ?? null;

        $studentRows[] = [
            'id' => $s->id,
            'school_id' => $school,
            'family_id' => isset($parentIds[(int) $s->parent_id]) ? $s->parent_id : null,
            'admission_no' => substr($no, 0, 30),
            'admission_date' => Importer::date($s->admission_date) ?? Importer::date($s->created_at) ?? '2021-04-01',
            'admission_type' => 'NEW',
            'admission_type_id' => $admissionNew,
            'first_name' => substr($first, 0, 60),
            'last_name' => substr((string) Importer::clean($s->last_name), 0, 60),
            'gender_id' => $gender($s->gender_id),
            'religion_id' => isset($religions[(int) $s->religion_id]) ? $im->lookupByName('religion', $religions[(int) $s->religion_id]) : null,
            'blood_group_id' => isset($religions[(int) $s->bloodgroup_id]) ? $im->lookupByName('blood_group', $religions[(int) $s->bloodgroup_id]) : null,
            'category_id' => $category ? $im->lookup('category', $category) : null,
            'dob' => Importer::date($s->date_of_birth),
            'aadhaar' => strlen($aadhaar) === 12 ? $aadhaar : null,
            'pen' => substr((string) Importer::clean($s->udise_no), 0, 30) ?: null,
            'is_rte' => in_array((int) $s->student_category_id, $rteCategoryIds, true) ? 1 : 0,
            'permanent_address' => $permanent ?? $current,
            'current_same_as_permanent' => ($permanent === null || $permanent === $current) ? 1 : 0,
            'current_address' => $current,
            'emergency_mobile' => Importer::mobile($s->mobile),
            'prev_school_name' => substr((string) Importer::clean($s->previous_school_details), 0, 160) ?: null,
            'status' => $status,
            'status_id' => $statusId,
            'created_at' => $s->created_at ?: $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ];
    }

    $im->insert('students', $studentRows);
    $im->log(count($studentRows).' students');

    // -------------------------------------------------------- enrollments ---
    // Where a student sat each year: their own row for the year they are in
    // now (or left in), then the promotion rows (both ends) for the years
    // before. The class row says which year it belongs to.
    $stage = $im->s('zz_enroll');
    DB::statement("DROP TABLE IF EXISTS {$stage}");
    DB::statement("CREATE TABLE {$stage} (student_id BIGINT, session_id BIGINT, class_id BIGINT, section_id BIGINT, roll_no VARCHAR(10), stream_old BIGINT NULL, priority TINYINT, KEY (student_id, session_id))");

    DB::statement("INSERT INTO {$stage}
        SELECT s.id, mc.session_id, s.class_id, s.section_id, NULLIF(TRIM(s.roll_no), ''), NULLIF(s.stream_id, 0), 1
        FROM {$im->s('sm_students')} s JOIN {$mapClass} mc ON mc.old_id = s.class_id");
    DB::statement("INSERT INTO {$stage}
        SELECT p.student_id, mc.session_id, p.current_class_id, p.current_section_id, p.current_roll_number, NULL, 2
        FROM {$im->s('sm_student_promotions')} p JOIN {$mapClass} mc ON mc.old_id = p.current_class_id");
    DB::statement("INSERT INTO {$stage}
        SELECT p.student_id, mc.session_id, p.previous_class_id, p.previous_section_id, p.previous_roll_number, NULL, 3
        FROM {$im->s('sm_student_promotions')} p JOIN {$mapClass} mc ON mc.old_id = p.previous_class_id");

    $streamByOld = [];

    foreach ($im->rows('SELECT id, name FROM '.$im->s('sm_class_section_streams')) as $st) {
        $streamByOld[(int) $st->id] = $im->ensureLookup('stream', trim($st->name));
    }

    $best = $im->rows("SELECT e.* FROM {$stage} e
        JOIN (SELECT student_id, session_id, MIN(priority) p FROM {$stage} GROUP BY student_id, session_id) b
          ON b.student_id = e.student_id AND b.session_id = e.session_id AND b.p = e.priority
        JOIN students st ON st.id = e.student_id
        ORDER BY e.student_id, e.session_id");

    $lastSession = [];

    foreach ($best as $e) {
        $lastSession[(int) $e->student_id] = max($lastSession[(int) $e->student_id] ?? 0, (int) $e->session_id);
    }

    $classMap = [];

    foreach ($im->rows("SELECT old_id, new_id, stream_id FROM {$mapClass}") as $m) {
        $classMap[(int) $m->old_id] = $m;
    }

    $sectionMap = [];

    foreach ($im->rows("SELECT old_id, new_id FROM {$mapSection}") as $m) {
        $sectionMap[(int) $m->old_id] = (int) $m->new_id;
    }

    $statusById = array_column($studentRows, 'status', 'id');
    $enrollRows = [];
    $seen = [];

    foreach ($best as $e) {
        $key = $e->student_id.'|'.$e->session_id;

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $class = $classMap[(int) $e->class_id];
        $isLast = $lastSession[(int) $e->student_id] === (int) $e->session_id;
        $gone = in_array($statusById[(int) $e->student_id] ?? 'ACTIVE', ['TRANSFERRED', 'INACTIVE'], true);

        $enrollRows[] = [
            'school_id' => $school,
            'academic_session_id' => $e->session_id,
            'student_id' => $e->student_id,
            'school_class_id' => $class->new_id,
            'section_id' => $sectionMap[(int) $e->section_id] ?? null,
            'stream_id' => $e->stream_old && isset($streamByOld[(int) $e->stream_old]) ? $streamByOld[(int) $e->stream_old] : $class->stream_id,
            'roll_no' => $e->roll_no !== null && $e->roll_no !== '' && (int) $e->roll_no !== 0 ? substr((string) $e->roll_no, 0, 10) : null,
            'status' => $isLast && $gone ? 'LEFT' : 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    $im->insert('enrollments', $enrollRows);

    // A section a session's enrollments use but Infix did not list for that
    // year is added switched off, so old records still resolve.
    $im->run("INSERT IGNORE INTO school_class_section (school_id, academic_session_id, school_class_id, section_id, is_active, created_at, updated_at)
        SELECT DISTINCT {$school}, academic_session_id, school_class_id, section_id, 0, '{$now}', '{$now}'
        FROM enrollments WHERE section_id IS NOT NULL AND academic_session_id IS NOT NULL");

    $bad = (int) DB::table('school_class_section')->where('academic_session_id', 0)->count();

    if ($bad > 0) {
        throw new RuntimeException("{$bad} class sections have no session.");
    }

    foreach ($im->rows('SELECT academic_session_id s, status, COUNT(*) n FROM enrollments GROUP BY 1, 2') as $r) {
        $im->log("  enrollments session {$r->s} {$r->status}: {$r->n}");
    }
};
