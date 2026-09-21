<?php

namespace Database\Seeders;

use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\User;
use App\Services\MarkEntryService;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * Marks for every exam whose date sheet is out, in every state Marks entry
 * can show - through MarkEntryService, so each box obeys the same rules a
 * teacher's would:
 *
 *   - every tenth list untouched ("Not started"), so there is still one to try;
 *   - every fifth list half done ("In progress");
 *   - the rest filled in, a third of those submitted.
 *
 * The numbers are made from the student, subject and part, so a re-seed gives
 * the same marks: mostly between 40% and 95% of the box, roughly one box in
 * thirty an absence. An exam that already has marks is left alone.
 */
class MarksSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::query()->where('email', 'principal@school.test')->first()
            ?? User::query()->where('email', 'admin@school.test')->first();

        if (! $user) {
            return;
        }

        $entry = app(MarkEntryService::class);

        // Oldest first, so a later exam's periodic test column has the
        // earlier test's marks to work from.
        foreach ($entry->exams()->sortBy(fn (Exam $exam) => $exam->starts_on->toDateString()) as $exam) {
            if (ExamMark::query()->where('exam_id', $exam->id)->exists()) {
                continue;
            }

            $counts = ['filled' => 0, 'half' => 0, 'untouched' => 0, 'submitted' => 0];

            foreach ($entry->sheets($exam, $user)->values() as $i => $list) {
                if ($i % 10 === 9) {
                    $counts['untouched']++;

                    continue;
                }

                $halfDone = $i % 5 === 4;

                try {
                    $sheet = $entry->sheet($exam, $list['class'], $list['section'], $list['subject'], $user);
                    $rows = [];

                    foreach ($sheet['rows']->values() as $n => $row) {
                        if ($halfDone && $n % 2 === 1) {
                            continue;
                        }

                        foreach ($sheet['entry'] as $part) {
                            $max = $sheet['max'][$part->id];
                            $seed = crc32($exam->id.'-'.$row['student']->id.'-'.$list['subject']->id.'-'.$part->id);

                            $rows[$row['student']->id][$part->id] = $seed % 31 === 0
                                ? 'A'
                                : (string) min($max, round($max * (0.40 + ($seed % 56) / 100) * 2) / 2);
                        }
                    }

                    if ($rows !== []) {
                        $entry->saveRows($exam, $list['class'], $list['section'], $list['subject'], $rows, $user);
                    }

                    if ($halfDone) {
                        $counts['half']++;
                    } elseif ($i % 3 === 0) {
                        $entry->submit($exam, $list['class'], $list['section'], $list['subject'], $user);
                        $counts['submitted']++;
                    } else {
                        $counts['filled']++;
                    }
                } catch (Throwable $e) {
                    $this->command?->warn("  {$exam->name} · {$list['subject']->name} {$list['class']->code}: {$e->getMessage()}");
                }
            }

            $this->command?->info(sprintf(
                '  Marks for %s: %d submitted, %d filled in, %d half done, %d not started.',
                $exam->name, $counts['submitted'], $counts['filled'], $counts['half'], $counts['untouched'],
            ));
        }
    }
}
