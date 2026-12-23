<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Support\Content\Words;
use App\Support\Exams\ResultTypes;
use App\Support\Imports\LookupMatcher;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Subjects from an Excel sheet (Settings -> Subjects -> Import from Excel).
 *
 * A school has tens of subjects, not thousands, so this is not a queued
 * import: the sheet is read in the request, every line is shown with what
 * will happen to it, and Import saves the good lines in one transaction -
 * all of them or none.
 *
 * - **Code is the key.** A code already on the list updates that subject;
 *   a new code adds one. A blank cell on an update keeps what the subject has.
 * - **List columns** (whose subject, examined as, category, result) are
 *   matched by the school's name for the value or its code, any case. A value
 *   not on the list is a mistake on that line; the import never adds to a list.
 * - **Classes** are added, never taken off: "All", or class names or codes
 *   separated by commas.
 */
class SubjectImportService
{
    /** More lines than this is not a subject list. */
    public const MAX_ROWS = 500;

    public const ADD = 'add';

    public const UPDATE = 'update';

    public const ERROR = 'error';

    /** The sheet's columns, in plain English, in order. */
    #[Words]
    public const HEADINGS = [
        'Code', 'Name', 'Short name', 'Whose subject', 'Examined as', 'Subject category',
        'Result as', 'Elective', 'Decides pass', 'Theory pass marks', 'Practical pass marks',
        'Active', 'Classes',
    ];

    /** Positions of the columns a line cannot do without. */
    private const REQUIRED = [0, 1];

    /** Column => the list it is matched on, and the field saveSubject() takes. */
    private const LISTS = [
        'Whose subject' => ['subject_source', 'source_code'],
        'Examined as' => ['subject_exam_type', 'exam_type_code'],
        'Subject category' => ['subject_kind', 'kind_code'],
        'Result as' => ['subject_result', 'result_code'],
    ];

    public function __construct(
        private readonly AcademicStructureService $structure,
        private readonly LookupCatalogue $catalogue,
        private readonly ResultTypes $results,
    ) {}

    // ============================================================ sample

