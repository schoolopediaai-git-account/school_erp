<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeChart;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlanInstalment;
use App\Models\SchoolClass;
use App\Support\Fees\Money;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Class-wise fees from one Excel sheet (fees-class-wise-instalments-plan.md
 * §4 Hissa C, M08-47..M08-50).
 *
 * The sheet has a row per class and a column per instalment of every fee head
 * ("Tuition Fee - April-June"), or one column for a head charged once. It is
 * downloaded from the ERP (template()), filled in, and read back strictly
 * (check()): every class, head and instalment must match what the ERP already
 * has - only letter case and extra spaces are forgiven - and nothing is ever
 * created to make a name fit. One mistake anywhere and nothing is imported;
 * every mistake is listed with its row and column.
 *
 * Saved (apply()), each class's amounts go into the fee group linked to the
 * class (FeeGroupClass), through FeeGroupService alone: a class with no group
 * gets "<Class> Fee"; an amount of 0 takes the head out of the group when
 * nobody was billed on it through the group. A group stores a head's yearly
 * amount, split evenly over the head's instalments when billed
 * (FeeStructureService::scheduleFor) - so the sheet's instalments of one head
 * must be that even split.
 *
 * ADR-011 holds: a student already billed keeps that bill; new amounts apply
 * to students given the group from now on.
 *
 * Fee charts (FeeChartService, owner 2026-10-31): every method that reads
 * or writes the chart takes the fee chart being worked on. Given one, the
 * columns are that chart's heads (FeeChartService::headIdsFor) and the rows
 * its classes; a class or head of another chart is never touched. Left out,
 * the whole school is used, as before charts existed.
 *
 * A class on several charts (2026-11-01) has its own groups on each: given a
 * chart, its amounts are read from and written to that chart's groups for
 * the class (linkedGroups()); without one, its main chart's groups only.
 */
class FeeSheetService
{
    /** The heading of the first column. */
    public const CLASS_HEADING = 'Class';

    public function __construct(
        private readonly FeeGroupService $groups,
        private readonly HeadAssignmentService $heads,
        private readonly FeeAssignmentService $assignments,
        private readonly ActivityLogger $activity,
        private readonly FeeChartService $charts,
    ) {}

    // ============================================================= template

    /**
     * The sheet's fee columns for a session, in the heads' order: every
     * active head the school prices (no system head, no head for chosen
     * students only) whose plan has its due dates in the session. One column per instalment, named
     * "<Head> - <Instalment>"; one column named "<Head>" for a head charged
     * once or on a one-instalment plan.
     *
     * `instalment` is the instalment's own name ("April-June"); null for a
     * head with one column.
     *
     * Given a fee chart, only the heads drawn on it (FeeChartService::headIdsFor).
     *
     * @return list<array{head: FeeHead, seq: ?int, parts: int, label: string, instalment: ?string}>
     */
    public function columns(AcademicSession $session, ?FeeChart $chart = null): array
    {
        $dated = $this->heads->datedPlanIds($session);

        $heads = FeeHead::query()
            ->chargeable()
            ->when($chart !== null, fn ($q) => $q->whereIn('id', $this->charts->headIdsFor($chart) ?: [0]))
            ->where('is_active', true)
            // Chosen students only is picked by hand, never priced by class.
            ->where('applies_to', '!=', FeeHead::FOR_CHOSEN)
            ->whereIn('fee_plan_id', $dated === [] ? [0] : $dated)
            ->with('plan')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $instalments = FeePlanInstalment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('fee_plan_id', $heads->pluck('fee_plan_id')->unique()->values())
            ->orderBy('seq')
            ->get()
            ->groupBy('fee_plan_id');

        $columns = [];

        foreach ($heads as $head) {
            $plan = $this->heads->planOf($head);

            if ($plan === null) {
                continue;
            }

            $parts = $this->partsOf($head);

            if ($parts === 1) {
                $columns[] = ['head' => $head, 'seq' => null, 'parts' => 1, 'label' => (string) $head->name, 'instalment' => null];

                continue;
            }

            foreach ($instalments->get($plan->id, collect())->take($parts) as $instalment) {
                $columns[] = [
                    'head' => $head,
                    'seq' => (int) $instalment->seq,
                    'parts' => $parts,
                    'label' => sprintf('%s - %s', $head->name, $instalment->name),
                    'instalment' => (string) $instalment->name,
                ];
            }
        }

        return $columns;
    }

