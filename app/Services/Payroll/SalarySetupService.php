<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\ActivityLog;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentBase;
use App\Models\Payroll\SalaryComponentSlab;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\SalaryTemplateLine;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Payroll\StaffSalaryStructureLine;
use App\Models\Staff;
use App\Services\ActivityLogger;
use App\Support\Context\SchoolContext;
use App\Support\Payroll\Rupees;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Salary setup (payroll design §4, §16.2; M16-02): the school's salary
 * components and their slabs, ready-made templates, and each staff member's
 * salary from a date.
 *
 * The one door for every write to those tables - the Salary setup screen and
 * any later API or console command call this, never the models.
 *
 * The rules it keeps:
 *
 *   - **Versions, not edits (ADR-011).** A staff member's salary is a new
 *     `staff_salary_structures` row from a date. Saving the same date again
 *     replaces that version only while no approved or paid sheet has used
 *     it; after that the change has to be saved from a later date.
 *   - **A component in use is never deleted** - it is switched off, and old
 *     payslips (which carry their own snapshot) read the same. Its kind and
 *     way of working out cannot change once a template or a salary names it:
 *     "₹3,000" would silently start meaning "3,000%".
 *   - **Basic and the stated gross are the person's own.** A template gives
 *     everything else; a template change rewrites what the template gives
 *     and keeps a staff member's Basic, stated gross and the lines marked
 *     "Template se alag" (`is_override`). A line is marked so, automatically,
 *     when its value is not the template's.
 *   - **Preview first.** A template change and a raise are shown staff by
 *     staff, with the difference, before anything is written.
 *   - Every change goes to the activity log, with what it was and what it is.
 *
 * PF, ESI and PT are switched on per staff member (the structure's flags) and
 * worked out from the payroll settings; their lines are never stored.
 */
class SalarySetupService
{
    /** Largest percent a structure or template line may carry (DA has gone past 100% before). */
    private const MAX_PERCENT = '999';

    /** Largest rupee figure a line may carry - decimal(12,3) leaves room for far more. */
    private const MAX_RUPEES = '99999999';

    /** Deductions the accounts poster sends to their own ledger whatever is picked. */
    private const OWN_LEDGER_CODES = [SalaryComponent::PF, SalaryComponent::ESI, SalaryComponent::PT, SalaryComponent::TDS, SalaryComponent::ADVANCE];

    /** The account-group natures a component of each kind may be posted to, in the order offered. */
    private const LEDGER_NATURES = [
        SalaryComponent::KIND_EARNING => [AccountGroup::EXPENSE],
        SalaryComponent::KIND_DEDUCTION => [AccountGroup::LIABILITY, AccountGroup::INCOME],
    ];

    /** Whether the last writeVersion() found the salary already said exactly that, and wrote nothing. */
    private bool $lastWriteUnchanged = false;

    public function __construct(
        private readonly SalaryCalculator $calculator,
        private readonly PayrollSettingsService $settings,
        private readonly ActivityLogger $activity,
    ) {}

    // =================================================================== components

    /**
     * Every component of the school, switched off ones last within their
     * order, with bases and slabs.
     *
     * @return Collection<int, SalaryComponent>
     */
    public function components(bool $activeOnly = false): Collection
    {
        return SalaryComponent::query()
            ->with(['bases', 'slabs', 'ledger' => fn ($q) => $q->withTrashed()])
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->ordered()
            ->get();
    }

    /**
     * Add a component, or change one.
     *
     * @param  array<string, mixed>  $data  name, short_name, kind, calc, percent, max_amount, prorate,
     *                                      counts_for_pf, counts_for_esi, taxable, bases (component ids)
     */
    public function saveComponent(array $data, ?SalaryComponent $component = null): SalaryComponent
    {
        $name = trim((string) ($data['name'] ?? ''));
        $short = trim((string) ($data['short_name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw DomainRefusal::forField('name', __('Give the component a name of up to 80 letters.'));
        }

        if ($short === '' || mb_strlen($short) > 20) {
            throw DomainRefusal::forField('short_name', __('Give the component a short name of up to 20 letters, for the payslip.'));
        }

        $clash = SalaryComponent::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($component, fn ($q) => $q->whereKeyNot($component->id))
            ->exists();

        if ($clash) {
            throw DomainRefusal::forField('name', __('There is already a component called “:name”.', ['name' => $name]));
        }

        $kind = (string) ($data['kind'] ?? $component?->kind ?? '');
        $calc = (string) ($data['calc'] ?? $component?->calc ?? '');

        if (! in_array($kind, SalaryComponent::KINDS, true)) {
            throw DomainRefusal::forField('kind', __('Choose whether this is an earning or a deduction.'));
        }

        if (! in_array($calc, SalaryComponent::CALCS, true)) {
            throw DomainRefusal::forField('calc', __('Choose how the amount is worked out.'));
        }

        if ($component !== null) {
            $this->guardKindAndCalc($component, $kind, $calc);
        }

        $percent = $this->optionalNumber($data['percent'] ?? null, 'percent', '0', self::MAX_PERCENT, __('The percent must be a number from 0 to 999.'));
        $max = $this->optionalNumber($data['max_amount'] ?? null, 'max_amount', '0', self::MAX_RUPEES, __('The upper limit must be an amount in rupees, or empty for none.'));

        $isEarning = $kind === SalaryComponent::KIND_EARNING;
        $ledgerId = $this->checkedLedger(
            array_key_exists('ledger_id', $data) ? $data['ledger_id'] : $component?->ledger_id,
            $kind,
            $component?->system_code,
        );
        $bases = $calc === SalaryComponent::CALC_PERCENT_OF
            ? array_values(array_unique(array_map('intval', (array) ($data['bases'] ?? []))))
            : [];

        $values = [
            'name' => $name,
            'short_name' => $short,
            'kind' => $kind,
            'calc' => $calc,
            'percent' => in_array($calc, [SalaryComponent::CALC_PERCENT_OF, SalaryComponent::CALC_PERCENT_OF_GROSS], true) ? $percent : null,
            'max_amount' => $max,
            // Only an earning is cut for days not paid; deductions never are.
            'prorate' => $isEarning && (bool) ($data['prorate'] ?? true),
            'counts_for_pf' => $isEarning && (bool) ($data['counts_for_pf'] ?? false),
            'counts_for_esi' => $isEarning && (bool) ($data['counts_for_esi'] ?? false),
            'taxable' => $isEarning && (bool) ($data['taxable'] ?? true),
            'ledger_id' => $ledgerId,
        ];

        return DB::transaction(function () use ($component, $values, $bases, $calc) {
            $before = $component === null ? null : $this->componentFacts($component->load('bases'));

            if ($component === null) {
                $component = new SalaryComponent([
                    ...$values,
                    'sort_order' => (int) SalaryComponent::query()->max('sort_order') + 10,
                    'is_active' => true,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);
                $component->save();
            } else {
                $component->fill([...$values, 'updated_by' => auth()->id()])->save();
            }

            $this->syncBases($component, $calc === SalaryComponent::CALC_PERCENT_OF ? $bases : []);
            $component->load('bases');

            $after = $this->componentFacts($component);

            $before === null
                ? $this->activity->log(ActivityLog::CREATED, "Added salary component \"{$component->name}\"", $component, $this->changes([], $after))
                : $this->activity->log(ActivityLog::UPDATED, "Changed salary component \"{$component->name}\"", $component, $this->changes($before, $after));

            return $component;
        });
    }

    /**
     * Whether the school may pick an accounts ledger for this component. PF,
     * ESI, PT, TDS and the advance recovery always go to their own payable
     * (or the staff advance) ledger, whatever is picked (PayrollPoster), so
     * they are not offered one.
     */
    public static function takesLedger(string $kind, ?string $systemCode): bool
    {
        return ! ($kind === SalaryComponent::KIND_DEDUCTION && in_array($systemCode, self::OWN_LEDGER_CODES, true));
    }

    /**
     * The ledgers a component of this kind may be posted to, grouped by their
     * account group (group first, then name): expense ledgers for an
     * earning; liability ledgers for a deduction held for somebody else (a
     * society, an insurer) and income ledgers for one the school keeps (a
     * uniform or bus recovery). Live ledgers only; never cash or bank.
     *
     * A component already saved with a ledger that has since been switched
     * off or removed keeps it in the list (`$keep`), marked, so the drawer
     * says what it is posted to instead of showing an empty field.
     *
     * @return array<int, string> ledger id => "Group · Ledger"
     */
    public function ledgerOptions(string $kind, ?int $keep = null): array
    {
        $options = Ledger::query()
            ->active()
            ->ofNature(...self::LEDGER_NATURES[$kind] ?? [])
            ->whereNotIn('kind', [Ledger::CASH, Ledger::BANK])
            ->with('group:id,name,nature')
            ->get(['id', 'name', 'account_group_id', 'kind'])
            ->sortBy([
                fn (Ledger $a, Ledger $b) => array_search($a->group->nature ?? '', self::LEDGER_NATURES[$kind] ?? [], true) <=> array_search($b->group->nature ?? '', self::LEDGER_NATURES[$kind] ?? [], true),
                fn (Ledger $a, Ledger $b) => strcasecmp((string) ($a->group->name ?? ''), (string) ($b->group->name ?? '')),
                fn (Ledger $a, Ledger $b) => strcasecmp($a->name, $b->name),
            ])
            ->mapWithKeys(fn (Ledger $l) => [$l->id => ($l->group->name ?? '—').' · '.$l->name])
            ->all();

        if ($keep !== null && ! array_key_exists($keep, $options)) {
            $name = Ledger::withTrashed()->whereKey($keep)->value('name');
            $options[$keep] = __(':name (cannot be used now)', ['name' => $name ?? "#{$keep}"]);
        }

        return $options;
    }

    /**
     * The ledger a component is saved with: null for the default, else a
     * live ledger of this school with the nature the kind takes.
     */
    private function checkedLedger(mixed $value, string $kind, ?string $systemCode): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0' || ! self::takesLedger($kind, $systemCode)) {
            return null;
        }

        if (! is_numeric($value)) {
            throw DomainRefusal::forField('ledger_id', __('Choose a ledger from the list, or leave it empty for the usual one.'));
        }

        // The school scope on Ledger keeps another school's ledger out; a
        // removed one is not found either.
        $ledger = Ledger::query()->with('group')->find((int) $value);

        if ($ledger === null) {
            throw DomainRefusal::forField('ledger_id', __('That ledger is not in this school’s accounts.'));
        }

        if (! $ledger->is_active) {
            throw DomainRefusal::forField('ledger_id', __('The ledger “:name” is switched off. Choose another, or switch it on in Accounts.', ['name' => $ledger->name]));
        }

        if ($ledger->isMoney() || ! in_array($ledger->group->nature ?? null, self::LEDGER_NATURES[$kind] ?? [], true)) {
            throw DomainRefusal::forField('ledger_id', $kind === SalaryComponent::KIND_EARNING
                ? __('An earning is posted to an expense ledger. “:name” is not one.', ['name' => $ledger->name])
                : __('A deduction is posted to a liability or income ledger. “:name” is neither.', ['name' => $ledger->name]));
        }

        return $ledger->id;
    }

    /** Switch a component off (it stays on old payslips) or back on. */
    public function setComponentActive(SalaryComponent $component, bool $active): SalaryComponent
    {
        if ($component->is_active === $active) {
            return $component;
        }

        $component->update(['is_active' => $active, 'updated_by' => auth()->id()]);

        $this->activity->log(
            ActivityLog::UPDATED,
            ($active ? 'Switched on' : 'Switched off')." salary component \"{$component->name}\"",
            $component,
            ['is_active' => ['from' => ! $active, 'to' => $active]],
        );

        return $component;
    }

    /**
     * Take a component off the list: deleted when nothing has ever used it,
     * switched off otherwise. The system's own (PF, Basic…) are only ever
     * switched off - reports look for them by their code.
     *
     * @return 'deleted'|'retired'
     */
    public function removeComponent(SalaryComponent $component): string
    {
        if ($component->system_code !== null || $this->componentInUse($component)) {
            $this->setComponentActive($component, false);

            return 'retired';
        }

        DB::transaction(function () use ($component) {
            SalaryComponentSlab::query()->where('component_id', $component->id)->delete();
            SalaryComponentBase::query()->where('component_id', $component->id)->delete();
            $component->delete();
        });

        $this->activity->log(ActivityLog::DELETED, "Removed salary component \"{$component->name}\"", $component);

        return 'deleted';
    }

    /** Named by a template, a salary, a payslip, or another component's percent. */
    public function componentInUse(SalaryComponent $component): bool
    {
        return SalaryTemplateLine::query()->where('component_id', $component->id)->exists()
            || StaffSalaryStructureLine::query()->where('component_id', $component->id)->exists()
            || PayrollLineComponent::query()->where('component_id', $component->id)->exists()
            || SalaryComponentBase::query()->where('base_component_id', $component->id)->exists();
    }

    /** Move a component one place up (-1) or down (+1) in the payslip order. */
    public function moveComponent(SalaryComponent $component, int $direction): void
    {
        $ids = SalaryComponent::query()->ordered()->pluck('id')->all();
        $at = array_search($component->id, $ids, true);

        if ($at === false) {
            return;
        }

        $to = $at + ($direction < 0 ? -1 : 1);

        if ($to < 0 || $to >= count($ids)) {
            return;
        }

        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];

        $this->reorderComponents($ids);
    }

    /**
     * The payslip order, as a list of component ids. Ids not named keep
     * their place after the named ones.
     *
     * @param  list<int>  $ids
     */
    public function reorderComponents(array $ids): void
    {
        DB::transaction(function () use ($ids) {
            $all = SalaryComponent::query()->ordered()->pluck('id')->all();
            $order = array_values(array_unique([...array_map('intval', $ids), ...$all]));
            $order = array_values(array_intersect($order, $all));

            foreach ($order as $i => $id) {
                SalaryComponent::query()->whereKey($id)->update(['sort_order' => ($i + 1) * 10]);
            }
        });

        $this->activity->log(ActivityLog::UPDATED, 'Changed the order of the salary components');
    }

    // ------------------------------------------------------------------------ slabs

    /**
     * The dates a component's slab sets start on, latest first.
     *
     * @return list<string> Y-m-d
     */
    public function slabDates(SalaryComponent $component): array
    {
        return SalaryComponentSlab::query()
            ->where('component_id', $component->id)
            ->orderByDesc('effective_from')
            ->pluck('effective_from')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The bands in force on a day: the set with the latest start on or before it.
     *
     * @return Collection<int, SalaryComponentSlab>
     */
    public function slabsOn(SalaryComponent $component, CarbonInterface|string $date): Collection
    {
        $day = $this->day($date)->toDateString();

        $from = SalaryComponentSlab::query()
            ->where('component_id', $component->id)
            ->whereDate('effective_from', '<=', $day)
            ->max('effective_from');

        if ($from === null) {
            return new Collection;
        }

        return SalaryComponentSlab::query()
            ->where('component_id', $component->id)
            ->whereDate('effective_from', Carbon::parse($from)->toDateString())
            ->orderBy('from_amount')
            ->get();
    }

    /**
     * Save a component's bands from a date, replacing any set of the same
     * date. A date a sheet has already been approved over is refused: that
     * sheet was worked out on the old bands.
     *
     * @param  list<array{from?: mixed, to?: mixed, amount?: mixed}>  $bands
     * @return Collection<int, SalaryComponentSlab>
     */
    public function saveSlabs(SalaryComponent $component, array $bands, CarbonInterface|string $from): Collection
    {
        if ($component->calc !== SalaryComponent::CALC_SLAB) {
            throw new DomainRefusal(__(':name is not worked out from a slab.', ['name' => $component->name]));
        }

        $from = $this->day($from);
        $rows = $this->validatedBands($bands);

        $lockedTo = $this->lastLockedPeriodEnd();

        if ($lockedTo !== null && $from->lte($lockedTo)) {
            throw DomainRefusal::forField('slab_from', __('A salary sheet up to :date is already approved. Save the new slab from a later date.', ['date' => $lockedTo->format('d/m/Y')]));
        }

        return DB::transaction(function () use ($component, $rows, $from) {
            $before = $this->slabsOn($component, $from)
                ->filter(fn (SalaryComponentSlab $s) => $s->effective_from->isSameDay($from));

            SalaryComponentSlab::query()
                ->where('component_id', $component->id)
                ->whereDate('effective_from', $from->toDateString())
                ->delete();

            foreach ($rows as $row) {
                SalaryComponentSlab::create([
                    'component_id' => $component->id,
                    'effective_from' => $from->toDateString(),
                    'from_amount' => $row['from'],
                    'to_amount' => $row['to'],
                    'amount' => $row['amount'],
                    'created_by' => auth()->id(),
                ]);
            }

            $describe = fn (iterable $bands) => collect($bands)
                ->map(fn ($b) => Rupees::money(is_array($b) ? $b['from'] : $b->from_amount).'–'
                    .((is_array($b) ? $b['to'] : $b->to_amount) === null ? '∞' : Rupees::money(is_array($b) ? $b['to'] : $b->to_amount))
                    .': '.Rupees::money(is_array($b) ? $b['amount'] : $b->amount))
                ->implode('; ');

            $this->activity->log(
                ActivityLog::UPDATED,
                "Saved the slab of \"{$component->name}\" from ".$from->format('d/m/Y'),
                $component,
                ['slab '.$from->toDateString() => ['from' => $describe($before) ?: null, 'to' => $describe($rows)]],
            );

            return $this->slabsOn($component, $from);
        });
    }

    // ==================================================================== templates

    /** @return Collection<int, SalaryTemplate> */
    public function templates(bool $activeOnly = false): Collection
    {
        return SalaryTemplate::query()
            ->with('lines')
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Add a template, or change one's name and lines. Staff already on it
     * keep their salary: a change reaches them only through applyTemplate().
     *
     * @param  array{name?: mixed, lines?: array<int|string, mixed>}  $data  lines: component_id => value (null/'' = the component's own percent)
     */
    public function saveTemplate(array $data, ?SalaryTemplate $template = null): SalaryTemplate
    {
        $name = trim((string) ($data['name'] ?? $template?->name ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw DomainRefusal::forField('name', __('Give the template a name of up to 80 letters.'));
        }

        $clash = SalaryTemplate::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($template, fn ($q) => $q->whereKeyNot($template->id))
            ->exists();

        if ($clash) {
            throw DomainRefusal::forField('name', __('There is already a template called “:name”.', ['name' => $name]));
        }

        $lines = array_key_exists('lines', $data) || $template === null
            ? $this->normaliseLines((array) ($data['lines'] ?? []))
            : null;

        if ($lines !== null) {
            $this->checkWorksOut($lines, '0');
        }

        return DB::transaction(function () use ($template, $name, $lines) {
            $before = $template === null ? null : $this->templateFacts($template->load('lines'));

            if ($template === null) {
                $template = SalaryTemplate::create([
                    'name' => $name,
                    'is_active' => true,
                    'sort_order' => (int) SalaryTemplate::query()->max('sort_order') + 10,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]);
            } else {
                $template->update(['name' => $name, 'updated_by' => auth()->id()]);
            }

            if ($lines !== null) {
                SalaryTemplateLine::query()->where('template_id', $template->id)->delete();

                foreach ($lines as $componentId => $value) {
                    SalaryTemplateLine::create(['template_id' => $template->id, 'component_id' => $componentId, 'value' => $value]);
                }
            }

            $template->load('lines');
            $after = $this->templateFacts($template);

            $before === null
                ? $this->activity->log(ActivityLog::CREATED, "Added salary template \"{$template->name}\"", $template, $this->changes([], $after))
                : $this->activity->log(ActivityLog::UPDATED, "Changed salary template \"{$template->name}\"", $template, $this->changes($before, $after));

            return $template;
        });
    }

    public function setTemplateActive(SalaryTemplate $template, bool $active): SalaryTemplate
    {
        if ($template->is_active === $active) {
            return $template;
        }

        $template->update(['is_active' => $active, 'updated_by' => auth()->id()]);

        $this->activity->log(
            ActivityLog::UPDATED,
            ($active ? 'Switched on' : 'Switched off')." salary template \"{$template->name}\"",
            $template,
            ['is_active' => ['from' => ! $active, 'to' => $active]],
        );

        return $template;
    }

    /**
     * Delete a template nobody's salary has named; switch it off otherwise.
     *
     * @return 'deleted'|'retired'
     */
    public function removeTemplate(SalaryTemplate $template): string
    {
        if (StaffSalaryStructure::query()->where('template_id', $template->id)->exists()) {
            $this->setTemplateActive($template, false);

            return 'retired';
        }

        DB::transaction(function () use ($template) {
            SalaryTemplateLine::query()->where('template_id', $template->id)->delete();
            $template->delete();
        });

        $this->activity->log(ActivityLog::DELETED, "Removed salary template \"{$template->name}\"", $template);

        return 'deleted';
    }

    /**
     * What saving these lines on the template would do to the staff on it,
     * from a date: each one's gross and net now and after. Writes nothing.
     *
     * @param  array<int|string, mixed>  $lines  the template's new lines
     * @return array{rows: list<array<string, mixed>>, totals: array{staff: int, changed: int, skipped: int, gross_before: string, gross_after: string, difference: string}}
     */
    public function previewTemplateChange(SalaryTemplate $template, array $lines, CarbonInterface|string $from): array
    {
        $from = $this->day($from);
        $lines = $this->normaliseLines($lines);
        $this->checkWorksOut($lines, '0');

        $proposed = new SalaryTemplate(['name' => $template->name]);
        $proposed->id = $template->id;
        $proposed->setRelation('lines', collect($lines)->map(fn ($v, $id) => new SalaryTemplateLine(['component_id' => $id, 'value' => $v]))->values());

        return $this->preview($this->staffOnTemplate($template, $from), $from, function (StaffSalaryStructure $current) use ($proposed) {
            return $this->fromTemplate($current, $proposed);
        });
    }

    /**
     * Save the template's new lines and give every staff member on it a new
     * salary version from $from (Basic, stated gross and their own lines
     * kept). Staff whose row the preview showed as skipped are left alone.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array{applied: int, skipped: int, difference: string}
     */
    public function applyTemplate(SalaryTemplate $template, array $lines, CarbonInterface|string $from): array
    {
        $from = $this->day($from);

        return DB::transaction(function () use ($template, $lines, $from) {
            $preview = $this->previewTemplateChange($template, $lines, $from);
            $this->saveTemplate(['lines' => $lines], $template);

            $applied = $this->applyRows($preview['rows'], $from, "Template \"{$template->name}\" changed");

            $this->activity->log(
                ActivityLog::UPDATED,
                "Applied salary template \"{$template->name}\" to {$applied} staff from ".$from->format('d/m/Y'),
                $template,
                ['monthly gross' => ['from' => $preview['totals']['gross_before'], 'to' => $preview['totals']['gross_after']]],
            );

            return ['applied' => $applied, 'skipped' => $preview['totals']['skipped'], 'difference' => $preview['totals']['difference']];
        });
    }

    // =================================================================== structures

    /** The salary version in force on a day - the latest on or before it - with its lines. */
    public function structureOn(Staff $staff, CarbonInterface|string $date): ?StaffSalaryStructure
    {
        return StaffSalaryStructure::query()
            ->with('lines')
            ->where('staff_id', $staff->id)
            ->whereDate('effective_from', '<=', $this->day($date)->toDateString())
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * The version in force on a day for many staff at once, keyed by staff id.
     *
     * @param  iterable<int>  $staffIds
     * @return Collection<int, StaffSalaryStructure>
     */
    public function structuresOn(iterable $staffIds, CarbonInterface|string $date): Collection
    {
        $ids = collect($staffIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return StaffSalaryStructure::query()
            ->with(['lines', 'template'])
            ->whereIn('staff_id', $ids)
            ->whereDate('effective_from', '<=', $this->day($date)->toDateString())
            ->orderByDesc('effective_from')
            ->get()
            ->unique('staff_id')
            ->keyBy('staff_id');
    }

    /**
     * Save a staff member's salary from a date.
     *
     * A new version, unless one of the same date exists and no approved or
     * paid sheet has used it - then that one is replaced. Nothing is written
     * when it says exactly what the version in force already says.
     *
     * @param  array<string, mixed>  $data  template_id, gross (stated; needed for percent-of-gross earnings),
     *                                      lines (component_id => value), attendance_deduction,
     *                                      pf_applicable, esi_applicable, pt_applicable, note,
     *                                      pay_basis (monthly|hourly), hourly_rate (needed when hourly)
     */
    public function saveStructure(Staff $staff, array $data, CarbonInterface|string $from): StaffSalaryStructure
    {
        $from = $this->day($from);

        if ($staff->left_on !== null && $from->gt($staff->left_on)) {
            throw DomainRefusal::forField('from', __(':name left on :date; a salary cannot start after that.', ['name' => $staff->fullName(), 'date' => $staff->left_on->format('d/m/Y')]));
        }

        return DB::transaction(function () use ($staff, $data, $from) {
            // One writer per person at a time: two clerks saving the same
            // staff member's salary would otherwise race on the same date.
            Staff::query()->whereKey($staff->id)->lockForUpdate()->first();

            $current = $this->structureOn($staff, $from);
            $attributes = $this->structureAttributes($staff, $data, $current);
            $lines = $this->normaliseLines((array) ($data['lines'] ?? []));

            return $this->writeVersion($staff, $attributes, $lines, $from, $current, $data['note'] ?? null);
        });
    }

    /**
     * Break a gross into a template's components (the gross-first path,
     * §4.4), for the screen to fill in. Writes nothing.
     *
     * @return array{values: array<int, ?string>, amounts: array<int, string>, gross: string, unallocated: string, solved_component_id: ?int}
     */
    public function splitGross(SalaryTemplate $template, string $gross): array
    {
        $gross = str_replace([',', '₹', ' '], '', $gross);

        if ($gross === '' || ! is_numeric($gross)) {
            throw DomainRefusal::forField('gross', __('Type the gross salary in rupees.'));
        }

        return $this->calculator->splitGross($template->loadMissing('lines'), $gross);
    }

    /**
     * A month's figures for a salary that is not saved yet - what the
     * staff drawer shows while it is being typed.
     *
     * @param  array<string, mixed>  $data  as saveStructure()
     * @return array{gross: string, deductions: string, net: string, basic: string, employer_pf: string, employer_esi: string, lines: array<int, array<string, mixed>>, error: ?string}
     */
    public function previewStructure(Staff $staff, array $data, CarbonInterface|string $on): array
    {
        $on = $this->day($on);

        try {
            $lines = $this->normaliseLines((array) ($data['lines'] ?? []));
            $attributes = $this->structureAttributes($staff, $data, $this->structureOn($staff, $on));
            $this->checkHourlyBasic($attributes, $lines);
            $attributes['gross'] = $this->grossFor($lines, $attributes['gross'], $on);

            return [...$this->figures($this->unsaved($staff, $attributes, $lines), $on), 'error' => null];
        } catch (DomainRefusal $refusal) {
            return ['gross' => '0.00', 'deductions' => '0.00', 'net' => '0.00', 'basic' => '0.00', 'employer_pf' => '0.00', 'employer_esi' => '0.00', 'lines' => [], 'error' => $refusal->getMessage()];
        }
    }

    /**
     * A saved version's month, in full, before any day is cut.
     *
     * @return array{gross: string, deductions: string, net: string, basic: string, employer_pf: string, employer_esi: string, lines: array<int, array<string, mixed>>}
     */
    public function figures(StaffSalaryStructure $structure, CarbonInterface|string|null $on = null): array
    {
        $on = $on === null ? $structure->effective_from->copy() : $this->day($on);
        $result = $this->calculator->compute($structure, $this->settings->on($on), '1', [], $on);

        $basic = collect($result['lines'])->first(fn (array $l) => $l['system_code'] === SalaryComponent::BASIC)['full'] ?? '0.00';

        return [
            // Ratio 1: nothing is cut, so the earned figures are the full month's.
            'gross' => $result['gross_earned'],
            'deductions' => $result['deductions'],
            'net' => $result['net'],
            'basic' => $basic,
            'employer_pf' => $result['employer_pf'],
            'employer_esi' => $result['employer_esi'],
            'lines' => $result['lines'],
        ];
    }

    /**
     * Whether a version may still be replaced on its own date: no approved
     * or paid sheet has been worked out on it.
     */
    public function versionIsLocked(StaffSalaryStructure $structure): bool
    {
        return PayrollLine::query()
            ->where('structure_id', $structure->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID]))
            ->exists();
    }

    /**
     * The last day an approved or paid sheet covers - a change from a date
     * up to it is a back-dated one (arrears, §4.5).
     */
    public function lastLockedPeriodEnd(): ?Carbon
    {
        $end = PayrollRun::query()
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->max('period_end');

        return $end === null ? null : Carbon::parse($end)->startOfDay();
    }

    /**
     * The date a change is offered from: the 1st of the month after the
     * last approved sheet, or of this month when none is.
     */
    public function suggestedFrom(): Carbon
    {
        $locked = $this->lastLockedPeriodEnd();
        $thisMonth = now()->startOfMonth();

        return $locked !== null && $locked->gte($thisMonth) ? $locked->copy()->addDay()->startOfMonth() : $thisMonth;
    }

    // =============================================================== monthly salary

    /**
     * The one-amount salary (owner, 2026-10-29): a monthly figure typed on
     * the staff form or on Salary setup, used by payroll straight away.
     *
     * Without a template the whole amount is Basic - most small schools pay
     * one figure and need no break-up. With a template the amount is split
     * through it (splitGross) and saved as that break-up.
     *
     * PF is on only when the staff record has a UAN and ESI only when it has
     * an ESI number; PT is off and the cut for days not paid on for a first
     * salary, and kept as they are on a change. Saved through the same
     * version rules as saveStructure() - a paid-on version is never changed.
     *
     * @param  string  $monthly  rupees, as typed ("25,000", "₹ 25000")
     * @return StaffSalaryStructure|null the version saved, or null when it already said exactly this
     */
    public function saveMonthlySalary(Staff $staff, string $monthly, CarbonInterface|string|null $from = null, ?int $templateId = null): ?StaffSalaryStructure
    {
        $amount = str_replace([',', '₹', ' '], '', trim($monthly));

        if ($amount === '' || ! is_numeric($amount) || Rupees::cmp($amount, '0') <= 0) {
            throw DomainRefusal::forField('monthly_salary', __('Type the monthly salary in rupees, more than 0.'));
        }

        if (Rupees::cmp($amount, self::MAX_RUPEES) > 0) {
            throw DomainRefusal::forField('monthly_salary', __('The monthly salary is too large. Check the amount.'));
        }

        $amount = Rupees::money($amount);
        $from = $from === null ? $this->defaultSalaryFrom($staff) : $this->day($from);
        $current = $this->structureOn($staff, $from);

        if ($templateId === null) {
            $basic = $this->basicForWholeSalary();
            $lines = [$basic->id => $amount];
        } else {
            $template = SalaryTemplate::query()->with('lines')->find($templateId);

            if ($template === null) {
                throw DomainRefusal::forField('template_id', __('That template is not on the list.'));
            }

            $lines = $this->splitGross($template, $amount)['values'];
        }

        $data = [
            'template_id' => $templateId,
            'gross' => $amount,
            'lines' => $lines,
            'pay_basis' => StaffSalaryStructure::PAY_MONTHLY,
            'attendance_deduction' => $current !== null ? (bool) $current->attendance_deduction : true,
            'pt_applicable' => $current !== null ? (bool) $current->pt_applicable : false,
            'pf_applicable' => filled($staff->pf_uan),
            'esi_applicable' => filled($staff->esi_number),
        ];

        $structure = $this->saveStructure($staff, $data, $from);

        if ($this->lastWriteUnchanged) {
            // Nothing new - but an old record's gross may still differ.
            $this->syncGrossSalary($staff);

            return null;
        }

        return $structure;
    }

    /**
     * The date a typed monthly salary starts from. A first salary: the day
     * the person joined - not before this session's start, and after the
     * last approved salary sheet. A change: suggestedFrom(), or the latest
     * version's own date when that is later (a person who joined this month
     * has their first salary corrected, not a second one added before it).
     */
    public function defaultSalaryFrom(Staff $staff): Carbon
    {
        $latest = StaffSalaryStructure::query()
            ->where('staff_id', $staff->id)
            ->max('effective_from');

        $locked = $this->lastLockedPeriodEnd();

        if ($latest !== null) {
            $suggested = $this->suggestedFrom();
            $latest = Carbon::parse($latest)->startOfDay();

            return $latest->gt($suggested) && ($locked === null || $latest->gt($locked)) ? $latest : $suggested;
        }

        $sessionStart = app(SchoolContext::class)->session()?->starts_on;
        $from = $staff->joined_on !== null
            ? Carbon::parse($staff->joined_on->toDateString())->startOfDay()
            : ($sessionStart !== null ? Carbon::parse($sessionStart->toDateString())->startOfDay() : now()->startOfMonth());

        if ($sessionStart !== null && $from->lt($sessionStart)) {
            $from = Carbon::parse($sessionStart->toDateString())->startOfDay();
        }

        if ($locked !== null && $from->lte($locked)) {
            $from = $locked->copy()->addDay();
        }

        return $from;
    }

    /**
     * The monthly gross of the version in force on a day (today when none
     * is given), as a money string; null when the person has no salary yet.
     */
    public function monthlySalaryOf(Staff $staff, CarbonInterface|string|null $on = null): ?string
    {
        $gross = StaffSalaryStructure::query()
            ->where('staff_id', $staff->id)
            ->whereDate('effective_from', '<=', $this->day($on ?? now())->toDateString())
            ->orderByDesc('effective_from')
            ->value('gross');

        return $gross === null ? null : Rupees::money($gross);
    }

    /**
     * The monthly gross in force on a day for many staff at once - one
     * query, no lines. Staff with no salary yet are left out.
     *
     * @param  iterable<int>  $staffIds
     * @return array<int, string> staff id => gross
     */
    public function monthlySalaries(iterable $staffIds, CarbonInterface|string|null $on = null): array
    {
        $ids = collect($staffIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $out = [];

        foreach ($ids->chunk(1000) as $chunk) {
            StaffSalaryStructure::query()
                ->whereIn('staff_id', $chunk->all())
                ->whereDate('effective_from', '<=', $this->day($on ?? now())->toDateString())
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get(['id', 'staff_id', 'gross', 'effective_from'])
                ->each(function (StaffSalaryStructure $s) use (&$out) {
                    $out[(int) $s->staff_id] ??= Rupees::money($s->gross);
                });
        }

        return $out;
    }

    /**
     * Whether a version is more than one plain monthly amount: it follows a
     * template, carries any component besides Basic, or is paid by the hour.
     */
    public function hasBreakup(StaffSalaryStructure $s): bool
    {
        if ($s->template_id !== null || $s->isHourly()) {
            return true;
        }

        $basicIds = $this->personalIds();

        return $s->loadMissing('lines')->lines->contains(fn (StaffSalaryStructureLine $l) => ! in_array((int) $l->component_id, $basicIds, true));
    }

    /**
     * Basic, ready to carry a whole salary: the usual components added when
     * missing, and Basic switched on and a fixed amount.
     */
    private function basicForWholeSalary(): SalaryComponent
    {
        $this->seedDefaults();

        $basic = SalaryComponent::query()->where('system_code', SalaryComponent::BASIC)->first();

        if ($basic === null || ! $basic->is_active || $basic->calc !== SalaryComponent::CALC_FIXED) {
            throw new DomainRefusal(__('Basic is switched off or is not a fixed amount, so the staff record’s gross cannot be used as Basic. Set Basic to fixed rupees first.'));
        }

        return $basic;
    }

    /**
     * Keep the staff record's gross salary the same as payroll's: the gross
     * in force today, else the person's next (future) version's. Written
     * quietly - it is a copy, not a change anybody made on the record.
     */
    private function syncGrossSalary(Staff $staff): void
    {
        $gross = $this->monthlySalaryOf($staff)
            ?? StaffSalaryStructure::query()->where('staff_id', $staff->id)->orderBy('effective_from')->value('gross');

        if ($gross === null) {
            return;
        }

        $gross = Rupees::money($gross);
        // toBase(): the school scope still applies, updated_at is left alone.
        Staff::query()->whereKey($staff->id)->toBase()->update(['gross_salary' => $gross]);
        $staff->setAttribute('gross_salary', $gross);
        $staff->syncOriginalAttribute('gross_salary');
    }

    // ======================================================================== raise

    /**
     * What a raise would do, staff by staff. Writes nothing.
     *
     * @param  array<string, mixed>  $spec  component_id (a `fixed` earning), mode (percent|amount), value,
     *                                      template_id (optional: only staff on it), staff_ids (optional)
     * @return array{rows: list<array<string, mixed>>, totals: array{staff: int, changed: int, skipped: int, gross_before: string, gross_after: string, difference: string}}
     */
    public function previewRaise(array $spec, CarbonInterface|string $from): array
    {
        $from = $this->day($from);
        [$component, $mode, $value] = $this->raiseSpec($spec);

        $staff = $this->staffPaidOn($from)
            ->when(! empty($spec['template_id']), function (Collection $all) use ($spec, $from) {
                $on = $this->structuresOn($all->pluck('id'), $from);

                return $all->filter(fn (Staff $s) => (int) ($on->get($s->id)?->template_id) === (int) $spec['template_id']);
            })
            ->when(! empty($spec['staff_ids']), fn (Collection $all) => $all->whereIn('id', array_map('intval', (array) $spec['staff_ids'])));

        return $this->preview($staff, $from, function (StaffSalaryStructure $current) use ($component, $mode, $value) {
            // An hourly salary's Basic is its rate x the hours; the Basic
            // figure on it is never paid, so raising it would change nothing.
            if ($current->isHourly() && $component->system_code === SalaryComponent::BASIC) {
                return null;
            }

            $lines = $current->lines->mapWithKeys(fn (StaffSalaryStructureLine $l) => [$l->component_id => $l->value])->all();

            if (! array_key_exists($component->id, $lines)) {
                return null;
            }

            $old = Rupees::of($lines[$component->id]);
            $lines[$component->id] = Rupees::money($mode === 'percent'
                ? Rupees::round(Rupees::add($old, Rupees::percent($old, $value)))
                : Rupees::round(Rupees::add($old, $value)));

            return [$this->attributesOf($current), $lines];
        });
    }

    /**
     * Give the raise: a new version from $from for every staff member the
     * preview did not skip.
     *
     * @param  array<string, mixed>  $spec
     * @return array{applied: int, skipped: int, difference: string}
     */
    public function applyRaise(array $spec, CarbonInterface|string $from): array
    {
        $from = $this->day($from);

        return DB::transaction(function () use ($spec, $from) {
            $preview = $this->previewRaise($spec, $from);
            [$component, $mode, $value] = $this->raiseSpec($spec);
            $what = $mode === 'percent' ? "{$component->name} +{$value}%" : "{$component->name} +₹{$value}";

            $applied = $this->applyRows($preview['rows'], $from, "Raise: {$what}");

            $this->activity->log(
                ActivityLog::UPDATED,
                "Raised salaries ({$what}) for {$applied} staff from ".$from->format('d/m/Y'),
                $component,
                ['monthly gross' => ['from' => $preview['totals']['gross_before'], 'to' => $preview['totals']['gross_after']]],
            );

            return ['applied' => $applied, 'skipped' => $preview['totals']['skipped'], 'difference' => $preview['totals']['difference']];
        });
    }

    // ===================================================================== settings

    /**
     * Save the payroll settings from a date, through PayrollSettingsService,
     * and log what moved.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveSettings(array $data, CarbonInterface|string $from): PayrollSetting
    {
        $from = $this->day($from);
        $before = $this->settings->on($from);
        $beforeValues = collect(PayrollSettingsService::DEFAULTS)->keys()->mapWithKeys(fn (string $k) => [$k => $before->getAttribute($k)])->all();

        $saved = $this->settings->save($data, $from);

        $changes = [];

        foreach ($beforeValues as $key => $was) {
            $now = $saved->getAttribute($key);

            if ((string) $was !== (string) $now) {
                $changes[$key] = ['from' => $was, 'to' => $now];
            }
        }

        $this->activity->log(ActivityLog::UPDATED, 'Saved the payroll settings from '.$from->format('d/m/Y'), $saved, $changes, 'Payroll settings');

        return $saved;
    }

    // ===================================================================== starting

    /**
     * The components a school starts with (§4.1), added where missing: by
     * system code, or by name for the ones without one. Safe to run again.
     *
     * @return int how many were added
     */
    public function seedDefaults(): int
    {
        return DB::transaction(function () {
            $existing = SalaryComponent::query()->get();
            $byCode = $existing->whereNotNull('system_code')->keyBy('system_code');
            $names = $existing->map(fn (SalaryComponent $c) => mb_strtolower($c->name))->all();
            $added = 0;

            foreach (SalaryComponent::DEFAULTS as $row) {
                $bases = $row['bases'];
                unset($row['bases']);

                $code = $row['system_code'];

                if ($code !== null ? $byCode->has($code) : in_array(mb_strtolower($row['name']), $names, true)) {
                    continue;
                }

                $component = SalaryComponent::create([...$row, 'is_active' => true, 'created_by' => auth()->id(), 'updated_by' => auth()->id()]);
                $added++;

                if ($code !== null) {
                    $byCode->put($code, $component);
                }

                foreach ($bases as $baseCode) {
                    $base = $byCode->get($baseCode);

                    if ($base !== null) {
                        SalaryComponentBase::create(['component_id' => $component->id, 'base_component_id' => $base->id]);
                    }
                }
            }

            if ($added > 0) {
                $this->activity->log(ActivityLog::CREATED, "Added the usual salary components ({$added})");
            }

            return $added;
        });
    }

    /**
     * The first salary of every working staff member who has a gross salary
     * on their record and no salary version yet (§4.7): all of it as Basic,
     * from the day they joined or the session's start, whichever is later.
     * PF and ESI are switched on for those with a UAN / ESI number. Safe to
     * run again: anybody with a version is left alone.
     *
     * @return int how many staff were given one
     */
    public function seedFromGrossSalary(): int
    {
        $this->seedDefaults();

        $basic = SalaryComponent::query()->where('system_code', SalaryComponent::BASIC)->first();

        if ($basic === null || ! $basic->is_active || $basic->calc !== SalaryComponent::CALC_FIXED) {
            throw new DomainRefusal(__('Basic is switched off or is not a fixed amount, so the staff record’s gross cannot be used as Basic. Set Basic to fixed rupees first.'));
        }

        $sessionStart = app(SchoolContext::class)->session()?->starts_on;
        $count = 0;

        $candidates = Staff::query()
            ->where('status', 'ACTIVE')
            ->whereNotNull('gross_salary')
            ->where('gross_salary', '>', 0)
            ->whereDoesntHave('salaryStructures')
            ->orderBy('id')
            ->get();

        foreach ($candidates as $staff) {
            $from = $staff->joined_on !== null ? $staff->joined_on->copy() : ($sessionStart?->copy() ?? now()->startOfMonth());

            if ($sessionStart !== null && $from->lt($sessionStart)) {
                $from = $sessionStart->copy();
            }

            DB::transaction(function () use ($staff, $basic, $from, &$count) {
                // Read again under the lock: two presses must not give two versions.
                Staff::query()->whereKey($staff->id)->lockForUpdate()->first();

                if (StaffSalaryStructure::query()->where('staff_id', $staff->id)->exists()) {
                    return;
                }

                $this->writeVersion($staff, [
                    'template_id' => null,
                    'gross' => Rupees::money($staff->gross_salary),
                    'attendance_deduction' => true,
                    'pf_applicable' => filled($staff->pf_uan),
                    'esi_applicable' => filled($staff->esi_number),
                    'pt_applicable' => true,
                ], [$basic->id => Rupees::money($staff->gross_salary)], $from, null, 'From the staff record’s gross salary');

                $count++;
            });
        }

        return $count;
    }

    // ==================================================================== internals

    /**
     * Write one version - new, or replacing the unlocked one of the same date.
     *
     * @param  array<string, mixed>  $attributes  template_id, gross (stated), flags
     * @param  array<int, ?string>  $lines
     */
    private function writeVersion(Staff $staff, array $attributes, array $lines, Carbon $from, ?StaffSalaryStructure $current, ?string $note): StaffSalaryStructure
    {
        $this->checkHourlyBasic($attributes, $lines);
        $attributes['gross'] = $this->grossFor($lines, $attributes['gross'] ?? null, $from);
        $this->checkWorksOut($lines, $attributes['gross']);

        $template = $attributes['template_id'] === null ? null : SalaryTemplate::query()->with('lines')->find($attributes['template_id']);
        $overrides = $this->overrides($lines, $template);

        $sameDate = $current !== null && $current->effective_from->isSameDay($from) ? $current : null;

        $this->lastWriteUnchanged = false;

        if ($current !== null && $this->signature($attributes, $lines) === $this->signature($this->attributesOf($current), $this->linesOf($current))) {
            $this->lastWriteUnchanged = true;

            return $current;
        }

        if ($sameDate !== null && $this->versionIsLocked($sameDate)) {
            throw DomainRefusal::forField('from', __('The salary from :date has already been paid on an approved sheet, so it cannot be changed. Save the change from a later date.', ['date' => $from->format('d/m/Y')]));
        }

        $before = $current === null ? [] : $this->structureFacts($current);
        $note = $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 255);

        $values = [
            'staff_id' => $staff->id,
            'template_id' => $attributes['template_id'],
            'effective_from' => $from->toDateString(),
            'gross' => $attributes['gross'],
            'pay_basis' => $attributes['pay_basis'] ?? StaffSalaryStructure::PAY_MONTHLY,
            'hourly_rate' => $attributes['hourly_rate'] ?? null,
            'attendance_deduction' => (bool) $attributes['attendance_deduction'],
            'pf_applicable' => (bool) $attributes['pf_applicable'],
            'esi_applicable' => (bool) $attributes['esi_applicable'],
            'pt_applicable' => (bool) $attributes['pt_applicable'],
            'note' => $note,
            'created_by' => auth()->id(),
        ];

        if ($sameDate !== null) {
            // Replaced in place, keeping its id: a draft sheet worked out on
            // it still points at it, and is rebuilt before it is approved.
            $sameDate->fill($values)->save();
            StaffSalaryStructureLine::query()->where('structure_id', $sameDate->id)->delete();
            $structure = $sameDate;
        } else {
            $structure = StaffSalaryStructure::create($values);
        }

        foreach ($lines as $componentId => $value) {
            StaffSalaryStructureLine::create([
                'structure_id' => $structure->id,
                'component_id' => $componentId,
                'value' => $value,
                'is_override' => in_array($componentId, $overrides, true),
            ]);
        }

        $structure->load('lines');
        $after = $this->structureFacts($structure);

        $this->activity->log(
            $sameDate !== null ? ActivityLog::UPDATED : ActivityLog::CREATED,
            ($sameDate !== null ? 'Changed' : 'Set')." the salary of {$staff->fullName()} from ".$from->format('d/m/Y').($note ? " ({$note})" : ''),
            $structure,
            $this->changes($before, $after),
            $staff->fullName(),
        );

        // The staff record's gross is payroll's, so the two never disagree.
        $this->syncGrossSalary($staff);

        return $structure;
    }

    /**
     * The flags and stated gross of a version being saved: what was asked
     * for, else what the version in force says, else the defaults.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function structureAttributes(Staff $staff, array $data, ?StaffSalaryStructure $current): array
    {
        $templateId = $data['template_id'] ?? null;
        $templateId = $templateId === '' || $templateId === null ? null : (int) $templateId;

        if ($templateId !== null && ! SalaryTemplate::query()->whereKey($templateId)->exists()) {
            throw DomainRefusal::forField('template_id', __('That template is not on the list.'));
        }

        $gross = $data['gross'] ?? null;
        $gross = is_string($gross) ? str_replace([',', '₹', ' '], '', $gross) : $gross;

        if ($gross !== null && $gross !== '' && (! is_numeric($gross) || Rupees::cmp($gross, '0') < 0 || Rupees::cmp($gross, self::MAX_RUPEES) > 0)) {
            throw DomainRefusal::forField('gross', __('The gross salary must be an amount in rupees.'));
        }

        $basis = $data['pay_basis'] ?? null;
        $basis = $basis === null || $basis === '' ? ($current->pay_basis ?? StaffSalaryStructure::PAY_MONTHLY) : (string) $basis;

        if (! in_array($basis, StaffSalaryStructure::PAY_BASES, true)) {
            throw DomainRefusal::forField('pay_basis', __('Choose whether this person is paid by the month or by the hour.'));
        }

        $rate = null;

        if ($basis === StaffSalaryStructure::PAY_HOURLY) {
            $rate = array_key_exists('hourly_rate', $data) ? $data['hourly_rate'] : $current?->hourly_rate;
            $rate = is_string($rate) ? str_replace([',', '₹', ' '], '', $rate) : $rate;

            if ($rate === null || $rate === '' || ! is_numeric($rate) || Rupees::cmp($rate, '0') < 0 || Rupees::cmp($rate, self::MAX_RUPEES) > 0) {
                throw DomainRefusal::forField('hourly_rate', __('Type the hourly rate in rupees, 0 or more.'));
            }

            $rate = Rupees::money($rate);
        }

        $flag = fn (string $key, bool $default) => array_key_exists($key, $data) && $data[$key] !== null
            ? (bool) $data[$key]
            : ($current !== null ? (bool) $current->getAttribute($key) : $default);

        return [
            'template_id' => $templateId,
            'gross' => $gross === null || $gross === '' ? null : Rupees::money($gross),
            'pay_basis' => $basis,
            'hourly_rate' => $rate,
            'attendance_deduction' => $flag('attendance_deduction', true),
            'pf_applicable' => $flag('pf_applicable', filled($staff->pf_uan)),
            'esi_applicable' => $flag('esi_applicable', filled($staff->esi_number)),
            'pt_applicable' => $flag('pt_applicable', true),
        ];
    }

    /**
     * Lines checked against their components: the system-worked ones (PF,
     * ESI, PT) and switched-off ones dropped, every value in range for how
     * its component is worked out.
     *
     * @param  array<int|string, mixed>  $lines
     * @return array<int, ?string>
     */
    private function normaliseLines(array $lines): array
    {
        $components = SalaryComponent::query()->get()->keyBy('id');
        $clean = [];

        foreach ($lines as $id => $value) {
            $component = $components->get((int) $id);

            if ($component === null) {
                throw DomainRefusal::forField("lines.{$id}", __('A salary component on this salary is not on the list any more. Reload the page.'));
            }

            if (! $component->is_active || $component->isStatutory()) {
                continue;
            }

            $value = is_string($value) ? str_replace([',', '₹', ' ', '%'], '', $value) : $value;
            $value = $value === '' ? null : $value;

            if ($value !== null && ! is_numeric($value)) {
                throw DomainRefusal::forField("lines.{$id}", __('The figure for :name is not a number.', ['name' => $component->name]));
            }

            switch ($component->calc) {
                case SalaryComponent::CALC_FIXED:
                    $value = Rupees::of($value);

                    if (Rupees::cmp($value, '0') < 0 || Rupees::cmp($value, self::MAX_RUPEES) > 0) {
                        throw DomainRefusal::forField("lines.{$id}", __(':name must be an amount in rupees, not below zero.', ['name' => $component->name]));
                    }

                    $value = Rupees::money($value);
                    break;

                case SalaryComponent::CALC_PERCENT_OF:
                case SalaryComponent::CALC_PERCENT_OF_GROSS:
                    // Empty: the component's own percent applies (§16.4).
                    if ($value !== null && (Rupees::cmp($value, '0') < 0 || Rupees::cmp($value, self::MAX_PERCENT) > 0)) {
                        throw DomainRefusal::forField("lines.{$id}", __('The percent for :name must be from 0 to 999.', ['name' => $component->name]));
                    }

                    $value = $value === null ? null : bcadd(Rupees::of($value), '0', 3);
                    break;

                case SalaryComponent::CALC_SLAB:
                    // Worked out from the slab; nothing to keep.
                    $value = null;
                    break;

                default: // manual: an amount typed each month, this is its default
                    if ($value !== null && Rupees::cmp($value, '0') < 0) {
                        throw DomainRefusal::forField("lines.{$id}", __(':name cannot be less than zero.', ['name' => $component->name]));
                    }

                    $value = $value === null ? null : Rupees::money($value);
            }

            $clean[(int) $id] = $value;
        }

        ksort($clean);

        return $clean;
    }

    /**
     * The stated gross a version keeps: as typed when an earning is a
     * percent of it, otherwise the full monthly gross its lines add up to.
     *
     * @param  array<int, ?string>  $lines
     */
    private function grossFor(array $lines, ?string $stated, CarbonInterface $on): string
    {
        $components = SalaryComponent::query()->whereIn('id', array_keys($lines))->get();

        $needsStated = $components->contains(fn (SalaryComponent $c) => $c->is_active && $c->isEarning() && $c->calc === SalaryComponent::CALC_PERCENT_OF_GROSS);

        if ($needsStated) {
            if ($stated === null || Rupees::isZero($stated)) {
                throw DomainRefusal::forField('gross', __('Some earnings here are a percent of the gross, so type the gross salary.'));
            }

            return Rupees::money($stated);
        }

        $probe = new StaffSalaryStructure(['gross' => '0', 'pf_applicable' => false, 'esi_applicable' => false, 'pt_applicable' => false]);
        $probe->setRelation('lines', $this->lineModels($lines));

        return $this->calculator->compute($probe, $this->settings->on($on), '1', [], $on)['gross_full'];
    }

    /**
     * Refuse lines the calculator cannot work out - a percent loop, a
     * percent of a deduction - before they are saved, not on payday.
     *
     * @param  array<int, ?string>  $lines
     */
    private function checkWorksOut(array $lines, string $gross): void
    {
        $probe = new StaffSalaryStructure(['gross' => $gross, 'pf_applicable' => true, 'esi_applicable' => true, 'pt_applicable' => true]);
        $probe->setRelation('lines', $this->lineModels($lines));

        $this->calculator->compute($probe, $this->settings->on(now()), '1', [], now());
    }

    /**
     * An hourly salary is paid as Basic (rate x hours, SalaryCalculator), so
     * it must carry a Basic line - any figure; the sheet replaces it - and
     * Basic must be an active earning that is not typed each month.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, ?string>  $lines
     */
    private function checkHourlyBasic(array $attributes, array $lines): void
    {
        if (($attributes['pay_basis'] ?? StaffSalaryStructure::PAY_MONTHLY) !== StaffSalaryStructure::PAY_HOURLY) {
            return;
        }

        $basic = SalaryComponent::query()->where('system_code', SalaryComponent::BASIC)->first();

        if ($basic === null || ! $basic->is_active || ! $basic->isEarning() || $basic->isManual()) {
            throw DomainRefusal::forField('pay_basis', __('Pay by the hour is paid as Basic, but Basic is switched off or typed each month. Set Basic up under Components first.'));
        }

        if (! array_key_exists($basic->id, $lines)) {
            throw DomainRefusal::forField('pay_basis', __('Pay by the hour is paid as Basic: tick Basic on this salary. Its figure does not matter; the sheet pays the rate times the hours.'));
        }
    }

    /**
     * The components whose value is not the template's ("Template se
     * alag"). Basic is the person's own and is never one of them.
     *
     * @param  array<int, ?string>  $lines
     * @return list<int>
     */
    private function overrides(array $lines, ?SalaryTemplate $template): array
    {
        if ($template === null) {
            return [];
        }

        $personal = $this->personalIds();
        $given = $template->lines->mapWithKeys(fn (SalaryTemplateLine $l) => [$l->component_id => $l->value])->all();
        $out = [];

        foreach ($lines as $id => $value) {
            if (in_array($id, $personal, true)) {
                continue;
            }

            if (! array_key_exists($id, $given) || ! $this->sameValue($given[$id], $value)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * A version rebuilt from a template: the template's lines, with the
     * person's Basic, stated gross and own lines kept.
     *
     * @return array{0: array<string, mixed>, 1: array<int, ?string>}
     */
    private function fromTemplate(StaffSalaryStructure $current, SalaryTemplate $template): array
    {
        $personal = $this->personalIds();
        $active = SalaryComponent::query()->where('is_active', true)->pluck('id')->all();
        $lines = [];

        foreach ($template->lines as $line) {
            if (in_array($line->component_id, $active, true)) {
                $lines[$line->component_id] = $line->value === null ? null : (string) $line->value;
            }
        }

        foreach ($current->lines as $line) {
            if (($line->is_override || in_array($line->component_id, $personal, true)) && in_array($line->component_id, $active, true)) {
                $lines[$line->component_id] = $line->value === null ? null : (string) $line->value;
            }
        }

        ksort($lines);

        return [[...$this->attributesOf($current), 'template_id' => $template->id], $this->normaliseLines($lines)];
    }

    /**
     * Staff by staff: the version in force on $from, and what $change makes
     * of it. A row is skipped, with the reason, when the person has a later
     * version (it would not carry the change) or their same-date version is
     * already paid on.
     *
     * @param  Collection<int, Staff>  $staff
     * @param  callable(StaffSalaryStructure): ?array{0: array<string, mixed>, 1: array<int, ?string>}  $change
     * @return array{rows: list<array<string, mixed>>, totals: array{staff: int, changed: int, skipped: int, gross_before: string, gross_after: string, difference: string}}
     */
    private function preview(Collection $staff, Carbon $from, callable $change): array
    {
        $current = $this->structuresOn($staff->pluck('id'), $from);
        $later = StaffSalaryStructure::query()
            ->whereIn('staff_id', $staff->pluck('id'))
            ->whereDate('effective_from', '>', $from->toDateString())
            ->selectRaw('staff_id, MIN(effective_from) AS next_from')
            ->groupBy('staff_id')
            ->pluck('next_from', 'staff_id');

        $rows = [];
        $totals = ['staff' => 0, 'changed' => 0, 'skipped' => 0, 'gross_before' => '0', 'gross_after' => '0', 'difference' => '0'];

        foreach ($staff as $person) {
            $structure = $current->get($person->id);

            if ($structure === null) {
                continue;
            }

            $proposal = $change($structure);

            if ($proposal === null) {
                continue;
            }

            [$attributes, $lines] = $proposal;
            $row = [
                'staff_id' => $person->id,
                'name' => $person->fullName(),
                'employee_code' => $person->employee_code,
                'structure_id' => $structure->id,
                'attributes' => $attributes,
                'lines' => $lines,
                'gross_before' => '0.00',
                'gross_after' => '0.00',
                'net_before' => '0.00',
                'net_after' => '0.00',
                'difference' => '0.00',
                'changed' => false,
                'error' => null,
            ];

            try {
                $before = $this->figures($structure, $from);
                $this->checkHourlyBasic($attributes, $lines);
                $attributes['gross'] = $this->grossFor($lines, $attributes['gross'] ?? null, $from);
                $after = $this->figures($this->unsaved($person, $attributes, $lines), $from);

                $row['gross_before'] = $before['gross'];
                $row['net_before'] = $before['net'];
                $row['gross_after'] = $after['gross'];
                $row['net_after'] = $after['net'];
                $row['difference'] = Rupees::money(Rupees::sub($after['gross'], $before['gross']));
                $row['attributes'] = $attributes;
                $row['changed'] = $this->signature($attributes, $lines) !== $this->signature($this->attributesOf($structure), $this->linesOf($structure));

                if ($later->has($person->id)) {
                    $row['error'] = __('Has a salary change from :date, after this date. Change that one on its own.', ['date' => Carbon::parse($later->get($person->id))->format('d/m/Y')]);
                } elseif ($row['changed'] && $structure->effective_from->isSameDay($from) && $this->versionIsLocked($structure)) {
                    $row['error'] = __('The salary from this date is already paid on an approved sheet. Choose a later date.');
                }
            } catch (DomainRefusal $refusal) {
                $row['error'] = $refusal->getMessage();
            }

            $totals['staff']++;

            if ($row['error'] !== null) {
                $totals['skipped']++;
            } elseif ($row['changed']) {
                $totals['changed']++;
                $totals['gross_before'] = Rupees::add($totals['gross_before'], $row['gross_before']);
                $totals['gross_after'] = Rupees::add($totals['gross_after'], $row['gross_after']);
            }

            $rows[] = $row;
        }

        $totals['difference'] = Rupees::money(Rupees::sub($totals['gross_after'], $totals['gross_before']));
        $totals['gross_before'] = Rupees::money($totals['gross_before']);
        $totals['gross_after'] = Rupees::money($totals['gross_after']);

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Write the preview's changed, not-skipped rows as versions.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function applyRows(array $rows, Carbon $from, string $note): int
    {
        $applied = 0;
        $staff = Staff::query()->whereIn('id', array_column($rows, 'staff_id'))->get()->keyBy('id');

        foreach ($rows as $row) {
            if ($row['error'] !== null || ! $row['changed'] || ! $staff->has($row['staff_id'])) {
                continue;
            }

            $person = $staff->get($row['staff_id']);
            Staff::query()->whereKey($person->id)->lockForUpdate()->first();

            $this->writeVersion($person, $row['attributes'], $row['lines'], $from, $this->structureOn($person, $from), $note);
            $applied++;
        }

        return $applied;
    }

    /**
     * Staff a salary from $from can be for: working, and not gone before it.
     *
     * @return Collection<int, Staff>
     */
    private function staffPaidOn(Carbon $from): Collection
    {
        return Staff::query()
            ->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('left_on')->orWhereDate('left_on', '>=', $from->toDateString()))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();
    }

    /** @return Collection<int, Staff> */
    private function staffOnTemplate(SalaryTemplate $template, Carbon $from): Collection
    {
        $staff = $this->staffPaidOn($from);
        $on = $this->structuresOn($staff->pluck('id'), $from);

        return $staff->filter(fn (Staff $s) => (int) ($on->get($s->id)?->template_id) === $template->id)->values();
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{0: SalaryComponent, 1: string, 2: string}
     */
    private function raiseSpec(array $spec): array
    {
        $component = SalaryComponent::query()->find((int) ($spec['component_id'] ?? 0));

        if ($component === null || ! $component->is_active || ! $component->isEarning() || $component->calc !== SalaryComponent::CALC_FIXED) {
            throw DomainRefusal::forField('component_id', __('Choose an earning paid in fixed rupees, such as Basic.'));
        }

        $mode = (string) ($spec['mode'] ?? 'percent');

        if (! in_array($mode, ['percent', 'amount'], true)) {
            throw DomainRefusal::forField('mode', __('Choose a raise by percent or by rupees.'));
        }

        $value = is_string($spec['value'] ?? null) ? str_replace([',', '₹', ' ', '%'], '', $spec['value']) : ($spec['value'] ?? null);

        if ($value === null || $value === '' || ! is_numeric($value) || Rupees::cmp($value, '0') <= 0
            || ($mode === 'percent' && Rupees::cmp($value, '100') > 0)) {
            throw DomainRefusal::forField('value', $mode === 'percent'
                ? __('Type the raise as a percent above 0 and up to 100.')
                : __('Type the raise as an amount in rupees above 0.'));
        }

        return [$component, $mode, Rupees::of($value)];
    }

    /** @return array<string, mixed> */
    private function attributesOf(StaffSalaryStructure $s): array
    {
        return [
            'template_id' => $s->template_id,
            'gross' => Rupees::money($s->gross),
            'pay_basis' => $s->pay_basis ?? StaffSalaryStructure::PAY_MONTHLY,
            'hourly_rate' => $s->hourly_rate === null ? null : Rupees::money($s->hourly_rate),
            'attendance_deduction' => (bool) $s->attendance_deduction,
            'pf_applicable' => (bool) $s->pf_applicable,
            'esi_applicable' => (bool) $s->esi_applicable,
            'pt_applicable' => (bool) $s->pt_applicable,
        ];
    }

    /** @return array<int, ?string> */
    private function linesOf(StaffSalaryStructure $s): array
    {
        $lines = $s->lines->mapWithKeys(fn (StaffSalaryStructureLine $l) => [$l->component_id => $l->value === null ? null : (string) $l->value])->all();
        ksort($lines);

        return $lines;
    }

    /**
     * What a version says, as one string - to tell "nothing changed".
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, ?string>  $lines
     */
    private function signature(array $attributes, array $lines): string
    {
        ksort($lines);

        return json_encode([
            (int) ($attributes['template_id'] ?? 0),
            Rupees::money($attributes['gross'] ?? '0'),
            (string) ($attributes['pay_basis'] ?? StaffSalaryStructure::PAY_MONTHLY),
            ($attributes['hourly_rate'] ?? null) === null ? null : Rupees::money($attributes['hourly_rate']),
            (bool) $attributes['attendance_deduction'], (bool) $attributes['pf_applicable'],
            (bool) $attributes['esi_applicable'], (bool) $attributes['pt_applicable'],
            array_map(fn ($v) => $v === null ? null : bcadd(Rupees::of($v), '0', 3), $lines),
        ]) ?: '';
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, ?string>  $lines
     */
    private function unsaved(Staff $staff, array $attributes, array $lines): StaffSalaryStructure
    {
        $s = new StaffSalaryStructure([
            'staff_id' => $staff->id,
            'template_id' => $attributes['template_id'] ?? null,
            'gross' => $attributes['gross'] ?? '0',
            'pay_basis' => $attributes['pay_basis'] ?? StaffSalaryStructure::PAY_MONTHLY,
            'hourly_rate' => $attributes['hourly_rate'] ?? null,
            'attendance_deduction' => (bool) ($attributes['attendance_deduction'] ?? true),
            'pf_applicable' => (bool) ($attributes['pf_applicable'] ?? false),
            'esi_applicable' => (bool) ($attributes['esi_applicable'] ?? false),
            'pt_applicable' => (bool) ($attributes['pt_applicable'] ?? false),
        ]);
        $s->setRelation('lines', $this->lineModels($lines));

        return $s;
    }

    /**
     * @param  array<int, ?string>  $lines
     * @return \Illuminate\Database\Eloquent\Collection<int, StaffSalaryStructureLine>
     */
    private function lineModels(array $lines): \Illuminate\Database\Eloquent\Collection
    {
        return new \Illuminate\Database\Eloquent\Collection(
            collect($lines)->map(fn ($value, $id) => new StaffSalaryStructureLine(['component_id' => (int) $id, 'value' => $value]))->values()->all(),
        );
    }

    /** @return list<int> the components that are a person's own figure, not the template's */
    private function personalIds(): array
    {
        return SalaryComponent::query()
            ->where('system_code', SalaryComponent::BASIC)
            ->where('calc', SalaryComponent::CALC_FIXED)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function sameValue(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return Rupees::cmp($a, $b) === 0;
    }

    /**
     * A component's kind and way of working out are fixed once anything
     * names it, and always for the statutory and sheet-typed ones.
     */
    private function guardKindAndCalc(SalaryComponent $component, string $kind, string $calc): void
    {
        $locked = in_array($component->system_code, [...SalaryComponent::STATUTORY, SalaryComponent::TDS, SalaryComponent::ADVANCE], true);

        if ($kind !== $component->kind && ($locked || $component->system_code !== null || $this->componentInUse($component))) {
            throw DomainRefusal::forField('kind', __(':name is already in use, so it stays :kind. Switch it off and add a new component instead.', [
                'name' => $component->name,
                'kind' => $component->isEarning() ? __('an earning') : __('a deduction'),
            ]));
        }

        if ($calc !== $component->calc && ($locked || $this->namedByASalary($component))) {
            throw DomainRefusal::forField('calc', $locked
                ? __(':name is worked out by the system; how it is worked out cannot change.', ['name' => $component->name])
                : __(':name is already on a template or a salary, so how it is worked out cannot change - the figures saved would mean something else. Switch it off and add a new component instead.', ['name' => $component->name]));
        }
    }

    private function namedByASalary(SalaryComponent $component): bool
    {
        return SalaryTemplateLine::query()->where('component_id', $component->id)->exists()
            || StaffSalaryStructureLine::query()->where('component_id', $component->id)->exists();
    }

    /**
     * Save what a percent_of component is a percent of, refusing a base that
     * is itself, worked out separately, or would make a loop.
     *
     * @param  list<int>  $baseIds
     */
    private function syncBases(SalaryComponent $component, array $baseIds): void
    {
        $all = SalaryComponent::query()->with('bases')->get()->keyBy('id');

        foreach ($baseIds as $id) {
            $base = $all->get($id);

            if ($base === null || $id === $component->id) {
                throw DomainRefusal::forField('bases', __('A component cannot be a percent of itself.'));
            }

            if ($base->isStatutory() || $base->isManual() || $base->calc === SalaryComponent::CALC_SLAB) {
                throw DomainRefusal::forField('bases', __(':base is worked out separately, so nothing can be a percent of it.', ['base' => $base->name]));
            }

            if ($component->isEarning() && $base->isDeduction()) {
                throw DomainRefusal::forField('bases', __('An earning cannot be a percent of :base, a deduction.', ['base' => $base->name]));
            }
        }

        if ($component->calc === SalaryComponent::CALC_PERCENT_OF && $baseIds === [] && $component->system_code !== SalaryComponent::PF) {
            throw DomainRefusal::forField('bases', __('Tick what this is a percent of - Basic, for instance.'));
        }

        // A loop: following the bases from any chosen base leads back here.
        $graph = $all->map(fn (SalaryComponent $c) => $c->bases->pluck('id')->map(fn ($i) => (int) $i)->all())->all();
        $graph[$component->id] = $baseIds;

        $seen = [];
        $stack = $baseIds;

        while ($stack !== []) {
            $next = array_pop($stack);

            if ($next === $component->id) {
                throw DomainRefusal::forField('bases', __('These bases make a loop back to :name. Choose others.', ['name' => $component->name]));
            }

            if (isset($seen[$next])) {
                continue;
            }

            $seen[$next] = true;
            array_push($stack, ...($graph[$next] ?? []));
        }

        SalaryComponentBase::query()->where('component_id', $component->id)->delete();

        foreach ($baseIds as $id) {
            SalaryComponentBase::create(['component_id' => $component->id, 'base_component_id' => $id]);
        }
    }

    /**
     * @param  list<array{from?: mixed, to?: mixed, amount?: mixed}>  $bands
     * @return list<array{from: string, to: ?string, amount: string}>
     */
    private function validatedBands(array $bands): array
    {
        $rows = [];

        foreach (array_values($bands) as $i => $band) {
            $clean = fn ($v) => is_string($v) ? str_replace([',', '₹', ' '], '', $v) : $v;
            $from = $clean($band['from'] ?? null);
            $to = $clean($band['to'] ?? null);
            $amount = $clean($band['amount'] ?? null);

            if (($from === null || $from === '') && ($to === null || $to === '') && ($amount === null || $amount === '')) {
                continue; // a blank row left on the form
            }

            $n = $i + 1;

            foreach (['from' => $from, 'amount' => $amount] as $what => $value) {
                if ($value === null || $value === '' || ! is_numeric($value) || Rupees::cmp($value, '0') < 0) {
                    throw DomainRefusal::forField("bands.{$i}.{$what}", __('Band :n: “from” and the amount must be rupees, 0 or more.', ['n' => $n]));
                }
            }

            if ($to !== null && $to !== '' && (! is_numeric($to) || Rupees::cmp($to, $from) < 0)) {
                throw DomainRefusal::forField("bands.{$i}.to", __('Band :n: “up to” must be at least “from”, or empty for “and above”.', ['n' => $n]));
            }

            $rows[] = ['from' => Rupees::money($from), 'to' => $to === null || $to === '' ? null : Rupees::money($to), 'amount' => Rupees::money($amount)];
        }

        if ($rows === []) {
            throw DomainRefusal::forField('bands', __('Add at least one band. A band from 0 with amount 0 means nothing is cut.'));
        }

        usort($rows, fn ($a, $b) => Rupees::cmp($a['from'], $b['from']));

        for ($i = 1; $i < count($rows); $i++) {
            $prev = $rows[$i - 1];

            if ($prev['to'] === null || Rupees::cmp($rows[$i]['from'], $prev['to']) <= 0) {
                throw DomainRefusal::forField('bands', __('The bands overlap: :a and :b. Each band must start above where the one before it ends.', [
                    'a' => Rupees::money($prev['from']).'–'.($prev['to'] === null ? '…' : Rupees::money($prev['to'])),
                    'b' => Rupees::money($rows[$i]['from']),
                ]));
            }
        }

        return $rows;
    }

    private function optionalNumber(mixed $value, string $field, string $min, string $max, string $message): ?string
    {
        $value = is_string($value) ? str_replace([',', '₹', ' ', '%'], '', $value) : $value;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || Rupees::cmp($value, $min) < 0 || Rupees::cmp($value, $max) > 0) {
            throw DomainRefusal::forField($field, $message);
        }

        return Rupees::of($value);
    }

    private function day(CarbonInterface|string $date): Carbon
    {
        if ($date instanceof CarbonInterface) {
            return Carbon::parse($date->toDateString())->startOfDay();
        }

        if (trim($date) === '') {
            throw DomainRefusal::forField('from', __('Choose the date this applies from.'));
        }

        try {
            return Carbon::parse($date)->startOfDay();
        } catch (InvalidArgumentException|InvalidFormatException) {
            throw DomainRefusal::forField('from', __('Choose the date this applies from.'));
        }
    }

    // -------------------------------------------------------------- log facts

    /** @return array<string, mixed> */
    private function componentFacts(SalaryComponent $c): array
    {
        return [
            'name' => $c->name,
            'short name' => $c->short_name,
            'kind' => $c->kind,
            'calc' => $c->calc,
            'percent' => $c->percent,
            'max amount' => $c->max_amount,
            'cut for days not paid' => (bool) $c->prorate,
            'counts for PF' => (bool) $c->counts_for_pf,
            'counts for ESI' => (bool) $c->counts_for_esi,
            'taxable' => (bool) $c->taxable,
            'percent of' => $c->bases->pluck('name')->implode(' + ') ?: null,
            'accounts ledger' => $c->ledger_id === null ? null : (Ledger::withTrashed()->whereKey($c->ledger_id)->value('name') ?? "#{$c->ledger_id}"),
        ];
    }

    /** @return array<string, mixed> */
    private function templateFacts(SalaryTemplate $t): array
    {
        $names = SalaryComponent::query()->pluck('name', 'id');
        $facts = ['name' => $t->name];

        foreach ($t->lines as $line) {
            $facts[(string) ($names[$line->component_id] ?? "#{$line->component_id}")] = $line->value;
        }

        return $facts;
    }

    /** @return array<string, mixed> */
    private function structureFacts(StaffSalaryStructure $s): array
    {
        $names = SalaryComponent::query()->pluck('name', 'id');
        $facts = [
            'from' => $s->effective_from->toDateString(),
            'template' => $s->template_id === null ? null : SalaryTemplate::query()->whereKey($s->template_id)->value('name'),
            'gross' => Rupees::money($s->gross),
            'paid' => $s->isHourly() ? 'by the hour' : 'by the month',
            'hourly rate' => $s->hourly_rate === null ? null : Rupees::money($s->hourly_rate),
            'attendance deduction' => (bool) $s->attendance_deduction,
            'PF' => (bool) $s->pf_applicable,
            'ESI' => (bool) $s->esi_applicable,
            'PT' => (bool) $s->pt_applicable,
        ];

        foreach ($s->lines as $line) {
            $facts[(string) ($names[$line->component_id] ?? "#{$line->component_id}")] = $line->value === null ? null : (string) $line->value;
        }

        return $facts;
    }

    /**
     * {field: {from, to}} for what differs.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $was = $before[$key] ?? null;
            $now = $after[$key] ?? null;

            if ($was !== $now && (string) json_encode($was) !== (string) json_encode($now)) {
                $changes[$key] = ['from' => $was, 'to' => $now];
            }
        }

        return $changes;
    }
}
