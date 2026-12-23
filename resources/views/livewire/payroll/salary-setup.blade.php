{{--
 | Payroll -> Salary setup (M16-02, docs/design/payroll-module.md §4, §16.3).
 |
 | Three tabs. "Staff salaries" opens first: one monthly figure per person,
 | typed into the list and saved with Enter. "Advanced: CTC break-up" holds
 | the components and templates (two steps) for schools that split a salary
 | into Basic, HRA, PF. "Payroll settings" has days and PF/ESI rates.
 |
 | Every other edit opens in a drawer (<x-drawer>); a template change and a
 | raise show staff by staff what changes before Apply, and Apply asks
 | through the app's own confirm dialog. Nothing here edits a salary in
 | place: it is a new version from a date.
--}}
@php
    use App\Livewire\Payroll\SalarySetup as Screen;
    use App\Models\Payroll\SalaryComponent;

    $staffTab = Screen::TAB_STAFF;
    $advancedTab = Screen::TAB_ADVANCED;
    $settingsTab = Screen::TAB_SETTINGS;
    $steps = [
        ['label' => __('Components'), 'caption' => __('What a salary is made of'), 'action' => 'goToStep(1)'],
        ['label' => __('Templates'), 'caption' => __('Ready-made salary shapes'), 'action' => 'goToStep(2)'],
    ];

    // What a component's figure means, for the hint beside it.
    $howOf = function (SalaryComponent $c) use ($calcLabels): string {
        return match ($c->calc) {
            SalaryComponent::CALC_PERCENT_OF => $c->isStatutory()
                ? __('Worked out from the payroll settings')
                : __('% of :bases', ['bases' => $c->bases->pluck('short_name')->implode(' + ') ?: '—']),
            SalaryComponent::CALC_PERCENT_OF_GROSS => $c->isStatutory() ? __('Worked out from the payroll settings') : __('% of gross'),
            default => $calcLabels[$c->calc] ?? $c->calc,
        };
    };
