{{--
 | The counter (M08-08).
 |
 | Every figure in the outstanding table is read-only. The cashier chooses a
 | student, a figure and a mode; how that figure is spread is the service's
 | decision, not theirs. That is the whole design, and it is why there is no
 | editable cell anywhere below.
 |
 | The list stays on the page. A student opens in a side panel over it, like
 | a student's record does: "Collect" on a row opens it on taking a payment,
 | the row itself on the assigned fees and dues.
--}}
@php
    $needsReference = fn (?string $mode) => in_array($mode, ['CHEQUE', 'DD', 'BANK', 'UPI', 'CARD', 'ONLINE'], true);

    // Taking money is its own permission. Without it the counter is a
    // look-up: a student's dues open, nothing that takes a payment does.
    $canCollect = Gate::allows('fees.collect:add');
    // "Change mode" on a receipt: the same people who may cancel one.
    $canChangeMode = Gate::allows('fees.receipt.cancel');
    $canAssign = Gate::allows('fees.setup:add');
    $showCollect = $canCollect && $panel === 'collect';
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Collect fees')"
        :subtitle="$canCollect
            ? __('Find the student, see what is owed, take the payment. The amounts are worked out — nothing here is typed over.')
            : __('Find the student and see what is owed. The amounts are worked out — nothing here is typed over.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="collect-fees" :steps="$guide" />

    {{-- ------------------------------------------------- find the student --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-5">
            {{-- Search, narrowed by class and section. A class on its own
                 lists that class, so a cashier can walk down it. --}}
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-12 lg:items-start">
                <div class="sm:col-span-2 lg:col-span-4" data-guide="find-student">
                    <x-form.field
                        name="search"
                        :label="__('Student')"
                        :helper="__('Name, admission number, or a mobile number.')"
                        wire:model.live.debounce.350ms="search"
                        placeholder="{{ __('Start typing…') }}"
                        autofocus
                    />
                </div>
                {{-- Class and Section side by side in their own half, so the
                     guide can point at both; the columns are what they were. --}}
                <div class="grid grid-cols-1 gap-5 sm:col-span-2 sm:grid-cols-2 lg:col-span-5 lg:items-start" data-guide="class-section">
                    <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="class" />
                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        :options="$sections"
                        :placeholder="$class ? __('All sections') : __('Pick a class first')"
                        :disabled="! $class"
                        wire:model.live="section"
                    />
                </div>
                {{-- Fee status (owner 2026-11-16): whole year paid, paid some
                     and still owing, or nothing paid yet. --}}
                <div class="sm:col-span-2 lg:col-span-3" data-guide="fee-status-filter">
                    <x-form.select
                        name="status"
                        :label="__('Fee status')"
                        :options="$statuses"
                        :keyed="true"
                        :placeholder="__('All students')"
                        wire:model.live="status"
                        dusk="fee-status-filter"
                    />
                </div>
            </div>

            <div class="flex items-center justify-between gap-3">
                <p class="t-overline text-ink-muted">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $matches->total(), ['count' => $matches->total()]) }}
                </p>
                @if ($search !== '' || $class || $status !== '')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>

            @if ($matches->isNotEmpty())
                <ul class="flex flex-col border-t border-line-soft" data-guide="student-list">
                    @foreach ($matches as $match)
                        <li wire:key="match-{{ $match->id }}" @class([
                            'flex items-center gap-3 border-b border-line-soft pr-2 transition-colors hover:bg-surface-alt',
                            'bg-surface-tint' => $studentId === $match->id,
                        ])>
                            {{-- The row opens the details; Collect is the quick way. --}}
                            <button
                                type="button"
                                wire:click="choose({{ $match->id }})"
                                class="flex min-w-0 flex-1 items-center gap-4 px-2 py-3 text-left"
                                @if ($loop->first) data-guide="open-details" @endif
                            >
                                <x-person-photo :person="$match" size="sm" />
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-ink">
                                        {{ $match->fullName() }} <x-rte-badge :student="$match" class="ml-1" />
                                        @if (in_array($match->id, $unassigned, true))
                                            <span class="t-overline ml-1 inline-block bg-warning-fill px-2 py-0.5 align-middle text-warning" dusk="no-fees-badge" title="{{ __('No fees are assigned to this student this session') }}">{{ __('No fees assigned') }}</span>
                                        @elseif (in_array($match->id, $tcTaken, true) && (($feeStatus[$match->id]['state'] ?? 'paid') === 'paid'))
                                            {{-- Dues closed on TC (owner, 2026-11-19). --}}
                                            <span class="t-overline ml-1 inline-block bg-surface-sunk px-2 py-0.5 align-middle text-ink-muted" dusk="tc-taken-badge-{{ $match->id }}" title="{{ __('The dues were closed when the student took a TC') }}">{{ __('TC taken') }}</span>
                                        @elseif ($rowStatus = $feeStatus[$match->id] ?? null)
                                            {{-- Due, not due yet or fully paid (owner, 2026-11-16). --}}
                                            @if ($rowStatus['state'] === 'due')
                                                <span class="t-overline ml-1 inline-block bg-error-fill px-2 py-0.5 align-middle text-error" dusk="fee-status-{{ $match->id }}" title="{{ __('Instalments past their date and still unpaid') }}">
                                                    {{ trans_choice('{1}Due ₹:amount · 1 instalment|[2,*]Due ₹:amount · :count instalments', $rowStatus['count'], ['amount' => \App\Support\Fees\Money::group($rowStatus['amount']), 'count' => $rowStatus['count']]) }}
                                                </span>
                                            @elseif ($rowStatus['state'] === 'upcoming')
                                                <span class="t-overline ml-1 inline-block bg-surface-alt px-2 py-0.5 align-middle text-ink-muted" dusk="fee-status-{{ $match->id }}" title="{{ __('Nothing is due yet') }}">
                                                    {{ $rowStatus['next'] ? __('Nothing due · next on :date', ['date' => $rowStatus['next']->format('d/m/Y')]) : __('Nothing due') }}
                                                </span>
                                            @else
                                                <span class="t-overline ml-1 inline-block bg-success-fill px-2 py-0.5 align-middle text-success" dusk="fee-status-{{ $match->id }}" title="{{ __('All fees this session are paid') }}">{{ __('Fully paid') }}</span>
                                            @endif
                                        @endif
                                    </span>
                                    <span class="t-num block text-sm text-ink-muted">
                                        {{ $match->admission_no }}
                                        @if ($match->enrollments->first()?->schoolClass)
                                            · {{ $match->enrollments->first()->classLabel() }}
                                        @endif
                                        @isset($feeCharts[$match->id])
                                            · <span class="text-copper-text" dusk="fee-chart-{{ $match->id }}" title="{{ __('The fee chart this student follows') }}">{{ __(':chart chart', ['chart' => $feeCharts[$match->id]]) }}</span>
                                        @endisset
                                    </span>
                                    {{-- Father's name and mobile, else the mother's (owner, 2026-11-23). --}}
                                    @php $parent = $match->namedParent(); @endphp
                                    @if ($parent)
                                        <span class="block text-sm text-ink-muted" dusk="parent-{{ $match->id }}">
                                            {{ $parent->relationshipLabel() }}: <span class="text-ink-soft">{{ $parent->name }}</span>@if (filled($parent->mobile)) · <span class="t-num">{{ $parent->mobile }}</span>@endif
                                        </span>
                                    @endif
                                </span>
                                <span class="t-label hidden shrink-0 text-sm text-ink-muted sm:inline">{{ __('Details') }} →</span>
                            </button>
                            @if ($canAssign && in_array($match->id, $unassigned, true))
                                {{-- No fees yet: nothing to collect, so give them first. --}}
                                <x-button size="sm" variant="copper" wire:click="askAssign({{ $match->id }})" wire:loading.attr="disabled" wire:target="askAssign({{ $match->id }})" dusk="assign-fees-{{ $match->id }}">
                                    {{ __('Assign fees') }}
                                </x-button>
                            @elseif ($canCollect)
                                <x-button size="sm" wire:click="collectFor({{ $match->id }})" wire:loading.attr="disabled" wire:target="collectFor({{ $match->id }})" :data-guide="$loop->first ? 'open-collect' : null">
                                    {{ __('Collect') }}
                                </x-button>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @if ($matches->hasPages())
                    <div>{{ $matches->links() }}</div>
                @endif
            @elseif (mb_strlen(trim($search)) >= 2)
                <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                    {{ __('Nobody matches “:term”.', ['term' => $search]) }}
                </p>
            @elseif ($class)
                <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                    {{ __('No students in this class this session.') }}
                </p>
            @else
                <p class="border-t border-line-soft pt-4 text-body text-ink-muted">
                    {{ __('No students this session.') }}
                </p>
            @endif
        </div>
    </x-card>

    {{-- A quiet, honest note: these figures follow rules nobody has signed. --}}
    <p class="text-sm text-ink-muted">
        {{ __('Working to proposed rules pending the accountant’s sign-off:') }}
        {{ implode(' · ', $unsigned) }}.
    </p>

    {{-- ======================================================= the side panel
         One panel, two views: Collect (take a payment, with every fee
         assigned) and Details (the assigned fees and dues, as a report). --}}
    @if ($student && $quote && $sheet)
        @php
            $statusLabel = [
                'PAID' => [__('Paid'), 'bg-success-fill text-success'],
                'PART_PAID' => [__('Part paid'), 'bg-warning-fill text-warning'],
                'OVERDUE' => [__('Overdue'), 'bg-error-fill text-error'],
                'DUE' => [__('Due'), 'bg-surface-sunk text-ink-soft'],
                'WRITTEN_OFF' => [__('Written off'), 'bg-surface-sunk text-ink-muted'],
                'TC_TAKEN' => [__('TC taken'), 'bg-surface-sunk text-ink-muted'],
                'CARRIED' => [__('Carried forward'), 'bg-surface-sunk text-ink-muted'],
                'RTE' => [__('RTE'), 'bg-surface-tint text-copper-text'],
            ];
            $money = fn ($value) => \App\Support\Fees\Money::group($value);
        @endphp

        <x-drawer wire:key="fees-drawer" close="clearStudent" :label="__('Fees for :name', ['name' => $student->fullName()])" :wide="true">
            <x-slot:header>
                <div class="flex flex-col gap-4">
                    <div class="flex items-center gap-4">
                        <x-student-link :student="$student"><x-person-photo :person="$student" size="md" /></x-student-link>
                        <div class="min-w-0">
                            <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no }}</span></p>
                            <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink"><x-student-link :student="$student" /></h2>
                            <p class="flex flex-wrap items-center gap-2 pt-2 text-sm text-ink-soft">
                                {{ $enrollment?->classLabel() ?? __('Not enrolled this session') }}
                                @isset($feeCharts[$student->id])
                                    <span class="t-overline border border-line-strong px-2 py-0.5 text-ink" dusk="panel-fee-chart" title="{{ __('The fee chart this student follows') }}">{{ __('Fee chart: :chart', ['chart' => $feeCharts[$student->id]]) }}</span>
                                @endisset
                                {{-- The student's board (owner, 2026-11-20): an exception to
                                     "board never shown" - the cashier must see it here. --}}
                                @if ($boardName = $student->lookupLabel('board_code'))
                                    <span class="t-overline border border-line-strong px-2 py-0.5 text-ink" dusk="panel-board" title="{{ __('The board this student studies under') }}">{{ __('Board: :board', ['board' => $boardName]) }}</span>
                                @endif
                                {{-- The school (accounts company) the money goes to - only with two or more. --}}
                                <x-company-chip :name="$companyChip ?? null" dusk="panel-company" />
                                @if ($student->is_rte)
                                    {{-- Worded, not only coloured: the parent pays only what RTE does not cover. --}}
                                    <span class="t-overline bg-copper px-2 py-0.5 text-ink-invert" dusk="rte-badge" title="{{ __('Admitted under the RTE quota - covered fees are paid by the government') }}">{{ __('RTE') }}</span>
                                @endif
                                @if ($quote['advance'] > 0)
                                    <span class="t-overline bg-surface-tint px-2 py-0.5 text-copper-text">
                                        {{ __(':amount in credit', ['amount' => \App\Support\Fees\Money::rupees($quote['advance'])]) }}
                                    </span>
                                @endif
                            </p>
                        </div>

                        {{-- The panel's own walk-through, for the view it is on;
                             the page's "Show me how" never starts it. --}}
                        @php $drawerGuideId = $showCollect ? 'collect-fees-take-payment' : 'collect-fees-details'; @endphp
                        <div class="ml-auto shrink-0 self-start">
                            <x-button variant="ghost" size="sm" @click="$dispatch('guide-start', { id: '{{ $drawerGuideId }}' })" dusk="show-me-how-drawer">{{ __('Show me how') }}</x-button>
                        </div>
                        <x-guide :id="$drawerGuideId" :steps="$showCollect ? $drawerGuides['collect'] : $drawerGuides['details']" :only="true" />
                    </div>

                    {{-- The two views of one student. Only one without Collect,
                         and a tab strip with one tab is not a choice. --}}
                    @if ($canCollect)
                    <div class="flex gap-6 border-b border-line" role="tablist" data-guide="panel-tabs">
                        @foreach (['collect' => __('Collect'), 'details' => __('Assigned fees & dues')] as $key => $label)
                            <button
                                type="button"
                                role="tab"
                                aria-selected="{{ $panel === $key ? 'true' : 'false' }}"
                                wire:click="showPanel('{{ $key }}')"
                                @class([
                                    't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                                    'border-copper text-copper-text' => $panel === $key,
                                    'border-transparent text-ink-muted hover:text-ink' => $panel !== $key,
                                ])
                            >{{ $label }}</button>
                        @endforeach
                    </div>
                    @endif
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-8">
                {{-- On the dues report each figure opens where it is itemised:
                     what was charged and paid on the student's full record,
                     what is owed on the counter ready to take it. Not on
                     Collect - the payment form below would lose what was
                     typed into it, and the fees are listed under it anyway. --}}
                @php
                    $record = ! $showCollect && Gate::allows('fees.dues') ? route('fees.student', $student->id) : null;
                    $owed = match (true) {
                        $showCollect => null,
                        $canCollect => route('fees.collect', ['student' => $student->id, 'view' => 'collect']),
                        Gate::allows('fees.dues') => route('fees.dues', ['search' => $student->admission_no]),
                        default => null,
                    };
                @endphp
                {{-- Read left to right as the sum: assigned, less concession and
                     waivers, less paid, plus fines, is what is outstanding. --}}
                @php
                    $why = collect($relief['concessions'])
                        ->map(fn ($c) => $c['reason'] ? $c['name'].' - '.$c['reason'] : $c['name'])
                        ->filter()
                        ->implode('; ');
                @endphp
                {{-- RTE (design §5.10): a summary only. Which instalments
                     the government pays is set on the rows of Fees assigned
                     below - "Govt pays (RTE)" on a row, or tick rows and
                     "Mark selected as RTE" (owner, 2026-10-06). --}}
                @php
                    $canMarkRte = $rte && Gate::allows('fees.rte:edit');
                    $rteRows = $rte && $rte['is_rte'];
                    $rteTicked = $rte['ticked_ids'] ?? [];
                @endphp
                @if ($rte)
                    <div class="flex flex-col gap-1 border-l-[3px] border-l-copper bg-surface-tint px-5 py-3" dusk="rte-card">
                        @if ($rte['is_rte'])
                            <p class="text-body text-ink" dusk="rte-line">
                                <span class="t-overline mr-2 bg-copper px-2 py-0.5 text-ink-invert">{{ __('RTE') }}</span>
                                {{ __('Government pays :claim of :billed this session · :due due so far · claim :status', [
                                    'claim' => \App\Support\Fees\Money::rupees($rte['claim']),
                                    'billed' => \App\Support\Fees\Money::rupees($rte['billed']),
                                    'due' => \App\Support\Fees\Money::rupees($rte['due']),
                                    'status' => $rte['status'],
                                ]) }}
                            </p>
                            @if (! $rte['covered'] && $rte['heads'] !== [])
                                <p class="text-sm text-warning" dusk="rte-prompt">{{ $canMarkRte ? __('Nothing is on RTE yet. Press “Govt pays (RTE)” on an instalment the government pays, or tick several and press “Govt pays (RTE)” at the foot.') : __('Nothing is on RTE yet. Ask the accountant to mark what the government pays.') }}</p>
                            @elseif ($rte['unmarked_new'] > 0)
                                <p class="text-sm text-warning" dusk="rte-new">{{ trans_choice('{1}1 new instalment not marked.|[2,*]:count new instalments not marked.', $rte['unmarked_new'], ['count' => $rte['unmarked_new']]) }}</p>
                            @endif
                            @if ($rte['shortfall'] > 0)
                                <p class="text-sm text-ink-soft">{{ __(':amount above the government’s rate is given up by the school.', ['amount' => \App\Support\Fees\Money::rupees($rte['shortfall'])]) }}</p>
                            @endif
                        @else
                            <p class="text-body text-ink">{{ __('No longer RTE: :amount is still on the government claim.', ['amount' => \App\Support\Fees\Money::rupees($rte['claim'])]) }}</p>
                            @if ($canMarkRte && $rte['claim'] > 0)
                                <div class="pt-2">
                                    <x-button size="sm" variant="ghost" wire:click="saveRteCovers" wire:loading.attr="disabled" wire:target="saveRteCovers" dusk="save-rte">{{ __('Move back to the parent') }}</x-button>
                                </div>
                            @endif
                        @endif
                    </div>
                @endif

                {{-- In the drawer: two, then three a row, six only on a wide screen;
                     the figures fit their tile (.t-figure), so a lakh never runs past the edge. --}}
                <div @class(['grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3', '2xl:grid-cols-6' => $sheet['totals']['rte'] <= 0]) data-guide="fee-figures">
                    <x-stat :label="__('Assigned')" :value="\App\Support\Fees\Money::rupees($sheet['totals']['gross'])" :note="__('All fees set for this student this session.')" :href="$record" />
                    <x-stat
                        :label="__('Concession')"
                        :value="\App\Support\Fees\Money::rupees($relief['concession'])"
                        :meta="$relief['concession'] > 0 ? ($why !== '' ? $why : __('Given by rule')) : __('None this session')"
                        :note="__('Fees reduced by a concession this session.')"
                        dusk="card-concession"
                    />
                    <x-stat
                        :label="__('Waived off')"
                        :value="\App\Support\Fees\Money::rupees($relief['waived'])"
                        :note="__('Fees and late fees let off at the counter.')"
                        :meta="match (true) {
                            $relief['waived'] <= 0 => __('Nothing waived'),
                            $relief['fine_waived'] > 0 && $relief['fine_waived'] < $relief['waived'] => __(':fine of it late fee, :fee of it fees', ['fine' => \App\Support\Fees\Money::rupees($relief['fine_waived']), 'fee' => \App\Support\Fees\Money::rupees($relief['waived'] - $relief['fine_waived'])]),
                            $relief['fine_waived'] > 0 => __('All of it late fee'),
                            default => __('All of it fees'),
                        }"
                        dusk="card-waived"
                    />
                    <x-stat :label="__('Payable')" :value="\App\Support\Fees\Money::rupees((float) $payable)" :note="\App\Services\FeeStandingFigures::note('payable')" dusk="card-payable" />
                    @if ($sheet['totals']['rte'] > 0)
                        {{-- So the row still adds up: assigned, less what the government pays, less paid. --}}
                        <x-stat :label="__('Paid by govt (RTE)')" :value="\App\Support\Fees\Money::rupees($sheet['totals']['rte'])" :meta="__('On the government claim')" :note="__('Fees the government pays for this student under RTE.')" dusk="card-rte" />
                    @endif
                    <x-stat :label="__('Paid')" :value="\App\Support\Fees\Money::rupees($sheet['totals']['paid'])" :note="__('Money this student has paid this session.')" :href="$record" />
                    <x-stat
                        :label="__('Outstanding')"
                        :value="\App\Support\Fees\Money::rupees($quote['total'])"
                        :note="__('What is left to pay, late fee included.')"
                        :meta="$quote['overdue'] > 0 ? __(':amount overdue', ['amount' => \App\Support\Fees\Money::rupees($quote['overdue'])]) : null"
                        :href="$owed"
                    />
                </div>

                {{-- Pay monthly, Previous year fees and Transport fees in one
                     row (owner 2026-11-16), with what is already done above them. --}}
                @include('livewire.fees.partials.fee-actions')

                {{-- Dues closed on TC (owner, 2026-11-19): what was assigned and
                     what it came to after the TC, and Undo. --}}
                @if ($tcStanding)
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 sm:flex-row sm:items-center sm:justify-between" dusk="tc-standing">
                        <div class="min-w-0">
                            <p class="font-medium text-ink">
                                {{ __('TC taken on :date — :amount of dues closed', ['date' => $tcStanding->adjusted_on->format('d M Y'), 'amount' => \App\Support\Fees\Money::rupees($tcStanding->adjustedTotal())]) }}
                            </p>
                            <p class="t-num text-sm text-ink-soft">
                                {{ __('Fees assigned :assigned · Paid :paid · Fees after TC :after', [
                                    'assigned' => \App\Support\Fees\Money::rupees((float) $tcStanding->assigned_amount),
                                    'paid' => \App\Support\Fees\Money::rupees((float) $tcStanding->paid_amount),
                                    'after' => \App\Support\Fees\Money::rupees((float) $tcStanding->after_tc_amount),
                                ]) }}
                            </p>
                            <p class="text-sm text-ink-muted">{{ $tcStanding->reason }}</p>
                        </div>
                        @can('fees.tc_adjust')
                            <x-button wire:click="askUndoTc" variant="ghost" size="sm" dusk="tc-undo">{{ __('Undo') }}</x-button>
                        @endcan
                    </div>
                @endif

                @if ($showCollect)
                    {{-- ------------------------------------------- fees assigned --}}
                    {{-- Tick the months being paid: the payment goes to them and no
                         others, and Collect waits for at least one. A late fee
                         can be waived on its own row, with a reason. --}}
                    @php
                        $openIds = collect($sheet['lines'])->filter(fn ($l) => $l['balance'] > 0.004)->map(fn ($l) => (int) $l['demand']->id)->values()->all();
                        $ticked = array_map('intval', $selected);
                        $allTicked = $openIds !== [] && array_diff($openIds, $ticked) === [];
                        $canWaive = Gate::allows('fees.waive');
                    @endphp

                    {{-- Waive off sent to the principal and not decided yet (owner, 2026-12-07). --}}
                    @if ($reliefWaiting->isNotEmpty())
                        <div class="mb-6 border border-warning bg-warning-fill px-4 py-3 text-body text-warning" role="status" dusk="relief-waiting-box">
                            <p class="font-medium">{{ __('Waiting for the principal’s approval') }}</p>
                            <ul class="mt-1 flex flex-col gap-0.5 text-sm">
                                @foreach ($reliefWaiting as $waitingRelief)
                                    <li wire:key="rw-{{ $waitingRelief->id }}">{{ ucfirst(app(\App\Services\FeeReliefApprovalService::class)->what($waitingRelief)) }} · {{ $waitingRelief->created_at?->format('d/m/Y h:i A') }}</li>
                                @endforeach
                            </ul>
                            <p class="mt-1 text-sm">{{ __('Nothing of it comes off the fees until it is approved.') }}</p>
                        </div>
                    @endif

                    <x-fieldset
                        :title="__('Fees assigned')"
                        :note="__('Tick the months being paid now, then type the amount below. Collect stays off until at least one is ticked.')"
                        :columns="1"
                        data-guide="tick-months"
                    >
                        @if (($inOrder && $sheet['lines'] !== []) || $errors->has('selected'))
                            {{-- Collect fees in order (Fee setup -> Settings): ticking a
                                 later line ticks the unpaid ones before it. A payment
                                 out of order is refused, and said here. --}}
                            <div class="-mt-3 flex flex-col gap-1">
                                @if ($inOrder && $sheet['lines'] !== [])
                                    <p class="text-sm text-ink-soft" dusk="in-order-note">{{ __('Fees are taken in order: previous year first, then instalment by instalment.') }}</p>
                                @endif
                                @error('selected')
                                    <p class="text-sm text-error" role="alert" dusk="selected-error">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                        @if ($sheet['lines'] === [])
                            <p class="text-body text-ink-muted">{{ __('No fees are assigned to this student this session.') }}</p>
                        @else
                            <div class="overflow-x-auto" x-data="{ waiving: null }" x-on:fine-waived.window="waiving = null">
                                <table class="w-full min-w-[50rem] border-collapse text-body" data-stack data-pin="1">
                                    <thead>
                                        <tr class="border-b border-line">
                                            <th class="w-10 px-3 py-3 text-left">
                                                @if ($openIds !== [])
                                                    <input
                                                        type="checkbox"
                                                        class="h-4 w-4 accent-copper"
                                                        aria-label="{{ __('Tick every month still owed') }}"
                                                        @checked($allTicked)
                                                        wire:click="selectAll({{ $allTicked ? 'false' : 'true' }})"
                                                        dusk="select-all"
                                                    />
                                                @endif
                                            </th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fee') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Due') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Concession') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Fine') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Status') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($sheet['lines'] as $line)
                                            @php
                                                $id = (int) $line['demand']->id;
                                                $open = $line['balance'] > 0.004;
                                                $fineOwing = (float) ($line['fine_owing'] ?? 0);
                                                // A waived late fee reads 0 in the Fine column (owner,
                                                // 2026-11-18); the fee part alone stays under "waived",
                                                // so the row still adds up to the balance.
                                                $fineWaived = (float) ($line['fine_waived'] ?? 0);
                                                // A paid late fee reads 0 too, like the balance (owner,
                                                // 2026-11-20); "paid" under Balance is then the fee part only.
                                                $finePaid = (float) ($line['fine_paid'] ?? 0);
                                                $fineShown = max(0.0, (float) $line['fine'] - $fineWaived - $finePaid);
                                                $reliefShown = max(0.0, (float) $line['relief'] - $fineWaived);
                                                $feePaid = max(0.0, (float) $line['paid'] - $finePaid);
                                            @endphp
                                            <tr
                                                wire:key="assigned-{{ $id }}"
                                                @class(['border-b border-line-soft', 'bg-surface-tint' => in_array($id, $ticked, true)])
                                            >
                                                <td class="px-3 py-3 align-middle">
                                                    @if ($open)
                                                        <input
                                                            type="checkbox"
                                                            value="{{ $id }}"
                                                            wire:model.live="selected"
                                                            class="block h-4 w-4 accent-copper"
                                                            aria-label="{{ __('Pay :head, :what', ['head' => $line['head'], 'what' => $line['label']]) }}"
                                                            dusk="pick-{{ $id }}"
                                                        />
                                                    @endif
                                                </td>
                                                <td data-cell="identity" class="px-3 py-3 text-left font-medium text-ink">
                                                    @include('livewire.fees.partials.previous-dues-name', ['line' => $line])
                                                </td>
                                                <td data-label="{{ __('Due') }}" class="px-3 py-3 whitespace-nowrap">
                                                    <span class="t-num block text-ink">{{ $line['due_date']->format('d M Y') }}</span>
                                                    @if ($line['late_shown'] ?? $line['days_overdue'] > 0)
                                                        <span class="t-overline block text-error">{{ \App\Support\Fees\FeeRules::lateText($line['days_overdue'], $line['months_overdue'] ?? null) }}</span>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink-soft">{{ $money($line['gross']) }}</td>
                                                {{-- Shown so the row adds up: amount, less concession and
                                                     anything waived or paid, plus the fine, is the balance. --}}
                                                <td data-label="{{ __('Concession') }}" class="t-num px-3 py-3 text-right {{ $line['concession'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">
                                                    {{ $line['concession'] > 0 ? '−'.$money($line['concession']) : '—' }}
                                                </td>
                                                <td data-label="{{ __('Fine') }}" class="px-3 py-3 text-right">
                                                    <span class="t-num block {{ $fineShown > 0.004 ? 'text-error' : 'text-ink-muted' }}" dusk="fine-{{ $id }}">
                                                        {{ $fineShown > 0.004 ? '+'.$money($fineShown) : ($fineWaived > 0.004 || $finePaid > 0.004 ? $money(0) : '—') }}
                                                    </span>
                                                    @if ($finePaid > 0.004)
                                                        <span class="t-num block text-sm text-ink-muted" dusk="fine-paid-{{ $id }}">{{ __('paid :amount', ['amount' => $money($finePaid)]) }}</span>
                                                    @endif
                                                    @if ($fineWaived > 0.004)
                                                        <span class="t-num block text-sm text-ink-muted">{{ __('waived :amount', ['amount' => $money($fineWaived)]) }}</span>
                                                    @endif
                                                    @if ($canWaive && $open && $fineOwing > 0.004)
                                                        <button
                                                            type="button"
                                                            wire:click="askWaiveFine({{ $id }})"
                                                            wire:loading.attr="disabled"
                                                            wire:target="askWaiveFine({{ $id }})"
                                                            class="t-label mt-1 text-sm text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep"
                                                            dusk="waive-fine-{{ $id }}"
                                                        >{{ __('Waive fine') }}</button>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Balance') }}" class="px-3 py-3 text-right">
                                                    @if ($line['status'] === 'RTE')
                                                        {{-- The government's, not the parent's: no balance to show. --}}
                                                        <span class="block font-medium whitespace-nowrap text-copper-text" dusk="rte-paid-{{ $id }}">{{ __('Paid by govt (RTE)') }}</span>
                                                        <span class="t-num block text-sm text-ink-muted">{{ $money($line['rte']) }}</span>
                                                    @else
                                                        <span class="t-num block font-medium text-ink">{{ $money($line['balance']) }}</span>
                                                        @if ($line['rte'] > 0)
                                                            <span class="t-num block text-sm text-copper-text">{{ __('govt (RTE) :amount', ['amount' => $money($line['rte'])]) }}</span>
                                                        @endif
                                                    @endif
                                                    @if ($feePaid > 0.004 || $reliefShown > 0.004)
                                                        <span class="t-num block text-sm text-ink-muted">
                                                            {{ implode(' · ', array_filter([
                                                                $feePaid > 0.004 ? __('paid :amount', ['amount' => $money($feePaid)]) : null,
                                                                $line['status'] === 'TC_TAKEN'
                                                                    ? __('closed on TC :amount', ['amount' => $money($line['tc_adjusted'])])
                                                                    : ($reliefShown > 0.004 ? __('waived :amount', ['amount' => $money($reliefShown)]) : null),
                                                            ])) }}
                                                        </span>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Status') }}" class="px-3 py-3">
                                                    <span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusLabel[$line['status']][1]])>{{ $statusLabel[$line['status']][0] }}</span>
                                                    @include('livewire.fees.partials.previous-dues-remove', ['line' => $line])
                                                    {{-- RTE students only: the government's share, set on the row itself. --}}
                                                    @if ($rteRows && $line['demand']->isOpen())
                                                        @php $onRte = in_array($id, $rteTicked, true); @endphp
                                                        <span class="mt-1 block">
                                                            @if ($onRte)
                                                                @if ($canMarkRte)
                                                                    <button type="button" wire:click="askRteUndo({{ $id }})" class="t-label text-sm text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep" dusk="rte-undo-{{ $id }}">{{ __('Undo') }}</button>
                                                                @endif
                                                            @elseif ($line['paid'] > 0.004)
                                                                <span class="text-sm whitespace-nowrap text-ink-muted">{{ __('Paid by parent') }}</span>
                                                            @elseif ($canMarkRte)
                                                                <button type="button" wire:click="rteMark({{ $id }})" wire:loading.attr="disabled" wire:target="rteMark({{ $id }})" class="t-label text-sm whitespace-nowrap text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep" dusk="rte-mark-{{ $id }}">{{ __('Govt pays (RTE)') }}</button>
                                                            @endif
                                                        </span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    @if ($ticked !== [])
                                        <tfoot>
                                            <tr class="border-t-2 border-line-strong">
                                                <td></td>
                                                <td colspan="5" class="px-3 py-3 text-ink">{{ trans_choice('{1}1 month ticked|[2,*]:count months ticked', count($ticked), ['count' => count($ticked)]) }}</td>
                                                <td class="t-num px-3 py-3 text-right font-medium text-ink">
                                                    {{ $money(collect($sheet['lines'])->filter(fn ($l) => in_array((int) $l['demand']->id, $ticked, true))->sum('balance')) }}
                                                </td>
                                                <td class="px-3 py-3">
                                                    <button type="button" wire:click="selectAll(false)" class="t-label text-sm text-copper-text underline decoration-1 underline-offset-4">{{ __('Unselect all') }}</button>
                                                </td>
                                            </tr>
                                        </tfoot>
                                    @endif
                                </table>
                            </div>
                        @endif
                    </x-fieldset>

                    {{-- ------------------------------------------ take the money --}}
                    {{-- Compact (owner 2026-11-16): the payment in one row, the
                         left-to-pay figure beside it (shown, never filled in - the
                         cashier types the amount), Concession and Waive off folded
                         behind "+" until wanted, the concessions line last. --}}
                    @php
                        $hasConcession = is_numeric($concessionAmount) && (float) $concessionAmount > 0;
                        $hasWaive = is_numeric($waive) && (float) $waive > 0;
                        $openConcession = $hasConcession || $errors->has('concessionAmount') || $errors->has('concessionReason');
                        $openWaive = $hasWaive || $errors->has('waive') || $errors->has('waiveReason');
                    @endphp
                    <x-fieldset :title="__('Take the payment')" :note="$selected !== [] ? null : __('Tick the months above first.')" :columns="1">
                        <div class="flex flex-col gap-4" x-data="{ conc: @js($openConcession), waive: @js($openWaive), hist: false }">
                            @if ($leftToPay !== null)
                                <div class="flex flex-wrap items-baseline justify-between gap-2 border-l-[3px] border-l-copper bg-surface-tint px-4 py-2" dusk="left-to-pay">
                                    <span class="text-sm text-ink-soft">{{ __('Left to pay on the ticked months') }}</span>
                                    <span class="t-num text-lead font-medium text-ink">{{ \App\Support\Fees\Money::rupees($leftToPay) }}</span>
                                </div>
                            @endif

                            <div class="grid grid-cols-1 gap-x-5 gap-y-4 sm:grid-cols-2 xl:grid-cols-4">
                                <div data-guide="pay-amount">
                                    <x-form.field
                                        name="amount"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        :label="__('Amount to pay (₹)')"
                                        wire:model="amount"
                                        dusk="pay-amount"
                                        required
                                    />
                                </div>
                                <div data-guide="pay-mode">
                                    <x-form.select lookup="payment_mode" name="modeCode" :label="__('Mode')" :options="$modes" wire:model.live="modeCode" required />
                                </div>
                                <x-form.date name="payDate" :value="$payDate" :label="__('Date')" wire:model.live="payDate" required />
                                <x-form.field name="remark" :label="__('Remark')" wire:model="remark" />

                                @if ($modeCode !== 'CASH')
                                    {{-- Which of the school's accounts it goes into, with the
                                         account number (Accounts -> Bank Accounts). --}}
                                    @if ($depositAccounts !== [])
                                        <div data-guide="paid-into">
                                            <x-form.select
                                                name="depositLedgerId"
                                                :label="__('Paid into')"
                                                :options="$depositAccounts"
                                                :placeholder="__('Select bank account')"
                                                wire:model="depositLedgerId"
                                            />
                                        </div>
                                    @else
                                        <div class="flex flex-col gap-2" data-guide="paid-into">
                                            <p class="t-overline text-ink-muted">{{ __('Paid into') }}</p>
                                            <p class="text-sm text-ink-muted">
                                                {{ __('No bank account added yet.') }}
                                                @can('accounts.settings')
                                                    <a href="{{ route('accounts.bank-accounts', ['panel' => 'add']) }}" wire:navigate class="text-copper-text underline">{{ __('Add one in Accounts → Bank Accounts') }}</a>
                                                @endcan
                                            </p>
                                        </div>
                                    @endif
                                @endif

                                @if ($needsReference($modeCode))
                                    <div data-guide="reference">
                                        <x-form.field name="instrumentNo" :label="__('Reference no.')" :helper="__('Cheque, DD, UPI or transaction no.')" wire:model="instrumentNo" />
                                    </div>
                                @endif
                                @if (in_array($modeCode, ['CHEQUE', 'DD'], true))
                                    {{-- The bank the cheque or DD is drawn on - for the cheque register. --}}
                                    <x-form.select lookup="bank" name="bankCode" :label="__('Cheque / DD bank')" :options="$banks" :placeholder="__('Select bank')" wire:model="bankCode" />
                                @endif
                            </div>

                            {{-- Concession, then Waive off: each comes off what is
                                 owed. On Collect the concession is given first, then
                                 the waiver, then the payment - all in one go. --}}
                            {{-- Show / hide (owner 2026-11-16): each opens its own row.
                                 Hiding Concession or Waive off empties it, so
                                 nothing hidden is still taken off. --}}
                            <div class="flex flex-wrap gap-3">
                                @if ($concession['can'])
                                    <button type="button" x-on:click="conc = ! conc; if (! conc) { $wire.set('concessionAmount', ''); $wire.set('concessionReason', '') }" x-bind:aria-expanded="conc" x-bind:class="conc && 'border-copper bg-surface-tint text-copper-text'" class="u-btn u-btn-light t-label inline-flex h-9 items-center gap-2 border border-line-strong bg-transparent px-3 text-sm text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text" dusk="show-concession">
                                        <span x-text="conc ? '−' : '+'">+</span> {{ __('Concession') }}
                                    </button>
                                @endif
                                @can('fees.waive')
                                    <button type="button" x-on:click="waive = ! waive; if (! waive) { $wire.set('waive', ''); $wire.set('waiveReason', '') }" x-bind:aria-expanded="waive" x-bind:class="waive && 'border-copper bg-surface-tint text-copper-text'" class="u-btn u-btn-light t-label inline-flex h-9 items-center gap-2 border border-line-strong bg-transparent px-3 text-sm text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text" dusk="show-waive">
                                        <span x-text="waive ? '−' : '+'">+</span> {{ __('Waive off') }}
                                    </button>
                                @endcan
                                @if ($concession['grants'] !== [] || $concession['given'] !== [] || $concession['can'])
                                    <button type="button" x-on:click="hist = ! hist" x-bind:aria-expanded="hist" x-bind:class="hist && 'border-copper bg-surface-tint text-copper-text'" class="u-btn u-btn-light t-label inline-flex h-9 items-center gap-2 border border-line-strong bg-transparent px-3 text-sm text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text" dusk="show-concessions-line">
                                        <span x-text="hist ? '−' : '+'">+</span>
                                        {{ __('Concessions this session') }}
                                        <span class="t-num">({{ count($concession['grants']) + count($concession['given']) }})</span>
                                    </button>
                                @endif
                            </div>

                            @if ($concession['can'])
                                <div x-show="conc" class="grid grid-cols-1 gap-x-5 gap-y-3 border-l-[3px] border-l-amber bg-surface-alt px-4 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]" dusk="concession-block" data-guide="concession">
                                    <x-form.field
                                        name="concessionAmount"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        :label="__('Concession (₹)')"
                                        wire:model.live.debounce.400ms="concessionAmount"
                                        dusk="concession-amount"
                                    />
                                    <x-form.field
                                        name="concessionReason"
                                        :label="__('Reason')"
                                        :required="$hasConcession"
                                        :helper="$selected !== [] ? __('Taken off the ticked months, oldest first.') : __('Taken off the fees, oldest instalment first.')"
                                        wire:model="concessionReason"
                                        dusk="concession-reason"
                                    />
                                </div>
                            @endif

                            @can('fees.waive')
                                <div x-show="waive" class="grid grid-cols-1 gap-x-5 gap-y-3 border-l-[3px] border-l-amber bg-surface-alt px-4 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]" data-guide="waive-off">
                                    <x-form.field
                                        name="waive"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        :label="__('Waive off (₹)')"
                                        wire:model.live.debounce.400ms="waive"
                                    />
                                    <x-form.field
                                        name="waiveReason"
                                        :label="__('Reason')"
                                        :required="$hasWaive"
                                        :helper="$selected !== [] ? __('Given up on the ticked months, oldest first.') : __('Given up, oldest instalment first.')"
                                        wire:model="waiveReason"
                                    />
                                </div>
                            @endcan

                            {{-- Concessions this session: one read-only line, and
                                 "Give one from the list" (owner 2026-10-14). --}}
                            <div x-show="hist">
                                @include('livewire.fees.partials.concession-strip')
                            </div>
                        </div>
                    </x-fieldset>

                    {{-- ------------------------------------ the receipt just issued --}}
                    @if ($lastReceipt)
                        <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4">
                            <div class="flex flex-wrap items-center justify-between gap-4">
                                <div>
                                    <p class="t-overline text-copper-text">{{ __('Receipt issued') }}</p>
                                    <p class="mt-1 text-lead text-ink">
                                        {{ $lastReceipt->receipt_no }} · {{ \App\Support\Fees\Money::rupees((float) $lastReceipt->total_amount) }}
                                    </p>
                                    @if ((float) $lastReceipt->advance_amount > 0)
                                        <p class="text-sm text-ink-soft">
                                            {{ __(':amount held as credit against the next instalment.', ['amount' => \App\Support\Fees\Money::rupees((float) $lastReceipt->advance_amount)]) }}
                                        </p>
                                    @endif
                                </div>
                                <x-button href="{{ route('fees.receipt', $lastReceipt) }}" target="_blank" variant="secondary" size="sm" data-guide="print-receipt">
                                    {{ __('Print receipt') }}
                                </x-button>
                            </div>
                        </div>
                    @endif
                @else
                    @include('livewire.fees.partials.concession-strip')

                    {{-- ------------------------------------- the dues report --}}
                    <x-fieldset :title="__('Assigned fees and dues')" :note="__('Worked out from the price list, concessions, late fees, waivers and payments. Nothing here is typed.')" :columns="1" data-guide="dues">
                        @if ($sheet['lines'] === [])
                            <p class="py-6 text-body text-ink-muted">{{ __('No fees are assigned to this student this session.') }}</p>
                        @else
                            <div class="overflow-x-auto">
                                <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                                    <thead>
                                        <tr class="border-b border-line">
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fee') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Due') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Concession') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Fine') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Waived') }}</th>
                                            @if ($sheet['totals']['rte'] > 0)
                                                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Govt (RTE)') }}</th>
                                            @endif
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Paid') }}</th>
                                            <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Balance') }}</th>
                                            <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Status') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($sheet['lines'] as $line)
                                            <tr class="border-b border-line-soft" wire:key="due-{{ $line['demand']->id }}">
                                                <td data-cell="identity" class="px-3 py-3 text-left font-medium text-ink">
                                                    @include('livewire.fees.partials.previous-dues-name', ['line' => $line])
                                                </td>
                                                <td data-label="{{ __('Due') }}" class="px-3 py-3 whitespace-nowrap">
                                                    <span class="t-num block text-ink">{{ $line['due_date']->format('d M Y') }}</span>
                                                    @if ($line['late_shown'] ?? $line['days_overdue'] > 0)
                                                        <span class="t-overline block text-error">{{ \App\Support\Fees\FeeRules::lateText($line['days_overdue'], $line['months_overdue'] ?? null) }}</span>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">{{ $money($line['gross']) }}</td>
                                                <td data-label="{{ __('Concession') }}" class="t-num px-3 py-3 text-right {{ $line['concession'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">
                                                    {{ $line['concession'] > 0 ? '−'.$money($line['concession']) : '—' }}
                                                </td>
                                                @php
                                                    // Same rule as the Collect tab: a waived late fee reads 0.
                                                    $dueFineWaived = (float) ($line['fine_waived'] ?? 0);
                                                    $dueFine = max(0.0, (float) $line['fine'] - $dueFineWaived);
                                                    $dueRelief = max(0.0, (float) $line['relief'] - $dueFineWaived);
                                                @endphp
                                                <td data-label="{{ __('Fine') }}" class="t-num px-3 py-3 text-right {{ $dueFine > 0.004 ? 'text-error' : 'text-ink-muted' }}">
                                                    {{ $dueFine > 0.004 ? '+'.$money($dueFine) : ($dueFineWaived > 0.004 ? $money(0) : '—') }}
                                                    @if ($dueFineWaived > 0.004)
                                                        <span class="block text-sm text-ink-muted">{{ __('waived :amount', ['amount' => $money($dueFineWaived)]) }}</span>
                                                    @endif
                                                </td>
                                                <td data-label="{{ __('Waived') }}" class="t-num px-3 py-3 text-right {{ $dueRelief > 0.004 ? 'text-copper-text' : 'text-ink-muted' }}">
                                                    {{ $dueRelief > 0.004 ? '−'.$money($dueRelief) : '—' }}
                                                </td>
                                                @if ($sheet['totals']['rte'] > 0)
                                                    <td data-label="{{ __('Govt (RTE)') }}" class="t-num px-3 py-3 text-right {{ $line['rte'] > 0 ? 'text-copper-text' : 'text-ink-muted' }}">{{ $line['rte'] > 0 ? '−'.$money($line['rte']) : '—' }}</td>
                                                @endif
                                                <td data-label="{{ __('Paid') }}" class="t-num px-3 py-3 text-right text-ink-soft">{{ $line['paid'] > 0 ? $money($line['paid']) : '—' }}</td>
                                                <td data-label="{{ __('Balance') }}" class="t-num px-3 py-3 text-right font-medium text-ink">{{ $money($line['balance']) }}</td>
                                                <td data-label="{{ __('Status') }}" class="px-3 py-3">
                                                    <span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusLabel[$line['status']][1]])>{{ $statusLabel[$line['status']][0] }}</span>
                                                    @include('livewire.fees.partials.previous-dues-remove', ['line' => $line])
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr class="border-t-2 border-ink font-medium text-ink">
                                            <th scope="row" colspan="2" class="px-3 py-3 text-left">{{ __('Total') }}</th>
                                            <td class="t-num px-3 py-3 text-right">{{ $money($sheet['totals']['gross']) }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $sheet['totals']['concession'] > 0 ? '−'.$money($sheet['totals']['concession']) : '—' }}</td>
                                            @php
                                                $totalFineWaived = (float) collect($sheet['lines'])->sum(fn ($l) => (float) ($l['fine_waived'] ?? 0));
                                                $totalFine = max(0.0, (float) $sheet['totals']['fine'] - $totalFineWaived);
                                                $totalRelief = max(0.0, (float) $sheet['totals']['relief'] - $totalFineWaived);
                                            @endphp
                                            <td class="t-num px-3 py-3 text-right">{{ $totalFine > 0.004 ? '+'.$money($totalFine) : '—' }}</td>
                                            <td class="t-num px-3 py-3 text-right">{{ $totalRelief > 0.004 ? '−'.$money($totalRelief) : '—' }}</td>
                                            @if ($sheet['totals']['rte'] > 0)
                                                <td class="t-num px-3 py-3 text-right">{{ '−'.$money($sheet['totals']['rte']) }}</td>
                                            @endif
                                            <td class="t-num px-3 py-3 text-right">{{ $money($sheet['totals']['paid']) }}</td>
                                            <td class="t-num px-3 py-3 text-right text-lead">{{ $money($sheet['totals']['balance']) }}</td>
                                            <td></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        @endif
                    </x-fieldset>
                @endif

                {{-- ----------------------------------------------- past receipts --}}
                @if ($history->isNotEmpty())
                    <x-fieldset :title="__('Receipts')" :columns="1" data-guide="receipts">
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="border-b border-line">
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Number') }}</th>
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Date') }}</th>
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Mode') }}</th>
                                        <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fees paid') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Print') }}</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($history as $receipt)
                                        <tr class="border-b border-line-soft" wire:key="rcpt-{{ $receipt->id }}">
                                            <td data-label="{{ __('Number') }}" class="t-num px-3 py-3 text-ink">
                                                {{ $receipt->receipt_no }}
                                                @if ($receipt->isCancelled())
                                                    <span class="t-overline ml-2 text-error">{{ __('Cancelled') }}</span>
                                                @endif
                                            </td>
                                            <td data-label="{{ __('Date') }}" class="t-num px-3 py-3 text-ink-soft">{{ $receipt->receipt_date->format('d M Y') }}</td>
                                            <td data-label="{{ __('Mode') }}" class="px-3 py-3 text-ink-soft" dusk="receipt-mode-{{ $receipt->id }}">
                                                {{ $receipt->mode?->name }}
                                                @if ($receipt->depositAccount)
                                                    <span class="block text-sm text-ink-muted">{{ __('into :account', ['account' => $receipt->depositAccount->name]) }}</span>
                                                @endif
                                            </td>
                                            <td data-label="{{ __('Fees paid') }}" class="px-3 py-3 text-ink-soft" dusk="receipt-paid-for-{{ $receipt->id }}">
                                                @forelse ($paidFor[$receipt->id] ?? [] as $paid)
                                                    <div class="flex flex-wrap items-baseline gap-x-2">
                                                        <span class="text-ink">{{ $paid['what'] }}</span>
                                                        <span class="t-num">{{ $money($paid['amount']) }}</span>
                                                        @if ($paid['fine'] > 0)
                                                            <span class="t-num text-error">{{ __('+ late fee :amount', ['amount' => $money($paid['fine'])]) }}</span>
                                                        @endif
                                                    </div>
                                                @empty
                                                    {{ __('Advance — no fee was due') }}
                                                @endforelse
                                            </td>
                                            <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">{{ $money((float) $receipt->total_amount) }}</td>
                                            <td data-cell="actions" class="px-3 py-3 text-right">
                                                <div class="flex flex-wrap justify-end gap-2">
                                                    {{-- Correct how it was paid (owner, 2026-11-20): Accounts follows. --}}
                                                    @if (! $receipt->isCancelled() && $canChangeMode)
                                                        <x-button variant="ghost" size="sm" wire:click="$dispatch('change-receipt-mode', { id: {{ $receipt->id }} })" dusk="change-mode-{{ $receipt->id }}">{{ __('Change mode') }}</x-button>
                                                    @endif
                                                    <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm">{{ __('Print') }}</x-button>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-fieldset>
                @endif
            </div>

            <x-slot:footer>
                @if ($showCollect)
                    <x-button
                        wire:click="collect"
                        wire:loading.attr="disabled"
                        wire:target="collect"
                        :disabled="$selected === []"
                        :title="$selected === [] ? __('Tick the months being paid first') : null"
                        dusk="collect"
                        data-guide="collect-button"
                    >
                        <span wire:loading.remove wire:target="collect">{{ __('Collect & issue receipt') }}</span>
                        <span wire:loading wire:target="collect">{{ __('Collecting…') }}</span>
                    </x-button>
                    {{-- The bulk way: tick the instalments above, then this. Counts
                         only the ticked rows that can go to RTE. --}}
                    @if ($rteRows && $canMarkRte)
                        @php
                            $rteEligible = collect($sheet['lines'])->filter(fn ($l) => in_array((int) $l['demand']->id, array_map('intval', $selected), true)
                                && $l['demand']->isOpen() && $l['paid'] <= 0.004 && ! in_array((int) $l['demand']->id, $rteTicked, true))->count();
                        @endphp
                        <x-button
                            variant="copper"
                            wire:click="askRteBulk"
                            :disabled="$rteEligible === 0"
                            :title="$rteEligible === 0 ? __('Tick the instalments the government pays first') : null"
                            dusk="rte-bulk"
                        >{{ $rteEligible > 0 ? __('Govt pays (RTE) · :n', ['n' => $rteEligible]) : __('Govt pays (RTE)') }}</x-button>
                    @endif
                @elseif ($canCollect)
                    <x-button wire:click="collectFor({{ $student->id }})">{{ __('Collect fees') }}</x-button>
                @endif
                {{-- The student took a TC without paying: close the ticked dues
                     (owner, 2026-11-19). --}}
                @if ($showCollect)
                    @can('fees.tc_adjust')
                        <x-button
                            variant="danger"
                            wire:click="askTc"
                            :disabled="$selected === []"
                            :title="$selected === [] ? __('Tick the dues to close first') : null"
                            dusk="tc-taken"
                        >{{ __('TC taken') }}</x-button>
                    @endcan
                @endif
                <x-button href="{{ route('fees.student', $student->id) }}" wire:navigate variant="ghost" data-guide="full-record">{{ __('Full record') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        @include('livewire.fees.partials.pay-monthly')

        {{-- Give a concession from the school's list. --}}
        @include('livewire.fees.partials.give-concession')

        {{-- Fees left unpaid from an earlier year: add, and remove while unpaid. --}}
        @include('livewire.fees.partials.previous-dues', ['part' => 'drawer'])
        @include('livewire.fees.partials.transport-fees')

        {{-- Every collection asks first, with the figures about to be saved. --}}
        @if ($collectConfirm)
            @php
                $figure = fn (string $typed) => \App\Support\Fees\Money::rupees(is_numeric($typed) ? (float) $typed : 0.0);
                $nothing = (float) $amount <= 0 && (float) $concessionAmount <= 0 && (float) $waive <= 0;
            @endphp
            <x-confirm
                :title="match (true) {
                    $nothing => __('Nothing typed. Go ahead?'),
                    $reliefNeedsApproval => __('Send to the principal for :name?', ['name' => $student->fullName()]),
                    default => __('Save this for :name?', ['name' => $student->fullName()]),
                }"
                :body="match (true) {
                    $nothing => __('Amount to pay, concession and waive off are all empty. Nothing will be saved, and no receipt will be issued.'),
                    $reliefNeedsApproval => __('The concession and waive off go above the limit, so the principal must approve them. Nothing is saved now — not the payment either, and no receipt is issued. Collect the payment after it is approved.'),
                    default => __('Check the figures before saving.'),
                }"
                :confirm="match (true) {
                    $nothing => __('Save nothing'),
                    $reliefNeedsApproval => __('Send for approval'),
                    (float) $amount > 0 => __('Collect & issue receipt'),
                    default => __('Save'),
                }"
                action="confirmCollect"
                cancel="cancelCollect"
                variant="primary"
            >
                <dl class="mt-4 flex flex-col gap-2 border-t border-line-soft pt-4 text-body" dusk="collect-confirm">
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-soft">{{ __('Amount to pay') }}</dt>
                        <dd class="t-num font-medium text-ink" dusk="confirm-amount">{{ $figure($amount) }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-soft">{{ __('Concession') }}</dt>
                        <dd class="t-num font-medium text-ink" dusk="confirm-concession">{{ $figure($concessionAmount) }}</dd>
                    </div>
                    <div class="flex justify-between gap-4">
                        <dt class="text-ink-soft">{{ __('Waive off') }}</dt>
                        <dd class="t-num font-medium text-ink" dusk="confirm-waive">{{ $figure($waive) }}</dd>
                    </div>
                </dl>
            </x-confirm>
        @endif

        {{-- The amount clears the fee but not its late fee: said in the middle
             of the window, and nothing is saved. --}}
        @if ($fineStop)
            <x-confirm
                :title="__('Late fee not paid or waived')"
                :body="$fineStop"
                cancel="closeFineStop"
                center
                dusk="fine-stop"
            />
        @endif

        {{-- "TC taken": what closes, and why. --}}
        @if ($tcAsking && $sheet)
            @php
                $tcLines = collect($sheet['lines'])->filter(fn ($l) => in_array((int) $l['demand']->id, array_map('intval', $selected), true) && $l['balance'] > 0.004);
                $tcFine = (float) $tcLines->sum(fn ($l) => min((float) $l['balance'], (float) ($l['fine_owing'] ?? 0)));
                $tcTotal = (float) $tcLines->sum('balance');
            @endphp
            <x-confirm
                :title="__('Close :amount of dues on TC?', ['amount' => \App\Support\Fees\Money::rupees($tcTotal)])"
                :body="__(':name took a TC without paying. These dues will be closed and no longer owed. Nothing goes into Accounts, because no money came in. Undo brings them back.', ['name' => $student->fullName()])"
                :confirm="__('TC taken')"
                action="confirmTc"
                cancel="closeTc"
                ready="($wire.tcReason ?? '').trim().length >= 3"
                center
                wide
                dusk="tc-box"
            >
                <dl class="mt-4 flex flex-col gap-2 border-t border-line-soft pt-4 text-body">
                    @foreach ($tcLines as $l)
                        <div class="flex justify-between gap-4"><dt class="text-ink-soft">{{ $l['head'] }} — {{ $l['label'] }}</dt><dd class="t-num text-ink">{{ \App\Support\Fees\Money::rupees((float) $l['balance']) }}</dd></div>
                    @endforeach
                    <div class="flex justify-between gap-4 border-t border-line-soft pt-2"><dt class="text-ink-soft">{{ __('Fees assigned this year') }}</dt><dd class="t-num text-ink">{{ \App\Support\Fees\Money::rupees((float) $sheet['totals']['gross']) }}</dd></div>
                    @if ($tcFine > 0.004)
                        <div class="flex justify-between gap-4"><dt class="text-ink-soft">{{ __('Of the dues, late fee') }}</dt><dd class="t-num text-ink">{{ \App\Support\Fees\Money::rupees($tcFine) }}</dd></div>
                    @endif
                    <div class="flex justify-between gap-4"><dt class="font-medium text-ink">{{ __('Fees after TC') }}</dt><dd class="t-num font-medium text-ink" dusk="tc-after">{{ \App\Support\Fees\Money::rupees((float) $sheet['totals']['gross'] - ($tcTotal - $tcFine)) }}</dd></div>
                </dl>
                <div class="mt-4">
                    <x-form.field name="tcReason" :label="__('Reason')" wire:model="tcReason" required maxlength="300"
                        :helper="__('Kept for good, against your name.')" dusk="tc-reason" />
                </div>
            </x-confirm>
        @endif

        {{-- Undo "TC taken": the dues are owed again. --}}
        @if ($tcUndoAsking && $tcStanding)
            <x-confirm
                :title="__('Bring back :amount of dues?', ['amount' => \App\Support\Fees\Money::rupees($tcStanding->adjustedTotal())])"
                :body="__('The dues closed on TC will be owed again, and late fee can start again on them.')"
                :confirm="__('Undo')"
                action="confirmUndoTc"
                cancel="closeUndoTc"
                ready="($wire.tcUndoReason ?? '').trim().length >= 3"
                center
                dusk="tc-undo-box"
            >
                <div class="mt-4">
                    <x-form.field name="tcUndoReason" :label="__('Why are they coming back?')" wire:model="tcUndoReason" required maxlength="300" dusk="tc-undo-reason" />
                </div>
            </x-confirm>
        @endif

        {{-- "Waive fine" on a row: the reason is asked in the middle of the
             window (owner, 2026-11-18), not on a row under the table. --}}
        @if ($fineWaiveId !== null && $sheet)
            @php
                $waiveLine = collect($sheet['lines'])->first(fn ($l) => (int) $l['demand']->id === $fineWaiveId);
                $waiveOwing = (float) ($waiveLine['fine_owing'] ?? 0);
            @endphp
            @if ($waiveLine && $waiveOwing > 0.004)
                <x-confirm
                    :title="__('Waive the :amount late fee?', ['amount' => \App\Support\Fees\Money::rupees($waiveOwing)])"
                    :body="__(':head, :what. The fee itself stays owed; only the late fee is given up.', ['head' => $waiveLine['head'], 'what' => $waiveLine['label']])"
                    :confirm="$fineNeedsApproval ? __('Send for approval') : __('Waive fine')"
                    action="waiveFine({{ $fineWaiveId }})"
                    cancel="closeWaiveFine"
                    variant="primary"
                    ready="($wire.fineReason ?? '').trim() !== ''"
                    center
                    dusk="waive-fine-box"
                >
                    @if ($fineNeedsApproval)
                        <p class="mt-3 text-sm text-warning" dusk="fine-needs-approval">{{ __('This goes above the limit, so it is sent to the principal. Nothing is waived until it is approved.') }}</p>
                    @endif
                    <div class="mt-4">
                        <x-form.field
                            name="fineReason"
                            :label="__('Why is it waived?')"
                            wire:model="fineReason"
                            wire:keydown.enter.prevent="waiveFine({{ $fineWaiveId }})"
                            wire:keydown.escape="closeWaiveFine"
                            x-init="$nextTick(() => $el.focus())"
                            required
                            dusk="fine-reason-{{ $fineWaiveId }}"
                        />
                    </div>
                </x-confirm>
            @endif
        @endif

        {{-- RTE actions ask first, naming what moves. --}}
        @if ($rteConfirm && $rteRows)
            @php
                $byId = collect($sheet['lines'])->keyBy(fn ($l) => (int) $l['demand']->id);
                if ($rteConfirm['kind'] === 'bulk') {
                    $chosen = collect(array_map('intval', $selected))->map(fn ($i) => $byId->get($i))->filter();
                    $eligible = $chosen->filter(fn ($l) => $l['demand']->isOpen() && $l['paid'] <= 0.004 && ! in_array((int) $l['demand']->id, $rteTicked, true));
                    $skippedRows = $chosen->reject(fn ($l) => $eligible->contains(fn ($e) => $e['demand']->id === $l['demand']->id))
                        ->map(fn ($l) => __(':head, instalment :n (:why)', ['head' => $l['head'], 'n' => $l['instalment'],
                            'why' => in_array((int) $l['demand']->id, $rteTicked, true) ? __('already on RTE') : __('paid by the parent')]));
                    $rteBody = trans_choice('{1}Move 1 instalment (:amount) to the government claim? The parent will owe nothing for it, and any late fee on it comes off.|[2,*]Move :count instalments (:amount) to the government claim? The parent will owe nothing for them, and any late fee on them comes off.', $eligible->count(), [
                        'count' => $eligible->count(),
                        'amount' => \App\Support\Fees\Money::rupees((float) $eligible->sum('gross')),
                    ]).($skippedRows->isNotEmpty() ? ' '.__('Skipped: :rows.', ['rows' => $skippedRows->implode('; ')]) : '');
                } else {
                    $l = $byId->get((int) $rteConfirm['id']);
                    $rteBody = __(':head, instalment :n (:amount) goes back to the parent, who will owe it again. The government claim is reversed in Accounts.', [
                        'head' => $l['head'] ?? '', 'n' => $l['instalment'] ?? '', 'amount' => \App\Support\Fees\Money::rupees((float) ($l['gross'] ?? 0)),
                    ]);
                }
            @endphp
            <x-confirm
                :title="$rteConfirm['kind'] === 'bulk' ? __('Government pays (RTE)?') : __('Undo RTE on this instalment?')"
                :body="$rteBody"
                :confirm="$rteConfirm['kind'] === 'bulk' ? __('Move to the government claim') : __('Give back to the parent')"
                action="confirmRte"
                cancel="cancelRte"
                :variant="$rteConfirm['kind'] === 'bulk' ? 'primary' : 'danger'"
            />
        @endif
    @endif

    {{-- "Assign fees" asks first, naming the class and its fee groups. --}}
    @if ($assigning)
        @php
            $assignClass = $assigning['class'] ?? __("This student's class");
            $assignBody = $assigning['groups'] !== []
                ? __(':name gets the fees set for :class on Fee setup: :groups. The bills start now.', [
                    'name' => $assigning['name'],
                    'class' => $assigning['class'] ?? __('their class'),
                    'groups' => implode(', ', $assigning['groups']),
                ])
                : __(':class has no fee group on Fee setup yet. Link a fee group to the class first.', ['class' => $assignClass]);
        @endphp
        <x-confirm
            :title="__('Assign fees to :name?', ['name' => $assigning['name']])"
            :body="$assignBody"
            :confirm="__('Assign fees')"
            action="confirmAssign"
            cancel="cancelAssign"
            variant="primary"
        />
    @endif

    {{-- "Change mode" on a receipt: its own component (owner, 2026-11-20). --}}
    @if ($canChangeMode)
        <livewire:fees.receipt-mode-change />
    @endif
</div>
