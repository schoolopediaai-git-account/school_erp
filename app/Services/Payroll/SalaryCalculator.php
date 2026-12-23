<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollSetting;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentSlab;
use App\Models\Payroll\SalaryTemplate;
use App\Models\Payroll\StaffSalaryStructure;
use App\Support\Payroll\Rupees;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Works one staff member's month out from their salary structure (payroll
 * design §4, §5, §6, §16.2). Pure: it reads, it never writes.
 *
 * Every figure is a bcmath string. Each component is rounded to the whole
 * rupee (half up; ESI up, as the law has it), and the totals are sums of the
 * rounded components - so the payslip always adds up to what it prints.
 *
 * The order, and why:
 *
 *   1. Earnings - `fixed`, `percent_of_gross` (of the structure's stated
 *      gross) and `percent_of` in dependency order, so "DA = 17% of Basic"
 *      works whether Basic is fixed or a percent of gross. A loop
 *      (A is a percent of B, B of A) is refused. Each has a full amount (the
 *      whole month) and an earned amount: `prorate` earnings are cut by
 *      $ratio, the rest are paid in full.
 *   2. Earnings on a `slab`, looked up on the earned gross of step 1.
 *   3. Deductions - `fixed`, `percent_of` (of the earned amounts),
 *      `percent_of_gross` and `slab` (of the earned gross). Never prorated.
 *   4. Statutory: PF on the `counts_for_pf` earnings as earned, capped at the
 *      wage ceiling (employee and employer rate); ESI on the
 *      `counts_for_esi` earnings when the full gross is within the limit
 *      (rounded up); PT from its slab on the earned gross. Each only when the
 *      structure says it applies.
 *   5. Manual amounts typed on the sheet (TDS, a bonus), from $manual or,
 *      failing that, the structure line's value. ADVANCE comes from $manual
 *      only - the instalment PayrollRunService worked out from the staff
 *      member's open advances - never from the structure; 0 when not given.
 *
 * Hourly structures (§17 Phase 2A): Basic is hourly_rate x $hours, rounded
 * to the rupee, whatever Basic's own calc; $ratio is ignored (no day cut).
 * Everything else - other components, PF/ESI/PT - works as for anyone.
 *
 * `max_amount` caps both the full and the earned amount of any component.
 */
