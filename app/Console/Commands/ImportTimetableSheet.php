<?php

namespace App\Console\Commands;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * A school's own time-table workbook - one sheet per class, a block per
 * section, "SUBJECT (Teacher)" in each cell - brought in as a DRAFT
 * time-table of this session (owner, 2026-11-01: "jitna match huya hai usko
 * kardo pehele, and jo nehi hoka usko manualy setup").
 *
 * What it writes: the subjects the sheet names (Hindi, Physics...), each on
 * its class; the class timings (bell schedules) the sheet gives; who teaches
 * each subject to each section; and the periods themselves, in a new DRAFT
 * time-table the office checks and publishes on the Time-table pages.
 *
 * Nothing is guessed. A cell comes in only when its class, section and
 * subject are clear; a teacher only when the name is one staff member here.
 * A teacher already teaching another class in that period (two classes
 * taught together) stays on the first class only - the ERP keeps one class
 * per teacher per period. Everything left out is written, with the reason,
 * to a JSON report for the office's own setup.
 *
 * Sheets marked 2025-26 are read as this session's (owner, 2026-11-01).
 */
class ImportTimetableSheet extends Command
{
    protected $signature = 'timetable:import-sheet
        {file : The time-table workbook (.xlsx)}
        {--dry-run : Only say what would happen; nothing is written}
        {--report= : Where to write the JSON report (default storage/app/imports/timetable-<date>.json)}';

    protected $description = 'Bring a time-table workbook in as a DRAFT time-table: subjects, class timings, subject teachers and periods';

    private const DAYS = ['MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4, 'FRIDAY' => 5, 'SATURDAY' => 6];

    /** Sheet text => [code, ERP subject name]. Keys are squashed (letters only, upper case). */
    private const SUBJECTS = [
        'HINDI' => ['HIN', 'Hindi'], 'हिंदी' => ['HIN', 'Hindi'],
        'ENGLISH' => ['ENG', 'English'],
        'MATHS' => ['MAT', 'Mathematics'],
        'EVS' => ['EVS', 'EVS'],
        'COMPUTER' => ['CMP', 'Computer'], 'COMP' => ['CMP', 'Computer'],
        'SPORTS' => ['SPT', 'Sports'],
        'GK' => ['GK', 'General Knowledge'],
        'ARTCRAFT' => ['ART', 'Art & Craft'], 'ART' => ['ART', 'Art & Craft'],
        'HINDIWRT' => ['HWR', 'Hindi Writing'],
        'ENGLISHWRT' => ['EWR', 'English Writing'],
        'AI' => ['AI', 'Artificial Intelligence'],
        'SST' => ['SST', 'Social Science'],
        'SCIENCE' => ['SCI', 'Science'],
        'SANSKRIT' => ['SKT', 'Sanskrit'],
        'PHYSICS' => ['PHY', 'Physics'],
        'CHEMISTRY' => ['CHE', 'Chemistry'],
        'BIOLOGY' => ['BIO', 'Biology'],
        'ACCOUNTS' => ['ACC', 'Accountancy'],
        'BUSINESSSTUDIES' => ['BST', 'Business Studies'],
        'ECONOMICS' => ['ECO', 'Economics'],
        'HISTORY' => ['HIS', 'History'],
        'POLSC' => ['POL', 'Political Science'], 'POLITICALSCIENCE' => ['POL', 'Political Science'],
        'PHYED' => ['PED', 'Physical Education'], 'PHYSICALEDUCATION' => ['PED', 'Physical Education'],
        'SPORTSACTIVITY' => ['SPA', 'Sports & Activity'],
        'DIARYORAL' => ['DRO', 'Diary & Oral'], 'DIARY' => ['DRO', 'Diary & Oral'],
        'ARTCOMPUTER' => ['ACP', 'Art & Computer'],
    ];

    /** Cells that mean "no period here". */
    private const EMPTY = ['NIL', 'LUNCH', 'HALFDAY', 'FIRSTLUNCH', 'SECONDLUNCH'];

    /** Sheet section words that are another name for the ERP's section. */
    private const SECTION_ALIASES = ['ARTS' => 'HUMANITIES'];

    /** The pre-primary sheets used: the versions with teachers (owner's copy has two of LKG and HKG). */
    private const KG_SHEETS = ['Nursery' => 'NURSERY', 'L.K.G.2' => 'LKG', 'H.K.G.2' => 'HKG'];

    private const KG_SKIPPED_SHEETS = ['L.K.G.', 'H.K.G.'];

    /** @var array<string, mixed> */
    private array $report = [
        'summary' => [],
        'timings' => [],
        'subjects_made' => [],
        'not_entered' => [],
        'teacher_not_found' => [],
        'teacher_busy' => [],
        'sections_without_timetable' => [],
        'sheets_not_used' => [],
    ];

    /** @var array<string, Staff> squashed name => staff */
    private array $staffByName = [];

    /** @var array<string, list<Staff>> squashed first name => staff */
    private array $staffByFirst = [];

    /** @var array<string, true> "staff|weekday|period" taken */
    private array $busy = [];

    /** @var array<string, int> "class|section|subject" => staff id => count, for the subject teacher */
    private array $teaches = [];

    public function handle(SchoolContext $context, AcademicStructureService $structure, TimetableSetupService $setup): int
    {
        $session = AcademicSession::query()->where('is_current', true)->first();

        if ($session === null) {
            $this->components->error('No current academic session.');

            return self::FAILURE;
        }

        $context->useSession($session);
        $user = User::query()->orderBy('id')->first();
        auth()->setUser($user);

        $file = (string) $this->argument('file');

        if (! is_file($file)) {
            $this->components->error("There is no file at {$file}.");

            return self::FAILURE;
        }

        if (Timetable::query()->where('academic_session_id', $session->id)->where('status', Timetable::DRAFT)->exists()) {
            $this->components->error('This session already has a draft time-table. Publish or discard it first (Time-table pages).');

            return self::FAILURE;
        }

        $this->loadStaff();
        $book = $this->workbook($file);
        $commit = ! $this->option('dry-run');

        DB::beginTransaction();

        try {
            $timetable = Timetable::create([
                'academic_session_id' => $session->id,
                'name' => 'From the time-table sheet ('.$session->name.')',
                'status' => Timetable::DRAFT,
                'generated_at' => now(),
            ]);

            $entries = 0;

            foreach ($book as $name => $rows) {
                if (str_starts_with(strtoupper($name), 'CLASS')) {
                    $entries += $this->seniorSheet($name, $rows, $timetable, $structure, $setup);
                } elseif (isset(self::KG_SHEETS[$name])) {
                    $entries += $this->kgSheet($name, self::KG_SHEETS[$name], $rows, $timetable, $structure, $setup);
                } else {
                    $this->report['sheets_not_used'][] = ['sheet' => $name, 'reason' => in_array($name, self::KG_SKIPPED_SHEETS, true)
                        ? 'A second copy of this class\'s time-table, without teachers. The copy with teachers ("'.$name.'2") was used.'
                        : 'Not a class sheet.'];
                }
            }

            $this->subjectTeachers($setup);
            $this->sectionsWithout($timetable);

            $this->report['summary'] = [
                'database' => DB::connection()->getDatabaseName(),
                'session' => $session->name,
                'timetable' => $timetable->name.' (DRAFT)',
                'periods_entered' => $entries,
                'periods_without_teacher' => TimetableEntry::query()->where('timetable_id', $timetable->id)->whereNull('staff_id')->count(),
                'cells_not_entered' => count($this->report['not_entered']),
                'written' => $commit,
            ];

            $commit ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $path = (string) ($this->option('report') ?: storage_path('app/imports/timetable-'.now()->format('Y-m-d-His').'.json'));
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($this->report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        foreach ($this->report['summary'] as $k => $v) {
            $this->components->twoColumnDetail(str_replace('_', ' ', $k), is_bool($v) ? ($v ? 'yes' : 'no (dry run)') : (string) $v);
        }
        $this->components->twoColumnDetail('teachers not found', (string) count($this->report['teacher_not_found']));
        $this->components->twoColumnDetail('teacher busy in another class', (string) count($this->report['teacher_busy']));
        $this->components->info('Report: '.$path);

        return self::SUCCESS;
    }

    // ------------------------------------------------------------ sheets

    /** Class I to XII: blocks of "CLASS: I-SPIDERMAN", a period row, maybe a time row, six day rows. */
    private function seniorSheet(string $sheet, array $rows, Timetable $timetable, AcademicStructureService $structure, TimetableSetupService $setup): int
    {
        $entries = 0;
        $block = null;

        foreach ($rows as $i => $row) {
            $first = $this->text($row[1] ?? null);

            // A new block: until its "CLASS:" line, nothing belongs to the last one.
            if (str_starts_with(strtoupper($first), 'TIME-TABLE')) {
                $block = null;

                continue;
            }

            if (str_starts_with(strtoupper($first), 'CLASS:')) {
                $block = ['label' => trim(substr($first, 6)), 'columns' => [], 'times' => [], 'lunch' => null, 'row' => $i + 1];

                continue;
            }

            if ($block === null) {
                continue;
            }

            if (str_starts_with(strtoupper($first), 'PERIOD')) {
                foreach ($row as $c => $cell) {
                    if ($c > 1 && ctype_digit($this->text($cell))) {
                        $block['columns'][$c] = (int) $this->text($cell);
                    }
                }

                // A time row under it (Class IX up): "7.45 to 8.20".
                $next = $rows[$i + 1] ?? [];
                foreach ($block['columns'] as $c => $p) {
                    if (($t = $this->to($this->text($next[$c] ?? null))) !== null) {
                        $block['times'][$p] = $t;
                    }
                }

                continue;
            }

            $day = self::DAYS[strtoupper($first)] ?? null;

            if ($day === null || $block['columns'] === []) {
                continue;
            }

            foreach ($row as $c => $cell) {
                if (str_contains(strtoupper($this->text($cell)), 'LUNCH') && ($t = $this->to($this->text($cell))) !== null) {
                    $block['lunch'] = $t;
                }
            }

            if ($day === 1) {
                $target = $this->sectionOf($block['label'], $sheet);

                if ($target === null) {
                    $block['skip'] = true;
                }

                if ($target !== null) {
                    $block['target'] = $target;
                    $block['schedule'] = $this->seniorSchedule($target['class'], $block, $sheet);
                }
            }

            if (($block['skip'] ?? false) || ! isset($block['target'])) {
                continue;
            }

            foreach ($block['columns'] as $c => $period) {
                $cell = $this->text($row[$c] ?? null);

                if ($cell === '') {
                    continue;
                }

                $entries += $this->cell($timetable, $structure, $block['target'], $block['schedule'], $sheet, $block['label'], $day, $period, $cell, false);
            }
        }

        return $entries;
    }

    /** Pre-primary: the first block of the sheet; the period row holds the period numbers and the break times. */
    private function kgSheet(string $sheet, string $className, array $rows, Timetable $timetable, AcademicStructureService $structure, TimetableSetupService $setup): int
    {
        $class = $this->classNamed($className);

        if ($class === null) {
            $this->report['sheets_not_used'][] = ['sheet' => $sheet, 'reason' => "There is no class {$className} in the ERP."];

            return 0;
        }

        $sections = $class->sections()->get();

        if ($sections->count() !== 1) {
            $this->report['sheets_not_used'][] = ['sheet' => $sheet, 'reason' => "{$class->name} has {$sections->count()} sections in the ERP; the sheet has one time-table."];

            return 0;
        }

        $target = ['class' => $class, 'section' => $sections->first(), 'label' => trim((string) $class->name).' '.trim((string) $sections->first()->name)];
        $header = null;
        $slots = [];
        $periods = [];
        $entries = 0;
        $schedule = null;
        $blocks = 0;

        foreach ($rows as $i => $row) {
            $first = strtoupper($this->text($row[1] ?? null));

            if (str_starts_with($first, 'TIME-TABLE') && ++$blocks > 1) {
                break;
            }

            if ($first === 'PERIOD') {
                $header = $row;
                $times = $rows[$i + 1] ?? [];

                for ($c = 2; $c < count($row); $c++) {
                    $label = $this->text($row[$c] ?? null);
                    $time = $this->range($label) ?? $this->range($this->text($times[$c] ?? null));

                    if ($label === '' && $time === null) {
                        break;
                    }

                    if ($time === null) {
                        continue;
                    }

                    if (ctype_digit($label)) {
                        $periods[$c] = count($periods) + 1;
                        $slots[] = ['kind' => BellSlot::PERIOD, 'label' => null, 'starts_at' => $time[0], 'ends_at' => $time[1]];
                    } elseif ($this->range($label) !== null) {
                        $slots[] = ['kind' => BellSlot::BREAK, 'label' => 'Break', 'starts_at' => $time[0], 'ends_at' => $time[1]];
                    } else {
                        $slots[] = ['kind' => BellSlot::ASSEMBLY, 'label' => $label, 'starts_at' => $time[0], 'ends_at' => $time[1]];
                    }
                }

                $schedule = $this->schedule(trim((string) $class->name).' timing', $slots, count($periods), [$class->id], $sheet);

                continue;
            }

            $day = self::DAYS[$first] ?? null;

            if ($day === null || $schedule === null) {
                continue;
            }

            foreach ($periods as $c => $period) {
                $cell = $this->text($row[$c] ?? null);

                if ($cell === '') {
                    continue;
                }

                $entries += $this->cell($timetable, $structure, $target, $schedule, $sheet, $target['label'], $day, $period, $cell, true);
            }
        }

        return $entries;
    }

    /**
     * One cell: its subject and teacher, entered for the section, weekday and
     * period - or left out, with the reason.
     *
     * @param  array{class: SchoolClass, section: Section, label: string}  $target
     */
    private function cell(Timetable $timetable, AcademicStructureService $structure, array $target, BellSchedule $schedule, string $sheet, string $label, int $day, int $period, string $cell, bool $kg): int
    {
        [$subjectText, $teacherTexts] = $kg ? $this->kgCell($cell) : $this->seniorCell($cell);
        $where = ['sheet' => $sheet, 'class' => $label, 'day' => array_search($day, self::DAYS, true), 'period' => $period, 'cell' => $cell];

        if ($subjectText === '' || in_array($this->squash($subjectText), self::EMPTY, true)) {
            return 0;
        }

        $subject = $this->subject($subjectText, $structure, $target['class']);

        if ($subject === null) {
            $this->report['not_entered'][] = $where + ['reason' => str_contains($subjectText, '/')
                ? 'Two subjects in one period. The ERP keeps one subject a period: enter the period by hand.'
                : 'The subject "'.$subjectText.'" is not clear. Enter the period by hand.'];

            return 0;
        }

        // A subject the class keeps for other sections only (Biology in XI
        // Science, the sheet's XI Arts): not guessed into this section.
        if (! $structure->teaches($target['class']->id, $target['section']->id, $subject->id, (int) $timetable->academic_session_id)) {
            $this->report['not_entered'][] = $where + ['reason' => $subject->name.' is not taught in '.$target['label'].'. Tick the section for it on the Subjects page, or enter the period by hand.'];

            return 0;
        }

        $slot = $schedule->slots->firstWhere('period_no', $period);

        if ($slot === null) {
            $this->report['not_entered'][] = $where + ['reason' => 'The class timing has no period '.$period.'.'];

            return 0;
        }

        $staff = null;
        $named = null;

        foreach ($teacherTexts as $teacherText) {
            $found = $this->staff($teacherText);

            if ($found === null) {
                if (! in_array($this->squash($teacherText), ['', 'NEWFACULTY'], true)) {
                    $this->report['teacher_not_found'][] = $where + ['teacher' => $teacherText];
                }

                continue;
            }

            $named ??= $found;
            $this->teaches[$target['class']->id.'|'.$target['section']->id.'|'.$subject->id][$found->id] = ($this->teaches[$target['class']->id.'|'.$target['section']->id.'|'.$subject->id][$found->id] ?? 0) + 1;

            $key = $found->id.'|'.$day.'|'.$period;

            if (isset($this->busy[$key])) {
                $this->report['teacher_busy'][] = $where + ['teacher' => $found->fullName(), 'also_in' => $this->busy[$key]];

                continue;
            }

            $staff = $found;
            $this->busy[$key] = $label;

            break;
        }

        TimetableEntry::create([
            'timetable_id' => $timetable->id,
            'school_class_id' => $target['class']->id,
            'section_id' => $target['section']->id,
            'subject_id' => $subject->id,
            'staff_id' => $staff?->id,
            'weekday' => $day,
            'period_no' => $period,
            'starts_at' => $slot->starts_at,
            'ends_at' => $slot->ends_at,
        ]);

        return 1;
    }

    // ------------------------------------------------------------- cells

    /** "PHYSICS  Practical (Priyanka Debnath)" => ["PHYSICS", ["Priyanka Debnath"]]. */
    private function seniorCell(string $cell): array
    {
        if (preg_match('/^(.*?)\s*\(([^()]*)\)\s*$/u', $cell, $m)) {
            $subject = trim(preg_replace('/\s+practical$/i', '', trim($m[1])));
            $teachers = array_values(array_filter(array_map('trim', preg_split('/\s*[\/,&]\s*/', $m[2])), fn ($t) => $t !== '' && $t !== '-'));

            return [$subject, $teachers];
        }

        return [trim(preg_replace('/\s+practical$/i', '', $cell)), []];
    }

    /** "ENGLISH Ma'am Madhu Ma'am Durga" => ["ENGLISH", ["Madhu", "Durga"]]. */
    private function kgCell(string $cell): array
    {
        $parts = preg_split("/\s*(?:Ma'am|Maam|Sir)\s+/iu", $cell);
        $subject = trim(preg_replace('/\s*New Faculty.*$/iu', '', (string) array_shift($parts)));
        $teachers = array_values(array_filter(array_map(fn ($t) => trim(preg_replace('/\s*New Faculty.*$/iu', '', $t)), $parts)));

        return [$subject, $teachers];
    }

    // ---------------------------------------------------------- matching

    private function loadStaff(): void
    {
        foreach (Staff::query()->get() as $staff) {
            $full = $this->squash(trim($staff->first_name.' '.$staff->middle_name.' '.$staff->last_name));
            $short = $this->squash(trim($staff->first_name.' '.$staff->last_name));
            $this->staffByName[$full] = $staff;
            $this->staffByName[$short] ??= $staff;
            $this->staffByFirst[$this->squash((string) $staff->first_name)][] = $staff;
        }
    }

    /** A staff member by the sheet's name: the full name, first and last, or a first name only one of them has. */
    private function staff(string $name): ?Staff
    {
        $key = $this->squash(preg_replace("/^(?:Ma'am|Maam|Sir|Mr\.?|Mrs\.?|Ms\.?|Dr\.?)\s+/iu", '', $name));

        if (isset($this->staffByName[$key])) {
            return $this->staffByName[$key];
        }

        if (! str_contains(trim($name), ' ') && count($this->staffByFirst[$key] ?? []) === 1) {
            return $this->staffByFirst[$key][0];
        }

        return null;
    }

    /** The ERP subject for the sheet's text, made (and put on the class) the first time. */
    private function subject(string $text, AcademicStructureService $structure, SchoolClass $class): ?Subject
    {
        $key = str_contains($text, 'हिंदी') ? 'हिंदी' : $this->squash($text);
        $known = self::SUBJECTS[$key] ?? null;

        if ($known === null) {
            return null;
        }

        [$code, $name] = $known;
        $subject = Subject::query()->where('code', $code)->first() ?? Subject::query()->where('name', $name)->first();

        if ($subject === null) {
            $subject = $structure->saveSubject(['code' => $code, 'name' => $name]);
            $this->report['subjects_made'][] = $name;
        }

        if (! $class->subjects()->whereKey($subject->id)->exists()) {
            $structure->assignSubject($class, $subject);
        }

        return $subject;
    }

    /**
     * "I-SPIDERMAN", "II GRAPES", "XI-ARTS" => the ERP class and section.
     *
     * @return array{class: SchoolClass, section: Section, label: string}|null
     */
    private function sectionOf(string $label, string $sheet): ?array
    {
        if (! preg_match('/^\s*([IVXL]+)\s*[-\s]\s*(.+)$/i', $label, $m)) {
            $this->report['not_entered'][] = ['sheet' => $sheet, 'class' => $label, 'day' => '-', 'period' => '-', 'cell' => '', 'reason' => 'The class name "'.$label.'" is not clear. Set this time-table by hand.'];

            return null;
        }

        $class = $this->classNamed($m[1]);
        $want = $this->squash($m[2]);
        $want = self::SECTION_ALIASES[$want] ?? $want;
        $section = $class?->sections()->get()->first(fn (Section $s) => $this->squash((string) $s->name) === $want);

        if ($class === null || $section === null) {
            $this->report['not_entered'][] = ['sheet' => $sheet, 'class' => $label, 'day' => '-', 'period' => '-', 'cell' => '', 'reason' => $class === null
                ? 'There is no class '.$m[1].' in the ERP.'
                : 'Class '.$class->name.' has no section "'.trim($m[2]).'" in the ERP. Set this time-table by hand.'];

            return null;
        }

        return ['class' => $class, 'section' => $section, 'label' => $class->name.' '.trim((string) $section->name)];
    }

    private function classNamed(string $name): ?SchoolClass
    {
        $want = $this->squash($name);

        return SchoolClass::query()->where('is_active', true)->get()->first(fn (SchoolClass $c) => $this->squash((string) $c->name) === $want);
    }

    // ----------------------------------------------------------- timings

    /** Class I to XII share one timing: the times the sheet gives (Class IX up), lunch after period 4. */
    private function seniorSchedule(SchoolClass $class, array $block, string $sheet): BellSchedule
    {
        $existing = BellSchedule::query()->with('slots')->where('name', 'Class I to XII')->first();

        if ($existing !== null) {
            if ($class->bell_schedule_id === null) {
                $class->update(['bell_schedule_id' => $existing->id]);
            }

            return $existing;
        }

        // The first block read is Class I, which has no times: the times of
        // the first block that has them are used, read from the workbook.
        $times = $this->seniorTimes();
        $slots = [];

        foreach ($times['periods'] as $p => [$start, $end]) {
            $slots[] = ['kind' => BellSlot::PERIOD, 'label' => null, 'starts_at' => $start, 'ends_at' => $end];
        }

        $slots[] = ['kind' => BellSlot::BREAK, 'label' => 'Lunch', 'starts_at' => $times['lunch'][0], 'ends_at' => $times['lunch'][1]];
        $schedule = $this->schedule('Class I to XII', $slots, count($times['periods']), [$class->id], $sheet);
        $this->report['timings'][] = ['timing' => 'Class I to XII', 'note' => 'Class I to VIII sheets have no times; they are given the times of Class IX to XII. Check them.'];

        return $schedule;
    }

    /** @var array{periods: array<int, array{0: string, 1: string}>, lunch: array{0: string, 1: string}}|null */
    private ?array $seniorTimes = null;

    private function seniorTimes(): array
    {
        if ($this->seniorTimes !== null) {
            return $this->seniorTimes;
        }

        foreach ($this->workbook((string) $this->argument('file')) as $rows) {
            foreach ($rows as $i => $row) {
                if (! str_starts_with(strtoupper($this->text($row[1] ?? null)), 'PERIOD')) {
                    continue;
                }

                $periods = [];
                $lunch = null;

                foreach ($row as $c => $cell) {
                    if ($c > 1 && ctype_digit($this->text($cell)) && ($t = $this->to($this->text($rows[$i + 1][$c] ?? null))) !== null) {
                        $periods[(int) $this->text($cell)] = $t;
                    }
                }

                foreach (array_slice($rows, $i, 4) as $r) {
                    foreach ($r as $cell) {
                        if (str_contains(strtoupper($this->text($cell)), 'LUNCH') && ($t = $this->to($this->text($cell))) !== null) {
                            $lunch = $t;
                        }
                    }
                }

                if (count($periods) >= 8 && $lunch !== null) {
                    ksort($periods);

                    return $this->seniorTimes = ['periods' => $periods, 'lunch' => $lunch];
                }
            }
        }

        throw new DomainRefusal('No sheet gives the period times ("7.45 to 8.20") and the lunch time.');
    }

    /** @param list<int> $classIds */
    private function schedule(string $name, array $slots, int $periods, array $classIds, string $sheet): BellSchedule
    {
        $days = array_fill_keys(range(1, 7), 0);
        foreach (range(1, 6) as $d) {
            $days[$d] = $periods;
        }

        $existing = BellSchedule::query()->where('name', $name)->first();
        $schedule = app(TimetableSetupService::class)->saveSchedule(['name' => $name, 'days' => $days, 'slots' => $slots, 'classes' => $classIds], $existing);

        // The first timing made becomes the school default; the classes are set explicitly either way.
        SchoolClass::query()->whereIn('id', $classIds)->update(['bell_schedule_id' => $schedule->id]);

        if ($name !== 'Class I to XII') {
            $this->report['timings'][] = ['timing' => $name, 'note' => 'From the "'.$sheet.'" sheet (made for 2025-26, used for this session).'];
        }

        return $schedule->fresh('slots');
    }

    // ----------------------------------------------------------- after

    /** Who teaches each subject to each section: the teacher the sheet names most for it. */
    private function subjectTeachers(TimetableSetupService $setup): void
    {
        foreach ($this->teaches as $key => $counts) {
            [$classId, $sectionId, $subjectId] = array_map('intval', explode('|', $key));
            arsort($counts);
            $staff = Staff::find((int) array_key_first($counts));

            try {
                $setup->setSubjectTeacher(SchoolClass::find($classId), Section::find($sectionId), Subject::find($subjectId), $staff);
            } catch (DomainRefusal $e) {
                $this->report['teacher_not_found'][] = ['sheet' => '-', 'class' => SchoolClass::find($classId)?->name.' '.Section::find($sectionId)?->name, 'day' => '-', 'period' => '-', 'cell' => Subject::find($subjectId)?->name, 'teacher' => $staff?->fullName().' ('.$e->getMessage().')'];
            }
        }
    }

    /** The ERP sections that got no time-table from the sheet. */
    private function sectionsWithout(Timetable $timetable): void
    {
        $done = TimetableEntry::query()->where('timetable_id', $timetable->id)->select('school_class_id', 'section_id')->distinct()->get()
            ->map(fn ($e) => $e->school_class_id.'|'.$e->section_id)->all();

        foreach (SchoolClass::query()->where('is_active', true)->ordered()->with('sections')->get() as $class) {
            foreach ($class->sections as $section) {
                if (! in_array($class->id.'|'.$section->id, $done, true)) {
                    $this->report['sections_without_timetable'][] = $class->name.' '.trim((string) $section->name);
                }
            }
        }
    }

    // ----------------------------------------------------------- helpers

    /** @var array<string, list<list<mixed>>>|null */
    private ?array $book = null;

    /**
     * Every sheet of the workbook, by name: its rows, each a list of cells
     * from column A (empty cells kept, so column B is index 1).
     *
     * @return array<string, list<list<mixed>>>
     */
    private function workbook(string $file): array
    {
        if ($this->book !== null) {
            return $this->book;
        }

        $options = new XlsxOptions;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new XlsxReader($options);
        $reader->open($file);
        $book = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }

                $book[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $this->book = $book;
    }

    private function text(mixed $cell): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $cell));
    }

    private function squash(string $text): string
    {
        return strtoupper(preg_replace('/[^A-Za-z]/', '', $text));
    }

    /** "7.45 to 8.20", "8.20 to 9", "LUNCH 10.20 to 10.40" => ["07:45", "08:20"]. */
    private function to(string $text): ?array
    {
        if (! preg_match('/(\d{1,2})(?:[.:](\d{2}))?\s*to\s*(\d{1,2})(?:[.:](\d{2}))?/i', $text, $m)) {
            return null;
        }

        return [$this->clock((int) $m[1], ($m[2] ?? '') !== '' ? $m[2] : '00'), $this->clock((int) $m[3], ($m[4] ?? '') !== '' ? $m[4] : '00')];
    }

    /** "7.45" in a school day: 1 to 6 o'clock are afternoon. */
    private function clock(int $hour, string $minute): string
    {
        return sprintf('%02d:%s', $hour < 7 ? $hour + 12 : $hour, $minute);
    }

    /** "(08:00 am - 08:45 am)" => ["08:00", "08:45"]. */
    private function range(string $text): ?array
    {
        if (! preg_match('/(\d{1,2}):(\d{2})\s*(am|pm)\s*-\s*(\d{1,2}):(\d{2})\s*(am|pm)/i', $text, $m)) {
            return null;
        }

        $h = fn (int $hour, string $ampm) => strtolower($ampm) === 'pm' && $hour < 12 ? $hour + 12 : (strtolower($ampm) === 'am' && $hour === 12 ? 0 : $hour);

        return [sprintf('%02d:%s', $h((int) $m[1], $m[3]), $m[2]), sprintf('%02d:%s', $h((int) $m[4], $m[6]), $m[5])];
    }
}
