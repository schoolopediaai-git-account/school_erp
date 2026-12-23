<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\ReportLayout;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutFields;
use App\Support\Exams\LayoutPreviewData;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Report layouts (owner, 2026-09-30): the school's own report card, uploaded
 * as it is printed, with each value placed on it. The only writer of
 * `report_layouts` and `report_layout_classes`.
 *
 * Pages are 0-based everywhere: `pages[0]` is the first page, a field's
 * `page` 0 sits on it, and pagePath($layout, 0) is its file.
 *
 * A class is in at most one layout. Giving a layout a class that another
 * layout has MOVES the class: classesElsewhere() says so before saving (for a
 * confirm), and `$moved` lists what the last create()/update() moved.
 */
class ReportLayoutService
{
    /** A card is a page or two - four is a generous ceiling. */
    public const MAX_PAGES = 4;

    public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

    /** Past this the scan is only bigger, not sharper: A4 at 300 dpi. */
    public const MAX_EDGE_PX = 3508;

    /** GD holds a picture as 4 bytes a pixel; beyond this it runs out of memory. */
    private const MAX_PIXELS = 40_000_000;

    public const MAX_FIELDS = 300;

    public const DATE_FORMATS = ['d-m-Y', 'd/m/Y', 'long'];

    /** The date fields - they take options.format. */
    public const DATE_KEYS = ['student.dob', 'card.result_date', 'card.reopen_date'];

    public const ALIGNS = ['left', 'center', 'right'];

    /** The room for the letterhead at the top of a layout, at most (mm): a third of A4. */
    public const MAX_LETTERHEAD_MM = 100;

    /**
     * What the last create()/update() took from other layouts:
     * list<{class_id, class, from_id, from}>.
     *
     * @var list<array{class_id: int, class: string, from_id: int, from: string}>
     */
    public array $moved = [];

