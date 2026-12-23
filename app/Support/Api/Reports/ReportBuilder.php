<?php

namespace App\Support\Api\Reports;

use App\Models\Student;
use App\Models\User;
use App\Services\FeeCompanyService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * One report of GET /api/v1/reports/{key} (docs/design/director-app-contract.md §2).
 *
 * A builder reads the query, hands it to the service the web report uses
 * (so the phone and the page always show the same figures), and lays the
 * answer out in the one shape the app's generic report screen reads:
 * filters, summary, columns, rows, totals, empty, plus paging meta.
 *
 * Builders hold no rule of their own about money, attendance or students -
 * only which filter goes to which service argument, and which figure goes
 * in which column.
 */
abstract class ReportBuilder
{
    /** Rows a page, as the contract's example. */
    public const PER_PAGE = 50;

    /** The report's address: fees-collection, accounts-dashboard ... */
    abstract public function key(): string;

    /** The report's name on the list and the screen, already through __(). */
    abstract public function title(): string;

    /** Fees, Accounts, Staff or Students, already through __(). */
    abstract public function group(): string;

    /** The ability its route carries - the same one the web report's page checks. */
    public function ability(): string
    {
        return Reports::ABILITIES[$this->key()];
    }

    /** Beyond the ability: whether this login may open it at all (a parent never opens a staff report). */
    public function opensFor(User $user): bool
    {
        return true;
    }

    /**
     * The report for this query.
     *
     * @return array{data: array<string, mixed>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    abstract public function build(Request $request): array;

    // ------------------------------------------------------------ envelope

    /**
     * The one envelope every report answers in.
     *
     * A row, the totals (`totals_drill`) or a summary card may carry a
     * `drill` (director-app-contract.md §6): tapping it opens one level down,
     * as the web page drills. See drill().
     *
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array<string, mixed>>  $summary
     * @param  list<array{key: string, label: string, kind: string, primary: bool}>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int|float|null>|null  $totals
     * @param  array{current_page: int, last_page: int, per_page: int, total: int}  $meta
     * @param  array{title: string, query: array<string, string|null>, key: ?string}|null  $totalsDrill
     * @return array{data: array<string, mixed>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    protected function respond(string $subtitle, array $filters, array $summary, array $columns, array $rows, ?array $totals, string $empty, array $meta, ?array $totalsDrill = null): array
    {
        return [
            'data' => [
                'key' => $this->key(),
                'title' => $this->title(),
                'subtitle' => $subtitle,
                'filters' => $filters,
                'summary' => $summary,
                'columns' => $columns,
                'rows' => $rows,
                'totals' => $totals,
                'totals_drill' => $totalsDrill,
                'empty' => $empty,
            ],
            'meta' => $meta,
        ];
    }

    /**
     * A page of an already worked-out list, and its meta.
     *
     * @template T
     *
     * @param  list<T>  $all
     * @return array{0: list<T>, 1: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    protected function slice(array $all, int $page): array
    {
        $total = count($all);
        $last = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $last);

        return [array_values(array_slice($all, ($page - 1) * self::PER_PAGE, self::PER_PAGE)), $this->meta($page, $last, $total)];
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int} */
    protected function meta(int $page, int $last, int $total): array
    {
        return ['current_page' => $page, 'last_page' => max(1, $last), 'per_page' => self::PER_PAGE, 'total' => $total];
    }

    /** @return array{current_page: int, last_page: int, per_page: int, total: int} */
    protected function onePage(int $total): array
    {
        return $this->meta(1, 1, $total);
    }

    protected function page(Request $request): int
    {
        $page = $request->query('page');

        return is_numeric($page) ? max(1, (int) $page) : 1;
    }

    // ------------------------------------------------------------- filters