@endphp
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Salary setup')"
        :subtitle="match ($tab) {
            $settingsTab => __('How the days of a month are counted, and the PF and ESI rates. Every change applies from a date; months before it keep the old settings.'),
            $advancedTab => __('Only for schools that break a salary into parts like Basic, HRA and PF. You can skip this and just type monthly salaries.'),
            default => __('Each staff member’s salary for a month, from a date. Old months always keep the salary they were paid on.'),
        }"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- One walk-through per tab and step, each with its own id. --}}
    <x-guide :id="$this->guideId()" :steps="$guide" />

    <div class="-mt-4 flex gap-6 overflow-x-auto overflow-y-hidden border-b border-line" role="tablist" aria-label="{{ __('Salary setup') }}" data-guide="setup-tabs">
        @foreach ([$staffTab => __('Staff salaries'), $advancedTab => __('Advanced: CTC break-up'), $settingsTab => __('Payroll settings')] as $key => $label)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="showTab('{{ $key }}')"
                dusk="tab-{{ $key }}"
                @class([
                    't-label -mb-px shrink-0 border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $tab === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])
            >{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === $settingsTab)
        {{-- ============================================================ settings --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="flex flex-col gap-10">
                <x-fieldset
                    :title="__('Payroll settings')"
                    :note="__('These are the defaults the build chose (calendar days, PF 12% on wages up to ₹15,000, ESI 0.75% up to ₹21,000 gross). Confirm them with your accountant or CA before the first salary sheet.')"
                    :columns="2"
                >
                    <div data-guide="settings-from">
                        <x-form.date name="settingsFrom" :label="__('Applies from')" :value="$settingsFrom" wire:model.live="settingsFrom" :helper="__('Months from this date use these settings.')" required dusk="settings-from" />
                    </div>
                    <div data-guide="settings-days">
                        <x-form.select name="settings.day_basis" :label="__('Days in a month')" :options="$dayBases" keyed wire:model="settings.day_basis" required dusk="settings-day-basis" />
                    </div>

                    <div class="flex flex-col gap-3 sm:col-span-2" data-guide="settings-cut">
                        <x-form.checkbox name="settings.attendance_deduction" :label="__('Cut salary for absent, half-day and leave-without-pay days')" :helper="__('Only days the principal approves are cut. Can be switched off for one person on their salary.')" wire:model="settings.attendance_deduction" />
                    </div>

                    <x-form.field name="settings.lates_per_half_day" type="number" min="0" max="31" :label="__('Lates for half a day')" :helper="__('3 = every 3 lates proposes half a day. Empty = lates never cut.')" wire:model="settings.lates_per_half_day" dusk="settings-lates" />
                    <div class="hidden sm:block"></div>

                    <x-form.field name="settings.pf_employee_rate" data-guide="settings-rates" inputmode="decimal" :label="__('PF, staff share (%)')" wire:model="settings.pf_employee_rate" required />
                    <x-form.field name="settings.pf_employer_rate" inputmode="decimal" :label="__('PF, school share (%)')" wire:model="settings.pf_employer_rate" required />
                    <x-form.money name="settings.pf_wage_ceiling" :label="__('PF wage ceiling')" :placeholder="__('No ceiling')" :helper="__('PF is worked out on wages up to this. Empty = on the whole wage.')" wire:model="settings.pf_wage_ceiling" />
                    <div class="hidden sm:block"></div>

                    <x-form.field name="settings.esi_employee_rate" inputmode="decimal" :label="__('ESI, staff share (%)')" wire:model="settings.esi_employee_rate" required />
                    <x-form.field name="settings.esi_employer_rate" inputmode="decimal" :label="__('ESI, school share (%)')" wire:model="settings.esi_employer_rate" required />
                    <x-form.money name="settings.esi_gross_limit" :label="__('ESI applies up to gross')" :helper="__('Staff whose full gross is above this pay no ESI.')" wire:model="settings.esi_gross_limit" required />
                </x-fieldset>

                <div class="flex flex-wrap items-center gap-3 border-t border-line-soft pt-6">
                    <x-button wire:click="saveSettings" wire:loading.attr="disabled" wire:target="saveSettings" dusk="save-settings" data-guide="save-settings">
                        <span wire:loading.remove wire:target="saveSettings">{{ __('Save settings') }}</span>
                        <span wire:loading wire:target="saveSettings">{{ __('Saving…') }}</span>
                    </x-button>
                </div>

                <x-fieldset :title="__('Saved settings')" :columns="1">
                    @if ($settingRows->isEmpty())
                        <p class="text-body text-ink-muted" dusk="settings-none">{{ __('Nothing saved yet: the defaults above apply.') }}</p>
                    @else
                        <div class="overflow-x-auto md:-mx-6">
                            <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('From') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Days') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('PF') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('ESI') }}</th>
                                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Attendance cut') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($settingRows as $row)
                                        <tr class="border-b border-line-soft last:border-0" wire:key="setting-{{ $row->id }}">
                                            <td class="t-num px-6 py-3 whitespace-nowrap" data-cell="identity">{{ $row->effective_from->format('d/m/Y') }}</td>
                                            <td class="px-3 py-3 text-sm" data-label="{{ __('Days') }}">{{ $dayBases[$row->day_basis] ?? $row->day_basis }}</td>
                                            <td class="t-num px-3 py-3 text-sm whitespace-nowrap" data-label="{{ __('PF') }}">{{ Screen::figure($row->pf_employee_rate) }}% + {{ Screen::figure($row->pf_employer_rate) }}% · {{ $row->pf_wage_ceiling === null ? __('no ceiling') : __('up to :amount', ['amount' => Screen::rupees($row->pf_wage_ceiling)]) }}</td>
                                            <td class="t-num px-3 py-3 text-sm whitespace-nowrap" data-label="{{ __('ESI') }}">{{ Screen::figure($row->esi_employee_rate) }}% + {{ Screen::figure($row->esi_employer_rate) }}% · {{ __('up to :amount', ['amount' => Screen::rupees($row->esi_gross_limit)]) }}</td>
                                            <td class="px-6 py-3 text-sm" data-label="{{ __('Attendance cut') }}">
                                                {{ $row->attendance_deduction ? __('On') : __('Off') }}@if ($row->lates_per_half_day) · {{ trans_choice('{1}1 late = ½ day|[2,*]:count lates = ½ day', $row->lates_per_half_day, ['count' => $row->lates_per_half_day]) }}@endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-fieldset>
            </div>
        </x-card>
    @elseif ($tab === $advancedTab)
        {{-- ============================================================ advanced: components and templates --}}
        <div class="flex flex-col gap-6">
            <x-steps-bar :steps="$steps" :current="$step" :passed="$passed" :label="__('Salary setup steps')" data-guide="setup-steps" />

            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                <div class="flex flex-col gap-10">

                    {{-- ------------------------------------------------ 1. components --}}
                    @if ($step === 1)
                        <x-fieldset
                            data-guide="components"
                            :title="__('What is a salary made of?')"
                            :note="__('Earnings and deductions, in the order the payslip shows them. Rename any of them, switch off what the school does not pay, or add its own. A component in use is switched off, never deleted, so old payslips read the same.')"
                            :columns="1"
                        >
                            @if ($components->isEmpty())
                                <div class="flex flex-col items-start gap-4 border border-dashed border-line px-6 py-8" dusk="components-empty">
                                    <p class="text-body text-ink-muted">{{ __('Nothing here yet. Start from the usual ones - Basic, DA, HRA, PF, ESI, PT, TDS - and change them, or add your own.') }}</p>
                                    <x-button wire:click="seedDefaults" variant="secondary" size="sm" dusk="seed-defaults" data-guide="seed-defaults">{{ __('Add the usual components') }}</x-button>
                                </div>
                            @else
                                <div class="relative overflow-x-auto md:-mx-6">
                                    <table class="w-full min-w-[60rem] border-collapse text-body" data-stack data-pin="1">
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th class="t-overline py-3 pr-3 pl-6 text-ink-muted">{{ __('Component') }}</th>
                                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Kind') }}</th>
                                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Worked out as') }}</th>
                                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Counts for') }}</th>
                                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Accounts ledger') }}</th>
                                                <th class="t-overline py-3 pr-6 pl-3 text-right text-ink-muted">{{ __('Actions') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($components as $comp)
                                                <tr @class(['border-b border-line-soft last:border-0', 'text-ink-muted' => ! $comp->is_active]) wire:key="component-{{ $comp->id }}" dusk="component-{{ $comp->id }}">
                                                    <td class="min-w-48 py-3 pr-3 pl-6" data-cell="identity">
                                                        <span @class(['font-medium', 'text-ink' => $comp->is_active])>{{ $comp->name }}</span>
                                                        <span class="t-num ml-2 text-sm text-ink-muted">{{ $comp->short_name }}</span>
                                                        @unless ($comp->is_active)
                                                            <span class="t-overline mt-1 block w-fit bg-surface-tint px-2 py-1 text-ink-muted">{{ __('Switched off') }}</span>
                                                        @endunless
                                                    </td>
                                                    <td class="px-3 py-3 text-sm whitespace-nowrap" data-label="{{ __('Kind') }}">{{ $comp->isEarning() ? __('Earning') : __('Deduction') }}</td>
                                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Worked out as') }}">
                                                        {{ $howOf($comp) }}
                                                        @if ($comp->percent !== null && ! $comp->isStatutory())
                                                            <span class="t-num text-ink-muted">· {{ __('default :pct%', ['pct' => Screen::figure($comp->percent)]) }}</span>
                                                        @endif
                                                        @if ($comp->max_amount !== null)
                                                            <span class="t-num block text-ink-muted">{{ __('up to :amount', ['amount' => Screen::rupees($comp->max_amount)]) }}</span>
                                                        @endif
                                                        @if ($comp->calc === SalaryComponent::CALC_SLAB && $comp->slabs->isEmpty())
                                                            <span class="t-overline mt-1 block w-fit bg-warning-fill px-2 py-1 text-warning">{{ __('Slab not filled in - cuts ₹0') }}</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Counts for') }}">
                                                        @if ($comp->isEarning())
                                                            {{ collect([
                                                                $comp->prorate ? __('cut for days not paid') : __('paid in full'),
                                                                $comp->counts_for_pf ? 'PF' : null,
                                                                $comp->counts_for_esi ? 'ESI' : null,
                                                                $comp->taxable ? __('taxable') : null,
                                                            ])->filter()->implode(' · ') }}
                                                        @else
                                                            <span class="text-ink-muted">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Accounts ledger') }}" dusk="component-ledger-{{ $comp->id }}">
                                                        @if (! \App\Services\Payroll\SalarySetupService::takesLedger($comp->kind, $comp->system_code))
                                                            <span class="text-ink-muted">{{ __('Its own payable') }}</span>
                                                        @elseif ($comp->ledger_id === null)
                                                            <span class="text-ink-muted">{{ __('Default') }}</span>
                                                        @else
                                                            {{ $comp->ledger?->name ?? __('Removed ledger') }}
                                                            @if ($comp->ledger !== null && (! $comp->ledger->is_active || $comp->ledger->trashed()))
                                                                <span class="t-overline mt-1 block w-fit bg-warning-fill px-2 py-1 text-warning">{{ __('Ledger switched off') }}</span>
                                                            @endif
                                                        @endif
                                                    </td>
                                                    <td class="py-3 pr-6 pl-3 text-right whitespace-nowrap" data-cell="actions">
                                                        <div class="flex flex-wrap justify-end gap-1">
                                                            <x-button wire:click="moveComponent({{ $comp->id }}, -1)" variant="ghost" size="sm" :disabled="$loop->first" aria-label="{{ __('Move :name up', ['name' => $comp->name]) }}">↑</x-button>
                                                            <x-button wire:click="moveComponent({{ $comp->id }}, 1)" variant="ghost" size="sm" :disabled="$loop->last" aria-label="{{ __('Move :name down', ['name' => $comp->name]) }}">↓</x-button>
                                                            <x-button wire:click="editComponent({{ $comp->id }})" variant="ghost" size="sm" dusk="edit-component-{{ $comp->id }}" :data-guide="$loop->first ? 'edit-component' : null">{{ __('Edit') }}</x-button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="flex flex-wrap gap-3">
                                    <x-button wire:click="newComponent" variant="secondary" size="sm" dusk="new-component" data-guide="new-component">{{ __('Add a component') }}</x-button>
                                    <x-button wire:click="seedDefaults" variant="ghost" size="sm">{{ __('Add any missing usual ones') }}</x-button>
                                </div>
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------ 2. templates --}}
                    @if ($step === 2)
                        <x-fieldset
                            data-guide="templates"
                            :title="__('Ready-made salary shapes')"
                            :note="__('“TGT Teacher”, “Peon”: the components and their usual figures. A new staff member gets a template and their own Basic, and the rest follows. Changing a template shows who it changes before anything is saved, and applies from a date you choose.')"
                            :columns="1"
                        >
                            @if ($templates->isEmpty())
                                <div class="flex flex-col items-start gap-4 border border-dashed border-line px-6 py-8" dusk="templates-empty">
                                    <p class="text-body text-ink-muted">{{ __('No templates yet. A template saves typing the same allowances for every teacher; a salary can also be set without one.') }}</p>
                                    @if ($components->where('is_active', true)->isNotEmpty())
                                        <x-button wire:click="newTemplate" variant="secondary" size="sm" dusk="new-template" data-guide="new-template">{{ __('Add a template') }}</x-button>
                                    @else
                                        <x-button wire:click="goToStep(1)" variant="ghost" size="sm">{{ __('Set up the components first') }}</x-button>
                                    @endif
                                </div>
                            @else
                                <div class="relative overflow-x-auto md:-mx-6">
                                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th class="t-overline py-3 pr-3 pl-6 text-ink-muted">{{ __('Template') }}</th>
                                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Components') }}</th>
                                                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Staff on it') }}</th>
                                                <th class="t-overline py-3 pr-6 pl-3 text-right text-ink-muted">{{ __('Actions') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($templates as $t)
                                                <tr @class(['border-b border-line-soft last:border-0', 'text-ink-muted' => ! $t->is_active]) wire:key="template-{{ $t->id }}" dusk="template-{{ $t->id }}">
                                                    <td class="py-3 pr-3 pl-6" data-cell="identity">
                                                        <span @class(['font-medium', 'text-ink' => $t->is_active])>{{ $t->name }}</span>
                                                        @unless ($t->is_active)
                                                            <span class="t-overline mt-1 block w-fit bg-surface-tint px-2 py-1 text-ink-muted">{{ __('Switched off') }}</span>
                                                        @endunless
                                                    </td>
                                                    <td class="px-3 py-3 text-sm" data-label="{{ __('Components') }}">
                                                        {{ $t->lines->map(function ($line) use ($components) {
                                                            $c = $components->firstWhere('id', $line->component_id);
                                                            if ($c === null) { return null; }
                                                            $v = $line->value === null ? null : Screen::figure($line->value);
                                                            return $c->short_name.($v === null ? '' : ($c->calc === SalaryComponent::CALC_FIXED || $c->calc === SalaryComponent::CALC_MANUAL ? ' ₹'.Screen::group($v) : ' '.$v.'%'));
                                                        })->filter()->implode(' · ') ?: '—' }}
                                                    </td>
                                                    <td class="t-num px-3 py-3 text-right" data-label="{{ __('Staff on it') }}">{{ $templateUse[$t->id] ?? 0 }}</td>
                                                    <td class="py-3 pr-6 pl-3 text-right whitespace-nowrap" data-cell="actions">
                                                        <x-button wire:click="editTemplate({{ $t->id }})" variant="ghost" size="sm" dusk="edit-template-{{ $t->id }}" :data-guide="$loop->first ? 'edit-template' : null">{{ __('Edit') }}</x-button>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div>
                                    <x-button wire:click="newTemplate" variant="secondary" size="sm" dusk="new-template" data-guide="new-template">{{ __('Add a template') }}</x-button>
                                </div>
                            @endif
                        </x-fieldset>
                    @endif

                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-6">
                        <x-button wire:click="goToStep(1)" variant="ghost" :disabled="$step === 1" dusk="back">{{ __('Back') }}</x-button>
                        @if ($step < 2)
                            <x-button wire:click="goToStep(2)" dusk="continue" data-guide="next-step">{{ __('Continue') }}</x-button>
                        @endif
                    </div>
                </div>
            </x-card>
        </div>
    @else
        {{-- ============================================================ staff salaries --}}
        @if ($grossOnRecord > 0)
            {{-- Old data (§4.7): staff records carry a gross, but there is no salary here for them yet. --}}
            <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-6 py-4 sm:flex-row sm:items-center sm:justify-between" role="note" dusk="start-from-gross" data-guide="start-from-gross">
                <p class="text-body text-ink-soft">
                    {{ trans_choice('{1}1 staff member has a salary on their staff record but none here yet. Use it as their monthly salary?|[2,*]:count staff have a salary on their staff record but none here yet. Use it as their monthly salary?', $grossOnRecord, ['count' => $grossOnRecord]) }}
                </p>
                <x-button wire:click="seedFromGross" variant="secondary" size="sm" class="shrink-0" wire:loading.attr="disabled" wire:target="seedFromGross" dusk="seed-from-gross">
                    <span wire:loading.remove wire:target="seedFromGross">{{ __('Start from staff gross salary') }}</span>
                    <span wire:loading wire:target="seedFromGross">{{ __('Starting…') }}</span>
                </x-button>
            </div>
        @endif

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="flex flex-col gap-6">
                <p class="text-body text-ink-soft" dusk="salary-note">{{ __('Type each person’s monthly salary. Breaking it into Basic, HRA, PF is optional — see Advanced.') }}</p>

                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4" data-guide="salary-filters">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Name, employee code or mobile')" wire:model.live.debounce.400ms="search" dusk="salary-search" />
                    <x-form.select
                        name="show"
                        :label="__('Show')"
                        :options="['missing' => __('No salary yet')]"
                        keyed
                        :placeholder="__('All')"
                        wire:model.live="show"
                        dusk="salary-show"
                    />
                    <div class="flex items-end lg:col-span-2 lg:justify-end">
                        <x-button wire:click="openRaise" variant="secondary" size="sm" :disabled="! $hasSalaries" dusk="open-raise" data-guide="open-raise">{{ __('Raise salaries') }}</x-button>
                    </div>
                </div>

                <p class="t-overline text-ink-muted">{{ trans_choice('{0}No staff|{1}1 person|[2,*]:count people', $people->total(), ['count' => $people->total()]) }}</p>

                @if ($people->isEmpty())
                    <div class="px-2 py-12 text-center" dusk="salaries-empty">
                        <p class="text-lead text-ink">{{ __('Nobody to show') }}</p>
                        <p class="mt-1 text-body text-ink-muted">{{ $search !== '' || $show !== '' ? __('No working staff match these filters.') : __('Add staff on the Staff page first.') }}</p>
                    </div>
                @else
                    @php $firstInline = true; @endphp
                    <div class="relative overflow-x-auto md:-mx-6">
                        <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline py-3 pr-3 pl-6 text-ink-muted">{{ __('Name') }}</th>
                                    <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Designation') }}</th>
                                    <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Monthly salary') }}</th>
                                    <th class="t-overline px-3 py-3 text-ink-muted">{{ __('From date') }}</th>
                                    <th class="t-overline py-3 pr-6 pl-3 text-right text-ink-muted">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($people as $row)
                                    @php $person = $row['staff']; $s = $row['structure']; @endphp
                                    <tr class="u-row border-b border-line-soft align-top last:border-0" wire:key="salary-{{ $person->id }}" dusk="salary-row-{{ $person->id }}">
                                        <td class="py-3 pr-3 pl-6" data-cell="identity">
                                            <button type="button" wire:click="editSalary({{ $person->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $person->fullName() }}</button>
                                            <span class="t-num block text-sm text-ink-muted">{{ $person->employee_code }}</span>
                                        </td>
                                        <td class="px-3 py-3 text-sm" data-label="{{ __('Designation') }}">{{ $person->lookupLabel('designation_code') ?? '—' }}</td>
                                        <td class="px-3 py-3" data-label="{{ __('Monthly salary') }}">
                                            @if ($row['inline'])
                                                {{-- One figure a month: Enter or Save writes it. --}}
                                                <form wire:submit="saveMonthly({{ $person->id }})" class="flex w-full max-w-xs items-end gap-3" dusk="monthly-form-{{ $person->id }}" @if ($firstInline) data-guide="monthly-salary" @endif>
                                                    <x-form.money
                                                        name="monthly.{{ $person->id }}"
                                                        :label="__('Monthly salary of :name', ['name' => $person->fullName()])"
                                                        hide-label
                                                        :placeholder="__('Not set')"
                                                        wire:model="monthly.{{ $person->id }}"
                                                        dusk="monthly-{{ $person->id }}"
                                                    />
                                                    <x-button type="submit" variant="ghost" size="sm" class="shrink-0" wire:loading.attr="disabled" wire:target="saveMonthly({{ $person->id }})" dusk="save-monthly-{{ $person->id }}">
                                                        <span wire:loading.remove wire:target="saveMonthly({{ $person->id }})">{{ __('Save') }}</span>
                                                        <span wire:loading wire:target="saveMonthly({{ $person->id }})">{{ __('Saving…') }}</span>
                                                    </x-button>
                                                </form>
                                                @php $firstInline = false; @endphp
                                            @elseif ($row['hourly'])
                                                <div dusk="hourly-{{ $person->id }}">
                                                    <span class="t-num font-medium whitespace-nowrap text-ink">{{ __(':rate / hour', ['rate' => $s->hourly_rate === null ? '—' : Screen::rate($s->hourly_rate)]) }}</span>
                                                    <span class="block text-sm text-ink-muted">{{ __('Paid by the hour') }}</span>
                                                </div>
                                            @elseif ($row['error'])
                                                <span class="text-sm text-error">{{ $row['error'] }}</span>
                                            @elseif ($row['figures'])
                                                <div dusk="breakup-{{ $person->id }}">
                                                    <span class="t-num font-medium whitespace-nowrap text-ink">{{ Screen::rupees($row['figures']['gross']) }}</span>
                                                    <span class="t-overline mt-1 block w-fit bg-surface-tint px-2 py-1 text-copper-text">{{ __('Break-up') }}@if ($s?->template) · {{ $s->template->name }}@endif</span>
                                                </div>
                                            @else
                                                <span class="t-overline block w-fit bg-warning-fill px-2 py-1 text-warning">{{ $row['next_from'] ? __('Starts :date', ['date' => $row['next_from']->format('d/m/Y')]) : __('No salary yet') }}</span>
                                            @endif
                                        </td>
                                        <td class="t-num px-3 py-3 text-sm whitespace-nowrap" data-label="{{ __('From date') }}">
                                            @if ($s !== null)
                                                {{ $s->effective_from->format('d/m/Y') }}
                                                @if ($row['next_from'])
                                                    <span class="block text-ink-muted">{{ __('Changes :date', ['date' => $row['next_from']->format('d/m/Y')]) }}</span>
                                                @endif
                                            @elseif ($row['next_from'])
                                                {{ $row['next_from']->format('d/m/Y') }}
                                            @else
                                                <span class="t-overline block w-fit bg-warning-fill px-2 py-1 text-warning">{{ __('No salary yet') }}</span>
                                                @if ($row['starts'])
                                                    <span class="mt-1 block text-ink-muted">{{ __('Will start :date', ['date' => $row['starts']->format('d/m/Y')]) }}</span>
                                                @endif
                                            @endif
                                        </td>
                                        <td class="py-3 pr-6 pl-3 text-right" data-cell="actions">
                                            <x-button wire:click="editSalary({{ $person->id }})" variant="ghost" size="sm" dusk="edit-salary-{{ $person->id }}" :data-guide="$loop->first ? 'edit-salary' : null">{{ __('Edit') }}</x-button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($people->hasPages())
                        <div class="border-t border-line-soft pt-5">{{ $people->links() }}</div>
                    @endif
                @endif
            </div>
        </x-card>
    @endif

    {{-- ================================================================ component drawer --}}
    @if ($componentId !== null)
        @php
            $c = $editingComponent ?? null;
            $statutory = $c?->isStatutory() || in_array($c?->system_code, [SalaryComponent::TDS, SalaryComponent::ADVANCE], true);
            $isEarning = ($componentForm['kind'] ?? '') === SalaryComponent::KIND_EARNING;
            $calc = $componentForm['calc'] ?? '';
        @endphp
        <x-drawer wire:key="component-drawer" close="closeComponent" :label="$c ? __('Edit :name', ['name' => $c->name]) : __('Add a component')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Salary component') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $c?->name ?? __('New component') }}</h2>
                @if ($c?->system_code)
                    <p class="pt-2 text-sm text-ink-soft">{{ __('The system knows this one as :code - its name and short name are yours to change.', ['code' => $c->system_code]) }}</p>
                @endif
            </x-slot:header>

            <x-fieldset :title="__('About it')" :columns="2">
                <x-form.field name="componentForm.name" :label="__('Name')" wire:model="componentForm.name" required dusk="component-name" />
                <x-form.field name="componentForm.short_name" :label="__('Short name on the payslip')" wire:model="componentForm.short_name" required dusk="component-short" />
                <x-form.select
                    name="componentForm.kind" :label="__('Kind')"
                    :options="[SalaryComponent::KIND_EARNING => __('Earning'), SalaryComponent::KIND_DEDUCTION => __('Deduction')]" keyed
                    wire:model.live="componentForm.kind" :disabled="$c?->system_code !== null" required
                />
                <x-form.select
                    name="componentForm.calc" :label="__('Worked out as')"
                    :options="$calcLabels" keyed
                    wire:model.live="componentForm.calc" :disabled="$statutory" required dusk="component-calc"
                />
            </x-fieldset>

            @if ($c?->isStatutory())
                <div class="border-l-[3px] border-l-line bg-surface-tint px-5 py-4" role="note">
                    <p class="text-body text-ink-soft">
                        {{ $c->system_code === SalaryComponent::PT
                            ? __('Worked out from the slab below on each month’s gross. Switched on per staff member on their salary.')
                            : __('Worked out from the rates on Payroll settings, on the earnings that count for it. Switched on per staff member on their salary.') }}
                    </p>
                </div>
            @endif

            @if (in_array($calc, [SalaryComponent::CALC_PERCENT_OF, SalaryComponent::CALC_PERCENT_OF_GROSS], true) && ! $c?->isStatutory())
                <x-fieldset :title="__('The percent')" :columns="2">
                    <x-form.field name="componentForm.percent" inputmode="decimal" :label="__('Default percent')" :helper="__('Used where a template or salary leaves it empty.')" wire:model="componentForm.percent" dusk="component-percent" />
                    <div></div>
                    @if ($calc === SalaryComponent::CALC_PERCENT_OF)
                        <div class="flex flex-col gap-3 sm:col-span-2">
                            <p class="t-overline text-ink-muted">{{ __('A percent of') }}</p>
                            @forelse ($baseOptions as $base)
                                <x-form.checkbox name="componentForm.bases.{{ $base->id }}" :label="$base->name" wire:model="componentForm.bases.{{ $base->id }}" wire:key="base-{{ $base->id }}" />
                            @empty
                                <p class="text-sm text-ink-muted">{{ __('There is no earning to take a percent of yet.') }}</p>
                            @endforelse
                            @error('componentForm.bases')
                                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                </x-fieldset>
            @endif

            <x-fieldset :title="__('Rules')" :columns="2">
                <x-form.money name="componentForm.max_amount" :label="__('Upper limit a month')" :placeholder="__('No limit')" wire:model="componentForm.max_amount" />
                <div></div>
                @if ($isEarning)
                    <div class="flex flex-col gap-3 sm:col-span-2">
                        <x-form.checkbox name="componentForm.prorate" :label="__('Cut for days not paid (absent, leave without pay)')" :helper="__('Off for something paid in full whatever the attendance, like a phone allowance.')" wire:model="componentForm.prorate" />
                        <x-form.checkbox name="componentForm.counts_for_pf" :label="__('Counts for PF')" wire:model="componentForm.counts_for_pf" />
                        <x-form.checkbox name="componentForm.counts_for_esi" :label="__('Counts for ESI')" wire:model="componentForm.counts_for_esi" />
                        <x-form.checkbox name="componentForm.taxable" :label="__('Taxable income')" wire:model="componentForm.taxable" />
                    </div>
                @endif
            </x-fieldset>

            <x-fieldset :title="__('Accounts')" :columns="2">
                @if ($ledgerOptions === null)
                    <p class="text-sm text-ink-muted sm:col-span-2" dusk="component-ledger-fixed">{{ __('Posted to its own payable ledger in Accounts, always. There is nothing to choose.') }}</p>
                @else
                    <x-form.select
                        name="componentForm.ledger_id" :label="__('Accounts ledger')"
                        :options="$ledgerOptions" keyed
                        :placeholder="__('Default')"
                        :helper="$isEarning
                            ? __('Empty: the salary ledger for teaching or non-teaching staff. Only expense ledgers are listed.')
                            : __('Empty: Salary payable. Liability ledgers (held for somebody else) and income ledgers (kept by the school) are listed.')"
                        wire:model="componentForm.ledger_id"
                        wire:key="ledger-{{ $componentForm['kind'] ?? '' }}"
                        dusk="component-ledger"
                    />
                @endif
            </x-fieldset>

            @if ($c !== null && $c->calc === SalaryComponent::CALC_SLAB)
                <x-fieldset
                    :title="__('Slab')"
                    :note="__('From what gross, up to what gross, how much. The last band can be left open (“and above”). A new slab applies from its date; months before keep the old one.')"
                    :columns="1"
                >
                    @if ($slabDates !== [])
                        <p class="t-num text-sm text-ink-muted">{{ __('Saved from: :dates', ['dates' => collect($slabDates)->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y'))->implode(', ')]) }}</p>
                    @endif
                    <div class="max-w-xs">
                        <x-form.date name="slabFrom" :label="__('Applies from')" :value="$slabFrom" wire:model="slabFrom" required />
                    </div>
                    <div class="flex flex-col gap-3" dusk="slab-bands">
                        @foreach ($bands as $i => $band)
                            <div class="grid grid-cols-2 items-end gap-x-4 gap-y-3 border-b border-line-soft pb-3 sm:grid-cols-[1fr_1fr_1fr_auto]" wire:key="band-{{ $i }}">
                                <x-form.money name="bands.{{ $i }}.from" :label="__('Gross from')" wire:model="bands.{{ $i }}.from" />
                                <x-form.money name="bands.{{ $i }}.to" :label="__('Gross up to')" :placeholder="__('and above')" wire:model="bands.{{ $i }}.to" />
                                <x-form.money name="bands.{{ $i }}.amount" :label="$c->isEarning() ? __('Pays') : __('Cuts')" wire:model="bands.{{ $i }}.amount" />
                                @if (count($bands) > 1)
                                    <div class="pb-1"><x-button wire:click="removeBand({{ $i }})" variant="ghost" size="sm">{{ __('Take out') }}</x-button></div>
                                @endif
                            </div>
                        @endforeach
                        @error('bands')
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <x-button wire:click="addBand" variant="ghost" size="sm">{{ __('Add a band') }}</x-button>
                        <x-button wire:click="saveSlab" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="saveSlab" dusk="save-slab">{{ __('Save slab') }}</x-button>
                    </div>
                </x-fieldset>
            @elseif ($c === null && $calc === SalaryComponent::CALC_SLAB)
                <p class="text-sm text-ink-muted">{{ __('Add the component first; its slab is filled in next.') }}</p>
            @endif

            <x-slot:footer>
                <x-button wire:click="saveComponent" wire:loading.attr="disabled" wire:target="saveComponent" dusk="save-component">
                    <span wire:loading.remove wire:target="saveComponent">{{ $c ? __('Save') : __('Add component') }}</span>
                    <span wire:loading wire:target="saveComponent">{{ __('Saving…') }}</span>
                </x-button>
                @if ($c)
                    <x-button wire:click="toggleComponent({{ $c->id }})" variant="ghost">{{ $c->is_active ? __('Switch off') : __('Switch on') }}</x-button>
                    @if ($c->system_code === null)
                        <x-button wire:click="askRemoveComponent({{ $c->id }})" variant="ghost-danger" dusk="remove-component">{{ __('Remove') }}</x-button>
                    @endif
                @endif
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ================================================================ template drawer --}}
    @if ($templateId !== null)
        @php $t = $editingTemplate ?? null; @endphp
        <x-drawer wire:key="template-drawer" close="closeTemplate" :label="$t ? __('Edit :name', ['name' => $t->name]) : __('Add a template')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Salary template') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $t?->name ?? __('New template') }}</h2>
                @if ($t)
                    <p class="t-num pt-2 text-sm text-ink-soft">{{ trans_choice('{0}No staff are on it today.|{1}1 staff member is on it today.|[2,*]:count staff are on it today.', $templateStaff, ['count' => $templateStaff]) }}</p>
                @endif
            </x-slot:header>

            <x-fieldset :title="__('Name')" :columns="2">
                <x-form.field name="templateForm.name" :label="__('Template name')" :placeholder="__('TGT Teacher')" wire:model="templateForm.name" required dusk="template-name" />
            </x-fieldset>

            <x-fieldset
                :title="__('Components and their usual figures')"
                :note="__('Tick what this kind of post is paid. Rupees for a fixed amount, a percent for a percent; empty takes the component’s default. Basic here is only the starting figure for a new staff member - each person keeps their own. PF, ESI and PT are switched on per person.')"
                :columns="1"
            >
                <div class="flex flex-col">
                    @foreach ($lineComponents as $lc)
                        @php $isRupees = in_array($lc->calc, [SalaryComponent::CALC_FIXED, SalaryComponent::CALC_MANUAL], true); @endphp
                        <div class="grid grid-cols-1 items-end gap-x-6 gap-y-2 border-b border-line-soft py-3 sm:grid-cols-[minmax(0,1fr)_14rem]" wire:key="tline-{{ $lc->id }}">
                            <div>
                                <x-form.checkbox name="templateForm.lines.{{ $lc->id }}.on" :label="$lc->name" :helper="$howOf($lc)" wire:model.live="templateForm.lines.{{ $lc->id }}.on" />
                            </div>
                            @if (($templateForm['lines'][$lc->id]['on'] ?? false) && $lc->calc !== SalaryComponent::CALC_SLAB)
                                @if ($isRupees)
                                    <x-form.money name="templateForm.lines.{{ $lc->id }}.value" :label="__('Figure for :name', ['name' => $lc->name])" hide-label :suffix="$lc->calc === SalaryComponent::CALC_MANUAL ? __('a month, typed') : __('a month')" wire:model.blur="templateForm.lines.{{ $lc->id }}.value" />
                                @else
                                    <x-form.field name="templateForm.lines.{{ $lc->id }}.value" inputmode="decimal" :label="__('Percent for :name', ['name' => $lc->name])" hide-label :placeholder="__('Default')" wire:model.blur="templateForm.lines.{{ $lc->id }}.value" />
                                @endif
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-fieldset>

            @if ($t && $templateStaff > 0)
                <x-fieldset
                    :title="__('Change the staff on it too')"
                    :note="__('Their Basic, their gross and anything of their own stay as they are. See who changes and by how much, then apply from a date. Months before it keep the old salary.')"
                    :columns="2"
                >
                    <x-form.date name="templateFrom" :label="__('Applies from')" :value="$templateFrom" wire:model.live="templateFrom" required dusk="template-from" />
                    <div class="flex items-end">
                        <x-button wire:click="previewTemplate" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="previewTemplate" dusk="preview-template">{{ __('Show who changes') }}</x-button>
                    </div>
                </x-fieldset>

                @if ($templatePreview)
                    @include('livewire.payroll.partials.salary-change-preview', ['preview' => $templatePreview, 'dusk' => 'template-preview'])
                @endif
            @endif

            <x-slot:footer>
                @if ($templatePreview && $templatePreview['totals']['changed'] > 0)
                    <x-button
                        wire:click="applyTemplate"
                        data-confirm-title="{{ trans_choice('{1}Change 1 salary?|[2,*]Change :count salaries?', $templatePreview['totals']['changed'], ['count' => $templatePreview['totals']['changed']]) }}"
                        data-confirm-label="{{ __('Apply') }}"
                        wire:confirm="{{ __('This saves the template and gives :count staff a new salary from :date. Monthly gross moves by :diff in all. Months before keep the old salary.', ['count' => $templatePreview['totals']['changed'], 'date' => \Illuminate\Support\Carbon::parse($templateFrom)->format('d/m/Y'), 'diff' => Screen::signed($templatePreview['totals']['difference'])]) }}"
                        wire:loading.attr="disabled" wire:target="applyTemplate"
                        dusk="apply-template"
                    >
                        <span wire:loading.remove wire:target="applyTemplate">{{ trans_choice('{1}Save and change 1 salary|[2,*]Save and change :count salaries', $templatePreview['totals']['changed'], ['count' => $templatePreview['totals']['changed']]) }}</span>
                        <span wire:loading wire:target="applyTemplate">{{ __('Applying…') }}</span>
                    </x-button>
                @endif
                <x-button wire:click="saveTemplate" :variant="$templatePreview && $templatePreview['totals']['changed'] > 0 ? 'ghost' : 'primary'" wire:loading.attr="disabled" wire:target="saveTemplate" dusk="save-template">
                    {{ $t === null ? __('Add template') : ($templateStaff > 0 ? __('Save for new staff only') : __('Save')) }}
                </x-button>
                @if ($t)
                    <x-button wire:click="toggleTemplate({{ $t->id }})" variant="ghost">{{ $t->is_active ? __('Switch off') : __('Switch on') }}</x-button>
                    <x-button wire:click="askRemoveTemplate({{ $t->id }})" variant="ghost-danger" dusk="remove-template">{{ __('Remove') }}</x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ================================================================ staff salary drawer --}}
    @if ($staffId !== null && ($editingStaff ?? null))
        @php $p = $salaryPreview; @endphp
        <x-drawer wire:key="salary-drawer" close="closeSalary" :label="__('Salary of :name', ['name' => $editingStaff->fullName()])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Salary') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="salary-name">{{ $editingStaff->fullName() }}</h2>
                <p class="t-num pt-2 text-sm text-ink-soft">{{ $editingStaff->employee_code }} · {{ $editingStaff->postLabel() }}</p>
            </x-slot:header>

            <x-fieldset :title="__('From when')" :note="__('A template is optional: leave it empty and type the Basic, or one monthly figure, below.')" :columns="2">
                <x-form.date name="salary.from" :label="__('Applies from')" :value="$salary['from']" wire:model.live="salary.from" :helper="__('Months from this date are paid on this salary.')" required dusk="salary-from" />
                <x-form.select
                    name="salary.template_id" :label="__('Template (optional)')"
                    :options="$templates->filter(fn ($t) => $t->is_active || (string) $t->id === $salary['template_id'])->mapWithKeys(fn ($t) => [(string) $t->id => $t->name])->all()" keyed
                    :placeholder="__('No template')"
                    wire:model.live="salary.template_id" dusk="salary-template"
                />
                <x-form.money
                    name="salary.gross" :label="$needsGross ? __('Gross a month') : __('Gross a month (optional)')"
                    :helper="$needsGross ? __('Some earnings here are a percent of it.') : __('Type a gross and press Split to break it into the template’s parts.')"
                    wire:model.blur="salary.gross" :required="$needsGross" dusk="salary-gross"
                />
                <div class="flex items-end">
                    <x-button wire:click="splitGross" variant="ghost" size="sm" :disabled="$salary['template_id'] === ''" dusk="split-gross">{{ __('Split into the template') }}</x-button>
                </div>
            </x-fieldset>

            @php $hourly = ($salary['pay_basis'] ?? '') === \App\Models\Payroll\StaffSalaryStructure::PAY_HOURLY; @endphp
            <x-fieldset :title="__('How they are paid')" :columns="2">
                <x-form.radio-group
                    name="salary.pay_basis" :label="__('Pay basis')"
                    :options="[\App\Models\Payroll\StaffSalaryStructure::PAY_MONTHLY => __('By the month'), \App\Models\Payroll\StaffSalaryStructure::PAY_HOURLY => __('By the hour')]"
                    :helper="$hourly ? __('For guest and part-time staff. The hours are typed on each month’s sheet and paid as Basic; no days are cut.') : null"
                    wire:model.live="salary.pay_basis" dusk="salary-pay-basis"
                />
                @if ($hourly)
                    <x-form.money name="salary.hourly_rate" :label="__('Hourly rate')" :suffix="__('an hour')" wire:model.blur="salary.hourly_rate" required dusk="salary-hourly-rate" />
                @endif
            </x-fieldset>

            <x-fieldset :title="__('Components')" :note="__('Tick what this person is paid or cut. A figure that differs from the template is marked “Own figure” and survives a template change.')" :columns="1">
                @php $given = $salaryTemplate?->lines->keyBy('component_id') ?? collect(); @endphp
                <div class="flex flex-col">
                    @foreach ($lineComponents as $lc)
                        @php
                            $isRupees = in_array($lc->calc, [SalaryComponent::CALC_FIXED, SalaryComponent::CALC_MANUAL], true);
                            $on = (bool) ($salary['lines'][$lc->id]['on'] ?? false);
                            $value = (string) ($salary['lines'][$lc->id]['value'] ?? '');
                            $tl = $given->get($lc->id);
                            $personal = $lc->system_code === SalaryComponent::BASIC && $lc->calc === SalaryComponent::CALC_FIXED;
                            $own = $salaryTemplate && $on && ! $personal && ($tl === null || ($tl->value === null ? $value !== '' : ($value === '' || ! is_numeric(str_replace(',', '', $value)) || bccomp((string) $tl->value, str_replace(',', '', $value), 3) !== 0)));
                            $amount = $p['lines'][$lc->id]['full'] ?? null;
                        @endphp
                        <div class="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-x-6 gap-y-2 border-b border-line-soft py-3 sm:grid-cols-[minmax(0,1fr)_14rem_7rem]" wire:key="sline-{{ $lc->id }}">
                            <div class="col-span-2 sm:col-span-1">
                                <x-form.checkbox name="salary.lines.{{ $lc->id }}.on" :label="$lc->name" :helper="$howOf($lc)" wire:model.live="salary.lines.{{ $lc->id }}.on" />
                                @if ($own)
                                    <span class="t-overline mt-1 ml-7 inline-block bg-surface-tint px-2 py-1 text-copper-text">{{ __('Own figure') }}</span>
                                @endif
                            </div>
                            <div>
                                @if ($on && $lc->calc !== SalaryComponent::CALC_SLAB)
                                    @if ($isRupees)
                                        <x-form.money name="salary.lines.{{ $lc->id }}.value" :label="__('Figure for :name', ['name' => $lc->name])" hide-label wire:model.blur="salary.lines.{{ $lc->id }}.value" dusk="salary-line-{{ $lc->id }}" />
                                    @else
                                        <x-form.field name="salary.lines.{{ $lc->id }}.value" inputmode="decimal" :label="__('Percent for :name', ['name' => $lc->name])" hide-label :placeholder="__('Default')" wire:model.blur="salary.lines.{{ $lc->id }}.value" dusk="salary-line-{{ $lc->id }}" />
                                    @endif
                                @endif
                            </div>
                            <p class="t-num pb-2 text-right text-sm text-ink-soft">{{ $on && $amount !== null ? Screen::rupees($amount) : '' }}</p>
                        </div>
                    @endforeach
                </div>
            </x-fieldset>

            <x-fieldset :title="__('Deductions by law, and attendance')" :columns="2">
                <x-form.checkbox name="salary.pf_applicable" :label="__('PF')" :helper="$editingStaff->pf_uan ? __('UAN :uan', ['uan' => $editingStaff->pf_uan]) : __('No UAN on the staff record')" wire:model.live="salary.pf_applicable" />
                <x-form.checkbox name="salary.esi_applicable" :label="__('ESI')" :helper="$editingStaff->esi_number ? __('ESI no. :no', ['no' => $editingStaff->esi_number]) : __('No ESI number on the staff record')" wire:model.live="salary.esi_applicable" />
                <x-form.checkbox name="salary.pt_applicable" :label="__('Professional tax')" wire:model.live="salary.pt_applicable" />
                <x-form.checkbox name="salary.attendance_deduction" :label="__('Cut for days not paid')" :helper="__('Off for somebody whose salary never follows attendance, like the principal.')" wire:model.live="salary.attendance_deduction" />
                <div class="sm:col-span-2">
                    <x-form.field name="salary.note" :label="__('Note')" :placeholder="__('Annual increment, promotion…')" wire:model="salary.note" />
                </div>
            </x-fieldset>

            {{-- The month, worked out as it is typed: a full month, nothing cut. --}}
            <section class="flex flex-col gap-3" aria-live="polite" dusk="salary-preview">
                <h3 class="t-title text-xl">{{ __('A full month on this salary') }}</h3>
                @if ($hourly)
                    <p class="text-body text-ink-soft" dusk="salary-preview-hourly">{{ __('Paid by the hour: Basic here counts no hours. The sheet pays the hourly rate times the hours typed for the month.') }}</p>
                @endif
                @if ($p['error'])
                    <p class="border-l-[3px] border-l-error bg-error-fill px-5 py-4 text-body text-error" dusk="salary-preview-error">{{ $p['error'] }}</p>
                @else
                    <dl class="grid max-w-xl grid-cols-1 gap-3 border-y border-line py-4">
                        <div class="flex items-baseline justify-between gap-3"><dt class="t-overline text-ink-muted">{{ __('Gross') }}</dt><dd class="t-num font-medium text-ink" dusk="preview-gross">{{ Screen::rupees($p['gross']) }}</dd></div>
                        <div class="flex items-baseline justify-between gap-3"><dt class="t-overline text-ink-muted">{{ __('Deductions') }}</dt><dd class="t-num text-ink">{{ Screen::rupees($p['deductions']) }}</dd></div>
                        <div class="flex items-baseline justify-between gap-3"><dt class="t-overline text-ink-muted">{{ __('Take-home') }}</dt><dd class="t-num font-medium text-ink" dusk="preview-net">{{ Screen::rupees($p['net']) }}</dd></div>
                        @if (! \App\Support\Payroll\Rupees::isZero($p['employer_pf']) || ! \App\Support\Payroll\Rupees::isZero($p['employer_esi']))
                            <div class="flex items-baseline justify-between gap-3"><dt class="t-overline text-ink-muted">{{ __('School pays on top (PF, ESI)') }}</dt><dd class="t-num text-ink-soft">{{ Screen::rupees(\App\Support\Payroll\Rupees::add($p['employer_pf'], $p['employer_esi'])) }}</dd></div>
                        @endif
                    </dl>
                @endif
            </section>

            @if ($salaryHistory->isNotEmpty())
                <x-fieldset :title="__('Salary history')" :columns="1">
                    <ul class="flex flex-col">
                        @foreach ($salaryHistory as $v)
                            <li class="t-num flex flex-wrap justify-between gap-x-6 gap-y-1 border-b border-line-soft py-2 text-sm last:border-0" wire:key="hist-{{ $v->id }}">
                                <span>{{ __('From :date', ['date' => $v->effective_from->format('d/m/Y')]) }} · {{ $v->template?->name ?? __('No template') }}</span>
                                <span class="text-ink-soft">{{ __('Gross :amount', ['amount' => Screen::rupees($v->gross)]) }}@if ($v->note) · {{ $v->note }}@endif</span>
                            </li>
                        @endforeach
                    </ul>
                </x-fieldset>
            @endif

            <x-slot:footer>
                <x-button wire:click="saveSalary" wire:loading.attr="disabled" wire:target="saveSalary" dusk="save-salary">
                    <span wire:loading.remove wire:target="saveSalary">{{ __('Save salary') }}</span>
                    <span wire:loading wire:target="saveSalary">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ================================================================ raise drawer --}}
    @if ($raiseOpen)
        <x-drawer wire:key="raise-drawer" close="closeRaise" :label="__('Raise salaries')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Raise salaries') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Everybody at once, from a date') }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('Nothing changes until you press Apply.') }}</p>
            </x-slot:header>

            <x-fieldset :title="__('The raise')" :columns="2">
                <x-form.select name="raise.component_id" :label="__('Raise')" :options="$raiseComponents->mapWithKeys(fn ($c) => [(string) $c->id => $c->name])->all()" keyed wire:model.live="raise.component_id" required dusk="raise-component" />
                <x-form.select name="raise.mode" :label="__('By')" :options="['percent' => __('Percent'), 'amount' => __('Rupees')]" keyed wire:model.live="raise.mode" required />
                @if ($raise['mode'] === 'amount')
                    <x-form.money name="raise.value" :label="__('Rupees more a month')" wire:model.live.debounce.400ms="raise.value" required dusk="raise-value" />
                @else
                    <x-form.field name="raise.value" inputmode="decimal" :label="__('Percent more')" :placeholder="__('5')" wire:model.live.debounce.400ms="raise.value" required dusk="raise-value" />
                @endif
                <x-form.date name="raise.from" :label="__('Applies from')" :value="$raise['from']" wire:model.live="raise.from" required dusk="raise-from" />
                <x-form.select
                    name="raise.template_id" :label="__('Only staff on')"
                    :options="$templates->mapWithKeys(fn ($t) => [(string) $t->id => $t->name])->all()" keyed
                    :placeholder="__('Every template')"
                    wire:model.live="raise.template_id"
                />
                <div class="flex items-end">
                    <x-button wire:click="previewRaise" variant="secondary" size="sm" wire:loading.attr="disabled" wire:target="previewRaise" dusk="preview-raise">{{ __('Show who changes') }}</x-button>
                </div>
            </x-fieldset>

            @if ($raisePreview)
                @include('livewire.payroll.partials.salary-change-preview', ['preview' => $raisePreview, 'dusk' => 'raise-preview'])
            @endif

            <x-slot:footer>
                @if ($raisePreview && $raisePreview['totals']['changed'] > 0)
                    <x-button
                        wire:click="applyRaise"
                        data-confirm-title="{{ trans_choice('{1}Raise 1 salary?|[2,*]Raise :count salaries?', $raisePreview['totals']['changed'], ['count' => $raisePreview['totals']['changed']]) }}"
                        data-confirm-label="{{ __('Apply') }}"
                        wire:confirm="{{ __('This gives :count staff a new salary from :date. Monthly gross moves by :diff in all. Months before keep the old salary.', ['count' => $raisePreview['totals']['changed'], 'date' => \Illuminate\Support\Carbon::parse($raise['from'])->format('d/m/Y'), 'diff' => Screen::signed($raisePreview['totals']['difference'])]) }}"
                        wire:loading.attr="disabled" wire:target="applyRaise"
                        dusk="apply-raise"
                    >
                        <span wire:loading.remove wire:target="applyRaise">{{ trans_choice('{1}Apply to 1 staff member|[2,*]Apply to :count staff', $raisePreview['totals']['changed'], ['count' => $raisePreview['totals']['changed']]) }}</span>
                        <span wire:loading wire:target="applyRaise">{{ __('Applying…') }}</span>
                    </x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ================================================================ confirmations --}}
    @if ($confirmingComponentRemoval !== null)
        @php $rc = $components->firstWhere('id', $confirmingComponentRemoval); @endphp
        @if ($rc)
            <x-confirm
                :title="__('Remove :name?', ['name' => $rc->name])"
                :body="__('If no template, salary or payslip has used it, it is deleted. Otherwise it is switched off: old payslips still show it, and new salaries leave it out.')"
                :confirm="__('Remove')"
                action="removeComponent"
                cancel="cancelRemoveComponent"
            />
        @endif
    @endif

    @if ($confirmingTemplateRemoval !== null)
        @php $rt = $templates->firstWhere('id', $confirmingTemplateRemoval); @endphp
        @if ($rt)
            <x-confirm
                :title="__('Remove template “:name”?', ['name' => $rt->name])"
                :body="__('If no staff salary has used it, it is deleted. Otherwise it is switched off: those salaries stay exactly as they are, and it is not offered for new ones.')"
                :confirm="__('Remove')"
                action="removeTemplate"
                cancel="cancelRemoveTemplate"
            />
        @endif
    @endif
</div>