class SalaryCalculator
{
    /**
     * @param  string  $ratio  payable days / days in the month, 0 to 1 (bcmath, 6 dp)
     * @param  array<int, string|int|null>  $manual  component_id => amount typed on the sheet
     * @param  CarbonInterface|null  $on  the day slabs are read on - the run passes its period_end; today when null
     * @param  string|null  $hours  hours worked, for an hourly structure; ignored otherwise
     * @return array{
     *     lines: array<int, array{component_id: int, name: string, short_name: string, kind: string, calc: string, system_code: ?string, full: string, amount: string, is_manual: bool, sort_order: int}>,
     *     gross_full: string, gross_earned: string, deductions: string, net: string,
     *     employer_pf: string, employer_esi: string, pf_wage: string, esi_wage: string, esi_applicable: bool, ratio: string
     * }
     */
    public function compute(StaffSalaryStructure $s, PayrollSetting $settings, string $ratio = '1', array $manual = [], ?CarbonInterface $on = null, ?string $hours = null): array
    {
        $ratio = $this->checkedRatio($s->isHourly() ? '1' : $ratio);
        $on ??= now();

        $components = $this->components();
        $lines = $s->relationLoaded('lines') ? $s->lines : $s->lines()->get();

        // component_id => the structure's value for it; switched-off components are left out (§4.1).
        $values = [];

        foreach ($lines as $line) {
            $component = $components->get($line->component_id);

            if ($component !== null && $component->is_active) {
                $values[$component->id] = $line->value;
            }
        }

        // component_id => the whole month's amount, fixed from outside (hourly Basic).
        $fixedAmounts = [];

        if ($s->isHourly()) {
            $basic = $components->first(fn (SalaryComponent $c) => $c->is_active && $c->system_code === SalaryComponent::BASIC);

            if ($basic === null || ! $basic->isEarning() || $basic->isManual()) {
                throw new DomainRefusal(__('Pay by the hour needs the Basic salary component switched on: the hours are paid as Basic.'));
            }

            $values[$basic->id] = $s->hourly_rate;
            $fixedAmounts[$basic->id] = $this->hourlyPay($s, $hours);
        }

        foreach (array_keys($manual) as $id) {
            $component = $components->get((int) $id);

            if ($component === null || ! $component->is_active) {
                throw new DomainRefusal(__('An amount was typed for a salary component that is not in use.'));
            }

            if (! $component->isManual()) {
                throw new DomainRefusal(__(':name is worked out by the system and cannot be typed on the sheet.', ['name' => $component->name]));
            }
        }

        $full = [];
        $amount = [];

        // 1 and 2: earnings.
        $this->earnings($values, $components, Rupees::of($s->gross), $ratio, $on, $full, $amount, $fixedAmounts);

        $grossFullBefore = $this->sumOf($full, $components, SalaryComponent::KIND_EARNING);
        $grossEarnedBefore = $this->sumOf($amount, $components, SalaryComponent::KIND_EARNING);

        // 3: deductions of the structure's own.
        $resolving = [];

        foreach ($this->regular($values, $components, SalaryComponent::KIND_DEDUCTION) as $component) {
            $this->deduction($component, $values, $components, $grossFullBefore, $grossEarnedBefore, $on, $full, $amount, $resolving);
        }

        // 4: statutory.
        $employerPf = '0';
        $employerEsi = '0';
        $pfWage = '0';
        $esiWage = '0';
        $esiApplicable = false;
        $statutory = $components->filter(fn (SalaryComponent $c) => $c->is_active && $c->isStatutory())->keyBy('system_code');

        if ($s->pf_applicable && ($pf = $statutory->get(SalaryComponent::PF)) !== null) {
            $wageFull = $this->wage($full, $components, 'counts_for_pf');
            $pfWage = $this->wage($amount, $components, 'counts_for_pf');

            if ($settings->pf_wage_ceiling !== null && $settings->pf_wage_ceiling !== '') {
                $wageFull = Rupees::min($wageFull, $settings->pf_wage_ceiling);
                $pfWage = Rupees::min($pfWage, $settings->pf_wage_ceiling);
            }

            $full[$pf->id] = $this->capped($pf, Rupees::round(Rupees::percent($wageFull, $settings->pf_employee_rate)));
            $amount[$pf->id] = $this->capped($pf, Rupees::round(Rupees::percent($pfWage, $settings->pf_employee_rate)));
            $employerPf = Rupees::round(Rupees::percent($pfWage, $settings->pf_employer_rate));
        }

        if ($s->esi_applicable && ($esi = $statutory->get(SalaryComponent::ESI)) !== null
            && Rupees::cmp($grossFullBefore, $settings->esi_gross_limit) <= 0) {
            $esiApplicable = true;
            $wageFull = $this->wage($full, $components, 'counts_for_esi');
            $esiWage = $this->wage($amount, $components, 'counts_for_esi');

            $full[$esi->id] = $this->capped($esi, Rupees::ceil(Rupees::percent($wageFull, $settings->esi_employee_rate)));
            $amount[$esi->id] = $this->capped($esi, Rupees::ceil(Rupees::percent($esiWage, $settings->esi_employee_rate)));
            $employerEsi = Rupees::ceil(Rupees::percent($esiWage, $settings->esi_employer_rate));
        }

        if ($s->pt_applicable && ($pt = $statutory->get(SalaryComponent::PT)) !== null) {
            $full[$pt->id] = $this->capped($pt, $this->slab($pt, $grossFullBefore, $on));
            $amount[$pt->id] = $this->capped($pt, $this->slab($pt, $grossEarnedBefore, $on));
        }

        // 5: typed on the sheet.
        $manualIds = array_unique([
            ...array_keys(array_filter($values, fn ($v, int $id) => $components->get($id)->isManual(), ARRAY_FILTER_USE_BOTH)),
            ...array_map('intval', array_keys($manual)),
        ]);

        foreach ($manualIds as $id) {
            $component = $components->get($id);
            $typed = Rupees::round(match (true) {
                array_key_exists($id, $manual) => $this->amountTyped($component, $manual[$id]),
                $component->system_code === SalaryComponent::ADVANCE => '0', // never the structure's value
                default => Rupees::of($values[$id] ?? null),
            });

            if (Rupees::cmp($typed, '0') < 0) {
                throw new DomainRefusal(__(':name cannot be less than zero.', ['name' => $component->name]));
            }

            if ($component->max_amount !== null && Rupees::cmp($typed, $component->max_amount) > 0) {
                throw new DomainRefusal(__(':name cannot be more than :max.', ['name' => $component->name, 'max' => Rupees::money($component->max_amount)]));
            }

            $full[$id] = $typed;
            $amount[$id] = $typed;
        }

        return $this->result($full, $amount, $components, $manualIds, $ratio, $employerPf, $employerEsi, $pfWage, $esiWage, $esiApplicable);
    }