    /**
     * @param  array<int|string, string>|null  $options  value => label, or null for a date or month
     * @return array{name: string, label: string, type: string, value: ?string, required: bool, options: list<array{value: string, label: string}>|null, depends_on: ?string}
     */
    protected function filter(string $name, string $label, string $type, int|string|null $value, bool $required = false, ?array $options = null, ?string $dependsOn = null): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'value' => $value === null || $value === '' ? null : (string) $value,
            'required' => $required,
            'options' => $options === null ? null : $this->options($options),
            'depends_on' => $dependsOn,
        ];
    }

    /**
     * @param  array<int|string, string>  $options
     * @return list<array{value: string, label: string}>
     */
    protected function options(array $options): array
    {
        $list = [];

        foreach ($options as $value => $label) {
            $list[] = ['value' => (string) $value, 'label' => (string) $label];
        }

        return $list;
    }

    /**
     * Class and Section, always two filters; the section only under its
     * class, and one the class does not run is dropped (no auto-pick).
     *
     * @return array{0: ?int, 1: ?int, 2: list<array<string, mixed>>}
     */
    protected function classAndSection(Request $request, ?User $for = null): array
    {
        $options = app(ClassSectionOptions::class);
        $classes = $options->classes($for);

        $class = $this->id($request, 'class_id');
        $class = $class !== null && array_key_exists($class, $classes) ? $class : null;

        $sections = $options->sections($class, $for);
        $section = $class !== null ? $this->id($request, 'section_id') : null;
        $section = $section !== null && array_key_exists($section, $sections) ? $section : null;

        return [$class, $section, [
            $this->filter('class_id', __('Class'), 'select', $class, false, $classes),
            $this->filter('section_id', __('Section'), 'select', $section, false, $sections, 'class_id'),
        ]];
    }

    /**
     * The "School" filter of the fee reports: only with two or more fee
     * companies, as on the web.
     *
     * @return array{0: ?int, 1: list<array<string, mixed>>}
     */
    protected function company(Request $request): array
    {
        $companies = app(FeeCompanyService::class);
        $options = $companies->filterOptions();

        if ($options === []) {
            return [null, []];
        }

        $company = $companies->validFilter($request->query('company_id'));

        return [$company, [$this->filter('company_id', __('School'), 'select', $company, false, $options)]];
    }

    /** A real Y-m-d from the query, else null. */
    protected function date(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** A real Y-m from the query, else null. */
    protected function month(Request $request, string $name): ?string
    {
        $value = $request->query($name);

        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value)) {
            return null;
        }

        return $value;
    }

    /** A positive whole number from the query, else null. */
    protected function id(Request $request, string $name): ?int
    {
        $value = $request->query($name);

        return is_scalar($value) && ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * One of the keys of $options, else the default.
     *
     * @param  array<int|string, string>  $options
     */
    protected function choice(Request $request, string $name, array $options, ?string $default = null): ?string
    {
        $value = $request->query($name);

        return is_scalar($value) && array_key_exists((string) $value, $options) ? (string) $value : $default;
    }

    // --------------------------------------------------------------- cells

    /**
     * @return array{key: string, label: string, kind: string, primary: bool}
     */
    protected function column(string $key, string $label, string $kind = 'text', bool $primary = false): array
    {
        return ['key' => $key, 'label' => $label, 'kind' => $kind, 'primary' => $primary];
    }

    /**
     * A summary card. One that narrows the list (the web page's pickCard)
     * carries a `drill`; one that does not has no `drill` key at all.
     *
     * @param  array{title: string, query: array<string, string|null>, key: ?string}|null  $drill
     * @return array<string, mixed>
     */
    protected function stat(string $label, int|float|null $value, string $kind = 'money', ?array $drill = null): array
    {
        $stat = ['label' => $label, 'value' => $value, 'kind' => $kind];

        if ($drill !== null) {
            $stat['drill'] = $drill;
        }

        return $stat;
    }

    /**
     * One level down (director-app-contract.md §6). `query` is laid over the
     * filters now applied (a null value clears that filter). With a `key` the
     * tap opens that other report instead, and only `query` is sent - so a
     * drill to another key names every filter it needs (from, to, student_id).
     *
     * @param  array<string, int|string|null>  $query
     * @return array{title: string, query: array<string, string|null>, key: ?string}
     */
    protected function drill(string $title, array $query, ?string $key = null): array
    {
        return [
            'title' => $title,
            'query' => array_map(fn ($value) => $value === null ? null : (string) $value, $query),
            'key' => $key,
        ];
    }

    /**
     * The `student_id` filter a drill sets: the student, and a select with
     * the one option (their name) so the person sees it and can clear it.
     * Left out of the filters while no student is picked.
     *
     * @return array{0: ?Student, 1: list<array<string, mixed>>}
     */
    protected function studentFilter(Request $request): array
    {
        $id = $this->id($request, 'student_id');
        $student = $id !== null ? Student::withTrashed()->find($id) : null;

        if (! $student instanceof Student) {
            return [null, []];
        }

        return [$student, [$this->filter('student_id', __('Student'), 'select', (int) $student->id, false, [(int) $student->id => $student->fullName()])]];
    }

    /**
     * The session so far: its first day to today (the session's last day for
     * an old session) - the dates a drill to a student's whole collection sends.
     *
     * @return array{0: string, 1: string}
     */
    protected function sessionRange(): array
    {
        $to = SessionDay::date();
        $from = app(SchoolContext::class)->session()?->starts_on?->toDateString() ?? $to;

        return $from <= $to ? [$from, $to] : [$to, $to];
    }

    /**
     * A drill from a student's line to their own collection (key
     * fees-collection) over the given dates.
     *
     * @return array{title: string, query: array<string, string|null>, key: ?string}
     */
    protected function collectionDrill(int $studentId, string $name, string $from, string $to): ?array
    {
        // Only offered to a login that may open Fee collection (fees.dues):
        // a dues-only login would tap into a 403.
        $collection = Reports::get('fees-collection');
        if ($collection === null || ! request()->user()?->tokenCan($collection->ability())) {
            return null;
        }

        return $this->drill($name, ['from' => $from, 'to' => $to, 'student_id' => $studentId], 'fees-collection');
    }

    /** A student's name with the RTE flag, for the primary column. */
    protected function student(string $name, bool $rte): array
    {
        return ['text' => $name, 'rte' => $rte];
    }

    /** @return array{text: string, tone: string} */
    protected function status(string $text, string $tone): array
    {
        return ['text' => $text, 'tone' => $tone];
    }

    protected function money(int|float|string|null $amount): float
    {
        return round((float) $amount, 2);
    }

    /**
     * Whether each student carries the RTE badge (Student::isRte), read once
     * for the page.
     *
     * @param  iterable<int|string|null>  $ids
     * @return array<int, bool>
     */
    protected function rte(iterable $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : iterator_to_array($ids)))));

        if ($ids === []) {
            return [];
        }

        return Student::withTrashed()->whereIn('id', $ids)
            ->get(['id', 'is_rte', 'concession_type_id'])
            ->mapWithKeys(fn (Student $student) => [(int) $student->id => $student->isRte()])
            ->all();
    }

    /** "1 Dec 2026". */
    protected function day(string $date): string
    {
        return Carbon::parse($date)->format('j M Y');
    }

    /** "1 Dec 2026 to 11 Dec 2026". */
    protected function range(string $from, string $to): string
    {
        return $from === $to ? $this->day($from) : $this->day($from).' '.__('to').' '.$this->day($to);
    }
}