    /**
     * The sheet to fill in: "Class" and the fee columns, then a row per
     * active class in the school's order, each with today's amounts from the
     * group linked to it (0 where it has none).
     *
     * Given a fee chart: its columns and its classes only, and the chart's
     * name in the file name.
     */
    public function template(AcademicSession $session, ?FeeChart $chart = null): StreamedResponse
    {
        $columns = $this->columns($session, $chart);
        $classes = SchoolClass::query()
            ->where('is_active', true)
            ->when($chart !== null, fn ($q) => $q->whereIn('id', $this->charts->classIds($chart) ?: [0]))
            ->ordered()
            ->get();
        $amounts = $this->todayAmounts($classes, $columns, $chart);

        $rows = (function () use ($classes, $amounts) {
            foreach ($classes as $class) {
                yield [(string) $class->name, ...array_map(fn (float $share) => $this->cellNumber($share), $amounts[(int) $class->id])];
            }
        })();

        $headings = [self::CLASS_HEADING, ...array_column($columns, 'label')];

        return Sheet::download(
            $chart === null
                ? sprintf('class-fees-%s.xlsx', preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $session->name))
                : sprintf('class-fees-%s-%s.xlsx', $this->fileWord((string) $chart->name), $this->fileWord((string) $session->name)),
            'Class fees',
            $headings,
            $rows,
        );
    }

    // ================================================================ check

    /**
     * Read a filled sheet and say what saving it would do - or everything
     * wrong with it. Nothing is written.
     *
     * `errors` is empty or the full list (row and column as on the sheet,
     * what is wrong, what to do); `preview` is null whenever there is an
     * error.
     *
     * $onProgress($done, $total, $phase) as it goes: "read" (rows read, the
     * total not known yet), "classes" (per row checked) and "plan" (working
     * out the fee groups, no count).
     *
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>, preview: ?array<string, mixed>}
     */
    public function check(UploadedFile|string $file, AcademicSession $session, ?FeeChart $chart = null, ?callable $onProgress = null): array
    {
        $path = $this->readablePath($file);

        try {
            $cells = [];
            foreach (Sheet::rows($path) as $number => $row) {
                $cells[$number] = $row;
                $onProgress !== null && $onProgress($number + 1, null, 'read');
            }
        } catch (Throwable) {
            return $this->failed(null, null, __('This file could not be read.'), __('Save it as an Excel workbook (.xlsx) and upload it again.'));
        }

        $read = $this->readSheet($cells, $session, $chart, $onProgress);

        if ($read['errors'] !== []) {
            return ['errors' => $read['errors'], 'preview' => null];
        }

        $onProgress !== null && $onProgress(0, 0, 'plan');
        $planned = $this->plan($read['amounts'], $read['rows'], $read['head_ids'], $session, $chart);

        return ['errors' => $planned['errors'], 'preview' => $planned['errors'] === [] ? $planned['preview'] : null];
    }

    /**
     * A checked sheet with mistakes as the "not imported" workbook
     * (NotImported). The sheet is all or nothing, so every class row is in
     * it, as typed, under the sheet's own headings: a row with a mistake says
     * what in "Why not imported"; a good row says it was held back by the
     * others. A mistake of the whole sheet (a heading) is on every row. Fix
     * the file and upload it again - the reason column is not read.
     *
     * @param  list<array{row: ?int, column: ?string, message: string, fix: string}>  $errors  from check()
     * @return array{id: string, rows: int}|null the kept file's id and its rows; null when the file cannot be read again or has no rows
     */
    public function notImported(UploadedFile|string $file, array $errors): ?array
    {
        $headings = [];
        $rows = [];

        try {
            foreach (Sheet::rows($this->readablePath($file)) as $number => $cells) {
                if ($number === 0) {
                    $headings = array_map(fn ($cell) => (string) Sheet::text($cell), $cells);
                } elseif (! Sheet::isBlankRow($cells)) {
                    $rows[$number + 1] = $cells;
                }
            }
        } catch (Throwable) {
            return null;
        }

        if ($rows === []) {
            return null;
        }

        $say = fn (array $e) => trim(($e['column'] !== null ? __('Column :column', ['column' => $e['column']]).': ' : '').$e['message'].' '.$e['fix']);
        $whole = [];
        $byRow = [];

        foreach ($errors as $error) {
            if ($error['row'] === null || $error['row'] === 1) {
                $whole[] = $say($error);
            } else {
                $byRow[(int) $error['row']][] = $say($error);
            }
        }

        $out = [];

        foreach ($rows as $line => $cells) {
            $reasons = [...($byRow[$line] ?? []), ...$whole];
            $out[] = [$cells, NotImported::reason($line, $reasons !== [] ? $reasons : [__('This row has no mistake. It was not saved because other rows have mistakes - nothing is saved until the whole sheet is right.')])];
        }

        return ['id' => NotImported::keep('Class fees', $headings, $out), 'rows' => count($out)];
    }

    // ===================================================== class fee chart

    /**
     * A column's key on the class fee chart: "h12" for a head with one
     * column, "h12-3" for its third instalment.
     *
     * @param  array{head: FeeHead, seq: ?int}  $column
     */
    public static function columnKey(array $column): string
    {
        return $column['seq'] === null
            ? sprintf('h%d', $column['head']->id)
            : sprintf('h%d-%d', $column['head']->id, $column['seq']);
    }

    /**
     * The class fee chart as the screen draws it: the sheet's columns, and a
     * row per class on the chart (FeeChartClassService - an active group is
     * linked to it) with today's amount in every column - the same figures
     * the template is filled with. Rows come back even with no columns yet.
     *
     * @return array{
     *     columns: list<array{key: string, head_id: int, head: string, instalment: ?string, seq: ?int, parts: int, applies_to: string}>,
     *     rows: list<array{class_id: int, class: string, values: array<string, float>}>
     * }
     */
    public function chart(AcademicSession $session, ?FeeChart $chart = null): array
    {
        $columns = $this->columns($session, $chart);
        // Only the classes put on the chart: those an active group is linked to
        // (and, given a fee chart, on that chart).
        $classes = app(FeeChartClassService::class)->classes($chart);

        $rows = [];
        foreach ($this->todayAmounts($classes, $columns, $chart) as $classId => $values) {
            $rows[] = [
                'class_id' => $classId,
                'class' => (string) $classes->firstWhere('id', $classId)?->name,
                'values' => array_combine(array_map(fn (array $c) => self::columnKey($c), $columns), $values),
            ];
        }

        return [
            'columns' => array_map(fn (array $c) => [
                'key' => self::columnKey($c),
                'head_id' => (int) $c['head']->id,
                'head' => (string) $c['head']->name,
                'instalment' => $c['instalment'],
                'seq' => $c['seq'],
                'parts' => $c['parts'],
                'applies_to' => (string) ($c['head']->applies_to ?? FeeHead::FOR_EVERYONE),
                'who_pays' => $c['head']->forWhomLabel(),
            ], $columns),
            'rows' => $rows,
        ];
    }

    /**
     * The class fee chart's amounts, checked by the same rules as the sheet
     * (check()) and answered in the same shape. Nothing is written.
     *
     * Only the classes given are saved; every other class is left as it is.
     * A class left out that shares a fee group with one given comes in at
     * today's amounts, so the rule that classes sharing a group carry one
     * amount still holds. Every error names its cell: `class_id`, and `key`
     * (one column, columnKey()) or `head_id` (every column of the head).
     *
     * @param  array<int|string, array<string, mixed>>  $rows  class id => column key => amount as typed
     * @return array{errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>, preview: ?array<string, mixed>}
     */
    public function checkGrid(array $rows, AcademicSession $session, ?FeeChart $chart = null): array
    {
        $columns = $this->columns($session, $chart);

        if ($columns === []) {
            return $this->failed(null, null, __('No fee head is ready for the chart yet.'), __('Add a fee head with + Fee head, or give one its due dates with + Instalment.'));
        }

        $byHead = [];
        $keys = [];
        $names = [];
        foreach ($columns as $index => $column) {
            $byHead[(int) $column['head']->id][] = $index;
            $keys[self::columnKey($column)] = $index;
            $names[$index] = $column['label'];
        }

        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get()->values();
        $lineOf = [];
        foreach ($classes as $position => $class) {
            $lineOf[(int) $class->id] = $position + 1;
        }

        $errors = [];
        $amounts = [];
        $lines = [];
        $onChart = $chart === null ? null : $this->charts->classIds($chart);

        foreach ($rows as $classId => $cells) {
            $classId = (int) $classId;
            $class = $classes->firstWhere('id', $classId);

            if ($class === null) {
                $errors[] = $this->error(null, null, __('A class on the chart is no longer in use.'), __('Reload the page, then type the amounts again.'), $classId);

                continue;
            }

            if ($onChart !== null && ! in_array($classId, $onChart, true)) {
                $errors[] = $this->error($lineOf[$classId], null, __(':class was moved to the ":chart" fee chart while you were typing.', ['class' => $class->name, 'chart' => $this->charts->chartOf($classId)->name]), __('Reload the page, then type its amounts on that chart.'), $classId);

                continue;
            }

            $unknown = array_diff(array_keys((array) $cells), array_keys($keys));

            if ($unknown !== []) {
                $errors[] = $this->error($lineOf[$classId], null, __('The fee heads changed while you were typing.'), __('Reload the page, then type the amounts again.'), $classId);

                continue;
            }

            $values = [];
            foreach ($keys as $key => $index) {
                $values[$index] = $cells[$key] ?? null;
            }

            // A head none of whose cells came keeps today's amounts - a cell
            // that is not sent is never read as 0.
            $today = null;
            foreach ($byHead as $indexes) {
                $sent = array_filter($indexes, fn (int $i) => array_key_exists(self::columnKey($columns[$i]), (array) $cells));

                if ($sent === []) {
                    $today ??= $this->todayAmounts(collect([$class]), $columns, $chart)[$classId];

                    foreach ($indexes as $i) {
                        $values[$i] = $today[$i];
                    }
                }
            }

            $read = $this->readRow($class, $lineOf[$classId], $values, $names, $columns, $byHead);
            array_push($errors, ...$read['errors']);

            if ($read['ok']) {
                $amounts[$classId] = $read['amounts'];
                $lines[$classId] = $lineOf[$classId];
            }
        }

        if ($errors !== []) {
            return ['errors' => $errors, 'preview' => null];
        }

        // The other classes of a shared group, at today's amounts.
        $given = array_keys($amounts);
        $groupIds = $this->linkedGroups($given, $chart)->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $partners = FeeGroupClass::query()
            ->whereIn('fee_group_id', $groupIds ?: [0])
            ->pluck('school_class_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn (int $id) => in_array($id, $given, true) || ! isset($lineOf[$id]))
            ->values()
            ->all();

        if ($partners !== []) {
            $today = $this->todayAmounts($classes->whereIn('id', $partners)->values(), $columns, $chart);

            foreach ($today as $classId => $values) {
                foreach ($byHead as $headId => $indexes) {
                    $amounts[$classId][$headId] = Money::paise(array_sum(array_map(fn (int $i) => (float) $values[$i], $indexes)));
                }
                $lines[$classId] = $lineOf[$classId];
            }
        }

        $planned = $this->plan($amounts, $lines, array_keys($byHead), $session, $chart);

        return ['errors' => $planned['errors'], 'preview' => $planned['errors'] === [] ? $planned['preview'] : null];
    }

    /**
     * Today's amount in every column for each class, from the groups linked
     * to it: a head's yearly amount split evenly, 0 where it has none.
     *
     * Given a fee chart, a class on it reads the groups of that chart for
     * the class (linkedGroups()).
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @param  list<array{head: FeeHead, seq: ?int, parts: int, label: string, instalment: ?string}>  $columns
     * @return array<int, list<float>> class id => column index => amount
     */
    private function todayAmounts(Collection $classes, array $columns, ?FeeChart $chart = null): array
    {
        $linked = $this->linkedGroups($classes->pluck('id')->map(fn ($id) => (int) $id)->all(), $chart);
        $amounts = [];

        foreach ($classes as $class) {
            $groups = $linked->get((int) $class->id, collect());
            $row = [];

            foreach ($columns as $column) {
                $annual = $this->amountIn($groups, (int) $column['head']->id) ?? 0.0;
                $row[] = (float) ($column['seq'] === null ? $annual : Money::split($annual, $column['parts'])[$column['seq']]);
            }

            $amounts[(int) $class->id] = $row;
        }

        return $amounts;
    }

    // ================================================================ apply

    /**
     * Save a checked sheet: create or update each class's fee group. The
     * plan is worked out again from the amounts inside the transaction, so
     * a change made on Fee setup since the check is caught, not overwritten.
     *
     * Given the fee chart it was checked on, refused when one of its heads
     * has left that chart since.
     *
     * $onProgress($done, $total, 'save') per change written.
     *
     * @param  array<string, mixed>  $preview  as check() returned it
     * @param  (callable(int, ?int=, ?string=): void)|null  $onProgress
     * @return array{created: int, updated: int, changed: int, spread: array{changed: int, kept: int, refused: list<array{student: string, reason: string}>}}
     */
    public function apply(array $preview, AcademicSession $session, ?FeeChart $chart = null, ?callable $onProgress = null): array
    {
        $this->assignments->refuseIfClosed($session);

        /** @var array<int|string, array<int|string, float|int|string>> $amounts */
        $amounts = (array) ($preview['amounts'] ?? []);
        /** @var array<int|string, int|string> $rows */
        $rows = (array) ($preview['rows'] ?? []);
        /** @var list<int|string> $headIds */
        $headIds = (array) ($preview['head_ids'] ?? []);

        if ($amounts === []) {
            throw new DomainRefusal(__('There is nothing to save. Upload the sheet again.'));
        }

        return DB::transaction(function () use ($amounts, $rows, $headIds, $session, $chart, $onProgress) {
            // Two desks importing at once take turns.
            FeeGroup::query()->lockForUpdate()->get(['id']);

            if ($chart !== null && array_diff(array_map('intval', $headIds), $this->charts->headIdsFor($chart)) !== []) {
                throw new DomainRefusal(__('The fee heads on ":chart" changed while you were typing. Reload the page and check again.', ['chart' => $chart->name]));
            }

            $planned = $this->plan(
                $this->normaliseAmounts($amounts),
                array_map('intval', $rows),
                array_values(array_map('intval', $headIds)),
                $session,
                $chart,
            );

            if ($planned['errors'] !== []) {
                $first = $planned['errors'][0];

                throw new DomainRefusal(__(':message Upload the sheet again to see what changed.', ['message' => $first['message']]));
            }

            $created = 0;
            $updated = [];
            $changed = 0;
            $spread = ['changed' => 0, 'kept' => 0, 'refused' => []];
            $follow = function (?array $done) use (&$spread): void {
                if ($done === null) {
                    return;
                }

                $spread['changed'] += $done['changed'];
                $spread['kept'] += $done['kept'];
                array_push($spread['refused'], ...$done['refused']);
            };

            $total = count($planned['ops']);
            $onProgress !== null && $onProgress(0, $total, 'save');

            foreach (array_values($planned['ops']) as $i => $op) {
                $onProgress !== null && $i > 0 && $onProgress($i, $total, 'save');

                switch ($op['type']) {
                    case 'create':
                        $group = $this->groups->saveGroup(['name' => $op['name']]);

                        // A class on this chart as an extra one: the group is this chart's.
                        if (($op['chart_id'] ?? null) !== null) {
                            $group->forceFill(['fee_chart_id' => (int) $op['chart_id']])->save();
                        }

                        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $op['class_id']]);

                        foreach ($op['heads'] as $headId => $amount) {
                            $follow($this->groups->setGroupHead($group, (int) $headId, $amount));
                            $changed++;
                        }

                        $created++;
                        break;

                    case 'set':
                        $follow($this->groups->setGroupHead($this->groupModel($op['group_id']), $op['head_id'], $op['amount']));
                        $updated[$op['group_id']] = true;
                        $changed++;
                        break;

                    case 'remove':
                        $follow($this->groups->removeGroupHead($this->groupModel($op['group_id']), $op['head_id']));
                        $updated[$op['group_id']] = true;
                        $changed++;
                        break;
                }
            }

            $onProgress !== null && $onProgress($total, $total, 'save');
            $result = ['created' => $created, 'updated' => count($updated), 'changed' => $changed, 'spread' => $spread];

            if ($changed > 0) {
                $this->activity->log(
                    'fee.sheet_imported',
                    sprintf(
                        'Imported class-wise fees for %s: %d fee group(s) created, %d updated, %d amount(s) changed',
                        $session->name, $result['created'], $result['updated'], $changed,
                    ),
                );
            }

            return $result;
        });
    }

    // ============================================================= internal

    /**
     * The sheet's cells checked against the ERP's names, read into
     * class => head => yearly amount.
     *
     * @param  array<int, list<mixed>>  $cells  row 0 the headings
     * @return array{
     *     errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>,
     *     amounts: array<int, array<int, float>>, rows: array<int, int>, head_ids: list<int>
     * }
     */
    private function readSheet(array $cells, AcademicSession $session, ?FeeChart $chart = null, ?callable $onProgress = null): array
    {
        $errors = [];
        $empty = ['errors' => [], 'amounts' => [], 'rows' => [], 'head_ids' => []];

        $headings = $cells[0] ?? [];

        if (Sheet::isBlankRow($headings)) {
            return [...$empty, 'errors' => [$this->error(1, null, __('The first row of the sheet is empty. It should have the column names.'), __('Download the template and fill it in.'))]];
        }

        if ($this->key((string) Sheet::text($headings[0] ?? null)) !== $this->key(self::CLASS_HEADING)) {
            $errors[] = $this->error(1, $this->letter(0), __('The first column must be called ":heading".', ['heading' => self::CLASS_HEADING]), __('Download the template and fill it in. Keep its first column as it is.'));
        }

        $columns = $this->columns($session, $chart);
        $known = [];
        foreach ($columns as $index => $column) {
            $known[$this->key($column['label'])] = $index;
        }

        // position => index into $columns
        $map = [];
        $seen = [];

        foreach ($headings as $position => $cell) {
            if ($position === 0) {
                continue;
            }

            $heading = Sheet::text($cell);

            // The "Why not imported" column of a file this page gave back.
            if (NotImported::isReasonHeading($heading)) {
                continue;
            }

            if ($heading === null) {
                if ($this->columnHasData($cells, $position)) {
                    $errors[] = $this->error(1, $this->letter($position), __('This column has amounts but no name.'), __('Give it the name from the template, or delete the column.'));
                }

                continue;
            }

            $key = $this->key($heading);

            if (isset($seen[$key])) {
                $errors[] = $this->error(1, $this->letter($position), __('The column ":heading" is there twice (also column :column).', ['heading' => $heading, 'column' => $seen[$key]]), __('Keep one of them and delete the other.'));

                continue;
            }

            $seen[$key] = $this->letter($position);

            if (isset($known[$key])) {
                $map[$position] = $known[$key];

                continue;
            }

            [$message, $fix] = $this->unknownColumn($heading, $columns, $session, $chart);
            $errors[] = $this->error(1, $this->letter($position), $message, $fix);
        }

        // A head with some of its instalments but not all.
        $byHead = [];
        foreach ($columns as $index => $column) {
            $byHead[(int) $column['head']->id][] = $index;
        }

        $present = array_flip($map);
        $headIds = [];

        foreach ($byHead as $headId => $indexes) {
            $have = array_filter($indexes, fn (int $i) => isset($present[$i]));

            if ($have === []) {
                continue;
            }

            $headIds[] = $headId;

            foreach ($indexes as $i) {
                if (! isset($present[$i])) {
                    $errors[] = $this->error(1, null, __('The column ":column" is missing.', ['column' => $columns[$i]['label']]), __('Every instalment of :head needs its own column. Download the template and copy the amounts into it.', ['head' => $columns[$i]['head']->name]));
                }
            }
        }

        if ($headIds === [] && $errors === []) {
            $errors[] = $this->error(1, null, __('The sheet has no fee columns.'), __('Download the template. It has a column for every fee head and instalment.'));
        }

        // The classes.
        $classes = SchoolClass::query()->where('is_active', true)->ordered()->get();
        $classByKey = [];
        foreach ($classes as $class) {
            $classByKey[$this->key((string) $class->name)][] = $class;
        }

        $amounts = [];
        $rows = [];
        $classRow = [];
        $onChart = $chart === null ? null : $this->charts->classIds($chart);

        $total = max(0, count($cells) - 1);
        $onProgress !== null && $onProgress(0, $total, 'classes');

        foreach ($cells as $number => $row) {
            $onProgress !== null && $number > 0 && $onProgress($number, $total, 'classes');

            if ($number === 0 || Sheet::isBlankRow($row)) {
                continue;
            }

            $line = $number + 1;
            $name = Sheet::text($row[0] ?? null);

            if ($name === null) {
                $errors[] = $this->error($line, $this->letter(0), __('This row has amounts but no class.'), __('Write the class name, or delete the row.'));

                continue;
            }

            $matches = $classByKey[$this->key($name)] ?? [];

            if ($matches === []) {
                $errors[] = $this->error($line, $this->letter(0), $this->unknownClassMessage($name), $this->classFix($classes));

                continue;
            }

            if (count($matches) > 1) {
                $errors[] = $this->error($line, $this->letter(0), __('Two classes in the ERP are called ":name".', ['name' => $name]), __('Give each class its own name on Classes, then download the template again.'));

                continue;
            }

            $class = $matches[0];
            $classId = (int) $class->id;

            if ($chart !== null && $onChart !== null && ! in_array($classId, $onChart, true)) {
                $other = (string) $this->charts->chartOf($classId)->name;
                $errors[] = $this->error($line, $this->letter(0), __(':class is on the ":other" fee chart, not on ":chart".', ['class' => $class->name, 'other' => $other, 'chart' => $chart->name]), __('Delete this row, and upload its amounts with the sheet of the ":other" chart.', ['other' => $other]), $classId);

                continue;
            }

            if (isset($classRow[$classId])) {
                $errors[] = $this->error($line, $this->letter(0), __(':class is in the sheet twice (also row :row).', ['class' => $class->name, 'row' => $classRow[$classId]]), __('Keep one row for each class and delete the other.'));

                continue;
            }

            $classRow[$classId] = $line;

            $values = [];
            $names = [];
            foreach ($map as $position => $index) {
                $values[$index] = $row[$position] ?? null;
                $names[$index] = $this->letter($position);
            }

            $read = $this->readRow($class, $line, $values, $names, $columns, $byHead);
            array_push($errors, ...$read['errors']);

            if ($read['ok']) {
                $amounts[$classId] = $read['amounts'];
                $rows[$classId] = $line;
            }
        }

        if ($classRow === [] && $errors === []) {
            $errors[] = $this->error(null, null, __('The sheet has no classes in it.'), __('Download the template. It has a row for every class.'));
        }

        return ['errors' => $errors, 'amounts' => $amounts, 'rows' => $rows, 'head_ids' => $headIds];
    }

    /**
     * One class's cells read into head => yearly amount: each cell an amount
     * of rupees (blank is 0), each head's instalments the even split of its
     * year, no head above the most any school charges.
     *
     * @param  array<int, mixed>  $values  column index => the cell as typed
     * @param  array<int, string>  $names  column index => where the cell is, as the person sees it
     * @param  list<array{head: FeeHead, seq: ?int, parts: int, label: string, instalment: ?string}>  $columns
     * @param  array<int, list<int>>  $byHead  head id => its column indexes
     * @return array{errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>, amounts: array<int, float>, ok: bool}
     */
    private function readRow(SchoolClass $class, ?int $line, array $values, array $names, array $columns, array $byHead): array
    {
        $errors = [];
        $amounts = [];
        $classId = (int) $class->id;

        // Each cell read; then each head's instalments added up.
        $parts = [];
        $rowOk = true;

        foreach ($values as $index => $cell) {
            $column = $columns[$index];
            $value = $this->amount($cell);

            if (is_string($value)) {
                $errors[] = $this->error($line, $names[$index] ?? null, __(':column for :class: :problem', ['column' => $column['label'], 'class' => $class->name, 'problem' => $value]), __('Type the amount in rupees, like 4500. Type 0 if this class does not pay it.'), $classId, (int) $column['head']->id, self::columnKey($column));
                $rowOk = false;

                continue;
            }

            $parts[(int) $column['head']->id][$column['seq'] ?? 1] = $value;
        }

        if (! $rowOk) {
            return ['errors' => $errors, 'amounts' => [], 'ok' => false];
        }

        foreach ($parts as $headId => $shares) {
            ksort($shares);
            $head = $columns[$byHead[$headId][0]]['head'];
            $annual = Money::paise(array_sum($shares));

            if (count($shares) > 1) {
                $even = Money::split($annual, count($shares));

                $uneven = false;
                foreach (array_values($shares) as $i => $share) {
                    $uneven = $uneven || ! Money::same($even[$i + 1], $share);
                }

                if ($uneven) {
                    $errors[] = $this->error(
                        $line,
                        (string) $head->name,
                        __(':head for :class: every instalment must be the same amount (the ERP splits the year evenly).', ['head' => $head->name, 'class' => $class->name]),
                        $this->evenFix($annual, $even),
                        $classId,
                        $headId,
                    );
                    $rowOk = false;

                    continue;
                }
            }

            if ($annual > Money::MAX_FEE) {
                $errors[] = $this->error($line, (string) $head->name, __(':head for :class comes to :amount a year, more than any school fee.', ['head' => $head->name, 'class' => $class->name, 'amount' => Money::rupees($annual)]), __('Check the amounts.'), $classId, $headId);
                $rowOk = false;

                continue;
            }

            $amounts[$headId] = $annual;
        }

        return ['errors' => $errors, 'amounts' => $amounts, 'ok' => $rowOk];
    }

    /**
     * What saving these amounts does to each class's fee group, or why it
     * cannot.
     *
     * Given a fee chart, each class on it is worked on through the groups of
     * that chart for the class; a class on it as an extra chart with no group
     * there yet gets "<Class> Fee - <Chart>", belonging to the chart.
     *
     * @param  array<int, array<int, float>>  $amounts  class => head => yearly amount
     * @param  array<int, int>  $rows  class => its row on the sheet
     * @param  list<int>  $headIds  the heads with columns on the sheet
     * @return array{
     *     errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>,
     *     preview: array<string, mixed>,
     *     ops: list<array<string, mixed>>
     * }
     */
    private function plan(array $amounts, array $rows, array $headIds, AcademicSession $session, ?FeeChart $chart = null): array
    {
        $errors = [];
        $ops = [];

        $heads = FeeHead::query()->whereIn('id', $headIds === [] ? [0] : $headIds)->get()->keyBy('id');
        $headIds = array_values(array_filter($headIds, fn (int $id) => $heads->has($id)));
        $classes = SchoolClass::query()->whereIn('id', array_keys($amounts) ?: [0])->ordered()->get();
        $linked = $this->linkedGroups($classes->pluck('id')->map(fn ($id) => (int) $id)->all(), $chart);
        $mains = $this->charts->mainChartIds($classes->pluck('id')->map(fn ($id) => (int) $id)->all());

        // Every class of a linked group, with that class's other groups -
        // a head added to a shared group must not reach a class twice.
        $groupIds = $linked->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $classesOfGroup = FeeGroupClass::query()
            ->whereIn('fee_group_id', $groupIds ?: [0])
            ->get(['fee_group_id', 'school_class_id'])
            ->groupBy('fee_group_id')
            ->map(fn (Collection $rows) => $rows->pluck('school_class_id')->map(fn ($id) => (int) $id)->all());
        $allLinkedClassIds = $classesOfGroup->flatten()->unique()->values()->all();
        $linkedEverywhere = $this->linkedGroups($allLinkedClassIds, $chart);
        $classNames = SchoolClass::query()->whereIn('id', $allLinkedClassIds ?: [0])->pluck('name', 'id');

        $taken = FeeGroup::query()->active()->pluck('name')->map(fn ($n) => mb_strtolower((string) $n))->all();

        /** @var array<string, array{class: string, amount: float, row: int}> $sharedSeen group:head => first class */
        $sharedSeen = [];
        /** @var array<string, array{type: string, group_id: int, head_id: int, amount?: float}> $groupOps */
        $groupOps = [];
        $previewClasses = [];

        foreach ($classes as $class) {
            $classId = (int) $class->id;
            $line = (int) ($rows[$classId] ?? 0);
            /** @var Collection<int, FeeGroup> $groups */
            $groups = $linked->get($classId, collect());
            $mine = $amounts[$classId] ?? [];
            $actions = [];
            $newHeads = [];

            foreach ($headIds as $headId) {
                $head = $heads->get($headId);
                $amount = Money::paise((float) ($mine[$headId] ?? 0));
                $holders = $groups->filter(fn (FeeGroup $g) => $g->heads->contains('id', $headId))->values();

                if ($holders->count() > 1) {
                    $errors[] = $this->error($line, (string) $head->name, __(':class gets :head from :count fee groups (:list).', ['class' => $class->name, 'head' => $head->name, 'count' => $holders->count(), 'list' => $holders->pluck('name')->implode(', ')]), __('A class can get a fee head from one group only. Take it out of the others in Fee setup.'), $classId, $headId);

                    continue;
                }

                $target = $holders->first() ?? ($groups->count() === 1 ? $groups->first() : null);

                if ($target === null && $groups->count() > 1) {
                    if ($amount > 0) {
                        $errors[] = $this->error($line, (string) $head->name, __(':class has :count fee groups (:list) and none of them has :head.', ['class' => $class->name, 'count' => $groups->count(), 'list' => $groups->pluck('name')->implode(', '), 'head' => $head->name]), __('Add :head to one of them in Fee setup, then upload the sheet again.', ['head' => $head->name]), $classId, $headId);
                    }

                    continue;
                }

                if ($target === null) {
                    // No group yet: one is made for the class.
                    if ($amount > 0) {
                        $newHeads[$headId] = $amount;
                    }

                    continue;
                }

                $groupId = (int) $target->id;
                $current = $this->amountIn(collect([$target]), $headId);

                // A group shared by several classes carries one amount.
                $sharedKey = $groupId.':'.$headId;
                if (count($classesOfGroup->get($groupId, [])) > 1) {
                    if (isset($sharedSeen[$sharedKey]) && ! Money::same($sharedSeen[$sharedKey]['amount'], $amount)) {
                        $first = $sharedSeen[$sharedKey];
                        $errors[] = $this->error(
                            $line,
                            (string) $head->name,
                            __(':first and :class share the fee group ":group", so their :head must be the same. :first has :first_amount, :class has :amount.', ['first' => $first['class'], 'class' => $class->name, 'group' => $target->name, 'head' => $head->name, 'first_amount' => Money::rupees($first['amount']), 'amount' => Money::rupees($amount)]),
                            __('Make the amounts the same, or give :class its own fee group in Fee setup.', ['class' => $class->name]),
                            $classId,
                            $headId,
                        );

                        continue;
                    }

                    $sharedSeen[$sharedKey] ??= ['class' => (string) $class->name, 'amount' => $amount, 'row' => $line];
                }

                if ($amount > 0) {
                    if ($current !== null && Money::same($current, $amount)) {
                        continue;
                    }

                    if ($current === null) {
                        // Added to a group: no class of it may already have the head from another group.
                        foreach ($classesOfGroup->get($groupId, []) as $otherClassId) {
                            $elsewhere = $linkedEverywhere->get($otherClassId, collect())
                                ->first(fn (FeeGroup $g) => (int) $g->id !== $groupId && $g->heads->contains('id', $headId));

                            if ($elsewhere !== null) {
                                $errors[] = $this->error($line, (string) $head->name, __(':head cannot go into ":group": :class, which also uses that group, already gets :head from ":elsewhere".', ['head' => $head->name, 'group' => $target->name, 'class' => $classNames->get($otherClassId, $class->name), 'elsewhere' => $elsewhere->name]), __('Type 0 for :head here, or take it out of ":elsewhere" in Fee setup.', ['head' => $head->name, 'elsewhere' => $elsewhere->name]), $classId, $headId);

                                continue 2;
                            }
                        }
                    }

                    $groupOps[$sharedKey] = [
                        'type' => 'set', 'group_id' => $groupId, 'head_id' => $headId, 'amount' => $amount,
                        'change' => $current === null ? FeeGroupService::CHANGE_ADD : FeeGroupService::CHANGE_AMOUNT,
                    ];
                    $actions[$groupId] = 'update';

                    continue;
                }

                if ($current === null) {
                    continue;
                }

                // 0 takes the head out of the group - and off its students who
                // paid nothing on it (owner, 2026-11-18); those who paid keep it.
                $groupOps[$sharedKey] = ['type' => 'remove', 'group_id' => $groupId, 'head_id' => $headId, 'change' => FeeGroupService::CHANGE_REMOVE];
                $actions[$groupId] = 'update';
            }

            $groupRows = $groups->map(fn (FeeGroup $g) => [
                'id' => (int) $g->id,
                'name' => (string) $g->name,
                'action' => $actions[(int) $g->id] ?? 'same',
                'also_for' => collect($classesOfGroup->get((int) $g->id, []))
                    ->reject(fn (int $id) => $id === $classId)
                    ->map(fn (int $id) => (string) $classNames->get($id, ''))
                    ->filter()
                    ->values()
                    ->all(),
            ])->values()->all();

            if ($groups->isEmpty() && $newHeads !== []) {
                // On this chart as an extra one: the new group is the chart's own.
                $extraOn = $chart !== null && ($mains[$classId] ?? null) !== (int) $chart->id ? $chart : null;
                $name = mb_substr($extraOn === null
                    ? sprintf('%s Fee', $class->name)
                    : sprintf('%s Fee - %s', $class->name, $extraOn->name), 0, 80);

                if (in_array(mb_strtolower($name), $taken, true)) {
                    $errors[] = $this->error($line, $this->letter(0), __('A fee group called ":name" already exists, but it is not linked to :class.', ['name' => $name, 'class' => $class->name]), __('In Fee setup, link that group to :class or rename it, then upload the sheet again.', ['class' => $class->name]), $classId);
                } else {
                    $taken[] = mb_strtolower($name);
                    $ops[] = ['type' => 'create', 'class_id' => $classId, 'name' => $name, 'heads' => $newHeads, 'chart_id' => $extraOn === null ? null : (int) $extraOn->id];
                    $groupRows[] = ['id' => null, 'name' => $name, 'action' => 'create', 'also_for' => []];
                }
            }

            $continuing = 0.0;
            $new = 0.0;
            foreach ($headIds as $headId) {
                $amount = (float) ($mine[$headId] ?? 0);
                $head = $heads->get($headId);
                $continuing += $head->appliesTo(false) ? $amount : 0;
                $new += $head->appliesTo(true) ? $amount : 0;
            }

            $previewClasses[] = [
                'class_id' => $classId,
                'class' => (string) $class->name,
                'row' => $line,
                'amounts' => array_map(fn ($a) => Money::paise((float) $a), $mine),
                'continuing' => Money::paise($continuing),
                'new' => Money::paise($new),
                'groups' => $groupRows,
                'changes' => count(array_filter($groupRows, fn (array $g) => $g['action'] !== 'same')),
                'billed' => $this->billedIn($session, $classId, $groups->pluck('id')->map(fn ($id) => (int) $id)->all()),
            ];
        }

        $ops = [...$ops, ...array_values($groupOps)];

        // The students who have these groups follow the change (owner,
        // 2026-11-18): how many bills change, and how many stay because
        // money was taken on that fee - for the confirm.
        $spread = ['changed' => 0, 'kept' => 0];
        if ($errors === []) {
            $groupModels = FeeGroup::query()->whereIn('id', array_map(fn (array $o) => $o['group_id'], array_values($groupOps)) ?: [0])->get()->keyBy('id');

            foreach ($groupOps as $op) {
                $model = $groupModels->get($op['group_id']);

                if ($model === null) {
                    continue;
                }

                $impact = $this->groups->headChangeImpact($model, (int) $op['head_id'], $op['change'], isset($op['amount']) ? (float) $op['amount'] : null, $session);
                $spread['changed'] += $impact['changed'];
                $spread['kept'] += $impact['kept'];
            }
        }

        $preview = [
            'session_id' => (int) $session->id,
            'heads' => array_map(fn (int $id) => [
                'id' => $id,
                'name' => (string) $heads->get($id)->name,
                'applies_to' => (string) ($heads->get($id)->applies_to ?? FeeHead::FOR_EVERYONE),
                'who_pays' => $heads->get($id)->forWhomLabel(),
                'charge_once' => (bool) $heads->get($id)->charge_once,
            ], $headIds),
            'classes' => $previewClasses,
            'creates' => count(array_filter($ops, fn (array $o) => $o['type'] === 'create')),
            'updates' => count(array_unique(array_map(fn (array $o) => $o['group_id'], array_filter($ops, fn (array $o) => $o['type'] !== 'create')))),
            'changes' => count($ops),
            'billed' => array_sum(array_column($previewClasses, 'billed')),
            // Bills of students who already have the groups: changed now / kept (paid on that fee).
            'spread' => $spread,
            // What apply() works from, again.
            'amounts' => $amounts,
            'rows' => $rows,
            'head_ids' => $headIds,
        ];

        return ['errors' => $errors, 'preview' => $preview, 'ops' => $ops];
    }

    /**
     * The active groups linked to each class, their heads loaded - of one fee
     * chart per class (owner, 2026-11-01: a class can be on several charts,
     * each with its own groups). Given a chart, a class on it keeps the
     * groups of that chart (chart(G, C)); every other class - and every
     * class when no chart is given - keeps its main chart's groups.
     *
     * @param  list<int>  $classIds
     * @return Collection<int, Collection<int, FeeGroup>>
     */
    private function linkedGroups(array $classIds, ?FeeChart $chart = null): Collection
    {
        if ($classIds === []) {
            return collect();
        }

        $mains = $this->charts->mainChartIds($classIds);
        $onChart = $chart === null ? [] : $this->charts->classIds($chart);
        $target = fn (int $classId) => $chart !== null && in_array($classId, $onChart, true) ? (int) $chart->id : $mains[$classId];

        $links = FeeGroupClass::query()
            ->whereIn('school_class_id', $classIds)
            ->get(['fee_group_id', 'school_class_id']);

        $groups = FeeGroup::query()
            ->active()
            ->whereIn('id', $links->pluck('fee_group_id')->unique()->values()->all() ?: [0])
            ->with('heads')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        return $links
            ->groupBy('school_class_id')
            ->map(fn (Collection $rows) => $rows
                ->map(fn (FeeGroupClass $link) => $groups->get($link->fee_group_id))
                ->filter()
                ->filter(fn (FeeGroup $g) => $this->charts->groupChartId($g, (int) $rows->first()->school_class_id, $mains)
                    === $target((int) $rows->first()->school_class_id))
                ->sortBy(fn (FeeGroup $g) => [$g->sort_order, $g->name])
                ->values())
            ->mapWithKeys(fn (Collection $groups, $classId) => [(int) $classId => $groups]);
    }

    /**
     * The yearly amount of a head in whichever of these groups has it.
     *
     * @param  Collection<int, FeeGroup>  $groups
     */
    private function amountIn(Collection $groups, int $headId): ?float
    {
        foreach ($groups as $group) {
            $head = $group->heads->firstWhere('id', $headId);

            if ($head !== null) {
                return Money::paise((float) $head->pivot->amount);
            }
        }

        return null;
    }

    /**
     * Students of this class already billed through its groups this session.
     *
     * @param  list<int>  $groupIds
     */
    private function billedIn(AcademicSession $session, int $classId, array $groupIds): int
    {
        if ($groupIds === []) {
            return 0;
        }

        return FeeAssignment::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('fee_group_id', $groupIds)
            ->active()
            ->whereIn('student_id', Enrollment::query()
                ->where('academic_session_id', $session->id)
                ->where('school_class_id', $classId)
                ->select('student_id'))
            ->distinct()
            ->count('student_id');
    }

    /** How many columns a head has: one when charged once or on a one-instalment plan. */
    private function partsOf(FeeHead $head): int
    {
        $plan = $this->heads->planOf($head);

        if ($plan === null || $head->charge_once) {
            return 1;
        }

        return max(1, (int) $plan->instalment_count);
    }

    /**
     * Why a column heading is not one of the sheet's, and what to do.
     *
     * @param  list<array{head: FeeHead, seq: ?int, parts: int, label: string, instalment: ?string}>  $columns
     * @return array{0: string, 1: string}
     */
    private function unknownColumn(string $heading, array $columns, AcademicSession $session, ?FeeChart $chart = null): array
    {
        $key = $this->key($heading);

        // Every head of the school, retired and the system's own included -
        // the longest name that the heading is, or starts with.
        $all = FeeHead::query()->with('plan')->get();
        $match = null;
        $rest = null;

        foreach ($all as $head) {
            $name = $this->key((string) $head->name);

            if ($key === $name || str_starts_with($key, $name.' - ')) {
                if ($match === null || mb_strlen($name) > mb_strlen($this->key((string) $match->name))) {
                    $match = $head;
                    $rest = $key === $name ? null : $this->afterName($heading, $name);
                }
            }
        }

        if ($match === null) {
            return [
                __('There is no fee head called ":heading" in the ERP.', ['heading' => $heading]),
                __('Check the spelling, or add the head in Fee setup first. Delete columns that are not fees, such as an old year\'s fee.'),
            ];
        }

        if ($match->isSystem()) {
            return [__('":head" is charged by the ERP by itself and cannot be set here.', ['head' => $match->name]), __('Delete this column.')];
        }

        if (! $match->is_active) {
            return [__('The fee head ":head" is no longer in use.', ['head' => $match->name]), __('Delete this column, or start using the head again in Fee setup.')];
        }

        if ($match->isForChosen()) {
            return [
                __(':head is for chosen students only.', ['head' => $match->name]),
                __('Pick its students on Fee setup instead of the sheet. Delete this column.'),
            ];
        }

        $mine = array_values(array_filter($columns, fn (array $c) => (int) $c['head']->id === (int) $match->id));

        if ($mine === [] && $chart !== null && ! in_array((int) $match->id, $this->charts->headIdsFor($chart), true)) {
            return [
                __(':head is not on the ":chart" fee chart.', ['head' => $match->name, 'chart' => $chart->name]),
                __('Delete this column, or show the fee head on this chart in Fee setup first.'),
            ];
        }

        if ($mine === []) {
            return [
                __(':head has no due dates in the :session session.', ['head' => $match->name, 'session' => $session->name]),
                __('Choose its instalment plan and set the due dates in Fee setup, then download the template again.'),
            ];
        }

        $labels = array_column($mine, 'label');

        if (count($mine) === 1) {
            return [
                __(':head is charged once, so it has one column called ":column".', ['head' => $match->name, 'column' => $labels[0]]),
                __('Rename this column to ":column".', ['column' => $labels[0]]),
            ];
        }

        if ($rest === null || $rest === '') {
            return [
                __(':head is paid in :count instalments, so it needs a column for each one.', ['head' => $match->name, 'count' => count($mine)]),
                __('Use these columns: :columns.', ['columns' => $this->quoteList($labels)]),
            ];
        }

        $names = array_map(fn (string $l) => trim(mb_substr($l, mb_strlen((string) $match->name) + 3)), $labels);

        return [
            __(':head has no instalment called ":name".', ['head' => $match->name, 'name' => $rest]),
            __('Its instalments are :names. Download the template to get the right column names.', ['names' => $this->quoteList($names)]),
        ];
    }

    /**
     * What follows the head's name and its dash in a heading, as typed:
     * "Tuition Fee - January-March" gives "January-March".
     */
    private function afterName(string $heading, string $nameKey): string
    {
        $offset = 0;

        while (($dash = mb_strpos($heading, '-', $offset)) !== false) {
            if ($this->key(mb_substr($heading, 0, $dash)) === $nameKey) {
                return trim(mb_substr($heading, $dash + 1));
            }

            $offset = $dash + 1;
        }

        return trim($heading);
    }

    /** Why a class name is not the ERP's. */
    private function unknownClassMessage(string $name): string
    {
        $retired = SchoolClass::query()
            ->get(['id', 'name', 'is_active'])
            ->first(fn (SchoolClass $c) => ! $c->is_active && $this->key((string) $c->name) === $this->key($name));

        return $retired !== null
            ? __('The class ":class" is no longer in use.', ['class' => $retired->name])
            : __('There is no class called ":name" in the ERP.', ['name' => $name]);
    }

    /** @param Collection<int, SchoolClass> $classes */
    private function classFix(Collection $classes): string
    {
        $names = $classes->pluck('name')->map(fn ($n) => (string) $n)->all();

        if ($names === [] || count($names) > 20) {
            return __('Write the class name exactly as on Classes. The template lists every class.');
        }

        return __('Write the class name exactly as on Classes: :list.', ['list' => implode(', ', $names)]);
    }

    /**
     * What to type for an even split.
     *
     * @param  array<int, float>  $even
     */
    private function evenFix(float $annual, array $even): string
    {
        $first = $even[1];
        $rest = $even[2] ?? $first;

        if (Money::same($first, $rest)) {
            return __('Type the same amount in each instalment. :year a year is :each in each.', ['year' => $this->rupees($annual), 'each' => $this->rupees($first)]);
        }

        return __(':year a year is :first in the first instalment and :rest in each of the others.', ['year' => $this->rupees($annual), 'first' => $this->rupees($first), 'rest' => $this->rupees($rest)]);
    }

    /**
     * An amount cell: blank is 0; a number of rupees, or a sentence saying
     * what is wrong with it.
     */
    private function amount(mixed $cell): float|string
    {
        $text = Sheet::text($cell);

        if ($text === null) {
            return 0.0;
        }

        $value = is_int($cell) || is_float($cell)
            ? Money::paise((float) $cell)
            : Money::parse((string) preg_replace('/^rs\.?/iu', '', $text));

        if ($value === null) {
            return __('":text" is not an amount.', ['text' => $text]);
        }

        if ($value < 0) {
            return __('the amount cannot be below 0.');
        }

        if ($value > Money::MAX_FEE) {
            return __(':amount is more than any school fee.', ['amount' => Money::rupees($value)]);
        }

        return $value;
    }

    /** @param array<int, list<mixed>> $cells */
    private function columnHasData(array $cells, int $position): bool
    {
        foreach ($cells as $number => $row) {
            if ($number > 0 && Sheet::text($row[$position] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Amounts as they came back from the screen, typed again.
     *
     * @param  array<int|string, array<int|string, float|int|string>>  $amounts
     * @return array<int, array<int, float>>
     */
    private function normaliseAmounts(array $amounts): array
    {
        $clean = [];

        foreach ($amounts as $classId => $heads) {
            foreach ((array) $heads as $headId => $amount) {
                $clean[(int) $classId][(int) $headId] = Money::paise(max(0.0, (float) $amount));
            }
        }

        return $clean;
    }

    private function groupModel(int $groupId): FeeGroup
    {
        $group = FeeGroup::query()->active()->find($groupId);

        if ($group === null) {
            throw new DomainRefusal(__('A fee group was removed while the sheet was being checked. Upload the sheet again.'));
        }

        return $group;
    }

    /**
     * A path the sheet reader can open - it goes by the extension, which a
     * temporary upload may not carry.
     */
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

        $copy = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fee-sheet-'.bin2hex(random_bytes(8)).'.'.$extension;
        copy($path, $copy);
        register_shutdown_function(fn () => @unlink($copy));

        return $copy;
    }

    /** A name as it can go in a file name: "2026-27", "Junior-classes". */
    private function fileWord(string $text): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9-]+/', '-', $text), '-');
    }

    /** How headings and names are compared: case, extra spaces and spaces around a dash forgiven. */
    private function key(string $text): string
    {
        return (string) preg_replace('/\s*-\s*/u', ' - ', Sheet::normal($text));
    }

    /** A column's letter as Excel shows it: 0 is A, 26 is AA. */
    private function letter(int $position): string
    {
        $letter = '';

        for ($n = $position + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + (($n - 1) % 26)).$letter;
        }

        return $letter;
    }

    /**
     * One thing wrong: row and column as the person sees them, what is wrong
     * and what to do - and, for the class fee chart, which cell it is on:
     * the class, the head (every cell of it) or one column (columnKey()).
     *
     * @return array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}
     */
    private function error(?int $row, ?string $column, string $message, string $fix, ?int $classId = null, ?int $headId = null, ?string $key = null): array
    {
        return ['row' => $row, 'column' => $column, 'message' => $message, 'fix' => $fix, 'class_id' => $classId, 'head_id' => $headId, 'key' => $key];
    }

    /** @return array{errors: list<array{row: ?int, column: ?string, message: string, fix: string, class_id: ?int, head_id: ?int, key: ?string}>, preview: null} */
    private function failed(?int $row, ?string $column, string $message, string $fix): array
    {
        return ['errors' => [$this->error($row, $column, $message, $fix)], 'preview' => null];
    }

    /** @param list<string> $items */
    private function quoteList(array $items): string
    {
        return implode(', ', array_map(fn (string $i) => '"'.$i.'"', $items));
    }

    /** A whole number of rupees as an integer, so the cell reads 4500, not 4500.00. */
    private function cellNumber(float $amount): int|float
    {
        return fmod(round($amount * 100), 100.0) === 0.0 ? (int) round($amount) : $amount;
    }

    /** "₹12,000", or "₹12,000.50" when there are paise. */
    private function rupees(float $amount): string
    {
        return Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    }
}