    /**
     * The gross-first path (§4.4): a template and the gross the school wants
     * to pay, broken into the template's earnings.
     *
     * When the template has Basic as a `fixed` earning, Basic is solved for -
     * the rupees that make the earnings add up to $gross, with DA, HRA and
     * the rest following from it. Otherwise the template's values stand as
     * they are (a percent-of-gross template). Whatever the earnings cannot
     * account for - fixed parts above the gross, caps - is `unallocated`, for
     * the screen to show, never silently dropped. Deductions keep the
     * template's values.
     *
     * @return array{values: array<int, ?string>, amounts: array<int, string>, gross: string, unallocated: string, solved_component_id: ?int}
     */
    public function splitGross(SalaryTemplate $t, string $gross): array
    {
        $gross = Rupees::of($gross);

        if (Rupees::cmp($gross, '0') < 0) {
            throw DomainRefusal::forField('gross', __('The gross salary cannot be less than zero.'));
        }

        $components = $this->components();
        $on = now();
        $values = [];

        foreach ($t->relationLoaded('lines') ? $t->lines : $t->lines()->get() as $line) {
            $component = $components->get($line->component_id);

            if ($component !== null && $component->is_active) {
                $values[$component->id] = $line->value;
            }
        }

        $basic = $components->first(fn (SalaryComponent $c) => $c->is_active && $c->system_code === SalaryComponent::BASIC
            && $c->calc === SalaryComponent::CALC_FIXED && array_key_exists($c->id, $values));

        $total = function (array $values) use ($components, $gross, $on): array {
            $full = [];
            $amount = [];
            $this->earnings($values, $components, $gross, '1', $on, $full, $amount);

            return [$this->sumOf($full, $components, SalaryComponent::KIND_EARNING), $full];
        };

        if ($basic !== null) {
            // Everything else is linear in Basic until a cap or a slab bites:
            // two trial values give the line, the third pass mops up rounding.
            [$at0] = $total(array_replace($values, [$basic->id => '0']));
            [$at1] = $total(array_replace($values, [$basic->id => '100000']));
            $slope = Rupees::div(Rupees::sub($at1, $at0), '100000');

            if (Rupees::cmp($slope, '0') <= 0) {
                throw DomainRefusal::forField('gross', __('This template’s earnings do not depend on Basic, so a gross cannot be split through it.'));
            }

            $x = Rupees::round(Rupees::div(Rupees::sub($gross, $at0), $slope));

            if (Rupees::cmp($x, '0') < 0) {
                throw DomainRefusal::forField('gross', __('The fixed parts of this template already add up to :amount, more than the gross.', ['amount' => Rupees::money($at0)]));
            }

            for ($pass = 0; $pass < 3; $pass++) {
                [$sum] = $total(array_replace($values, [$basic->id => $x]));
                $residue = Rupees::sub($gross, $sum);

                if (Rupees::isZero($residue)) {
                    break;
                }

                $x = Rupees::max('0', Rupees::round(Rupees::add($x, Rupees::div($residue, $slope))));
            }

            $values[$basic->id] = Rupees::money($x);
        }

        [$sum, $full] = $total($values);

        return [
            'values' => array_map(fn ($v) => $v === null ? null : Rupees::of($v), $values),
            'amounts' => array_map(fn ($v) => Rupees::money($v), $full),
            'gross' => Rupees::money($sum),
            'unallocated' => Rupees::money(Rupees::sub($gross, $sum)),
            'solved_component_id' => $basic?->id,
        ];
    }

