{{--
 | "Assign fees to students" (owner, 2026-10-14; made as simple as possible
 | on 2026-11-01). One class, one list, one Save:
 |
 |   filters  - Class, Section, Category, House, Search;
 |   fees     - what the class pays, one line per fee chart;
 |   list     - every student: a tick (has the fees), the fee chart when the
 |              class is on two or more, and what they are billed;
 |   Save     - in a bar at the foot, saying what will change, behind the
 |              app's own confirm.
 |
 | A student who has paid is locked: tick and chart cannot change here.
--}}
@php
    use App\Support\Fees\Money;

    $chartName = $class !== null && $pageChart !== null ? ($class['charts'][$pageChart] ?? '') : '';
    $changes = count($plan['give']) + count($plan['take']);
    // Whole rupees unless there are paise: ₹20,700, ₹1,234.50.
    $rs = fn (float $amount) => Money::rupees($amount, paise: fmod(round($amount * 100), 100.0) !== 0.0);
    $filtered = $section || $category !== '' || $house !== '' || $search !== '';
@endphp
{{-- Below lg the help button floats over the bottom right corner: room
     at the foot so the last button can scroll clear of it. --}}
<div class="flex flex-col gap-6 pb-20 lg:pb-0">
    <x-page-header
        :title="__('Assign fees to students')"
        :subtitle="__('Pick a class. Tick the students who pay its fees, untick those who do not, and press Save.')"
    >
        @if ($fromChartName !== null)
            <x-slot:eyebrow>
                {{-- The fee chart this page was opened from. --}}
                <span class="inline-flex flex-wrap items-center gap-2" dusk="from-chart">
                    <span class="t-overline text-ink-muted">{{ __('Fee chart') }}</span>
                    <span class="t-overline border border-copper bg-surface-tint px-2 py-0.5 text-copper-text">{{ $fromChartName }}</span>
                </span>
            </x-slot:eyebrow>
        @endif
        <x-slot:actions>
            @if ($guide !== [])
                <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @endif
            <x-button variant="ghost" :href="route('fees.setup')" wire:navigate dusk="back-to-setup">{{ __('Back to Fee setup') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="give-fees-2" :steps="$guide" />

    @if ($session === null)
        <x-card tone="raised" accent="copper" :lift="false">
            <p class="px-2 py-6 text-body text-ink-soft">{{ __('There is no current session yet. Start one on Sessions first.') }}</p>
        </x-card>
    @else
        @if ($closed)
            <div class="flex flex-col gap-1 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4" dusk="give-closed">
                <p class="t-overline text-ink-muted">{{ __('Read only') }}</p>
                <p class="text-body text-ink-soft">{{ __('The :session session is closed, so no fees can be given in it.', ['session' => $session->name]) }}</p>
            </div>
        @endif

        {{-- ================================================ filters --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5" data-guide="give-filters">
            <x-form.select name="pickClass" :label="__('Class')" :options="$classOptions" keyed :placeholder="__('Select class')" wire:model.live="pickClass" dusk="pick-class" />
            <x-form.select name="section" :label="__('Section')" :options="$sections" keyed :placeholder="__('All sections')" wire:model.live="section" :disabled="$class === null" />
            <x-form.select name="category" :label="__('Category')" :options="$categories" keyed :placeholder="__('All categories')" wire:model.live="category" :disabled="$class === null" dusk="filter-category" />
            <x-form.select name="house" :label="__('House')" :options="$houses" keyed :placeholder="__('All houses')" wire:model.live="house" :disabled="$class === null" dusk="filter-house" />
            <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or admission number')" wire:model.live.debounce.300ms="search" :disabled="$class === null" />
        </div>

        @if ($class === null)
            {{-- ======================================== nothing picked yet --}}
            <div class="border border-dashed border-line-strong px-6 py-12 text-center" dusk="give-pick-first">
                @if ($problem !== null)
                    <p class="text-lead text-ink" dusk="give-problem">{{ $problem }}</p>
                @else
                    <p class="text-lead text-ink">{{ __('Pick a class to see its students') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Only the classes on the fee chart are in the list.') }}</p>
                @endif
            </div>
        @elseif ($class['groups'] === [])
            <div class="border border-dashed border-line-strong px-6 py-12 text-center" dusk="give-no-fees">
                <p class="text-lead text-ink">{{ __(':class has no fees yet', ['class' => $classOptions[$classId] ?? '']) }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Type its fees on the Fee setup chart and save them, then come back.') }}</p>
                <x-button class="mt-4" variant="ghost" :href="route('fees.setup')" wire:navigate>{{ __('Back to Fee setup') }}</x-button>
            </div>
        @else
            {{-- ====================================== the class's fees --}}
            <div class="flex flex-col gap-2 border-l-[3px] border-l-copper bg-surface-sunk px-5 py-4" data-guide="give-fees" dusk="group-fees">
                <p class="t-overline text-ink-muted">{{ __('Fees of :class', ['class' => $class['name']]) }}</p>
                <p class="text-body text-ink" dusk="fees-line-{{ $pageChart }}">
                    {{ $class['fees'][$pageChart] !== [] ? implode(' · ', $class['fees'][$pageChart]) : __('No fees typed on the chart yet') }}
                    @isset($class['not_ready'][$pageChart])
                        <span class="block text-sm text-warning">{{ $class['not_ready'][$pageChart] }}</span>
                    @endisset
                </p>
                <p class="text-sm text-ink-muted">{{ __('A student who joined mid-session pays :rule.', ['rule' => mb_strtolower($ruleLabel)]) }}</p>
            </div>

            {{-- ============================================== the list --}}
            <p class="t-overline text-ink-muted" dusk="student-count">
                <span wire:loading.remove wire:target="section,search,category,house,pickClass">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $rows->count(), ['count' => $rows->count()]) }} · {{ trans_choice('{0}nobody has these fees yet|{1}1 has these fees|[2,*]:count have these fees', $rows->where('here', true)->where('has', true)->count(), ['count' => $rows->where('here', true)->where('has', true)->count()]) }}
                </span>
                <span wire:loading wire:target="section,search,category,house,pickClass">{{ __('Searching…') }}</span>
            </p>

            @php $partly = $rows->where('here', true)->where('has', true)->where('partial', true)->count(); @endphp
            @if ($partly > 0)
                {{-- A fee added to the group after they got it (owner, 2026-11-18). --}}
                <p class="max-w-prose border-l-[3px] border-l-warning pl-4 text-body leading-6 text-ink-soft" data-partly>
                    {{ trans_choice('{1}1 student has these fees but not a fee added to them later. Press Save to give it.|[2,*]:count students have these fees but not a fee added to them later. Press Save to give it to them.', $partly, ['count' => $partly]) }}
                </p>
            @endif

            @if ($rows->isEmpty())
                <div class="border border-dashed border-line-strong px-6 py-12 text-center" dusk="students-empty">
                    <p class="text-lead text-ink">{{ $filtered ? __('No student matches') : __('No students in this class this session') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ $filtered ? __('Clear the search or pick All in each filter.') : __('Admit students into this class first.') }}</p>
                </div>
            @else
                @php
                    // A box that can change: this chart's student who is not locked, and
                    // the change is one this person may make - or a student of another
                    // chart with no fees there, who would join this one.
                    $canTickRow = fn (array $r) => ! $r['locked'] && ($r['here']
                        ? ($r['has'] ? $canTake : $canAdd && $r['can_give'])
                        : $canAdd && ! $r['has']);
                    $tickable = $rows->filter($canTickRow)->keys()->all();
                    $allOn = $rows->filter(fn (array $r) => $r['here'] ? $r['has'] || ($canAdd && $r['can_give']) : $canAdd && ! $r['has'])->keys()->diff($tickedNow)->isEmpty();
                @endphp
                <div class="overflow-x-auto border border-line-soft bg-surface-raised" data-guide="give-students" dusk="students-box">
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-14 py-3 pr-2 pl-4">
                                    @if ($tickable !== [])
                                        <label class="inline-flex h-10 w-10 items-center justify-center">
                                            <input type="checkbox" class="h-4 w-4 accent-copper" @checked($allOn) wire:click="tickAll" dusk="tick-all" />
                                            <span class="sr-only">{{ __('All') }}</span>
                                        </label>
                                    @endif
                                </th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Student') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Section') }}</th>
                                <th class="t-overline py-3 pr-4 pl-3 text-ink-muted">{{ __('Fees') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $id => $r)
                                @php
                                    $student = $r['student'];
                                    $moving = in_array($id, $plan['move'], true);
                                    $gets = in_array($id, $plan['give'], true);
                                    $loses = in_array($id, $plan['take'], true);
                                    $canTick = $canTickRow($r);
                                    $otherChart = $r['here'] ? null : ($class['charts'][$r['chart_id']] ?? '');
                                @endphp
                                <tr wire:key="st-{{ $id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-tint' => $moving || $gets || $loses]) dusk="student-{{ $id }}">
                                    <td class="w-14 py-2 pr-2 pl-4 align-middle" data-cell="identity">
                                        @if ($canTick || ($r['here'] && $r['has']))
                                            <label class="inline-flex h-10 w-10 items-center justify-center">
                                                <input type="checkbox" class="h-5 w-5 accent-copper disabled:opacity-50 md:h-4 md:w-4" value="{{ $id }}" wire:model.live="ticked" @disabled(! $canTick) dusk="tick-{{ $id }}" />
                                                <span class="sr-only">{{ __('Fees for :name', ['name' => $student->fullName()]) }}</span>
                                            </label>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            <x-student-photo :student="$student" size="sm" />
                                            <span class="min-w-0">
                                                <span class="block font-medium text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                                <span class="t-num block text-sm text-ink-muted">
                                                    {{ $student->admission_no ?? '—' }}
                                                    @if ($r['joined_mid_session'])
                                                        · <span class="text-copper-text" dusk="joined-{{ $id }}">{{ __('Joined mid-session') }}</span>
                                                    @endif
                                                </span>
                                            </span>
                                        </span>
                                    </td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Section') }}">
                                        {{ $r['enrollment']->section?->name ?? '—' }}@if ($r['enrollment']->roll_no) <span class="t-num text-ink-muted">· {{ __('Roll :no', ['no' => $r['enrollment']->roll_no]) }}</span>@endif
                                    </td>
                                    <td class="py-3 pr-4 pl-3" data-label="{{ __('Fees') }}" dusk="status-{{ $id }}">
                                        <span class="flex flex-col items-start gap-1">
                                            @if ($otherChart !== null)
                                                {{-- On another fee chart: shown, changed only from that chart's page. --}}
                                                <span class="t-overline bg-surface-sunk px-2 py-0.5 whitespace-nowrap text-ink-muted" dusk="other-chart-{{ $id }}">{{ __('On :chart', ['chart' => $otherChart]) }}</span>
                                                @if ($r['has'])
                                                    <span class="text-sm text-ink-muted">{{ __('Has the fees of :chart. To give this chart\'s fees, take those off on the :chart page first.', ['chart' => $otherChart]) }}</span>
                                                @elseif ($moving)
                                                    <span class="t-overline bg-success-fill px-2 py-0.5 whitespace-nowrap text-success" dusk="will-move-{{ $id }}">{{ __('Moves to :chart and gets its fees when you save', ['chart' => $chartName]) }}</span>
                                                @elseif ($canTick)
                                                    <span class="text-sm text-ink-muted">{{ __('No fees yet. Tick to move them to :chart.', ['chart' => $chartName]) }}</span>
                                                @endif
                                            @elseif ($r['has'])
                                                <span class="t-overline {{ $r['partial'] ? 'bg-warning-fill text-warning' : 'bg-success-fill text-success' }} px-2 py-0.5 whitespace-nowrap">{{ $r['partial'] ? __('Partly') : __('Has fees') }}</span>
                                                <span class="t-num text-sm text-ink-soft">{{ __('Billed :billed · Paid :paid', ['billed' => $rs((float) ($r['amount'] ?? 0)), 'paid' => $rs((float) $r['paid'])]) }}</span>
                                                @if ($r['partial'])
                                                    <span class="text-sm text-ink-muted">{{ __('A fee added later is missing. Press Save to give it.') }}</span>
                                                @endif
                                            @elseif ($r['can_give'])
                                                <span class="t-overline border border-line-strong px-2 py-0.5 whitespace-nowrap text-ink">{{ __('Not given yet') }}</span>
                                                <span class="t-num text-sm text-ink-soft">{{ __('Will be billed :amount', ['amount' => $rs((float) $r['will_pay'])]) }}</span>
                                                @if ($canTick && ! $gets)
                                                    <span class="text-sm text-ink-muted">{{ __('Tick and press Save to give them') }}</span>
                                                @endif
                                            @else
                                                <span class="t-overline bg-surface-sunk px-2 py-0.5 whitespace-nowrap text-ink-muted">{{ __('Nothing to give') }}</span>
                                                <span class="text-sm text-ink-muted">{{ $r['nothing_reason'] }}</span>
                                            @endif

                                            @if ($otherChart !== null)
                                            @elseif ($r['locked'])
                                                <span class="text-sm text-ink-muted">{{ __('Paid some, so it cannot change here') }}</span>
                                            @elseif ($gets)
                                                <span class="t-overline bg-success-fill px-2 py-0.5 whitespace-nowrap text-success" dusk="will-give-{{ $id }}">{{ __('Gets the fees when you save') }}</span>
                                            @elseif ($loses)
                                                <span class="t-overline bg-error-fill px-2 py-0.5 whitespace-nowrap text-error" dusk="will-take-{{ $id }}">{{ __('Fees come off when you save') }}</span>
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- ================================================= save --}}
                @if ($canAdd || $canTake)
                    {{-- Below lg the help button floats over the bottom right corner,
                         so the bar keeps that corner clear (as on the fee chart). --}}
                    <div class="sticky bottom-0 z-20 flex flex-col gap-3 border-t border-l-[3px] border-t-line-strong border-l-copper bg-surface-raised py-3 pr-20 pl-4 sm:flex-row sm:items-center sm:justify-between sm:pr-52 lg:pr-4" data-guide="give-save" dusk="give-bar">
                        <p class="t-num text-body text-ink" aria-live="polite" dusk="changes-line">
                            {{ $changes === 0 ? __('No changes yet.') : implode(' · ', array_filter([
                                $plan['give'] !== [] ? trans_choice('{1}1 student gets the fees|[2,*]:count students get the fees', count($plan['give']), ['count' => count($plan['give'])]).($plan['give_total'] > 0 ? ' ('.$rs($plan['give_total']).')' : '') : null,
                                $plan['take'] !== [] ? trans_choice('{1}1 student loses them|[2,*]:count students lose them', count($plan['take']), ['count' => count($plan['take'])]) : null,
                                $plan['move'] !== [] ? trans_choice('{1}1 of them moves from another fee chart|[2,*]:count of them move from another fee chart', count($plan['move']), ['count' => count($plan['move'])]) : null,
                            ])) }}
                        </p>
                        <x-button
                            wire:click="save"
                            :disabled="$changes === 0"
                            data-confirm-title="{{ __('Save the :chart fees of :class?', ['chart' => $chartName, 'class' => $class['name']]) }}"
                            data-confirm-label="{{ __('Save') }}"
                            wire:confirm="{{ __('Ticked students get these fees on their instalment dates. Unticked students lose them: their unpaid bills are cancelled. Nobody else changes. Continue?') }}"
                            wire:loading.attr="disabled"
                            wire:target="save"
                            class="w-full sm:w-auto"
                            dusk="save-ticks"
                        >
                            <span wire:loading.remove wire:target="save">{{ __('Save') }}</span>
                            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                        </x-button>
                    </div>
                @endif
            @endif
        @endif
    @endif
</div>
