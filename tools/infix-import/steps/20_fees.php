<?php

/**
 * Fees: heads, plans, head-wise price lists, one bill line per Infix fee
 * row, receipts for every Infix payment, waivers, previous year dues, the
 * late-fee switch, a reconciliation against Infix, then accounts posting.
 *
 * How Infix kept fees (read from its code, SmFeesController and the
 * collect_fees_student_wise view):
 *
 *   sm_fees_masters   a fee type (a quarter, the admission fee) priced and dated
 *   sm_fees_assigns   one master given to one student in one year
 *   sm_fees_payments  money against one assign row; a deleted payment is
 *                     deleted outright (so every row here stands)
 *
 * The balance Infix shows for a row is
 *     max(0, master.amount - applied_discount - SUM(payment.amount) - SUM(waive_off_amount))
 * and 0 when the row has a "Student take tc" payment. The late fee it shows
 * on an unpaid row is worked out on the screen each time (sm_fees_fines);
 * it is not a charge, so only the fine a payment actually took comes over.
 *
 * What payment.amount means changed over the years:
 *   - until about Sept 2024 the fine was added into amount (the income row,
 *     sm_add_incomes, holds amount - fine);
 *   - from about May 2024 amount is the fee only and fine sits beside it;
 *   - before 31 May 2025, a row with a waive-off often carries the full fee
 *     in amount as well (amount = waive = fee) although nothing was paid -
 *     Infix's own view floors the row at 0, so the "payment" is not money.
 *   - from 31 May 2025 (the multi-row collect screen) amount is the fee
 *     part, fine the late fee, waive_off the "Less" - exactly.
 * So each payment is split here into fee paid, fine paid, waived, and what
 * is left over (an overpayment held as advance, or, beside a waive-off in
 * the old code, money that was never received and is dropped).
 *
 * Rows a later year repeats (Infix "carry forward to next year", and a few
 * old-year rows assigned again in the next year) are counted once: the old
 * line is carried out (carry_forward, CARRIED) and owed in the later year on
 * a "Previous year pending fees" line, as PreviousYearDuesService does.
 * Old years' unpaid balances of students on the roll now are carried the
 * same way into the current session (see CARRY_TO_CURRENT).
 *
 * Map made: zz_map_fee_demand (old_id = sm_fees_assigns.id -> fee_demands.id).
 */

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tools\InfixImport\Importer;