    /**
     * Steps 1 and 2: every regular earning's full and earned amount.
     *
     * @param  array<int, mixed>  $values
     * @param  Collection<int, SalaryComponent>  $components
     * @param  array<int, string>  $full
     * @param  array<int, string>  $amount
     * @param  array<int, string>  $fixedAmounts  component_id => whole-month amount decided outside (hourly Basic)
     */
    private function earnings(array $values, Collection $components, string $statedGross, string $ratio, CarbonInterface $on, array &$full, array &$amount, array $fixedAmounts = []): void
    {
        foreach ($fixedAmounts as $id => $whole) {
            $c = $components->get($id);
            $full[$id] = $this->capped($c, $whole);
            $amount[$id] = $full[$id];
        }

        $resolving = [];
        $slabs = [];

        foreach ($this->regular($values, $components, SalaryComponent::KIND_EARNING) as $component) {
            if (isset($fixedAmounts[$component->id])) {
                continue;
            }

            if ($component->calc === SalaryComponent::CALC_SLAB) {
                $slabs[] = $component;

                continue;
            }

            $this->earning($component, $values, $components, $statedGross, $ratio, $full, $amount, $resolving);
        }

        $grossFull = $this->sumOf($full, $components, SalaryComponent::KIND_EARNING);
        $grossEarned = $this->sumOf($amount, $components, SalaryComponent::KIND_EARNING);

        foreach ($slabs as $component) {
            $full[$component->id] = $this->capped($component, $this->slab($component, $grossFull, $on));
            $amount[$component->id] = $this->capped($component, $this->slab($component, $grossEarned, $on));
        }
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  Collection<int, SalaryComponent>  $components
     * @param  array<int, string>  $full
     * @param  array<int, string>  $amount
     * @param  array<int, true>  $resolving
     */
    private function earning(SalaryComponent $c, array $values, Collection $components, string $statedGross, string $ratio, array &$full, array &$amount, array &$resolving): void
    {
        if (isset($full[$c->id])) {
            return;
        }

        $this->enter($c, $components, $resolving);

        $value = $values[$c->id] ?? null;

        $whole = match ($c->calc) {
            SalaryComponent::CALC_FIXED => Rupees::round($value),
            SalaryComponent::CALC_PERCENT_OF_GROSS => Rupees::round(Rupees::percent($statedGross, $value ?? $c->percent)),
            SalaryComponent::CALC_PERCENT_OF => Rupees::round(Rupees::percent(
                $this->baseSum($c, $values, $components, function (SalaryComponent $base) use ($c, $values, $components, $statedGross, $ratio, &$full, &$amount, &$resolving) {
                    if (! $base->isEarning()) {
                        throw new DomainRefusal(__(':name is an earning and cannot be a percent of :base, a deduction.', ['name' => $c->name, 'base' => $base->name]));
                    }

                    $this->earning($base, $values, $components, $statedGross, $ratio, $full, $amount, $resolving);

                    return $full[$base->id];
                }),
                $value ?? $c->percent,
            )),
            default => throw new InvalidArgumentException("Not a regular earning: {$c->calc}"),
        };

        unset($resolving[$c->id]);

        $full[$c->id] = $this->capped($c, $whole);
        $amount[$c->id] = $c->prorate ? $this->capped($c, Rupees::round(Rupees::mul($full[$c->id], $ratio))) : $full[$c->id];
    }

    /**
     * @param  array<int, mixed>  $values
     * @param  Collection<int, SalaryComponent>  $components
     * @param  array<int, string>  $full
     * @param  array<int, string>  $amount
     * @param  array<int, true>  $resolving
     */
    private function deduction(SalaryComponent $c, array $values, Collection $components, string $grossFull, string $grossEarned, CarbonInterface $on, array &$full, array &$amount, array &$resolving): void
    {
        if (isset($full[$c->id])) {
            return;
        }

        $this->enter($c, $components, $resolving);

        $value = $values[$c->id] ?? null;

        switch ($c->calc) {
            case SalaryComponent::CALC_FIXED:
                $f = $a = Rupees::round($value);
                break;

            case SalaryComponent::CALC_PERCENT_OF_GROSS:
                $f = Rupees::round(Rupees::percent($grossFull, $value ?? $c->percent));
                $a = Rupees::round(Rupees::percent($grossEarned, $value ?? $c->percent));
                break;

            case SalaryComponent::CALC_SLAB:
                $f = $this->slab($c, $grossFull, $on);
                $a = $this->slab($c, $grossEarned, $on);
                break;

            case SalaryComponent::CALC_PERCENT_OF:
                $earnedBases = '0';
                $fullBases = $this->baseSum($c, $values, $components, function (SalaryComponent $base) use ($values, $components, $grossFull, $grossEarned, $on, &$full, &$amount, &$resolving, &$earnedBases) {
                    if ($base->isDeduction()) {
                        $this->deduction($base, $values, $components, $grossFull, $grossEarned, $on, $full, $amount, $resolving);
                    }

                    // An earning is already worked out (steps 1-2), or not on this structure at all.
                    $earnedBases = Rupees::add($earnedBases, $amount[$base->id] ?? '0');

                    return $full[$base->id] ?? '0';
                });
                $f = Rupees::round(Rupees::percent($fullBases, $value ?? $c->percent));
                $a = Rupees::round(Rupees::percent($earnedBases, $value ?? $c->percent));
                break;

            default:
                throw new InvalidArgumentException("Not a regular deduction: {$c->calc}");
        }

        unset($resolving[$c->id]);

        $full[$c->id] = $this->capped($c, $f);
        $amount[$c->id] = $this->capped($c, $a);
    }

    /**
     * Sum a percent_of component's bases, each worked out through $resolve.
     * A base not on this structure counts as nothing; a base the system or
     * the sheet decides (PF, a slab, TDS) cannot be one at all.
     *
     * @param  array<int, mixed>  $values
     * @param  Collection<int, SalaryComponent>  $components
     * @param  callable(SalaryComponent): string  $resolve
     */
    private function baseSum(SalaryComponent $c, array $values, Collection $components, callable $resolve): string
    {
        $sum = '0';

        foreach ($c->bases as $base) {
            $base = $components->get($base->id) ?? $base;

            if ($base->isStatutory() || $base->isManual() || $base->calc === SalaryComponent::CALC_SLAB) {
                throw new DomainRefusal(__(':name cannot be a percent of :base: it is worked out separately.', ['name' => $c->name, 'base' => $base->name]));
            }

            if (! $base->is_active || ! array_key_exists($base->id, $values)) {
                continue;
            }

            $sum = Rupees::add($sum, $resolve($base));
        }

        return $sum;
    }

    /**
     * Mark a component as being worked out, refusing a loop.
     *
     * @param  Collection<int, SalaryComponent>  $components
     * @param  array<int, true>  $resolving
     */
    private function enter(SalaryComponent $c, Collection $components, array &$resolving): void
    {
        if (isset($resolving[$c->id])) {
            $chain = collect(array_keys($resolving))
                ->map(fn (int $id) => $components->get($id)?->name)
                ->push($c->name)
                ->implode(' → ');

            throw new DomainRefusal(__('These salary components are a percent of each other in a loop: :chain. Change one of them so the loop is broken.', ['chain' => $chain]));
        }

        $resolving[$c->id] = true;
    }

    /**
     * The structure's components of one kind that steps 1 to 3 work out -
     * not the statutory ones, not the ones typed on the sheet.
     *
     * @param  array<int, mixed>  $values
     * @param  Collection<int, SalaryComponent>  $components
     * @return list<SalaryComponent>
     */
    private function regular(array $values, Collection $components, string $kind): array
    {
        return collect(array_keys($values))
            ->map(fn (int $id) => $components->get($id))
            ->filter(fn (SalaryComponent $c) => $c->kind === $kind && ! $c->isStatutory() && ! $c->isManual())
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values()
            ->all();
    }

    /** The slab amount for this gross, from the slab set in force on $on; nothing when no band fits. */
    private function slab(SalaryComponent $c, string $gross, CarbonInterface $on): string
    {
        $day = $on->toDateString();

        /** @var Collection<int, SalaryComponentSlab> $inForce */
        $inForce = $c->slabs->filter(fn (SalaryComponentSlab $s) => $s->effective_from->toDateString() <= $day);
        $from = $inForce->max(fn (SalaryComponentSlab $s) => $s->effective_from->toDateString());

        $band = $inForce
            ->filter(fn (SalaryComponentSlab $s) => $s->effective_from->toDateString() === $from
                && Rupees::cmp($gross, $s->from_amount) >= 0
                && ($s->to_amount === null || Rupees::cmp($gross, $s->to_amount) <= 0))
            ->sortByDesc(fn (SalaryComponentSlab $s) => (float) $s->from_amount)
            ->first();

        return $band === null ? '0.00' : Rupees::round($band->amount);
    }

    private function capped(SalaryComponent $c, string $amount): string
    {
        return $c->max_amount === null ? Rupees::money($amount) : Rupees::money(Rupees::min($amount, $c->max_amount));
    }

    /**
     * @param  array<int, string>  $amounts
     * @param  Collection<int, SalaryComponent>  $components
     */
    private function sumOf(array $amounts, Collection $components, string $kind): string
    {
        $sum = '0';

        foreach ($amounts as $id => $value) {
            if ($components->get($id)?->kind === $kind) {
                $sum = Rupees::add($sum, $value);
            }
        }

        return Rupees::money($sum);
    }

    /**
     * The earnings that count for PF or ESI.
     *
     * @param  array<int, string>  $amounts
     * @param  Collection<int, SalaryComponent>  $components
     */
    private function wage(array $amounts, Collection $components, string $flag): string
    {
        $sum = '0';

        foreach ($amounts as $id => $value) {
            $c = $components->get($id);

            if ($c !== null && $c->isEarning() && $c->getAttribute($flag)) {
                $sum = Rupees::add($sum, $value);
            }
        }

        return Rupees::money($sum);
    }

    private function amountTyped(SalaryComponent $c, mixed $typed): string
    {
        $typed = is_string($typed) ? str_replace([',', '₹', ' '], '', $typed) : $typed;

        if ($typed !== null && $typed !== '' && ! is_numeric($typed)) {
            throw new DomainRefusal(__('The amount for :name is not a number.', ['name' => $c->name]));
        }

        return Rupees::of($typed);
    }

    /** Rate x hours, to the rupee; refused when the rate or the hours make no sense. */
    private function hourlyPay(StaffSalaryStructure $s, ?string $hours): string
    {
        $rate = $s->hourly_rate;

        if ($rate === null || ! is_numeric($rate) || Rupees::cmp($rate, '0') < 0) {
            throw new DomainRefusal(__('This salary is paid by the hour but has no hourly rate. Set the rate under Payroll → Salary setup.'));
        }

        $hours = $hours === null || trim($hours) === '' ? '0' : trim($hours);

        if (! is_numeric($hours) || Rupees::cmp($hours, '0') < 0 || Rupees::cmp($hours, '744') > 0) {
            throw DomainRefusal::forField('hours', __('Type the hours worked, from 0 to 744.'));
        }

        return Rupees::round(Rupees::mul($rate, $hours));
    }

    private function checkedRatio(string $ratio): string
    {
        if (! is_numeric($ratio) || Rupees::cmp($ratio, '0') < 0 || Rupees::cmp($ratio, '1') > 0) {
            throw new InvalidArgumentException("The pay ratio must be between 0 and 1, not [{$ratio}].");
        }

        return Rupees::of($ratio);
    }

    /**
     * Every component of the school, switched off or not, with its bases and
     * slabs - three queries per call.
     *
     * @return Collection<int, SalaryComponent>
     */
    private function components(): Collection
    {
        return SalaryComponent::query()->with(['bases', 'slabs'])->get()->keyBy('id');
    }

    /**
     * @param  array<int, string>  $full
     * @param  array<int, string>  $amount
     * @param  Collection<int, SalaryComponent>  $components
     * @param  list<int>  $manualIds
     * @return array{
     *     lines: array<int, array{component_id: int, name: string, short_name: string, kind: string, calc: string, system_code: ?string, full: string, amount: string, is_manual: bool, sort_order: int}>,
     *     gross_full: string, gross_earned: string, deductions: string, net: string,
     *     employer_pf: string, employer_esi: string, pf_wage: string, esi_wage: string, esi_applicable: bool, ratio: string
     * }
     */
    private function result(array $full, array $amount, Collection $components, array $manualIds, string $ratio, string $employerPf, string $employerEsi, string $pfWage, string $esiWage, bool $esiApplicable): array
    {
        $lines = collect($full)
            ->map(function (string $whole, int $id) use ($amount, $components, $manualIds) {
                $c = $components->get($id);

                return [
                    'component_id' => $id,
                    'name' => $c->name,
                    'short_name' => $c->short_name,
                    'kind' => $c->kind,
                    'calc' => $c->calc,
                    'system_code' => $c->system_code,
                    'full' => Rupees::money($whole),
                    'amount' => Rupees::money($amount[$id]),
                    'is_manual' => in_array($id, $manualIds, true),
                    'sort_order' => $c->sort_order,
                ];
            })
            ->sortBy([['sort_order', 'asc'], ['component_id', 'asc']])
            ->all();

        $grossFull = $this->sumOf($full, $components, SalaryComponent::KIND_EARNING);
        $grossEarned = $this->sumOf($amount, $components, SalaryComponent::KIND_EARNING);
        $deductions = $this->sumOf($amount, $components, SalaryComponent::KIND_DEDUCTION);

        return [
            'lines' => $lines,
            'gross_full' => $grossFull,
            'gross_earned' => $grossEarned,
            'deductions' => $deductions,
            'net' => Rupees::money(Rupees::sub($grossEarned, $deductions)),
            'employer_pf' => Rupees::money($employerPf),
            'employer_esi' => Rupees::money($employerEsi),
            'pf_wage' => $pfWage,
            'esi_wage' => $esiWage,
            'esi_applicable' => $esiApplicable,
            'ratio' => $ratio,
        ];
    }
}