    /**
     * The sample workbook: the Subjects sheet with example lines in this
     * school's own words, and a Help sheet with every value each column takes
     * and the school's class names.
     */
    public function sample(): StreamedResponse
    {
        return response()->streamDownload(
            fn () => Sheet::writeBook('php://output', [
                [
                    'name' => 'Subjects',
                    'headings' => $this->headings(),
                    'rows' => $this->exampleRows(),
                    'required' => self::REQUIRED,
                    'widths' => [2 => 24, 4 => 20, 5 => 18, 6 => 20, 7 => 18, 13 => 30],
                ],
                [
                    'name' => 'Help',
                    'headings' => [__('Column'), __('What to write'), __('Allowed values')],
                    'rows' => $this->helpRows(),
                    'widths' => [1 => 22, 2 => 60, 3 => 60],
                ],
            ]),
            'subjects-import-sample.xlsx',
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @return list<string> the headings in the school's wording */
    private function headings(): array
    {
        return array_map(fn (string $h) => __($h), self::HEADINGS);
    }

    /** @return list<list<string|int|null>> */
    private function exampleRows(): array
    {
        $name = fn (string $type, string $behaviour) => $this->catalogue->labelFor($type, $this->catalogue->firstMappedTo($type, $behaviour)) ?? $behaviour;
        $board = $name('subject_source', 'BOARD');
        $own = $name('subject_source', 'SCHOOL');
        $theory = $name('subject_exam_type', 'THEORY');
        $both = $name('subject_exam_type', 'BOTH');
        $marked = $name('subject_kind', 'MARKS');
        $graded = $name('subject_kind', 'GRADE');
        $marks = $name('subject_result', 'MARKS');
        $grade = $name('subject_result', ResultTypes::GRADE);

        $classes = SchoolClass::query()->ordered()->pluck('name');
        $senior = $classes->slice(-4)->implode(', ') ?: __('All');
        $yes = __('Yes');
        $no = __('No');

        return [
            ['ENG', 'English', 'Eng', $board, $theory, $marked, $marks, $no, $yes, 33, null, $yes, __('All')],
            ['HIN', 'Hindi', 'Hin', $board, $theory, $marked, $marks, $no, $yes, 33, null, $yes, __('All')],
            ['MATH', 'Mathematics', 'Maths', $board, $theory, $marked, $marks, $no, $yes, 33, null, $yes, __('All')],
            ['SCI', 'Science', 'Sci', $board, $both, $marked, $marks, $no, $yes, 33, 33, $yes, $senior],
            ['COMP', 'Computer', 'Comp', $own, $both, $marked, $marks, $yes, $no, null, null, $yes, $senior],
            ['GK', 'General Knowledge', 'GK', $own, $theory, $marked, $marks, $no, $no, null, null, $yes, null],
            ['ART', 'Art Education', 'Art', $own, $theory, $graded, $grade, $no, $no, null, null, $yes, __('All')],
        ];
    }

    /** @return list<list<string>> */
    private function helpRows(): array
    {
        $values = fn (string $type) => implode(', ', array_values($this->catalogue->options($type)));
        $yesNo = __('Yes').' / '.__('No');

        return [
            [__('Code').' *', __('Required. Short, letters, digits, _ . and - only, up to 12 — like ENG, SOC_SCI or W.E. A code already in the list updates that subject.'), ''],
            [__('Name').' *', __('Required. Up to 80 letters — like English.'), ''],
            [__('Short name'), __('Optional. Up to 20 letters, for the marksheet column.'), ''],
            [__('Whose subject'), __('Blank means the first value.'), $values('subject_source')],
            [__('Examined as'), __('Blank means the first value.'), $values('subject_exam_type')],
            [__('Subject category'), __('Each category is its own part of the report card. Blank means the first value.'), $values('subject_kind')],
            [__('Result as'), __('Only the admin or the principal can set it. Blank goes by the category.'), implode(', ', array_values($this->results->options()))],
            [__('Elective'), __('Students choose it. Blank means No.'), $yesNo],
            [__('Decides pass'), __('No for a subject nobody fails. Blank means Yes.'), $yesNo],
            [__('Theory pass marks'), __('A number from 1 to 999. Blank means none.'), ''],
            [__('Practical pass marks'), __('A number from 1 to 999. Blank means none.'), ''],
            [__('Active'), __('Blank means Yes.'), $yesNo],
            [__('Classes'), __('All, or class names separated by commas — like I, II, III. Blank puts it on no class. Classes are only added, never taken off.'), SchoolClass::query()->ordered()->pluck('name')->implode(', ')],
        ];
    }

    // ============================================================ check

    /**
     * Read the sheet and say what each line will do. Nothing is saved.
     *
     * $onProgress($done, $total, $phase) as it goes, for a page's busy
     * cover: phase "read" (rows read so far, the total once the end is
     * reached), then "check" (lines under the headings checked, of all of
     * them). Null does nothing.
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return list<array{line: int, code: string, name: string, action: string, errors: list<string>, classes: list<string>, data: array<string, mixed>, class_ids: list<int>}>
     *
     * @throws DomainRefusal the file is not a subject sheet
     */
    public function check(UploadedFile|string $file, bool $maySetResult, bool $mayUpdate = true, ?callable $onProgress = null): array
    {
        $columns = [];
        $lines = [];
        $seen = [];
        $matcher = new LookupMatcher($this->catalogue);
        $existing = Subject::query()->get()->keyBy(fn (Subject $s) => strtoupper($s->code));
        $classes = SchoolClass::query()->ordered()->get();

        try {
            $rows = [];

            foreach (Sheet::rows($this->readablePath($file)) as $cells) {
                $rows[] = $cells;
                $onProgress !== null && count($rows) > 1 && $onProgress(count($rows) - 1, null, 'read');
            }
        } catch (\Throwable) {
            throw new DomainRefusal(__('This file could not be read. Save it as an Excel workbook (.xlsx) and try again.'));
        }

        // The lines under the headings, blank ones too: what "check" counts.
        $under = max(0, count($rows) - 1);
        $onProgress !== null && $onProgress($under, $under, 'read');

        foreach ($rows as $number => $cells) {
            $onProgress !== null && $number > 0 && $onProgress($number - 1, $under, 'check');

            if ($number === 0) {
                $columns = Sheet::columnsOf($cells, self::HEADINGS, $this->headings());

                if (! in_array('Code', $columns, true) || ! in_array('Name', $columns, true)) {
                    throw new DomainRefusal(__('The first row must have the column headings Code and Name. Download the sample file and fill that in.'));
                }

                continue;
            }

            if (Sheet::isBlankRow($cells)) {
                continue;
            }

            if (count($lines) >= self::MAX_ROWS) {
                throw new DomainRefusal(__('The file has more than :max lines. A subject list is never that long — check you chose the right file.', ['max' => self::MAX_ROWS]));
            }

            $cell = function (string $label) use ($columns, $cells): mixed {
                $position = array_search($label, $columns, true);

                return $position === false ? null : ($cells[$position] ?? null);
            };

            $lines[] = $this->checkLine($number + 1, $cell, $matcher, $existing, $classes, $seen, $maySetResult, $mayUpdate);
        }

        if ($lines === []) {
            throw new DomainRefusal(__('The file has headings but no subjects under them.'));
        }

        $onProgress !== null && $onProgress($under, $under, 'check');

        return $lines;
    }

    /**
     * @param  callable(string): mixed  $cell
     * @param  Collection<string, Subject>  $existing
     * @param  Collection<int, SchoolClass>  $classes
     * @param  array<string, int>  $seen  code => the line that had it first
     */
    private function checkLine(int $line, callable $cell, LookupMatcher $matcher, $existing, $classes, array &$seen, bool $maySetResult, bool $mayUpdate): array
    {
        $errors = [];
        $text = fn (string $label) => Sheet::text($cell($label));

        $code = strtoupper((string) $text('Code'));
        $name = (string) $text('Name');

        if ($code === '') {
            $errors[] = __('Code is empty.');
        } elseif (! preg_match(Subject::CODE_PATTERN, $code)) {
            $errors[] = __('Code “:code” must be letters, digits, _ . and - only, up to 12.', ['code' => $code]);
        } elseif (isset($seen[$code])) {
            $errors[] = __('Code :code is also on line :line.', ['code' => $code, 'line' => $seen[$code]]);
        } else {
            $seen[$code] = $line;
        }

        if ($name === '') {
            $errors[] = __('Name is empty.');
        } elseif (mb_strlen($name) > 80) {
            $errors[] = __('Name is longer than 80 letters.');
        }

        $subject = $code !== '' ? $existing->get($code) : null;

        if ($subject !== null && ! $mayUpdate) {
            $errors[] = __(':code is already in the list, and you may add subjects but not change them.', ['code' => $code]);
        }

        // An update starts from what the subject has, so a blank cell keeps it.
        $data = [
            'code' => $code,
            'name' => $name,
            'short_name' => $subject?->short_name,
            'is_elective' => $subject?->is_elective ?? false,
            'is_active' => $subject?->is_active ?? true,
            'decides_pass' => $subject?->decides_pass ?? true,
            'modules' => $subject?->modules,
        ];

        if (($short = $text('Short name')) !== null) {
            if (mb_strlen($short) > 20) {
                $errors[] = __('Short name is longer than 20 letters.');
            }
            $data['short_name'] = $short;
        }

        foreach (self::LISTS as $label => [$type, $field]) {
            $value = $text($label);

            if ($value === null || ($label === 'Result as' && ! $maySetResult)) {
                continue;
            }

            $found = $matcher->code($type, $value);

            if ($found === null || ! in_array($found, $this->catalogue->codes($type, activeOnly: true), true)) {
                $errors[] = __(':column “:value” is not on the list. Use one of: :values.', [
                    'column' => __($label),
                    'value' => $value,
                    'values' => implode(', ', array_values($this->catalogue->options($type))),
                ]);

                continue;
            }

            // Result: Number or Grade. An old Grade-only or Marks -> grade
            // value reads as Grade, as on the Subjects page.
            $data[$field] = $field === 'result_code' ? $this->results->codeFor($found) : $found;
        }

        // A new subject with no Result starts as its category says: Grade for
        // a graded category, Number otherwise.
        if ($subject === null && $maySetResult && ! isset($data['result_code'])) {
            $data['result_code'] = $this->results->defaultFor($data['kind_code'] ?? null);
        }

        foreach (['Elective' => 'is_elective', 'Decides pass' => 'decides_pass', 'Active' => 'is_active'] as $label => $field) {
            if ($text($label) === null) {
                continue;
            }

            $flag = Sheet::flag($cell($label));

            if ($flag === null) {
                $errors[] = __(':column must be Yes or No.', ['column' => __($label)]);
            } else {
                $data[$field] = $flag;
            }
        }

        foreach (['Theory pass marks' => 'theory_pass_marks', 'Practical pass marks' => 'practical_pass_marks'] as $label => $field) {
            $value = $text($label);

            if ($value === null) {
                continue;
            }

            if (! preg_match('/^\d{1,3}$/', $value) || (int) $value < 1) {
                $errors[] = __(':column must be a whole number from 1 to 999.', ['column' => __($label)]);
            } else {
                $data[$field] = (int) $value;
            }
        }

        // A new subject shows where its kind of subject usually shows.
        if ($data['modules'] === null) {
            $source = $this->catalogue->mapsTo('subject_source', $data['source_code'] ?? '')
                ?? $this->catalogue->mapsTo('subject_source', (string) $this->catalogue->firstMappedTo('subject_source', 'BOARD'))
                ?? 'BOARD';
            $data['modules'] = Subject::defaultModules(in_array($source, Subject::SOURCES, true) ? $source : 'BOARD');
        }

        [$classIds, $classNames, $classErrors] = $this->classesFrom($text('Classes'), $classes);
        array_push($errors, ...$classErrors);

        return [
            'line' => $line,
            'code' => $code,
            'name' => $name,
            'action' => $errors !== [] ? self::ERROR : ($subject ? self::UPDATE : self::ADD),
            'errors' => $errors,
            'classes' => $classNames,
            'data' => $data,
            'class_ids' => $classIds,
        ];
    }

    /**
     * "All", or class names or codes separated by commas or semicolons.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{0: list<int>, 1: list<string>, 2: list<string>}
     */
    private function classesFrom(?string $value, $classes): array
    {
        if ($value === null) {
            return [[], [], []];
        }

        if (in_array(Sheet::normal($value), ['all', Sheet::normal(__('All'))], true)) {
            return [$classes->pluck('id')->all(), [__('All')], []];
        }

        $byName = [];

        foreach ($classes as $class) {
            $byName[Sheet::normal((string) $class->code)] ??= $class;
            $byName[Sheet::normal($class->name)] = $class;
        }

        $ids = [];
        $names = [];
        $unknown = [];

        foreach (preg_split('/[,;]+/', $value) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $class = $byName[Sheet::normal($part)] ?? null;

            if ($class === null) {
                $unknown[] = $part;
            } elseif (! in_array($class->id, $ids, true)) {
                $ids[] = $class->id;
                $names[] = $class->name;
            }
        }

        return [$ids, $names, $unknown === [] ? [] : [__('No class named :names. Write the class names as they are on Settings → Classes.', ['names' => '“'.implode('”, “', $unknown).'”'])]];
    }

    /**
     * The lines with mistakes from check() as the "not imported" workbook
     * (NotImported): the file's own columns in its own order, each line as
     * typed, and a "Why not imported" column - to fix and upload again.
     * Returns the kept file's id, or null when every line was good.
     *
     * @param  list<array<string, mixed>>  $lines  from check()
     */
    public function notImported(UploadedFile|string $file, array $lines): ?string
    {
        $bad = array_values(array_filter($lines, fn (array $line) => $line['action'] === self::ERROR));

        if ($bad === []) {
            return null;
        }

        $headings = [];
        $rows = [];

        foreach (Sheet::rows($this->readablePath($file)) as $number => $cells) {
            if ($number === 0) {
                $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);

                continue;
            }

            $rows[$number + 1] = $cells;
        }

        return NotImported::keep('Subjects', $headings, array_map(
            fn (array $line) => [$rows[(int) $line['line']] ?? [], NotImported::reason((int) $line['line'], (array) $line['errors'])],
            $bad,
        ));
    }

    /** An upload as a path Sheet::rows() reads: it tells CSV from Excel by the ending. */
    private function readablePath(UploadedFile|string $file): string
    {
        if (is_string($file)) {
            return $file;
        }

        $path = (string) $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';

        if (str_ends_with(strtolower($path), '.'.$extension)) {
            return $path;
        }

        $copy = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subjects-'.bin2hex(random_bytes(8)).'.'.$extension;
        copy($path, $copy);
        register_shutdown_function(fn () => @unlink($copy));

        return $copy;
    }

    // ============================================================ import

    /**
     * Save every good line from check(), all or nothing. Lines with mistakes
     * are left out.
     *
     * $onProgress($saved, $good) after each subject saved, $good being the
     * lines without mistakes. Null does nothing.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{added: int, updated: int}
     */
    public function import(array $lines, bool $maySetResult, ?callable $onProgress = null): array
    {
        $counts = ['added' => 0, 'updated' => 0];
        $good = count(array_filter($lines, fn (array $line) => $line['action'] !== self::ERROR));
        $onProgress !== null && $onProgress(0, $good);

        DB::transaction(function () use ($lines, $maySetResult, &$counts, $good, $onProgress) {
            $classes = SchoolClass::query()->get()->keyBy('id');

            foreach ($lines as $line) {
                if ($line['action'] === self::ERROR) {
                    continue;
                }

                $data = $line['data'];

                if (! $maySetResult) {
                    unset($data['result_code']);
                }

                $existing = Subject::query()->whereRaw('UPPER(code) = ?', [$line['code']])->first();

                try {
                    $subject = $this->structure->saveSubject($data, $existing);
                } catch (DomainRefusal $e) {
                    throw new DomainRefusal(__('Line :line (:code): :message', ['line' => $line['line'], 'code' => $line['code'], 'message' => $e->getMessage()]));
                }

                foreach ($line['class_ids'] as $classId) {
                    if ($class = $classes->get($classId)) {
                        $this->structure->assignSubject($class, $subject);
                    }
                }

                $counts[$existing ? 'updated' : 'added']++;
                $onProgress !== null && $onProgress($counts['added'] + $counts['updated'], $good);
            }
        });

        return $counts;
    }
}
