<?php

namespace Database\Seeders;

use App\Models\Exam;
use App\Models\GradeScale;
use App\Models\ResultSetup;
use App\Models\Room;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\ExamAttendanceService;
use App\Services\GradeScaleService;
use App\Services\MarkEntryService;
use App\Services\ResultService;
use App\Services\SeatPlanService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * The second half of the exam term, so every screen after Marks entry has
 * something on it: grade scales, a seated hall, a day's attendance, and a
 * result that has actually been made.
 *
 * Runs after MarksSeeder, and leaves alone anything that already exists, so a
 * re-seed on a school that has started its own results changes nothing.
 */
class ResultSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->session() === null) {
            return;
        }

        $user = User::query()->where('email', 'principal@school.test')->first()
            ?? User::query()->where('email', 'admin@school.test')->first();

        if (! $user) {
            return;
        }

        $this->gradeScales();
        $this->attendanceAndSeating($user);
        $this->results($user);
    }

    /** A marks scale for the scholastic subjects, and a grade one beside it. */
    private function gradeScales(): void
    {
        if (GradeScale::query()->exists()) {
            $this->command?->info('  Grade scales: already set up.');

            return;
        }

        $scales = app(GradeScaleService::class);
        $catalogue = app(LookupCatalogue::class);
        $classes = SchoolClass::query()->ordered()->pluck('id')->all();

        $scholastic = $catalogue->find('report_card_part', 'SCHOLASTIC');
        $coScholastic = $catalogue->find('report_card_part', 'CO_SCHOLASTIC');

        try {
            // Marks turned into a grade, for everything that is marked.
            $marks = $scales->createFromTemplate('percentage-five');
            $scales->setUses($marks, array_filter([$scholastic]), $classes);

            // The grade a teacher gives directly - art, music, conduct.
            $direct = $scales->createFromTemplate('cbse-coscholastic-3');
            $scales->setUses($direct, array_filter([$coScholastic]), $classes);

            $this->command?->info('  Grade scales: '.$marks->name.' and '.$direct->name.'.');
        } catch (Throwable $e) {
            $this->command?->warn('  Grade scales: '.$e->getMessage());
        }
    }

    /**
     * One exam's papers seated and marked present, so Seat plan and Exam
     * attendance both open on something real.
     */
    private function attendanceAndSeating(User $user): void
    {
        $entry = app(MarkEntryService::class);
        $attendance = app(ExamAttendanceService::class);
        $seating = app(SeatPlanService::class);

        // The oldest exam that has been sat: its day is safely in the past.
        $exam = $entry->exams()->sortBy(fn (Exam $e) => $e->starts_on->toDateString())->first();

        if (! $exam) {
            return;
        }

        $day = $attendance->days($exam)->first(fn (string $d) => $d <= today()->toDateString());

        if (! $day) {
            $this->command?->info('  Exam attendance and seating: no paper has been sat yet.');

            return;
        }

        // Attendance: a couple of absences on the first paper of the day, so
        // Marks entry has an AB to show.
        foreach ($attendance->sheets($exam, $day)->take(2) as $i => $sheet) {
            if ($sheet['taken']) {
                continue;
            }

            try {
                $rows = $attendance->sheet($sheet['paper'], $sheet['section'])['rows'];
                $absent = $rows->take($i + 1)->pluck('student.id')->all();

                $attendance->save(
                    $sheet['paper'],
                    $sheet['section'],
                    $absent,
                    array_fill_keys($absent, 'Unwell — informed by the parent'),
                    $user,
                );
            } catch (Throwable $e) {
                $this->command?->warn('  Exam attendance: '.$e->getMessage());
            }
        }

        try {
            $plan = $seating->plan($exam, $day);

            if ($plan->seats()->doesntExist()) {
                // Enough halls for the day, each laid out as its capacity
                // suggests - what the screen offers when it first opens.
                $needed = $seating->candidates($exam, $day)->count();
                $rooms = [];
                $seats = 0;

                foreach (Room::query()->where('is_active', true)->ordered()->get() as $room) {
                    if ($seats >= $needed) {
                        break;
                    }

                    $layout = SeatPlanService::suggestedLayout($room);
                    $rooms[$room->id] = $layout;
                    $seats += $layout['rows'] * $layout['columns'];
                }

                if ($rooms !== []) {
                    $seating->setRooms($plan, $rooms);
                    $seated = $seating->generate($plan, 'MIX', $user);
                    $this->command?->info("  Seat plan for {$exam->name} on {$day}: {$seated} seated in ".count($rooms).' rooms.');
                }
            }
        } catch (Throwable $e) {
            $this->command?->warn('  Seat plan: '.$e->getMessage());
        }
    }

    /**
     * A result that has been made, for the two classes nearest to having
     * every mark in. Their few gaps are filled first - the same made-up marks
     * MarksSeeder gives - so the rank list, the tabulation sheet and the
     * report cards all have something to show. Every other class keeps its
     * gaps, so Marks entry still has lists in every state.
     */
    private function results(User $user): void
    {
        if (ResultSetup::query()->exists()) {
            $this->command?->info('  Results: already set up.');

            return;
        }

        $results = app(ResultService::class);
        $entry = app(MarkEntryService::class);

        // The first exam of the year: the one that has actually been sat.
        $exam = $entry->exams()->sortBy(fn (Exam $e) => $e->starts_on->toDateString())->first();

        if (! $exam) {
            return;
        }

        $lists = $entry->sheets($exam, $user)->groupBy(fn ($l) => $l['class']->id);

        $classes = $lists
            ->sortByDesc(fn ($forClass) => $forClass->whereIn('status', ['COMPLETE', 'SUBMITTED'])->count() / max(1, $forClass->count()))
            ->take(2);

        if ($classes->isEmpty()) {
            return;
        }

        foreach ($classes->flatten(1) as $list) {
            if (in_array($list['status'], ['COMPLETE', 'SUBMITTED'], true)) {
                continue;
            }

            try {
                $this->finish($entry, $exam, $list, $user);
            } catch (Throwable $e) {
                $this->command?->warn("  {$list['subject']->name} {$list['class']->code}: {$e->getMessage()}");
            }
        }

        try {
            $setup = $results->save([
                'name' => 'Term 1',
                'report_title' => 'Term 1 Report Card',
                'compartment_limit' => '1',
                'classes' => $classes->keys()->all(),
                'exams' => [$exam->id => '100'],
            ]);

            $made = $results->generate($setup, $user);
            $this->command?->info("  Results: Term 1 made for {$made} students in ".$classes->count().' classes.');
        } catch (Throwable $e) {
            $this->command?->warn('  Results: '.$e->getMessage());
        }
    }

    /**
     * Fill the empty rows of one list, as MarksSeeder would have.
     *
     * @param  array<string, mixed>  $list
     */
    private function finish(MarkEntryService $entry, Exam $exam, array $list, User $user): void
    {
        $sheet = $entry->sheet($exam, $list['class'], $list['section'], $list['subject'], $user);
        $grades = $sheet['bands']->pluck('grade')->values();
        $rows = [];

        foreach ($sheet['rows'] as $row) {
            if ($row['complete'] ?? false) {
                continue;
            }

            $sid = $row['student']->id;

            if ($sheet['graded']) {
                if ($grades->isNotEmpty()) {
                    $rows[$sid] = [MarkEntryService::GRADE => $grades[crc32($exam->id.'-'.$sid.'-'.$list['subject']->id) % $grades->count()]];
                }

                continue;
            }

            foreach ($sheet['entry'] as $part) {
                $max = $sheet['max'][$part->id];
                $seed = crc32($exam->id.'-'.$sid.'-'.$list['subject']->id.'-'.$part->id);
                $rows[$sid][$part->id] = (string) min($max, round($max * (0.40 + ($seed % 56) / 100) * 2) / 2);
            }
        }

        if ($rows !== []) {
            $entry->saveRows($exam, $list['class'], $list['section'], $list['subject'], $rows, $user);
        }
    }
}