    private ?string $samplesFile = null;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
    ) {}

    // ============================================================= reading

    /** @return Collection<int, ReportLayout> with classes, the lowest class first; a layout with no class last */
    public function layouts(): Collection
    {
        return ReportLayout::query()
            ->with(['classes' => fn ($q) => $q->orderBy('sequence')->orderBy('code')])
            ->get()
            ->sortBy(fn (ReportLayout $l) => [$l->classes->min('sequence') ?? PHP_INT_MAX, $l->name])
            ->values();
    }

    public function layoutFor(SchoolClass $class): ?ReportLayout
    {
        return ReportLayout::query()
            ->whereHas('classes', fn ($q) => $q->whereKey($class->id))
            ->first();
    }

    /**
     * The card a class prints on when the school has given it no layout, or
     * one with no pages yet: the built-in sample for its stage, as the old
     * ERP printed - picture and all, on plain paper (owner, 2026-12-04). Not
     * saved. The stage is read from the class's code only to pick a design;
     * nothing is linked by it, and an unknown code gets Classes I - VIII.
     */
    public function standardFor(SchoolClass $class): ?ReportLayout
    {
        $samples = $this->samples();
        if ($samples === []) {
            return null;
        }

        $key = collect($samples)->search(fn (array $s) => in_array($class->id, $s['class_ids'] ?? [], true));
        if ($key === false) {
            $band = LayoutPreviewData::band([(string) $class->code]);
            $key = match ($band) {
                LayoutPreviewData::PRE_PRIMARY => 'pre-primary',
                LayoutPreviewData::SENIOR => 'senior',
                default => 'primary-middle',
            };
            $key = isset($samples[$key]) ? $key : array_key_first($samples);
        }

        return $this->sampleLayout($key);
    }

    /** A built-in sample as an unsaved layout, its pages read from the sample's own files. */
    public function sampleLayout(string $key): ?ReportLayout
    {
        $data = $this->samples()[$key] ?? null;
        if ($data === null) {
            return null;
        }
        $dir = dirname($this->samplesFile ?? database_path('data/report-layouts.php')).DIRECTORY_SEPARATOR.'report-layouts';

        $layout = new ReportLayout([
            'name' => (string) $data['name'],
            'paper' => (string) ($data['paper'] ?? 'A4'),
            'orientation' => (string) ($data['orientation'] ?? 'portrait'),
            'pages' => collect((array) $data['pages'])->map(fn ($file) => [
                'path' => '', 'file' => $dir.DIRECTORY_SEPARATOR.basename((string) $file),
            ])->all(),
            'fields' => $this->cleanFields(new ReportLayout([
                'paper' => (string) ($data['paper'] ?? 'A4'),
                'orientation' => (string) ($data['orientation'] ?? 'portrait'),
                'pages' => array_fill(0, count((array) $data['pages']), ['path' => 'x']),
            ]), (array) $data['fields']),
            'print_background' => true,
            'letterhead_mm' => (float) ($data['letterhead_mm'] ?? 0),
            'print_letterhead' => true,
        ]);
        $layout->setRelation('classes', collect());

        return $layout;
    }

    /**
     * The classes asked for that another layout prints now - what saving
     * would move. The screen asks this before saving, to confirm.
     *
     * @param  list<int|string>  $classIds
     * @return list<array{class_id: int, class: string, from_id: int, from: string}>
     */
    public function classesElsewhere(array $classIds, ?ReportLayout $layout = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $classIds)));

        if ($ids === []) {
            return [];
        }

        return DB::table('report_layout_classes')
            ->join('report_layouts', 'report_layouts.id', '=', 'report_layout_classes.report_layout_id')
            ->join('school_classes', 'school_classes.id', '=', 'report_layout_classes.school_class_id')
            ->where('report_layout_classes.school_id', $this->context->schoolId())
            ->whereIn('report_layout_classes.school_class_id', $ids)
            ->when($layout?->exists, fn ($q) => $q->where('report_layouts.id', '!=', $layout->id))
            ->orderBy('school_classes.sequence')
            ->get(['school_classes.id as class_id', 'school_classes.name as class', 'report_layouts.id as from_id', 'report_layouts.name as from'])
            ->map(fn ($r) => ['class_id' => (int) $r->class_id, 'class' => (string) $r->class, 'from_id' => (int) $r->from_id, 'from' => (string) $r->from])
            ->all();
    }

    public function pagePath(ReportLayout $layout, int $index): string
    {
        $page = $layout->pages[$index] ?? null;

        if (! is_array($page) || empty($page['path'])) {
            throw new DomainRefusal(__('This layout has no page :n.', ['n' => $index + 1]));
        }

        return (string) $page['path'];
    }

    // ============================================================ the layout

    /**
     * @param  array{name?: mixed, paper?: mixed, orientation?: mixed, class_ids?: mixed, print_background?: mixed, letterhead_mm?: mixed, print_letterhead?: mixed}  $data
     */
    public function create(array $data, User $user): ReportLayout
    {
        $clean = $this->details($data, null);

        return DB::transaction(function () use ($clean, $user) {
            $layout = ReportLayout::create([
                'school_id' => $this->context->schoolId(),
                'name' => $clean['name'],
                'paper' => $clean['paper'],
                'orientation' => $clean['orientation'],
                'print_background' => $clean['print_background'],
                'letterhead_mm' => $clean['letterhead_mm'],
                'print_letterhead' => $clean['print_letterhead'],
                'pages' => [],
                'fields' => [],
                'updated_by' => $user->id,
            ]);

            $this->assignClasses($layout, $clean['class_ids']);

            return $layout->fresh(['classes']);
        });
    }

    /**
     * Keys not sent keep their value. A new paper must still hold every field
     * placed on the layout.
     *
     * @param  array{name?: mixed, paper?: mixed, orientation?: mixed, class_ids?: mixed, print_background?: mixed, letterhead_mm?: mixed, print_letterhead?: mixed}  $data
     */
    public function update(ReportLayout $layout, array $data, User $user): ReportLayout
    {
        $clean = $this->details($data, $layout);

        $probe = $layout->replicate();
        $probe->paper = $clean['paper'];
        $probe->orientation = $clean['orientation'];
        [$pw, $ph] = $probe->paperMm();

        foreach ((array) $layout->fields as $field) {
            if ((float) $field['x'] + (float) $field['w'] > $pw + 0.05 || (float) $field['y'] + (float) $field['h'] > $ph + 0.05) {
                throw DomainRefusal::forField('paper', __(':field does not fit on :paper :orientation paper - move it first.', [
                    'field' => $this->labelOf($field),
                    'paper' => $clean['paper'],
                    'orientation' => __($clean['orientation']),
                ]));
            }
        }

        return DB::transaction(function () use ($layout, $clean, $user, $data) {
            $layout->update([
                'name' => $clean['name'],
                'paper' => $clean['paper'],
                'orientation' => $clean['orientation'],
                'print_background' => $clean['print_background'],
                'letterhead_mm' => $clean['letterhead_mm'],
                'print_letterhead' => $clean['print_letterhead'],
                'updated_by' => $user->id,
            ]);

            $this->moved = [];

            if (array_key_exists('class_ids', $data)) {
                $this->assignClasses($layout, $clean['class_ids']);
            }

            return $layout->fresh(['classes']);
        });
    }

    /** The layout, its classes and its page files. */
    public function delete(ReportLayout $layout): void
    {
        $paths = collect((array) $layout->pages)->pluck('path')->filter()->all();

        DB::transaction(function () use ($layout) {
            $layout->classes()->detach();
            $layout->delete();
        });

        $this->deleteFiles($layout, $paths);
    }

    // ================================================================ pages

    /** A page at the end. PNG or JPG - the screen turns a PDF into PNGs first. */
    public function addPage(ReportLayout $layout, UploadedFile $file, User $user): ReportLayout
    {
        if (count((array) $layout->pages) >= self::MAX_PAGES) {
            throw DomainRefusal::forField('page', __('A layout has at most :n pages.', ['n' => self::MAX_PAGES]));
        }

        $page = $this->storePage($layout, $file);

        $pages = (array) $layout->pages;
        $pages[] = $page;
        $layout->update(['pages' => $pages, 'updated_by' => $user->id]);

        return $layout->fresh(['classes']);
    }

    /** A new picture for a page; the fields on it stay where they are. */
    public function replacePage(ReportLayout $layout, int $index, UploadedFile $file, User $user): ReportLayout
    {
        $old = $this->pagePath($layout, $index);
        $page = $this->storePage($layout, $file);

        $pages = (array) $layout->pages;
        $pages[$index] = $page;
        $layout->update(['pages' => $pages, 'updated_by' => $user->id]);
        Storage::disk(ReportLayout::DISK)->delete($old);

        return $layout->fresh(['classes']);
    }

    /** The page and every field on it; the pages after it move up one. */
    public function removePage(ReportLayout $layout, int $index, ?User $user = null): ReportLayout
    {
        $old = $this->pagePath($layout, $index);

        $pages = (array) $layout->pages;
        array_splice($pages, $index, 1);

        $fields = [];

        foreach ((array) $layout->fields as $field) {
            $page = (int) $field['page'];

            if ($page === $index) {
                continue;
            }

            $field['page'] = $page > $index ? $page - 1 : $page;
            $fields[] = $field;
        }

        $layout->update(['pages' => $pages, 'fields' => $fields] + ($user ? ['updated_by' => $user->id] : []));
        Storage::disk(ReportLayout::DISK)->delete($old);

        return $layout->fresh(['classes']);
    }

    /** Page $index to position $to; the fields go with their pages. */
    public function movePage(ReportLayout $layout, int $index, int $to, ?User $user = null): ReportLayout
    {
        $pages = (array) $layout->pages;
        $this->pagePath($layout, $index);

        if ($to < 0 || $to >= count($pages)) {
            throw DomainRefusal::forField('page', __('There is no page :n to move it to.', ['n' => $to + 1]));
        }

        if ($to === $index) {
            return $layout;
        }

        $order = array_keys($pages);
        array_splice($order, $index, 1);
        array_splice($order, $to, 0, [$index]);
        // old index => new index
        $where = array_flip($order);

        $fields = array_map(function (array $field) use ($where) {
            $field['page'] = $where[(int) $field['page']] ?? (int) $field['page'];

            return $field;
        }, (array) $layout->fields);

        $layout->update([
            'pages' => array_map(fn (int $old) => $pages[$old], $order),
            'fields' => $fields,
        ] + ($user ? ['updated_by' => $user->id] : []));

        return $layout->fresh(['classes']);
    }

    // =============================================================== fields

    /**
     * Every field placed on the layout, as the designer has them - replaces
     * what was there. Refuses on the first field that is wrong, naming it.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    public function saveFields(ReportLayout $layout, array $fields, User $user): ReportLayout
    {
        $layout->update(['fields' => $this->cleanFields($layout, $fields), 'updated_by' => $user->id]);

        return $layout->fresh(['classes']);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    public function cleanFields(ReportLayout $layout, array $fields): array
    {
        if (count($fields) > self::MAX_FIELDS) {
            throw DomainRefusal::forField('fields', __('A layout holds at most :n fields.', ['n' => self::MAX_FIELDS]));
        }

        $catalogue = LayoutFields::all();
        [$pw, $ph] = $layout->paperMm();
        $pages = count((array) $layout->pages);
        $out = [];
        $ids = [];

        foreach (array_values($fields) as $n => $raw) {
            $raw = (array) $raw;
            $key = (string) ($raw['key'] ?? '');
            $def = $catalogue[$key] ?? null;
            $name = $def['label'] ?? __('Field :n', ['n' => $n + 1]);
            $refuse = fn (string $why): never => throw DomainRefusal::forField('fields', $name.': '.$why);

            if ($def === null) {
                $refuse(__('this is not a value a report card can print.'));
            }

            $page = $raw['page'] ?? null;

            if (! is_numeric($page) || (int) $page != $page || (int) $page < 0 || (int) $page >= $pages) {
                $refuse(__('it is on a page the layout does not have.'));
            }

            $box = [];

            foreach (['x', 'y', 'w', 'h'] as $axis) {
                $v = $raw[$axis] ?? null;

                if (! is_numeric($v)) {
                    $refuse(__('its position and size must be numbers of mm.'));
                }

                $box[$axis] = round((float) $v, 2);
            }

            if ($box['x'] < 0 || $box['y'] < 0 || $pw + 0.05 < $box['x'] + $box['w'] || $ph + 0.05 < $box['y'] + $box['h']) {
                $refuse(__('it runs off the paper.'));
            }

            if ($box['w'] < 3 || $box['h'] < 3) {
                $refuse(__('its box must be at least 3 mm wide and 3 mm high.'));
            }

            $size = $raw['size'] ?? null;

            if (! is_numeric($size) || (float) $size < 6 || (float) $size > 36) {
                $refuse(__('its text size is 6 to 36 pt.'));
            }

            $align = $raw['align'] ?? 'left';

            if (! in_array($align, self::ALIGNS, true)) {
                $refuse(__('it is aligned left, center or right.'));
            }

            $bold = $raw['bold'] ?? false;

            if (! in_array($bold, [true, false, 0, 1, '0', '1'], true)) {
                $refuse(__('bold is yes or no.'));
            }

            $exam = $raw['exam'] ?? null;

            if ($def['exam']) {
                if (! is_numeric($exam) || (int) $exam != $exam || (int) $exam < 1 || (int) $exam > 3) {
                    $refuse(__('pick which exam it shows - the first, second or third.'));
                }

                $exam = (int) $exam;
            } elseif ($exam !== null && $exam !== '') {
                $refuse(__('it does not belong to an exam.'));
            } else {
                $exam = null;
            }

            $id = $raw['id'] ?? null;
            $id = is_string($id) && preg_match('/^[A-Za-z0-9-]{1,40}$/', $id) && ! isset($ids[$id]) ? $id : (string) Str::uuid();
            $ids[$id] = true;

            $out[] = [
                'id' => $id,
                'key' => $key,
                'page' => (int) $page,
                'x' => $box['x'],
                'y' => $box['y'],
                'w' => $box['w'],
                'h' => $box['h'],
                'size' => round((float) $size, 1),
                'align' => $align,
                'bold' => (bool) (int) $bold,
                'exam' => $exam,
                'options' => $this->cleanOptions($key, $def, (array) ($raw['options'] ?? []), $refuse),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function cleanOptions(string $key, array $def, array $options, callable $refuse): array
    {
        if ($def['type'] === LayoutFields::LABEL) {
            $text = trim((string) ($options['text'] ?? ''));

            if ($text === '' || mb_strlen($text) > 200) {
                $refuse(__('type its text, up to 200 letters.'));
            }

            return ['text' => $text];
        }

        if ($key === LayoutFields::CUSTOM) {
            return $this->cleanCustomOptions($options, $refuse);
        }

        if ($def['type'] === LayoutFields::TABLE) {
            $columns = $options['columns'] ?? null;

            if (! is_array($columns) || $columns === []) {
                $refuse(__('pick at least one column.'));
            }

            $columns = array_values(array_map('strval', $columns));

            foreach ($columns as $column) {
                if (! in_array($column, $def['columns'] ?? [], true)) {
                    $refuse(__(':column is not a column this table can have.', ['column' => $column]));
                }
            }

            if (count(array_unique($columns)) !== count($columns)) {
                $refuse(__('a column is there twice.'));
            }

            $height = $options['row_height'] ?? 6;

            if (! is_numeric($height) || (float) $height < 4 || (float) $height > 20) {
                $refuse(__('its row height is 4 to 20 mm.'));
            }

            $header = $options['header'] ?? true;

            if (! in_array($header, [true, false, 0, 1, '0', '1'], true)) {
                $refuse(__('the header row is yes or no.'));
            }

            $clean = ['columns' => $columns, 'row_height' => round((float) $height, 2), 'header' => (bool) (int) $header];

            // Optional: each column's share of the width, to line up with the
            // rules printed on the school's card (`parts` is one share, split).
            if (array_key_exists('widths', $options) && $options['widths'] !== null && $options['widths'] !== []) {
                $widths = $options['widths'];

                if (! is_array($widths) || count($widths) !== count($columns)) {
                    $refuse(__('give one width for each column, or none.'));
                }

                $clean['widths'] = [];

                foreach (array_values($widths) as $width) {
                    if (! is_numeric($width) || (float) $width <= 0 || (float) $width > 100) {
                        $refuse(__('a column width is a share from 0.1 to 100.'));
                    }

                    $clean['widths'][] = round((float) $width, 2);
                }
            }

            // Kept only when not the default, so a layout saved before them reads the same.
            if ($key === 'exam.marks') {
                $rows = $this->cleanRowOptions($options, $refuse);
                $clean += array_filter(['parts_as_rows' => $rows['parts_as_rows'] ?: null, 'empty' => $rows['empty'] === '-' ? null : $rows['empty']], fn ($v) => $v !== null);
            }

            if ($key === 'exam.category') {
                $kind = (string) ($options['kind'] ?? '');

                if ($kind === '' || $this->lookups->find('subject_kind', $kind) === null) {
                    $refuse(__('pick the subject category it lists.'));
                }

                $clean['kind'] = $kind;
            }

            return $clean;
        }

        if (in_array($key, self::DATE_KEYS, true)) {
            $format = (string) ($options['format'] ?? 'd-m-Y');

            if (! in_array($format, self::DATE_FORMATS, true)) {
                $refuse(__('a date prints as 30-09-2026, 30/09/2026 or 30th September, 2026.'));
            }

            return ['format' => $format];
        }

        if (in_array($key, LayoutFields::NUMBER_KEYS, true)) {
            $clean = [];
            $decimals = $this->cleanDecimals($options['decimals'] ?? null, $refuse);

            if ($decimals !== null) {
                $clean['decimals'] = $decimals;
            }

            if (in_array($key, LayoutFields::PERCENT_KEYS, true) && $this->yesNo($options['percent_sign'] ?? false, $refuse, __('the % sign is yes or no.'))) {
                $clean['percent_sign'] = true;
            }

            return $clean;
        }

        return [];
    }

    /**
     * "Your own table": its columns one by one, and how its rows print.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function cleanCustomOptions(array $options, callable $refuse): array
    {
        $columns = $options['columns'] ?? null;

        if (! is_array($columns) || $columns === []) {
            $refuse(__('add at least one column.'));
        }

        if (count($columns) > LayoutFields::CUSTOM_MAX_COLUMNS) {
            $refuse(__('it has at most :n columns.', ['n' => LayoutFields::CUSTOM_MAX_COLUMNS]));
        }

        $clean = [];

        foreach (array_values($columns) as $i => $column) {
            $column = (array) $column;
            $n = $i + 1;
            $source = (string) ($column['source'] ?? '');

            if (! in_array($source, LayoutFields::CUSTOM_SOURCES, true)) {
                $refuse(__('column :n: pick what it shows - the subject, an exam, or all exams added.', ['n' => $n]));
            }

            $one = ['source' => $source];

            if ($source !== 'subject') {
                $value = (string) ($column['value'] ?? '');
                $allowed = $source === 'all' ? LayoutFields::CUSTOM_ALL_VALUES : LayoutFields::CUSTOM_SLOT_VALUES;

                if (! in_array($value, $allowed, true)) {
                    $refuse(__('column :n: pick which value of it it shows.', ['n' => $n]));
                }

                $one['value'] = $value;

                $decimals = $this->cleanDecimals($column['decimals'] ?? null, $refuse);

                if ($decimals !== null) {
                    $one['decimals'] = $decimals;
                }
            }

            $header = trim((string) ($column['header'] ?? ''));

            if (mb_strlen($header) > 60) {
                $refuse(__('column :n: its heading is up to 60 letters.', ['n' => $n]));
            }

            if ($header !== '') {
                $one['header'] = $header;
            }

            $width = $column['width'] ?? null;

            if ($width !== null && $width !== '') {
                if (! is_numeric($width) || (float) $width <= 0 || (float) $width > 100) {
                    $refuse(__('a column width is a share from 0.1 to 100.'));
                }

                $one['width'] = round((float) $width, 2);
            }

            $clean[] = $one;
        }

        $height = $options['row_height'] ?? 6;

        if (! is_numeric($height) || (float) $height < 4 || (float) $height > 20) {
            $refuse(__('its row height is 4 to 20 mm.'));
        }

        return [
            'columns' => $clean,
            'row_height' => round((float) $height, 2),
            'header' => $this->yesNo($options['header'] ?? true, $refuse, __('the header row is yes or no.')),
        ] + $this->cleanRowOptions($options, $refuse);
    }

    /**
     * A subject's parts as rows of their own under it, and what an empty cell prints.
     *
     * @param  array<string, mixed>  $options
     * @return array{parts_as_rows: bool, empty: string}
     */
    private function cleanRowOptions(array $options, callable $refuse): array
    {
        $empty = (string) ($options['empty'] ?? '-');

        if (! in_array($empty, LayoutFields::EMPTY_CELLS, true)) {
            $refuse(__('an empty cell prints "-" or nothing.'));
        }

        return [
            'parts_as_rows' => $this->yesNo($options['parts_as_rows'] ?? false, $refuse, __('parts as rows is yes or no.')),
            'empty' => $empty,
        ];
    }

    /** null: as entered; else 0, 1 or 2 places. */
    private function cleanDecimals(mixed $decimals, callable $refuse): ?int
    {
        if ($decimals === null || $decimals === '') {
            return null;
        }

        if (! is_numeric($decimals) || ! in_array((int) $decimals, LayoutFields::DECIMALS, true) || (float) $decimals != (int) $decimals) {
            $refuse(__('decimals are as entered, 0, 1 or 2.'));
        }

        return (int) $decimals;
    }

    private function yesNo(mixed $value, callable $refuse, string $why): bool
    {
        if (! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
            $refuse($why);
        }

        return (bool) (int) $value;
    }

    // ============================================================== samples

    /** Read samples from another file - the tests' own fixture. */
    public function samplesFrom(?string $file): static
    {
        $this->samplesFile = $file;

        return $this;
    }

    /**
     * The built-in layouts a school can start from: key => {name, classes
     * (class codes), class_ids (this school's classes with those codes),
     * paper, orientation, pages (file names), fields}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function samples(): array
    {
        $file = $this->samplesFile ?? database_path('data/report-layouts.php');

        if (! is_file($file)) {
            return [];
        }

        $list = require $file;

        if (! is_array($list)) {
            return [];
        }

        $codes = SchoolClass::query()->pluck('id', 'code');
        $out = [];

        foreach ($list as $key => $sample) {
            if (! is_string($key) || ! is_array($sample)) {
                continue;
            }

            $sample['class_ids'] = collect((array) ($sample['classes'] ?? []))
                ->map(fn ($code) => $codes->get($code))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
            $out[$key] = $sample;
        }

        return $out;
    }

    /**
     * A new layout from a sample: its pages copied to the private disk, its
     * fields as they are. A category table naming a subject category this
     * school does not have is left out (the school places its own).
     *
     * @param  list<int|string>  $classIds
     */
    public function installSample(string $key, array $classIds, User $user): ReportLayout
    {
        $sample = $this->samples()[$key] ?? null;

        if ($sample === null) {
            throw new DomainRefusal(__('There is no sample layout called :key.', ['key' => $key]));
        }

        $dir = dirname($this->samplesFile ?? database_path('data/report-layouts.php')).DIRECTORY_SEPARATOR.'report-layouts';
        $files = [];

        foreach ((array) ($sample['pages'] ?? []) as $name) {
            $path = $dir.DIRECTORY_SEPARATOR.basename((string) $name);

            if (! is_file($path) || ($size = @getimagesize($path)) === false) {
                throw new DomainRefusal(__('The sample :name is missing its page :file.', ['name' => $sample['name'] ?? $key, 'file' => (string) $name]));
            }

            $files[] = [$path, $size];
        }

        $layout = $this->create([
            'name' => $sample['name'] ?? $key,
            'paper' => $sample['paper'] ?? 'A4',
            'orientation' => $sample['orientation'] ?? 'portrait',
            'class_ids' => $classIds,
            'print_background' => (bool) ($sample['print_background'] ?? true),
            // The room the sample keeps blank at the top for the letterhead.
            'letterhead_mm' => (float) ($sample['letterhead_mm'] ?? 0),
            'print_letterhead' => true,
        ], $user);

        $stored = [];

        try {
            $pages = [];

            foreach ($files as [$path, $size]) {
                $to = $this->newPagePath($layout);
                $png = $size[2] === IMAGETYPE_PNG ? file_get_contents($path) : $this->toPng($path);
                Storage::disk(ReportLayout::DISK)->put($to, (string) $png);
                $stored[] = $to;
                $pages[] = ['path' => $to, 'width_px' => (int) $size[0], 'height_px' => (int) $size[1]];
            }

            $layout->update(['pages' => $pages, 'sample_key' => mb_substr($key, 0, 40)]);

            $fields = array_values(array_filter((array) ($sample['fields'] ?? []), fn ($f) => ($f['key'] ?? null) !== 'exam.category'
                || $this->lookups->find('subject_kind', (string) ($f['options']['kind'] ?? '')) !== null));

            $layout->update(['fields' => $this->cleanFields($layout->fresh(), $fields), 'updated_by' => $user->id]);
        } catch (Throwable $e) {
            // Half a sample is worse than none.
            $this->delete($layout->fresh() ?? $layout);
            $this->deleteFiles($layout, $stored);

            throw $e;
        }

        return $layout->fresh(['classes']);
    }

    // ============================================================ internals

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, paper: string, orientation: string, print_background: bool, letterhead_mm: float, print_letterhead: bool, class_ids: list<int>}
     */
    private function details(array $data, ?ReportLayout $layout): array
    {
        $name = trim((string) ($data['name'] ?? $layout?->name ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw DomainRefusal::forField('name', __('Name the layout, up to 80 letters - "Classes I to V".'));
        }

        $paper = (string) ($data['paper'] ?? $layout?->paper ?? 'A4');

        if (! in_array($paper, ReportLayout::PAPERS, true)) {
            throw DomainRefusal::forField('paper', __('The paper is A4, A3 or Letter.'));
        }

        $orientation = (string) ($data['orientation'] ?? $layout?->orientation ?? 'portrait');

        if (! in_array($orientation, ReportLayout::ORIENTATIONS, true)) {
            throw DomainRefusal::forField('orientation', __('The paper is portrait or landscape.'));
        }

        $room = $data['letterhead_mm'] ?? $layout?->letterhead_mm ?? 0;
        $room = is_string($room) ? trim($room) : $room;
        $room = $room === '' || $room === null ? 0 : $room;

        if (! is_numeric($room) || (float) $room < 0 || (float) $room > self::MAX_LETTERHEAD_MM) {
            throw DomainRefusal::forField('letterhead_mm', __('The room for the letterhead is 0 to :max mm (0 = no room).', ['max' => self::MAX_LETTERHEAD_MM]));
        }

        $ids = collect((array) ($data['class_ids'] ?? []))
            ->map(fn ($id) => is_numeric($id) ? (int) $id : 0)
            ->unique()
            ->values();

        if ($ids->contains(fn (int $id) => $id <= 0) || SchoolClass::query()->whereIn('id', $ids)->count() !== $ids->count()) {
            throw DomainRefusal::forField('class_ids', __('One of those classes was not found.'));
        }

        return [
            'name' => $name,
            'paper' => $paper,
            'orientation' => $orientation,
            'print_background' => (bool) ($data['print_background'] ?? $layout?->print_background ?? false),
            'letterhead_mm' => round((float) $room, 1),
            'print_letterhead' => (bool) ($data['print_letterhead'] ?? $layout?->print_letterhead ?? true),
            'class_ids' => $ids->all(),
        ];
    }

    /** @param list<int> $classIds */
    private function assignClasses(ReportLayout $layout, array $classIds): void
    {
        $this->moved = $this->classesElsewhere($classIds, $layout);

        DB::table('report_layout_classes')
            ->where('school_id', $layout->school_id)
            ->whereIn('school_class_id', $classIds)
            ->where('report_layout_id', '!=', $layout->id)
            ->delete();

        $layout->classes()->sync(collect($classIds)->mapWithKeys(fn (int $id) => [$id => ['school_id' => $layout->school_id]])->all());
    }

    /** @return array{path: string, width_px: int, height_px: int} */
    private function storePage(ReportLayout $layout, UploadedFile $file): array
    {
        if (! in_array((string) $file->getMimeType(), ['image/png', 'image/jpeg'], true)) {
            throw DomainRefusal::forField('page', __('Upload the page as a PNG or JPG picture. A PDF is turned into pictures on the screen first.'));
        }

        if ((int) $file->getSize() > self::MAX_UPLOAD_BYTES) {
            throw DomainRefusal::forField('page', __('A page can be at most 10 MB. Scan it at 200 or 300 dpi.'));
        }

        $size = @getimagesize((string) $file->getRealPath());

        if ($size === false) {
            throw DomainRefusal::forField('page', __('That picture could not be read. Try a PNG or JPG.'));
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw DomainRefusal::forField('page', __('That picture is too large. Scan the page at 300 dpi or less.'));
        }

        try {
            $image = app(ImageManager::class)->read((string) $file->getRealPath())->scaleDown(self::MAX_EDGE_PX, self::MAX_EDGE_PX);
            $png = (string) $image->toPng();
            $width = $image->width();
            $height = $image->height();
        } catch (Throwable) {
            throw DomainRefusal::forField('page', __('That picture could not be read. Try a PNG or JPG.'));
        }

        $path = $this->newPagePath($layout);
        Storage::disk(ReportLayout::DISK)->put($path, $png);

        return ['path' => $path, 'width_px' => $width, 'height_px' => $height];
    }

    private function toPng(string $path): string
    {
        return (string) app(ImageManager::class)->read($path)->scaleDown(self::MAX_EDGE_PX, self::MAX_EDGE_PX)->toPng();
    }

    private function newPagePath(ReportLayout $layout): string
    {
        return 'report-layouts/'.$layout->id.'/'.Str::random(24).'.png';
    }

    /** @param list<string> $paths */
    private function deleteFiles(ReportLayout $layout, array $paths): void
    {
        $disk = Storage::disk(ReportLayout::DISK);
        $disk->delete($paths);

        // Its own folder, once nothing is left in it.
        $dir = 'report-layouts/'.$layout->id;

        if ($disk->exists($dir) && $disk->allFiles($dir) === []) {
            $disk->deleteDirectory($dir);
        }
    }

    /** @param array<string, mixed> $field */
    private function labelOf(array $field): string
    {
        return LayoutFields::all()[$field['key'] ?? '']['label'] ?? (string) ($field['key'] ?? '');
    }
}