return function (Importer $im): void {
    /** Bring old years' unpaid balances of students on the roll now into the current session. */
    $CARRY_TO_CURRENT = true;
    /** Post the receipts to accounts at the end (accounts:post-fees). */
    $POST_TO_ACCOUNTS = true;

    $school = $im->schoolId;
    $now = now()->format('Y-m-d H:i:s');
    $NEW_CODE_FROM = '2025-05-31 13:25:00';
    $cents = fn ($v) => (int) round(((float) $v) * 100);
    $rupees = fn (int $c) => round($c / 100, 2);
    $indian = function (float $amount): string {
        $whole = (string) (int) round($amount);
        if (strlen($whole) <= 3) {
            return $whole;
        }
        $last = substr($whole, -3);
        $rest = substr($whole, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);

        return $rest.','.$last;
    };

    // ---------------------------------------------------------------- wipe --
    // Accounts first: only the vouchers fee receipts made.
    $feeVouchers = array_map(fn ($r) => (int) $r->id, $im->rows("SELECT id FROM vouchers WHERE source_type IN ('fee_receipt', 'fee_refund')"));
    foreach (array_chunk($feeVouchers, 2000) as $chunk) {
        $ids = implode(',', $chunk);
        DB::statement("DELETE FROM voucher_lines WHERE voucher_id IN ({$ids})");
        DB::statement("DELETE FROM voucher_edit_logs WHERE voucher_id IN ({$ids})");
        DB::statement("DELETE FROM vouchers WHERE id IN ({$ids})");
    }
    // Receipt voucher numbers start again where no other receipt voucher is left.
    DB::statement("DELETE FROM document_sequences WHERE series = 'ACC-RV' AND session_key NOT IN (SELECT DISTINCT financial_year_id FROM vouchers WHERE type = 'RV')");
    if ($feeVouchers !== []) {
        DB::statement('ALTER TABLE vouchers AUTO_INCREMENT = 1');
        DB::statement('ALTER TABLE voucher_lines AUTO_INCREMENT = 1');
    }
    $im->log(count($feeVouchers).' fee vouchers removed');

    $im->wipe([
        'fee_receipt_lines', 'fee_receipts', 'fee_ledger_entries', 'fee_previous_year_dues',
        'fee_demands', 'fee_assignments', 'fee_structure_lines', 'fee_structure_scopes',
        'fee_structure_versions', 'fee_structures', 'fee_group_heads', 'fee_group_classes',
        'fee_groups', 'fee_plan_instalments', 'fee_fine_rules', 'fee_billing_rules',
        'fee_concession_grants', 'fee_concession_heads', 'fee_concessions', 'fee_instalment_splits',
        'fee_receipt_mode_changes', 'fee_refund_lines', 'fee_refunds', 'fee_tc_adjustment_lines',
        'fee_tc_adjustments', 'fee_entry_deletions', 'fee_payment_import_runs',
    ]);
    // The library fine head is the app's own; every other head is this step's.
    DB::statement("DELETE FROM fee_heads WHERE system_key IS NULL OR system_key <> 'library_fine'");
    DB::statement('ALTER TABLE fee_heads AUTO_INCREMENT = 1');
    DB::statement('DELETE FROM fee_plans');
    DB::statement('ALTER TABLE fee_plans AUTO_INCREMENT = 1');

    // ----------------------------------------------------- sessions, users --
    $sessions = [];
    foreach ($im->rows('SELECT id, name, starts_on, ends_on, is_current FROM academic_sessions ORDER BY starts_on') as $s) {
        $sessions[(int) $s->id] = $s;
    }
    $currentSession = (int) collect($sessions)->firstWhere('is_current', 1)->id;
    $userIds = array_flip(array_map(fn ($r) => (int) $r->id, $im->rows('SELECT id FROM users')));
    $userOrNull = fn ($id) => isset($userIds[(int) $id]) ? (int) $id : null;

    // ----------------------------------------------------- masters, heads ---
    $groups = [];
    foreach ($im->rows('SELECT id, name FROM '.$im->s('sm_fees_groups')) as $g) {
        $groups[(int) $g->id] = trim($g->name);
    }
    $masters = [];
    foreach ($im->rows('SELECT m.id, m.date, m.amount, m.fees_group_id, m.fees_type_id, m.academic_id, t.name AS type_name
        FROM '.$im->s('sm_fees_masters').' m JOIN '.$im->s('sm_fees_types').' t ON t.id = m.fees_type_id') as $m) {
        $gname = strtoupper($groups[(int) $m->fees_group_id] ?? '');
        $tname = strtoupper($m->type_name);
        $head = match (true) {
            str_contains($gname, 'ADMISSION') => 'ADMISSION',
            str_contains($gname, 'OLD FEE') || str_contains($gname, 'OUTSTANDING') => 'PREV',
            str_contains($tname, 'QUARTER') => 'TUITION',
            str_contains($gname, 'SPORT') => 'SPORT',
            str_contains($gname, 'ACADEMIC') => 'ACADEMIC',
            // 2021-22 test rows on a group since deleted ("MONTHLY FEES").
            $gname === '' && str_contains($tname, 'MONTHLY') => 'ACADEMIC',
            // Masters nobody was given (old test rows): never billed.
            default => 'UNUSED',
        };
        $month = (int) substr($m->date, 5, 2);
        $m->head = $head;
        $m->seq = $head === 'TUITION' ? match (true) {
            $month >= 4 && $month <= 6 => 1, $month >= 7 && $month <= 9 => 2, $month >= 10 => 3, default => 4,
        } : 1;
        $m->group_name = $groups[(int) $m->fees_group_id] ?? '';
        $m->cents = $cents($m->amount);
        $masters[(int) $m->id] = $m;
    }

    $plans = [];
    foreach ([['QUARTERLY', 'Quarterly', 'QUARTERLY', 4], ['ONE_TIME', 'One time', 'ONE_TIME', 1]] as [$code, $name, $cycle, $count]) {
        $plans[$code] = DB::table('fee_plans')->insertGetId([
            'school_id' => $school, 'code' => $code, 'name' => $name, 'cycle' => $cycle,
            'instalment_count' => $count, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $kind = fn ($code) => $im->lookup('fee_head_kind', $code) ?? throw new RuntimeException("fee_head_kind {$code} missing");
    $applies = fn ($code) => $im->lookup('fee_applies_to', $code) ?? throw new RuntimeException("fee_applies_to {$code} missing");
    $headDefs = [
        'TUITION' => ['TUITION_FEE', null, 'Tuition Fee', 'TUITION', 'QUARTERLY', 'ALL', 10, 1],
        'ADMISSION' => ['ADMISSION_FEE', null, 'Admission Fee', 'ADMISSION', 'ONE_TIME', 'NEW', 20, 1],
        'ACADEMIC' => ['ACADEMIC_FEE_2021', null, 'Academic Fee (2021-22)', 'TUITION', 'ONE_TIME', 'CHOSEN', 30, 0],
        'SPORT' => ['SPORT_FEE_2021', null, 'Sport Fee (2021-22)', 'ACTIVITY', 'ONE_TIME', 'CHOSEN', 40, 0],
        'PREV' => ['PREV_DUES', 'previous_year_dues', 'Previous year pending fees', 'OTHER', null, 'ALL', 900, 1],
    ];
    $heads = [];
    $headNames = [];
    foreach ($headDefs as $key => [$code, $systemKey, $name, $kindCode, $plan, $appliesCode, $sort, $active]) {
        $heads[$key] = DB::table('fee_heads')->insertGetId([
            'school_id' => $school, 'code' => $code, 'system_key' => $systemKey, 'name' => $name,
            'kind_id' => $kind($kindCode), 'is_refundable' => 0, 'charge_once' => 0, 'amount' => null,
            'fee_plan_id' => $plan ? $plans[$plan] : null, 'fee_chart_id' => null,
            'applies_to_id' => $applies($appliesCode), 'applies_to' => $appliesCode,
            'sort_order' => $sort, 'is_active' => $active, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $headNames[$key] = $name;
    }
    $headPlan = ['TUITION' => 'QUARTERLY', 'ADMISSION' => 'ONE_TIME', 'ACADEMIC' => 'ONE_TIME', 'SPORT' => 'ONE_TIME'];

    // Plan instalments per session: the quarter dates Infix used most, 19 days' grace (Infix fine_after_days).
    $settings = $im->rows('SELECT fine_after_days, fees_fine, fees_type FROM '.$im->s('sm_general_settings').' LIMIT 1')[0];
    $grace = (int) $settings->fine_after_days;
    $instalments = []; // [session][plan][seq] => id
    $quarterNames = [1 => 'April-June', 2 => 'July-September', 3 => 'October-December', 4 => 'January-March'];
    $dates = [];
    foreach ($masters as $m) {
        if ($m->head === 'TUITION') {
            $dates[(int) $m->academic_id][$m->seq][$m->date] = ($dates[(int) $m->academic_id][$m->seq][$m->date] ?? 0) + 1;
        }
    }
    $instalmentRows = [];
    foreach ($sessions as $sid => $s) {
        if (isset($dates[$sid])) {
            for ($seq = 1; $seq <= 4; $seq++) {
                if (! isset($dates[$sid][$seq])) {
                    continue;
                }
                arsort($dates[$sid][$seq]);
                $instalmentRows[] = ['QUARTERLY', $sid, $seq, $quarterNames[$seq], array_key_first($dates[$sid][$seq])];
            }
        }
        if ($sid <= $currentSession) {
            $instalmentRows[] = ['ONE_TIME', $sid, 1, 'One time', $s->starts_on];
        }
    }
    foreach ($instalmentRows as [$plan, $sid, $seq, $name, $due]) {
        $instalments[$sid][$plan][$seq] = DB::table('fee_plan_instalments')->insertGetId([
            'school_id' => $school, 'academic_session_id' => $sid, 'fee_plan_id' => $plans[$plan], 'seq' => $seq,
            'name' => $name, 'due_date' => $due, 'grace_days' => $grace, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $im->log(count($heads).' fee heads, 2 plans, '.count($instalmentRows).' plan instalments');

    // ------------------------------------------------------------ assigns ---
    $assigns = [];
    foreach ($im->rows('SELECT a.id, a.student_id, a.academic_id, a.fees_master_id, COALESCE(a.applied_discount, 0) AS discount,
            a.fees_carry_forward, a.created_at, s.admission_date
        FROM '.$im->s('sm_fees_assigns').' a JOIN students s ON s.id = a.student_id ORDER BY a.id') as $a) {
        $a->m = $masters[(int) $a->fees_master_id];
        if ($a->m->head === 'UNUSED') {
            throw new RuntimeException("Fee row #{$a->id} uses fee master #{$a->fees_master_id}, which fits no head.");
        }
        $a->sid = (int) $a->academic_id;
        $assigns[(int) $a->id] = $a;
    }
    // A row whose master belongs to an earlier year repeats an old fee in a
    // later one (Infix carry forward, or the old fee given again).
    $byStudentMaster = [];
    foreach ($assigns as $a) {
        if ((int) $a->m->academic_id === $a->sid || ! isset($sessions[(int) $a->m->academic_id])) {
            $byStudentMaster[$a->student_id.'|'.$a->fees_master_id] = (int) $a->id;
        }
    }
    foreach ($assigns as $a) {
        $a->repeat = isset($sessions[(int) $a->m->academic_id]) && (int) $a->m->academic_id !== $a->sid;
        $a->old = $a->repeat ? ($byStudentMaster[$a->student_id.'|'.$a->fees_master_id] ?? null) : null;
    }

    // Infix's income copy of each payment, indexed (the dump has no index on it).
    $income = $im->s('zz_fee_income');
    DB::statement("DROP TABLE IF EXISTS {$income}");
    DB::statement("CREATE TABLE {$income} (payment_id BIGINT NOT NULL PRIMARY KEY, amount DECIMAL(12,2), account_id BIGINT NULL)");
    DB::statement("INSERT IGNORE INTO {$income} SELECT fees_collection_id, amount, account_id FROM {$im->s('sm_add_incomes')} WHERE fees_collection_id > 0");

    $payments = [];
    foreach ($im->rows('SELECT p.id, p.assign_id, p.fees_type_id, p.student_id, p.payment_date, p.payment_mode, p.amount, p.fine,
            COALESCE(p.waive_off_amount, 0) AS waive, COALESCE(p.fine_waive_off, 0) AS fine_waive, p.note, p.created_by, p.created_at,
            i.amount AS income, i.account_id AS income_account
        FROM '.$im->s('sm_fees_payments').' p
        LEFT JOIN '.$income.' i ON i.payment_id = p.id
        ORDER BY p.payment_date, p.created_at, p.id') as $p) {
        $date = Importer::date($p->payment_date);
        $p->date = ($date === null || $date < '2015-01-01') ? substr($p->created_at, 0, 10) : $date;
        $payments[(int) $p->assign_id][] = $p;
    }

    // ------------------------------------------------- work every row out ---
    // Per assign: fee owed, what each payment did. Money in cents.
    $stats = ['phantom' => 0, 'phantom_rows' => 0, 'advance' => 0, 'advance_rows' => 0, 'tc' => 0, 'tc_rows' => 0,
        'fine_waive' => 0, 'waive_capped' => 0, 'carried_paid_extra' => 0];
    $moves = []; // assign id => list of [kind, cents, payment]
    $remaining = [];
    foreach ($assigns as $id => $a) {
        $owed = $a->m->cents - $cents($a->discount);
        $list = [];
        $tc = false;
        foreach ($payments[$id] ?? [] as $p) {
            $amount = $cents($p->amount);
            $fine = $cents($p->fine);
            $waive = $cents($p->waive);
            $stats['fine_waive'] += $cents($p->fine_waive);
            if (trim((string) $p->note) === 'Student take tc') {
                $tc = true;
            }
            $newCode = $p->created_at >= $NEW_CODE_FROM;
            $fineInside = ! $newCode && $fine > 0 && $p->income !== null && abs($cents($p->income) - ($amount - $fine)) <= 1;

            // The waive-off first, never more than is owed.
            $w = min($waive, max(0, $owed));
            if ($waive > $w) {
                $stats['waive_capped'] += $waive - $w;
            }
            $owed -= $w;

            if ($fineInside) {
                // Infix counted the whole amount against the fee; the fine is what is left over.
                $gross = $amount;
                $fee = min($gross, max(0, $owed));
                $finePaid = min($fine, $gross - $fee);
                $extra = $gross - $fee - $finePaid;
            } else {
                $fee = $newCode ? $amount : min($amount, max(0, $owed));
                $extra = $newCode ? 0 : $amount - $fee;
                if ($newCode && $fee > max(0, $owed)) {
                    $extra = $fee - max(0, $owed);
                    $fee = max(0, $owed);
                }
                $finePaid = $fine;
            }
            $owed -= $fee;

            $advance = 0;
            if ($extra > 0) {
                if ($waive > 0) {
                    // The old screen put the waived fee in amount too: not money.
                    $stats['phantom'] += $extra;
                    $stats['phantom_rows']++;
                } else {
                    $advance = $extra;
                    $stats['advance'] += $extra;
                    $stats['advance_rows']++;
                }
            }
            $list[] = ['p' => $p, 'waive' => $w, 'fee' => $fee, 'fine' => $finePaid, 'advance' => $advance];
        }
        $a->tc = $tc;
        $a->tcCents = 0;
        if ($tc && $owed > 0) {
            $a->tcCents = $owed;
            $stats['tc'] += $owed;
            $stats['tc_rows']++;
            $owed = 0;
        }
        $moves[$id] = $list;
        $remaining[$id] = $owed;
    }

    // ------------------------------------------- previous year due lines ----
    // Old-dues groups (typed lump sums), repeated rows, and - for students on
    // the roll now - every old year still owing.
    $prev = []; // key => [session, student, for_year, from_session, note, parts: list of [kind, cents, assign id], carried]
    $prevKey = function (int $sid, int $student, string $forYear) {
        return $sid.'|'.$student.'|'.$forYear;
    };
    $sessionByName = [];
    foreach ($sessions as $sid => $s) {
        $sessionByName[$s->name] = $sid;
    }
    $forYearOf = function (string $text) {
        if (preg_match('/(20\d\d)\s*-\s*(20)?(\d\d)/', $text, $m)) {
            return $m[1].'-'.$m[3];
        }

        return mb_substr($text, 0, 40);
    };

    $demandOf = []; // assign id => 'own' | prev key
    foreach ($assigns as $id => $a) {
        if ($a->m->head === 'PREV') {
            $forYear = $forYearOf($a->m->type_name);
            $key = $prevKey($a->sid, (int) $a->student_id, $forYear);
            $prev[$key] ??= ['sid' => $a->sid, 'student' => (int) $a->student_id, 'for_year' => $forYear, 'from' => null,
                'note' => 'Old ERP: '.$a->m->group_name, 'parts' => [], 'due' => $a->m->date, 'assigns' => []];
            $prev[$key]['parts'][] = ['typed', $a->m->cents - $cents($a->discount), $id];
            $prev[$key]['assigns'][] = $id;
            $demandOf[$id] = $key;
        } elseif ($a->repeat) {
            $from = (int) $a->m->academic_id;
            $key = $prevKey($a->sid, (int) $a->student_id, $sessions[$from]->name);
            $prev[$key] ??= ['sid' => $a->sid, 'student' => (int) $a->student_id, 'for_year' => $sessions[$from]->name, 'from' => $from,
                'note' => 'Brought forward in the old ERP', 'parts' => [], 'due' => substr($a->created_at, 0, 10), 'assigns' => []];
            if ($a->old !== null) {
                // The old row's balance moves here; the old row is carried out.
                $prev[$key]['parts'][] = ['carry', 0, (int) $a->old];
            } else {
                $prev[$key]['parts'][] = ['typed', $a->m->cents - $cents($a->discount), $id];
            }
            $prev[$key]['assigns'][] = $id;
            $demandOf[$id] = $key;
            $prev[$key]['due'] = min($prev[$key]['due'], substr($a->created_at, 0, 10));
        } else {
            $demandOf[$id] = 'own';
        }
    }

    // A carried old row: what it still owes after its own payments.
    $carriedOut = []; // assign id => cents
    foreach ($prev as $key => &$line) {
        foreach ($line['parts'] as &$part) {
            if ($part[0] === 'carry') {
                $old = $part[2];
                $owes = max(0, $remaining[$old]);
                if (isset($carriedOut[$old])) {
                    $owes = 0; // two later rows repeating one old row
                }
                $part[1] = $owes;
                if ($owes > 0) {
                    $carriedOut[$old] = $owes;
                    $remaining[$old] = 0;
                }
            }
        }
        unset($part);
    }
    unset($line);

    // What each previous-year line still owes after payments made on it.
    $prevOwed = [];
    foreach ($prev as $key => $line) {
        $owed = array_sum(array_column($line['parts'], 1));
        foreach ($line['assigns'] as $id) {
            foreach ($moves[$id] as $mv) {
                $owed -= $mv['waive'] + $mv['fee'];
            }
            $owed -= $assigns[$id]->tcCents;
        }
        $prevOwed[$key] = $owed;
    }

    // Students on the roll now: old years still owing come into the current session.
    $genericCarry = 0;
    if ($CARRY_TO_CURRENT) {
        $onRoll = array_flip(array_map(fn ($r) => (int) $r->student_id, $im->rows(
            "SELECT e.student_id FROM enrollments e JOIN students s ON s.id = e.student_id
             WHERE e.academic_session_id = ? AND e.status = 'ACTIVE' AND s.status = 'ACTIVE'", [$currentSession])));
        // Own rows of earlier sessions.
        foreach ($assigns as $id => $a) {
            if ($demandOf[$id] !== 'own' || $a->sid >= $currentSession || ! isset($onRoll[(int) $a->student_id]) || $remaining[$id] <= 0) {
                continue;
            }
            $key = $prevKey($currentSession, (int) $a->student_id, $sessions[$a->sid]->name);
            $prev[$key] ??= ['sid' => $currentSession, 'student' => (int) $a->student_id, 'for_year' => $sessions[$a->sid]->name, 'from' => $a->sid,
                'note' => 'Unpaid in the old ERP, brought forward on import', 'parts' => [], 'due' => $sessions[$currentSession]->starts_on, 'assigns' => []];
            $prev[$key]['parts'][] = ['carry', $remaining[$id], $id, true];
            $carriedOut[$id] = $remaining[$id];
            $genericCarry += $remaining[$id];
            $prevOwed[$key] = ($prevOwed[$key] ?? 0) + $remaining[$id];
            $remaining[$id] = 0;
        }
        // Previous-year lines of earlier sessions still owing.
        foreach (array_keys($prev) as $key) {
            $line = $prev[$key];
            if ($line['sid'] >= $currentSession || ! isset($onRoll[$line['student']]) || ($prevOwed[$key] ?? 0) <= 0) {
                continue;
            }
            $target = $prevKey($currentSession, $line['student'], $sessions[$line['sid']]->name);
            $prev[$target] ??= ['sid' => $currentSession, 'student' => $line['student'], 'for_year' => $sessions[$line['sid']]->name, 'from' => $line['sid'],
                'note' => 'Unpaid in the old ERP, brought forward on import', 'parts' => [], 'due' => $sessions[$currentSession]->starts_on, 'assigns' => []];
            $prev[$target]['parts'][] = ['carry_prev', $prevOwed[$key], $key, true];
            $prev[$key]['carried_out'] = $prevOwed[$key];
            $genericCarry += $prevOwed[$key];
            $prevOwed[$target] = ($prevOwed[$target] ?? 0) + $prevOwed[$key];
            $prevOwed[$key] = 0;
        }
    }
    $im->log(sprintf('%d previous-year lines; %s brought into %s for students on the roll', count($prev), $indian($rupees($genericCarry)), $sessions[$currentSession]->name));

    // ------------------------------------------- structures, assignments ----
    // Head-wise price lists, as HeadAssignmentService makes them: one
    // published add-on version per session, head and amount.
    $enrollment = [];
    foreach ($im->rows('SELECT id, student_id, academic_session_id, school_class_id FROM enrollments') as $e) {
        $enrollment[$e->student_id.'|'.$e->academic_session_id] = $e;
    }
    $signature = []; // session|group|head => [seq => cents]
    foreach ($masters as $m) {
        if ($m->head === 'TUITION') {
            $signature[$m->academic_id.'|'.$m->fees_group_id.'|TUITION'][$m->seq] = $m->cents;
        }
    }
    $versions = []; // version key => version id
    $structureN = 0;
    $makeVersion = function (int $sid, string $headKey, array $lines) use (&$versions, &$structureN, $school, $now, $heads, $headNames, $plans, $headPlan, $sessions, $indian, $rupees) {
        ksort($lines);
        $annual = count($lines) === ($headPlan[$headKey] === 'QUARTERLY' ? 4 : 1) && count(array_unique($lines)) === 1;
        $vkey = $sid.'|'.$headKey.'|'.json_encode($lines);
        if (isset($versions[$vkey])) {
            return $versions[$vkey];
        }
        $plan = $headPlan[$headKey];
        $total = array_sum($lines);
        $structureN++;
        $structureId = DB::table('fee_structures')->insertGetId([
            'school_id' => $school,
            'code' => 'INFIX-'.$structureN,
            'name' => mb_substr(sprintf('%s · %s · %s', $headNames[$headKey], $indian($rupees($total)), $plan === 'QUARTERLY' ? 'Quarterly' : 'One time'), 0, 77),
            'fee_plan_id' => $plans[$plan],
            'is_addon' => 1,
            'origin' => $annual ? 'HEAD' : 'SETUP',
            'is_active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $versionId = DB::table('fee_structure_versions')->insertGetId([
            'school_id' => $school, 'fee_structure_id' => $structureId, 'academic_session_id' => $sid,
            'effective_from' => $sessions[$sid]->starts_on, 'published_at' => $now, 'published_by' => null,
            'locked_at' => $now, 'note' => 'Imported from the old ERP', 'created_by' => null,
            'created_at' => $now, 'updated_at' => $now, 'alive' => 1,
        ]);
        $rows = $annual
            ? [[null, $total]]
            : array_map(fn ($seq, $c) => [$seq, $c], array_keys($lines), $lines);
        foreach ($rows as [$seq, $c]) {
            DB::table('fee_structure_lines')->insert([
                'school_id' => $school, 'fee_structure_version_id' => $versionId, 'fee_head_id' => $heads[$headKey],
                'instalment_seq' => $seq, 'amount' => $rupees($c), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $versions[$vkey] = $versionId;
    };

    // Fee groups for the current session: one per Infix class band, Tuition + Admission.
    $currentGroups = []; // infix group id => fee_groups.id
    $groupSort = 0;
    $admissionCurrent = null;
    foreach ($masters as $m) {
        if ((int) $m->academic_id === $currentSession && $m->head === 'ADMISSION') {
            $admissionCurrent = $m->cents;
        }
    }
    foreach ($signature as $sig => $lines) {
        [$sid, $gid] = explode('|', $sig);
        if ((int) $sid !== $currentSession) {
            continue;
        }
        $groupId = DB::table('fee_groups')->insertGetId([
            'school_id' => $school, 'fee_chart_id' => null, 'name' => $groups[(int) $gid],
            'is_active' => 1, 'sort_order' => ++$groupSort, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('fee_group_heads')->insert([
            'school_id' => $school, 'fee_group_id' => $groupId, 'fee_head_id' => $heads['TUITION'],
            'amount' => $rupees(array_sum($lines)), 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($admissionCurrent !== null) {
            DB::table('fee_group_heads')->insert([
                'school_id' => $school, 'fee_group_id' => $groupId, 'fee_head_id' => $heads['ADMISSION'],
                'amount' => $rupees($admissionCurrent), 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $currentGroups[(int) $gid] = $groupId;
    }

    // Assignments: one per student, session and price list.
    $assignmentOf = []; // assign id => fee_assignments.id
    $assignmentRows = [];
    $assignmentKey = [];
    $studentGroup = []; // student => current fee group (by tuition)
    $assignmentN = 0;
    foreach ($assigns as $id => $a) {
        if ($demandOf[$id] !== 'own') {
            continue;
        }
        $m = $a->m;
        if ($m->head === 'TUITION') {
            $vid = $makeVersion($a->sid, 'TUITION', $signature[$m->academic_id.'|'.$m->fees_group_id.'|TUITION']);
            $akey = $a->student_id.'|'.$a->sid.'|'.$vid.'|'.$m->fees_group_id;
        } else {
            $vid = $makeVersion($a->sid, $m->head, [1 => $m->cents]);
            $akey = $a->student_id.'|'.$a->sid.'|'.$vid.'|'.$m->id;
        }
        if (! isset($assignmentKey[$akey])) {
            $assignmentN++;
            $groupId = null;
            if ($a->sid === $currentSession && $m->head === 'TUITION') {
                $groupId = $currentGroups[(int) $m->fees_group_id] ?? null;
                $studentGroup[(int) $a->student_id] = $groupId;
            }
            $assignmentKey[$akey] = $assignmentN;
            $assignmentRows[$assignmentN] = [
                'id' => $assignmentN, 'school_id' => $school, 'academic_session_id' => $a->sid,
                'student_id' => $a->student_id,
                'enrollment_id' => $enrollment[$a->student_id.'|'.$a->sid]->id ?? null,
                'fee_structure_version_id' => $vid, 'fee_group_id' => $groupId, 'source' => 'MANUAL',
                'status' => 'ACTIVE', 'note' => 'Imported from the old ERP', 'assigned_by' => null,
                'created_at' => $a->created_at ?: $now, 'updated_at' => $now,
            ];
        }
        $assignmentOf[$id] = $assignmentKey[$akey];
    }
    foreach ($assignmentRows as &$row) {
        $headIsAdmission = false;
        if ($row['fee_group_id'] === null && $row['academic_session_id'] === $currentSession && isset($studentGroup[(int) $row['student_id']])) {
            $headIsAdmission = true;
        }
        if ($headIsAdmission) {
            $row['fee_group_id'] = $studentGroup[(int) $row['student_id']];
        }
    }
    unset($row);
    $im->insert('fee_assignments', array_values($assignmentRows));

    // Which classes each current group is for: the class most of its students sit in.
    $classVotes = [];
    foreach ($assigns as $id => $a) {
        if ($a->sid === $currentSession && $a->m->head === 'TUITION' && $demandOf[$id] === 'own' && isset($currentGroups[(int) $a->m->fees_group_id])) {
            $class = $enrollment[$a->student_id.'|'.$a->sid]->school_class_id ?? null;
            if ($class !== null) {
                $classVotes[(int) $class][(int) $a->m->fees_group_id] = ($classVotes[(int) $class][(int) $a->m->fees_group_id] ?? 0) + 1;
            }
        }
    }
    foreach ($classVotes as $class => $votes) {
        arsort($votes);
        DB::table('fee_group_classes')->insert([
            'school_id' => $school, 'fee_group_id' => $currentGroups[array_key_first($votes)],
            'school_class_id' => $class, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
    $im->log(count($versions).' price list versions, '.count($assignmentRows).' assignments, '.count($currentGroups).' fee groups for '.$sessions[$currentSession]->name);

    // ------------------------------------------------------------ demands ---
    $demandRows = [];
    $demandId = []; // assign id or prev key => demand id
    $n = 0;
    $chargeDate = []; // demand id => date
    foreach ($assigns as $id => $a) {
        if ($demandOf[$id] !== 'own') {
            continue;
        }
        $m = $a->m;
        $sid = $a->sid;
        $session = $sessions[$sid];
        $due = $m->date;
        if ($m->head === 'ADMISSION') {
            // Due the day they joined, inside the session.
            $admitted = Importer::date($a->admission_date) ?? $m->date;
            $due = max($session->starts_on, min($m->date, $admitted));
            $due = min($due, $session->ends_on);
        }
        $plan = $headPlan[$m->head];
        $n++;
        $demandRows[] = [
            'id' => $n, 'school_id' => $school, 'academic_session_id' => $sid, 'student_id' => $a->student_id,
            'fee_assignment_id' => $assignmentOf[$id], 'fee_head_id' => $heads[$m->head], 'instalment_seq' => $m->seq,
            'split_part' => 0, 'split_from_id' => null, 'fee_instalment_split_id' => null,
            'fee_plan_instalment_id' => $instalments[$sid][$plan][$m->seq] ?? null,
            'due_date' => $due, 'grace_days' => $grace, 'gross_amount' => $rupees($m->cents),
            'status' => isset($carriedOut[$id]) ? 'CARRIED' : ($a->tcCents > 0 ? 'WRITTEN_OFF' : 'OPEN'),
            'created_at' => $a->created_at ?: $now, 'updated_at' => $now,
        ];
        $demandId[$id] = $n;
        $first = isset($moves[$id][0]) ? $moves[$id][0]['p']->date : $due;
        $chargeDate[$n] = min(substr((string) $a->created_at, 0, 10) ?: $due, $due, $first);
    }
    $prevRows = [];
    $prevN = 0;
    foreach ($prev as $key => $line) {
        $gross = array_sum(array_column($line['parts'], 1));
        if ($gross <= 0 && $line['assigns'] === []) {
            continue;
        }
        $n++;
        $prevN++;
        $carriedAway = $line['carried_out'] ?? 0;
        $demandRows[] = [
            'id' => $n, 'school_id' => $school, 'academic_session_id' => $line['sid'], 'student_id' => $line['student'],
            'fee_assignment_id' => null, 'fee_head_id' => $heads['PREV'], 'instalment_seq' => 1,
            'split_part' => 0, 'split_from_id' => null, 'fee_instalment_split_id' => null, 'fee_plan_instalment_id' => null,
            'due_date' => $line['due'], 'grace_days' => 0, 'gross_amount' => $rupees($gross),
            'status' => $carriedAway > 0 ? 'CARRIED' : 'OPEN',
            'created_at' => $line['due'].' 09:00:00', 'updated_at' => $now,
        ];
        $demandId[$key] = $n;
        $chargeDate[$n] = $line['due'];
        foreach ($line['assigns'] as $id) {
            $demandId[$id] = $n;
        }
        $prevRows[$key] = [
            'id' => $prevN, 'school_id' => $school, 'academic_session_id' => $line['sid'], 'student_id' => $line['student'],
            'fee_demand_id' => $n, 'for_year' => $line['for_year'], 'from_session_id' => $line['from'],
            'amount' => $rupees($gross),
            'carried_amount' => $rupees(array_sum(array_map(fn ($p) => in_array($p[0], ['carry', 'carry_prev'], true) ? $p[1] : 0, $line['parts']))),
            'note' => mb_substr($line['note'], 0, 500), 'created_by' => null, 'removed_at' => null, 'removed_by' => null,
            'removed_reason' => null, 'created_at' => $line['due'].' 09:00:00', 'updated_at' => $now,
        ];
    }
    $im->insert('fee_demands', $demandRows);
    $im->insert('fee_previous_year_dues', array_values($prevRows));

    $mapDemand = $im->makeMap('fee_demand');
    $mapRows = [];
    foreach ($demandId as $key => $did) {
        if (is_int($key)) {
            $mapRows[] = "({$key}, {$did})";
        }
    }
    foreach (array_chunk($mapRows, 2000) as $chunk) {
        DB::statement("INSERT INTO {$mapDemand} (old_id, new_id) VALUES ".implode(',', $chunk));
    }
    $im->log(count($demandRows).' bill lines ('.count($prevRows).' previous year pending fees)');

    // ----------------------------------------------------------- receipts ---
    $modeOf = function (?string $mode) use ($im) {
        $code = match (strtolower(trim((string) $mode))) {
            'cash' => 'CASH', 'cheque' => 'CHEQUE', 'online' => 'ONLINE', 'bank' => 'BANK', 'dd' => 'DD',
            default => 'BANK',
        };

        return [$code, $im->lookup('payment_mode', $code)];
    };
    // The school's two bank accounts in Infix, as bank ledgers here (kept between runs).
    $bankGroup = (int) $im->value("SELECT account_group_id FROM ledgers WHERE system_key = 'bank' LIMIT 1");
    $companyId = (int) $im->value('SELECT id FROM account_companies WHERE is_default = 1 LIMIT 1');
    $bankLedger = [];
    foreach ($im->rows('SELECT id, bank_name, account_number FROM '.$im->s('sm_bank_accounts')) as $b) {
        $existing = $im->value('SELECT id FROM ledgers WHERE account_no = ? AND kind = ? LIMIT 1', [$b->account_number, 'bank']);
        if ($existing === null) {
            $existing = DB::table('ledgers')->insertGetId([
                'school_id' => $school, 'company_id' => $companyId, 'account_group_id' => $bankGroup,
                'name' => trim($b->bank_name).' - '.substr($b->account_number, -4), 'code' => null, 'kind' => 'bank',
                'system_key' => null, 'bank_name' => trim($b->bank_name),
                'bank_id' => $im->lookupByName('bank', trim($b->bank_name)), 'account_no' => $b->account_number,
                'is_active' => 1, 'alive' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $bankLedger[(int) $b->id] = (int) $existing;
    }

    // One receipt per collection: the rows Infix saved together.
    $collections = [];
    foreach ($assigns as $id => $a) {
        foreach ($moves[$id] as $i => $mv) {
            $cash = $mv['fee'] + $mv['fine'] + $mv['advance'];
            if ($cash <= 0) {
                continue;
            }
            $p = $mv['p'];
            [$mode] = $modeOf($p->payment_mode);
            $ckey = implode('|', [$a->student_id, $a->sid, $p->date, $mode, (int) $p->created_by, $p->created_at]);
            $collections[$ckey][] = ['assign' => $id, 'i' => $i];
        }
    }
    uksort($collections, function ($x, $y) use ($collections, $moves) {
        $px = $moves[$collections[$x][0]['assign']][$collections[$x][0]['i']]['p'];
        $py = $moves[$collections[$y][0]['assign']][$collections[$y][0]['i']]['p'];

        return [$px->date, $px->created_at, (int) $px->id] <=> [$py->date, $py->created_at, (int) $py->id];
    });

    $receiptRows = [];
    $lineRows = [];
    $serial = [];
    $receiptN = 0;
    $receiptOf = []; // "assign|i" => [receipt id, receipt no]
    foreach ($collections as $ckey => $items) {
        $first = $moves[$items[0]['assign']][$items[0]['i']]['p'];
        $sid = $assigns[$items[0]['assign']]->sid;
        $serial[$sid] = ($serial[$sid] ?? 0) + 1;
        $receiptN++;
        $no = $sessions[$sid]->name.'/'.str_pad((string) $serial[$sid], 5, '0', STR_PAD_LEFT);
        [$mode, $modeId] = $modeOf($first->payment_mode);
        $total = 0;
        $fine = 0;
        $advance = 0;
        $old = [];
        $notes = [];
        foreach ($items as $it) {
            $mv = $moves[$it['assign']][$it['i']];
            $total += $mv['fee'] + $mv['fine'] + $mv['advance'];
            $fine += $mv['fine'];
            $advance += $mv['advance'];
            $old[] = $mv['p']->fees_type_id.'/'.$mv['p']->id;
            if (trim((string) $mv['p']->note) !== '') {
                $notes[trim((string) $mv['p']->note)] = true;
            }
            $receiptOf[$it['assign'].'|'.$it['i']] = [$receiptN, $no];
            $a = $assigns[$it['assign']];
            if ($mv['fee'] + $mv['fine'] > 0) {
                $did = $demandId[$it['assign']];
                $lineRows[] = [
                    'fee_receipt_id' => $receiptN, 'fee_demand_id' => $did,
                    'head_name' => $demandOf[$it['assign']] === 'own' ? $headNames[$a->m->head] : $headNames['PREV'],
                    'instalment_seq' => $demandOf[$it['assign']] === 'own' ? $a->m->seq : 1,
                    'due_date' => null, 'principal_amount' => $rupees($mv['fee']), 'fine_amount' => $rupees($mv['fine']),
                    'removed_at' => null,
                ];
            }
        }
        $remark = 'Old ERP payment '.implode(', ', $old);
        if (mb_strlen($remark) > 150) {
            $remark = mb_substr($remark, 0, 140).' +more';
        }
        if ($notes !== []) {
            $remark .= ' - '.implode('; ', array_keys($notes));
        }
        $deposit = in_array($mode, ['BANK', 'ONLINE', 'CHEQUE'], true) ? ($bankLedger[(int) $first->income_account] ?? null) : null;
        $receiptRows[] = [
            'id' => $receiptN, 'school_id' => $school, 'academic_session_id' => $sid, 'student_id' => $first->student_id,
            'receipt_no' => $no, 'receipt_date' => $first->date, 'mode_id' => $modeId,
            'instrument_no' => null, 'instrument_date' => null, 'bank_name' => null, 'bank_id' => null,
            'deposit_ledger_id' => $deposit, 'total_amount' => $rupees($total), 'fine_amount' => $rupees($fine),
            'advance_amount' => $rupees($advance), 'remark' => mb_substr($remark, 0, 200), 'status' => 'ISSUED',
            'cancel_reason' => null, 'cancelled_by' => null, 'cancelled_at' => null, 'replaced_by_receipt_id' => null,
            'collected_by' => $userOrNull($first->created_by), 'created_at' => $first->created_at ?: $now, 'updated_at' => $now,
            'removed_at' => null, 'removed_by' => null, 'remove_reason' => null,
        ];
    }
    // The line's due date is the bill line's.
    $dueOf = array_column($demandRows, 'due_date', 'id');
    foreach ($lineRows as &$l) {
        $l['due_date'] = $dueOf[$l['fee_demand_id']];
    }
    unset($l);
    $im->insert('fee_receipts', $receiptRows);
    $im->insert('fee_receipt_lines', $lineRows);
    $im->log(count($receiptRows).' receipts, '.count($lineRows).' receipt lines');

    // ------------------------------------------------------ ledger entries --
    $entries = [];
    $entry = function (int $sid, int $student, ?int $demand, string $type, int $signedCents, string $date, ?string $time, ?string $refType, ?int $refId, ?string $reason, ?int $by) use (&$entries, $school, $rupees) {
        $entries[] = [
            'school_id' => $school, 'academic_session_id' => $sid, 'student_id' => $student, 'fee_demand_id' => $demand,
            'type' => $type, 'amount' => $rupees($signedCents), 'posted_at' => $time ?? $date.' 09:00:00',
            'value_date' => $date, 'reference_type' => $refType, 'reference_id' => $refId, 'reversal_of_id' => null,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 200), 'created_by' => $by,
            'created_at' => $time ?? $date.' 09:00:00', 'removed_at' => null,
        ];
    };

    // Charges first, in bill order.
    foreach ($assigns as $id => $a) {
        if ($demandOf[$id] !== 'own') {
            continue;
        }
        $did = $demandId[$id];
        $entry($a->sid, (int) $a->student_id, $did, 'charge', $a->m->cents, $chargeDate[$did], $a->created_at, null, null, null, null);
        if ($cents($a->discount) > 0) {
            $entry($a->sid, (int) $a->student_id, $did, 'concession', -$cents($a->discount), $chargeDate[$did], $a->created_at,
                'counter_concession', null, 'Discount given in the old ERP', null);
        }
    }
    foreach ($prev as $key => $line) {
        if (! isset($demandId[$key])) {
            continue;
        }
        foreach ($line['parts'] as $part) {
            if ($part[1] > 0) {
                $generic = $part[3] ?? false;
                $entry($line['sid'], $line['student'], $demandId[$key], 'charge', $part[1], $generic ? $sessions[$currentSession]->starts_on : $line['due'], null,
                    'previous_year_due', $prevRows[$key]['id'], 'Previous year pending fees ('.$line['for_year'].')'.($generic ? ', brought forward on import' : ''), null);
            }
        }
    }

    // Payments, waivers and TC clearances, as they happened.
    foreach ($assigns as $id => $a) {
        $did = $demandId[$id];
        foreach ($moves[$id] as $i => $mv) {
            $p = $mv['p'];
            $by = $userOrNull($p->created_by);
            if ($mv['waive'] > 0) {
                $entry($a->sid, (int) $a->student_id, $did, 'waiver', -$mv['waive'], $p->date, $p->created_at, null, null,
                    'Waived in the old ERP (payment '.$p->fees_type_id.'/'.$p->id.')', $by);
            }
            if (! isset($receiptOf[$id.'|'.$i])) {
                continue;
            }
            [$rid, $no] = $receiptOf[$id.'|'.$i];
            if ($mv['fine'] > 0) {
                $entry($a->sid, (int) $a->student_id, $did, 'fine', $mv['fine'], $p->date, $p->created_at, null, null, 'Late fee from the old ERP', $by);
            }
            if ($mv['fee'] + $mv['fine'] > 0) {
                $entry($a->sid, (int) $a->student_id, $did, 'payment', -($mv['fee'] + $mv['fine']), $p->date, $p->created_at, null, null, 'Receipt '.$no, $by);
            }
            if ($mv['advance'] > 0) {
                $entry($a->sid, (int) $a->student_id, null, 'payment', -$mv['advance'], $p->date, $p->created_at, 'FeeReceipt', $rid, 'Advance against receipt '.$no, $by);
            }
        }
        if ($a->tcCents > 0) {
            $tcDate = collect($moves[$id])->first(fn ($mv) => trim((string) $mv['p']->note) === 'Student take tc')['p']->date;
            $entry($a->sid, (int) $a->student_id, $did, 'waiver', -$a->tcCents, $tcDate, null, null, null, 'Fees cleared on TC in the old ERP', null);
        }
    }

    // Lines carried out to a later year.
    foreach ($prev as $key => $line) {
        if (! isset($demandId[$key])) {
            continue;
        }
        foreach ($line['parts'] as $part) {
            if ($part[1] <= 0) {
                continue;
            }
            $generic = $part[3] ?? false;
            $date = $generic ? $sessions[$currentSession]->starts_on : $line['due'];
            $why = ($generic ? 'Brought forward on import to ' : 'Brought forward to ').$sessions[$line['sid']]->name.' as Previous year pending fees';
            if ($part[0] === 'carry') {
                $old = $assigns[$part[2]];
                $entry($old->sid, (int) $old->student_id, $demandId[$part[2]], 'carry_forward', -$part[1], $date, null,
                    'previous_year_due', $prevRows[$key]['id'], $why, null);
            } elseif ($part[0] === 'carry_prev') {
                $from = $prev[$part[2]];
                $entry($from['sid'], $from['student'], $demandId[$part[2]], 'carry_forward', -$part[1], $date, null,
                    'previous_year_due', $prevRows[$key]['id'], $why, null);
            }
        }
    }
    $im->insert('fee_ledger_entries', $entries, 2000);
    $im->log(count($entries).' ledger entries');

    // ---------------------------------------------------- late fee switch ---
    // Infix: a flat ₹150 once a quarter is 19 days late. Kept here switched
    // off, and counted only from tomorrow, so the daily fees:accrue adds no
    // late fee to any bill brought over (FeeFineRule::current()).
    DB::table('fee_fine_rules')->insert([
        'school_id' => $school, 'mode' => 'FLAT', 'grace_days' => $grace,
        'applies_from' => now()->addDay()->toDateString(), 'amount' => (float) $settings->fees_fine, 'percent' => 0,
        'max_months' => null, 'cap_percent' => null, 'fine_on_one_time' => 0, 'is_active' => 0,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    // Infix let the counter pay any row first.
    DB::table('fee_billing_rules')->insert([
        'school_id' => $school, 'mid_year_from' => 'JOINING', 'collect_in_order' => 0,
        'counter_concession_limit' => 5000, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $im->log(sprintf('Payments: %s never received beside a waive-off (%d rows, dropped); %s overpaid (%d rows, held as advance); %s cleared on TC (%d rows); fine waived in Infix %s (no fine was charged, nothing to bring); waive-off above the fee %s (ignored)',
        $indian($rupees($stats['phantom'])), $stats['phantom_rows'], $indian($rupees($stats['advance'])), $stats['advance_rows'],
        $indian($rupees($stats['tc'])), $stats['tc_rows'], $indian($rupees($stats['fine_waive'])), $indian($rupees($stats['waive_capped']))));

    // ---------------------------------------------------- reconciliation ----
    // Infix side, as its collect screen works the balance out per row.
    $infix = []; // session => totals
    $infixStudent = []; // session|student => balance cents
    $typeSum = [];
    foreach ($assigns as $id => $a) {
        foreach ($payments[$id] ?? [] as $p) {
            $k = $a->student_id.'|'.$p->fees_type_id;
            $typeSum[$k]['amount'] = ($typeSum[$k]['amount'] ?? 0) + $cents($p->amount);
            $typeSum[$k]['waive'] = ($typeSum[$k]['waive'] ?? 0) + $cents($p->waive);
        }
    }
    foreach ($assigns as $id => $a) {
        $sid = $a->sid;
        $t = $typeSum[$a->student_id.'|'.$a->m->fees_type_id] ?? ['amount' => 0, 'waive' => 0];
        $bal = $a->tc ? 0 : max(0, $a->m->cents - $cents($a->discount) - $t['amount'] - $t['waive']);
        $infix[$sid] ??= ['rows' => 0, 'charged' => 0, 'discount' => 0, 'amount' => 0, 'fine' => 0, 'waive' => 0, 'balance' => 0, 'pair_old' => 0];
        $infix[$sid]['rows']++;
        $infix[$sid]['charged'] += $a->m->cents;
        $infix[$sid]['discount'] += $cents($a->discount);
        foreach ($payments[$id] ?? [] as $p) {
            $infix[$sid]['amount'] += $cents($p->amount);
            $infix[$sid]['fine'] += $cents($p->fine);
            $infix[$sid]['waive'] += $cents($p->waive);
        }
        $infix[$sid]['balance'] += $bal;
        $infixStudent[$sid.'|'.$a->student_id] = ($infixStudent[$sid.'|'.$a->student_id] ?? 0) + $bal;
    }
    // The old row of a repeated pair shows the same balance as the new one in Infix: count it once (in the later year).
    foreach ($assigns as $id => $a) {
        if ($a->repeat && $a->old !== null) {
            $old = $assigns[$a->old];
            $t = $typeSum[$old->student_id.'|'.$old->m->fees_type_id] ?? ['amount' => 0, 'waive' => 0];
            $bal = $old->tc ? 0 : max(0, $old->m->cents - $cents($old->discount) - $t['amount'] - $t['waive']);
            $infix[$old->sid]['balance'] -= $bal;
            $infix[$old->sid]['pair_old'] += $bal;
            $infixStudent[$old->sid.'|'.$old->student_id] -= $bal;
        }
    }

    // This ERP, from the ledger. Brought-forward-on-import entries are set
    // apart, so each year can be held against Infix as Infix keeps it.
    $ours = [];
    foreach ($im->rows("SELECT academic_session_id sid, type,
            SUM(amount) amt,
            SUM(CASE WHEN reason LIKE '%on import%' AND type = 'carry_forward' THEN amount ELSE 0 END) gen_out,
            SUM(CASE WHEN reason LIKE '%on import%' AND type = 'charge' THEN amount ELSE 0 END) gen_in
        FROM fee_ledger_entries GROUP BY 1, 2") as $r) {
        $ours[(int) $r->sid][$r->type] = $cents($r->amt);
        $ours[(int) $r->sid]['gen_out'] = ($ours[(int) $r->sid]['gen_out'] ?? 0) + $cents($r->gen_out);
        $ours[(int) $r->sid]['gen_in'] = ($ours[(int) $r->sid]['gen_in'] ?? 0) + $cents($r->gen_in);
    }
    $receiptsBySession = [];
    foreach ($im->rows('SELECT academic_session_id sid, COUNT(*) n, SUM(total_amount) total, SUM(fine_amount) fine, SUM(advance_amount) adv FROM fee_receipts GROUP BY 1') as $r) {
        $receiptsBySession[(int) $r->sid] = $r;
    }

    $f = fn (int $c) => str_pad($indian($rupees($c)), 13, ' ', STR_PAD_LEFT);
    $im->log('Reconciliation (rupees). Infix: charged = master amounts, paid = SUM(payment.amount) as stored, balance = its collect-screen balance.');
    $im->log(str_pad('session', 8).' | '.implode(' | ', array_map(fn ($h) => str_pad($h, 13, ' ', STR_PAD_LEFT), ['I charged', 'I paid', 'I fine', 'I waive+disc', 'I balance', 'charged', 'paid', 'fine', 'waived+conc', 'carried out', 'balance', 'bal-gen'])));
    $grand = ['i' => 0, 'o' => 0];
    foreach ($sessions as $sid => $s) {
        $i = $infix[$sid] ?? ['charged' => 0, 'amount' => 0, 'fine' => 0, 'waive' => 0, 'discount' => 0, 'balance' => 0];
        $o = $ours[$sid] ?? [];
        $charged = $o['charge'] ?? 0;
        $paid = -($o['payment'] ?? 0);
        $fine = $o['fine'] ?? 0;
        $relief = -(($o['waiver'] ?? 0) + ($o['concession'] ?? 0));
        $carried = -($o['carry_forward'] ?? 0);
        $balance = array_sum(array_map(fn ($k) => $o[$k] ?? 0, ['charge', 'payment', 'fine', 'waiver', 'concession', 'carry_forward', 'adjustment', 'reversal', 'refund']));
        // As Infix keeps it: without the import's own bringing forward.
        $asInfix = $balance - ($o['gen_out'] ?? 0) - ($o['gen_in'] ?? 0);
        $grand['i'] += $i['balance'];
        $grand['o'] += $balance;
        $im->log(str_pad($s->name, 8).' | '.implode(' | ', [$f($i['charged']), $f($i['amount']), $f($i['fine']), $f($i['waive'] + $i['discount']), $f($i['balance']),
            $f($charged), $f($paid), $f($fine), $f($relief), $f($carried), $f($balance), $f($asInfix)]));
    }
    $im->log(sprintf('All years: Infix balance %s, here %s', $indian($rupees($grand['i'])), $indian($rupees($grand['o']))));
    foreach ($receiptsBySession as $sid => $r) {
        $im->log(sprintf('  %s receipts: %d, money %s (fine %s, advance %s)', $sessions[$sid]->name, $r->n, $indian((float) $r->total), $indian((float) $r->fine), $indian((float) $r->adv)));
    }

    // Per student and session: this ERP (without the import's bringing forward) against Infix.
    $oursStudent = [];
    foreach ($im->rows("SELECT academic_session_id sid, student_id,
            SUM(amount) - SUM(CASE WHEN reason LIKE '%on import%' THEN amount ELSE 0 END) bal
        FROM fee_ledger_entries GROUP BY 1, 2") as $r) {
        $oursStudent[$r->sid.'|'.$r->student_id] = $cents($r->bal);
    }
    $mismatch = [];
    foreach (array_unique(array_merge(array_keys($oursStudent), array_keys($infixStudent))) as $k) {
        $d = ($oursStudent[$k] ?? 0) - ($infixStudent[$k] ?? 0);
        if ($d !== 0) {
            $mismatch[$k] = $d;
        }
    }
    $advanceOf = [];
    foreach ($im->rows("SELECT academic_session_id sid, student_id, SUM(-amount) adv FROM fee_ledger_entries WHERE fee_demand_id IS NULL AND type = 'payment' GROUP BY 1, 2") as $r) {
        $advanceOf[$r->sid.'|'.$r->student_id] = $cents($r->adv);
    }
    $im->log(count($mismatch).' student-years differ from Infix:');
    $why = [];
    $shown = [];
    foreach ($mismatch as $k => $d) {
        [$sid, $student] = array_map('intval', explode('|', $k));
        $adv = $advanceOf[$k] ?? 0;
        $reason = $adv > 0 && abs($d + $adv) <= 1 ? 'overpayment held as advance (Infix floors each row at 0 and loses it)' : 'unexplained';
        $why[$reason] = ($why[$reason] ?? 0) + 1;
        if (($shown[$reason] ?? 0) < ($reason === 'unexplained' ? 20 : 5)) {
            $shown[$reason] = ($shown[$reason] ?? 0) + 1;
            $im->log(sprintf('    %s student %d: here minus Infix %s%s', $sessions[$sid]->name, $student, $indian($rupees(abs($d))) === '0' ? '0' : ($d < 0 ? '-' : '').$indian($rupees(abs($d))), $adv > 0 ? ' (advance '.$indian($rupees($adv)).')' : ''));
        }
    }
    foreach ($why as $reason => $count) {
        $im->log("  {$reason}: {$count}");
    }

    // ----------------------------------------------------------- accounts ---
    if ($POST_TO_ACCOUNTS) {
        $im->log('Posting receipts to accounts (accounts:post-fees) ...');
        $t = microtime(true);
        Artisan::call('accounts:post-fees');
        foreach (explode("\n", trim(Artisan::output())) as $line) {
            if (trim($line) !== '') {
                $im->log('  '.$line);
            }
        }
        $v = $im->rows("SELECT COUNT(*) n, SUM(total_amount) total FROM vouchers WHERE source_type = 'fee_receipt' AND status <> 'cancelled'")[0];
        $im->log(sprintf('  %d fee vouchers, %s, in %.0fs', $v->n, $indian((float) $v->total), microtime(true) - $t));
    }
};
