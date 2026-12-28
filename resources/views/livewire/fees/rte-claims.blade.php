{{--
 | Fees -> RTE claims (design §5.10): what the government owes for RTE
 | students, one academic session at a time.
 |
 | The claim builds itself as RTE students' covered fees are billed
 | (RteService). Received comes from Accounts (Receipts on RTE fee income
 | for the session); with fees.rte:edit the page marks the claim submitted
 | and adjusts the received money to students (RteAdjustmentService). The
 | claim tiles and the export are every row the filters match; Received,
 | Still due and the student counts are always the whole session.
--}}
@php
    use App\Support\Fees\Money;
    use App\Models\RteClaimAdjustment;
    use App\Services\RteAdjustmentService;

    $canEdit = Gate::allows('fees.rte:edit');
    // The tag always carries its word; the colour only backs it up.
    $tagClasses = [
        RteClaimAdjustment::ADJUSTED => 'bg-success-fill text-success',
        RteClaimAdjustment::PART => 'bg-warning-fill text-warning',
        RteClaimAdjustment::PENDING => 'bg-surface-sunk text-ink-soft',
    ];
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('RTE claims')"
        :subtitle="__('What the government owes for RTE students this session, and what the school gives up above the rate.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($rows->total() > 0)
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="rte-export" data-guide="rte-export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="rte-claims" :steps="$guide" />

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5" data-guide="rte-filters">
            {{-- As on Students: a name or admission number, with the filters beside it. --}}
            <x-form.field
                name="search"
                :label="__('Search')"
                :placeholder="__('Name or admission number')"
                wire:model.live.debounce.300ms="search"
                dusk="rte-search"
            />
            <x-form.select name="session" :label="__('Session')" wire:model.live="session" :options="$sessions" required />
            <x-form.select name="class" :label="__('Class')" wire:model.live="class" :options="$classes" :placeholder="__('All classes')" />
            {{-- A section belongs to a class, so it waits for one. --}}
            <x-form.select
                name="section" :label="__('Section')" wire:model.live="section"
                :options="$sections"
                :placeholder="$class ? __('All sections') : __('Pick a class first')"
                :disabled="! $class"
            />
            <x-form.select name="state" :label="__('Received')" wire:model.live="state" :options="$states" :keyed="true" :placeholder="__('Adjusted, part and pending')" />
        </div>

        @if (trim($search) !== '' || $class || $state || $only)
            <div class="mt-5 flex justify-end border-t border-line-soft pt-4">
                <x-button wire:click="clearFilters" variant="ghost" size="sm" dusk="rte-clear-filters">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- ------------------------------------------------------------ figures --}}
    {{-- Every tile opens what is behind its figure (owner, 2026-11-13). Most
         narrow the claim list below, with no reload, and the page scrolls to
         it; Received opens the receipts panel; the rate opens School settings,
         only for who may (a plain figure otherwise). --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-guide="rte-figures">
        <x-stat
            :label="__('RTE students')"
            :value="number_format($totals['students'])"
            :meta="__('Claim status: :status', ['status' => $status])"
            :note="__('Students on RTE this session, whose fees the government pays.')"
            accent="copper" :index="0"
            class="u-lift" href="#rte-list" click="showAll" :cta="__('View')"
            :aria-label="__('Show all :count RTE students in the list', ['count' => number_format($totals['students'])])"
            dusk="rte-tile-students"
        />
        <x-stat
            :label="__('Claim on the government')"
            :value="Money::rupees($totals['claim'], false)"
            :meta="__('Whole claim for the session')"
            :note="__('Fees the government owes the school for these students.')"
            :picked="$only === 'claim'"
            accent="amber" :index="1"
            class="u-lift" href="#rte-list" click="showOnly('claim')" :cta="__('View')"
            :aria-label="__('Show the students with a claim on the government')"
            dusk="rte-tile-claim"
        />
        <x-stat
            :label="__('Shortfall (school)')"
            :value="Money::rupees($totals['shortfall'], false)"
            :meta="$totals['shortfall'] > 0 ? __('Covered fees above the government’s rate') : __('None')"
            :note="__('Covered fees above the government rate. The school bears it.')"
            :picked="$only === 'shortfall'"
            accent="stone" :index="2"
            class="u-lift" href="#rte-list" click="showOnly('shortfall')" :cta="__('View')"
            :aria-label="__('Show the students with a shortfall')"
            dusk="rte-tile-shortfall"
        />
        <x-stat
            :label="__('Government rate per child')"
            :value="$rate === null ? __('No limit') : Money::rupees($rate, false)"
            :meta="$rate === null ? __('The whole covered fee is claimed') : __('A year, per child')"
            :note="__('The most the government pays for one child in a year.')"
            accent="ink" :index="3"
            :class="$rateUrl ? 'u-lift' : ''" :href="$rateUrl" :cta="__('Change')"
            :aria-label="$rateUrl ? __('Open School settings to change the government rate') : null"
            dusk="rte-tile-rate"
        />
    </div>

    {{-- ------------------------------------------ money from the government --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-guide="rte-received">
        <x-stat
            :label="__('Received')"
            :value="Money::rupees($summary['received'], false)"
            :meta="__('Entered in Accounts as a Receipt')"
            :note="__('Money the government has paid, entered in Accounts.')"
            accent="copper" :index="4"
            class="u-lift" click="openReceipts" :cta="__('View')"
            :aria-label="__('Show the receipts from the government')"
            dusk="rte-tile-received"
        />
        <x-stat
            :label="__('Still due')"
            :value="Money::rupees($summary['still_due'], false)"
            :meta="$summary['claim'] > 0 && $summary['still_due'] <= 0 ? __('The whole claim is received') : __('Claim less what is received')"
            :note="__('Claim minus the money received from the government.')"
            :picked="$only === 'due'"
            accent="amber" :index="5"
            class="u-lift" href="#rte-list" click="showOnly('due')" :cta="__('View')"
            :aria-label="__('Show the students with money still due')"
            dusk="rte-tile-still-due"
        />
        <x-stat
            :label="__('Students adjusted')"
            :value="__(':done of :all', ['done' => number_format($summary['adjusted_students']), 'all' => number_format($summary['students'])])"
            :meta="$summary['part_students'] > 0 ? trans_choice('{1}1 more is part adjusted|[2,*]:count more are part adjusted', $summary['part_students'], ['count' => $summary['part_students']]) : __('Whole claim received for them')"
            :note="__('Students whose whole claim money is received.')"
            :picked="$state === 'adjusted'"
            accent="stone" :index="6"
            class="u-lift" href="#rte-list" click="showState('adjusted')" :cta="__('View')"
            :aria-label="__('Show the adjusted students')"
            dusk="rte-tile-adjusted"
        />
        <x-stat
            :label="__('Pending')"
            :value="number_format($summary['pending_students'])"
            :meta="__('Students with nothing received yet')"
            :note="__('Students with no government money received yet.')"
            :picked="$state === 'pending'"
            accent="ink" :index="7"
            class="u-lift" href="#rte-list" click="showState('pending')" :cta="__('View')"
            :aria-label="__('Show the pending students')"
            dusk="rte-tile-pending"
        />
    </div>

    {{-- ------------------------------------------------------------ status --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
            <div class="flex min-w-0 flex-col gap-1" data-guide="rte-status">
                <p class="t-overline text-ink-muted">{{ __('Claim status') }}</p>
                <p class="text-lead text-ink" dusk="rte-status-line">{{ $summary['status'] }}</p>
                @if ($summary['available'] > 0)
                    <p class="text-sm text-ink-soft" dusk="rte-available">{{ __(':amount received is not yet adjusted to students.', ['amount' => Money::rupees($summary['available'])]) }}</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-3">
                <x-button wire:click="openReceipts" variant="ghost" wire:loading.attr="disabled" wire:target="openReceipts" dusk="rte-open-receipts">{{ __('Receipts') }}</x-button>
                @if ($canEdit)
                    <x-button wire:click="openSubmit" variant="ghost" wire:loading.attr="disabled" wire:target="openSubmit" dusk="rte-open-submit">{{ __('Mark submitted') }}</x-button>
                    <x-button wire:click="openAdjust" wire:loading.attr="disabled" wire:target="openAdjust" dusk="rte-open-adjust" data-guide="rte-adjust">
                        <span wire:loading.remove wire:target="openAdjust">{{ __('Adjust to students') }}</span>
                        <span wire:loading wire:target="openAdjust">{{ __('Opening…') }}</span>
                    </x-button>
                @endif
            </div>
        </div>

        @if ($summary['over_adjusted'] > 0)
            <div class="mt-5 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="rte-over-adjusted">
                {{ RteAdjustmentService::overAdjustedMessage($summary['over_adjusted']) }}
                {{ __('A receipt may have been cancelled in Accounts. Open a student and press Undo.') }}
            </div>
        @endif

        @if ($unlinked > 0)
            <div class="mt-5 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" role="status" dusk="rte-unlinked-note">
                {{ __(':amount of RTE receipts are not linked to a session.', ['amount' => Money::rupees($unlinked)]) }}
                <button type="button" wire:click="openReceipts" class="font-medium text-copper-text underline underline-offset-4">{{ __('See them') }}</button>
            </div>
        @endif
    </x-card>

    {{-- ------------------------------------------------------ all sessions --}}
    @if ($allSessions !== [])
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <p class="mb-4 border-b border-line-soft pb-4 text-lead text-ink" data-guide="rte-sessions">{{ __('All sessions') }}</p>
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" dusk="rte-all-sessions">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Session') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Claim') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Received') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Still due') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($allSessions as $line)
                            <tr @class(['border-b border-line-soft last:border-0', 'bg-surface-tint' => $line['session_id'] === (int) $session]) wire:key="rte-ses-{{ $line['session_id'] }}">
                                <td class="px-4 py-3 font-medium text-ink" data-cell="identity">{{ $line['session'] }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Claim') }}">{{ Money::group($line['claim']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Received') }}">{{ Money::group($line['received']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Still due') }}">{{ Money::group($line['still_due']) }}</td>
                                <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Status') }}">{{ $line['status'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if (count($allSessions) > 1)
                        <tfoot class="hidden md:table-footer-group">
                            <tr class="border-t border-line bg-surface-sunk">
                                <td class="t-overline px-4 py-3 text-ink-muted">{{ __('Total') }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group(array_sum(array_column($allSessions, 'claim'))) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group(array_sum(array_column($allSessions, 'received'))) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group(array_sum(array_column($allSessions, 'still_due'))) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </x-card>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    {{-- A summary tile narrows this list and the page comes down to it. --}}
    <x-card
        :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-24" id="rte-list"
        x-data x-on:rte-list-shown.window="$nextTick(() => $el.scrollIntoView({ behavior: 'smooth', block: 'start' }))"
        wire:loading.class="opacity-60" wire:target="search,showAll,showOnly,showState,clearChip,clearFilters"
    >
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4" data-guide="rte-list">
            <p class="text-lead text-ink">
                {{ __('Claim for :session', ['session' => $sessionModel?->name ?? '—']) }}
                <span class="t-overline ml-2 bg-surface-sunk px-2 py-0.5 text-ink-soft" dusk="rte-status">{{ $status }}</span>
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        {{-- What a tile (or the Received filter) narrowed the list to, here
             by the list where the page lands - the filters are up above -
             each with a cross to take it off again. --}}
        @if ($only || $state)
            @php
                $chips = array_filter([
                    'only' => $only ? $onlyLabels[$only] : null,
                    'state' => $state ? __('Received: :tag', ['tag' => $states[$state] ?? '']) : null,
                ]);
            @endphp
            <div class="-mt-1 mb-5 flex flex-col gap-3" dusk="rte-chips">
                <div class="flex flex-wrap items-center gap-2" aria-label="{{ __('Filters in use') }}">
                    @foreach ($chips as $key => $chip)
                        <span class="t-label inline-flex items-center gap-2 rounded-full border border-copper bg-surface-tint py-1 pr-1 pl-3 text-copper-text" wire:key="rte-chip-{{ $key }}" dusk="rte-chip-{{ $key }}">
                            {{ $chip }}
                            <button type="button" class="flex h-6 w-6 items-center justify-center rounded-full hover:bg-copper hover:text-ink-invert" wire:click="clearChip('{{ $key }}')" aria-label="{{ __('Remove :f', ['f' => $chip]) }}" dusk="rte-chip-clear-{{ $key }}">×</button>
                        </span>
                    @endforeach
                </div>
                @if ($only === \App\Services\RteClaimService::ONLY_DUE && $summary['available'] > 0)
                    {{-- Still due is the claim less every rupee received; a
                         student's due is the claim less what is adjusted to them. --}}
                    <p class="text-sm text-ink-soft" dusk="rte-due-note">{{ __(':amount received is not yet adjusted to students, so these students’ due adds up to more than Still due.', ['amount' => Money::rupees($summary['available'])]) }}</p>
                @endif
            </div>
        @endif

        @if ($rows->isEmpty())
            <div class="px-2 py-12 text-center" dusk="rte-empty" data-guide="rte-empty">
                @if (trim($search) !== '')
                    <p class="text-lead text-ink">{{ __('No RTE student matches “:term”', ['term' => trim($search)]) }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Check the spelling, or search by admission number.') }}</p>
                @elseif ($state)
                    <p class="text-lead text-ink">{{ __('No student here is :tag', ['tag' => mb_strtolower($states[$state] ?? '')]) }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Choose another option under Received, or press Clear filters.') }}</p>
                @elseif ($only)
                    <p class="text-lead text-ink">{{ [
                        \App\Services\RteClaimService::ONLY_CLAIM => __('No student here has a claim on the government'),
                        \App\Services\RteClaimService::ONLY_SHORTFALL => __('No student here has a shortfall'),
                        \App\Services\RteClaimService::ONLY_DUE => __('Nothing is still due for any student here'),
                    ][$only] }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Press the cross on the filter above the list to see every student.') }}</p>
                @else
                    <p class="text-lead text-ink">{{ __('No RTE students here') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Mark a student RTE on their admission record, then tick the fees the government pays for them on Collect fees.') }}</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Section') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Instalments') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Covered fee') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Claim') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Shortfall') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Received') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="rte-{{ $row['student_id'] }}">
                                <td class="px-4 py-3" data-cell="identity">
                                    {{-- The name opens the student's instalments in a drawer. --}}
                                    <button type="button" wire:click="showStudent({{ $row['student_id'] }})" class="text-left font-medium text-ink underline-offset-4 hover:underline" dusk="rte-student-{{ $row['student_id'] }}" @if ($loop->first) data-guide="rte-student" @endif>{{ $row['name'] }}</button>
                                    <x-rte-badge :rte="$row['is_rte']" class="ml-1" />
                                    <x-lwtc-badge :lwtc="$row['is_lwtc']" class="ml-1" />
                                    <span class="t-num block text-sm text-ink-muted">
                                        {{ $row['admission_no'] }}
                                        @unless ($row['is_rte'])
                                            · <span class="text-warning">{{ __('No longer RTE') }}</span>
                                        @endunless
                                    </span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Section') }}">{{ $row['section'] ?: '—' }}</td>
                                <td class="px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Instalments') }}">
                                    <x-count-link :count="$row['instalments']" click="showStudent({{ $row['student_id'] }})" :label="__('Show the :count instalments of :name on RTE', ['count' => $row['instalments'], 'name' => $row['name']])" />
                                </td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Covered fee') }}">{{ Money::group($row['covered']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Claim') }}">{{ Money::group($row['claim']) }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Shortfall') }}">{{ $row['shortfall'] > 0 ? Money::group($row['shortfall']) : '—' }}</td>
                                <td class="px-4 py-3 text-right" data-label="{{ __('Received') }}" dusk="rte-received-{{ $row['student_id'] }}">
                                    <span class="t-num block">{{ $row['adjusted'] > 0 ? Money::group($row['adjusted']) : '—' }}</span>
                                    @if ($row['tag'])
                                        <span class="t-overline mt-1 block w-fit px-2 py-0.5 md:ml-auto {{ $tagClasses[$row['tag']] }}" data-tag="{{ $row['tag'] }}">{{ RteClaimAdjustment::tagLabel($row['tag']) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="hidden md:table-footer-group">
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="3" class="t-overline px-4 py-3 text-ink-muted">{{ __('Total (all pages)') }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ $totals['instalments'] }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['covered']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="rte-total-claim">{{ Money::group($totals['claim']) }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink">{{ Money::group($totals['shortfall']) }}</td>
                            <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink" dusk="rte-total-received">{{ Money::group($adjustedTotal) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $rows->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>

    {{-- ---------------------------------------------- one student's claim --}}
    @if ($detail)
        @php
            $d = $detail;
            $collectUrl = Gate::allows('fees.collect')
                ? route('fees.collect', array_filter(['class' => $d['enrollment']?->school_class_id, 'student' => $d['student']->id, 'view' => 'details']))
                : null;
        @endphp
        <x-drawer wire:key="rte-detail-{{ $d['student']->id }}" close="closeDetail" :label="__('RTE claim for :name', ['name' => $d['student']->fullName()])" :wide="true">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="rte-detail">
                    <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $d['student']->admission_no }}</span></p>
                    <h2 class="text-xl leading-7 font-medium text-ink">
                        <x-student-link :student="$d['student']" />
                        <x-rte-badge :student="$d['student']" class="ml-1" />
                        <x-lwtc-badge :lwtc="$d['student']->status === \App\Services\LwtcService::STATUS || $d['enrollment']?->status === \App\Services\LwtcService::STATUS" class="ml-1" dusk="rte-detail-lwtc" />
                    </h2>
                    <p class="text-sm text-ink-soft">
                        {{ $d['enrollment']?->classLabel() ?? __('Not enrolled this session') }}
                        · {{ __('Claim for :session', ['session' => $sessionModel?->name ?? '—']) }}
                    </p>
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-8">
                @php $dTag = RteClaimAdjustment::tagFor($d['totals']['claim'], $d['adjusted']); @endphp
                <x-fieldset :title="__('Received from the government')" :columns="1">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between" dusk="rte-detail-received">
                        <p class="text-body text-ink">
                            {{ __(':amount of the claim of :claim is adjusted to this student.', ['amount' => Money::rupees($d['adjusted']), 'claim' => Money::rupees($d['totals']['claim'])]) }}
                            @if ($dTag)
                                <span class="t-overline ml-1 inline-block px-2 py-0.5 align-middle {{ $tagClasses[$dTag] }}">{{ RteClaimAdjustment::tagLabel($dTag) }}</span>
                            @endif
                        </p>
                        @if ($canEdit && $d['adjusted'] > 0)
                            <x-button wire:click="askUndo({{ $d['student']->id }})" variant="ghost-danger" size="sm" dusk="rte-undo">{{ __('Undo') }}</x-button>
                        @endif
                    </div>
                </x-fieldset>

                <x-fieldset :title="__('Paid by the government (RTE)')" :columns="1">
                    @if ($d['covered'] === [])
                        <p class="text-body text-ink-muted">{{ __('No instalment of this student is on RTE this session.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[46rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="border-b border-line bg-surface-sunk text-left">
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Fee') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Due') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Fee amount') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Claim') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Shortfall') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Marked') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($d['covered'] as $line)
                                        <tr class="border-b border-line-soft" wire:key="rte-cov-{{ $loop->index }}">
                                            <td data-cell="identity" class="px-3 py-3 font-medium text-ink">
                                                {{ $line['head'] }}
                                                <span class="t-overline block text-ink-muted">{{ __('Instalment :n', ['n' => $line['seq']]) }}</span>
                                            </td>
                                            <td data-label="{{ __('Due') }}" class="t-num px-3 py-3 whitespace-nowrap">{{ $line['due_date']?->format('d M Y') }}</td>
                                            <td data-label="{{ __('Fee amount') }}" class="t-num px-3 py-3 text-right">{{ Money::group($line['fee']) }}</td>
                                            <td data-label="{{ __('Claim') }}" class="t-num px-3 py-3 text-right font-medium text-ink">{{ Money::group($line['claim']) }}</td>
                                            <td data-label="{{ __('Shortfall') }}" class="t-num px-3 py-3 text-right">{{ $line['shortfall'] > 0 ? Money::group($line['shortfall']) : '—' }}</td>
                                            <td data-label="{{ __('Marked') }}" class="px-3 py-3 text-sm whitespace-nowrap text-ink-soft">
                                                <span class="t-num block">{{ $line['marked_at']?->timezone('Asia/Kolkata')->format('d M Y') ?? '—' }}</span>
                                                <span class="block">{{ $line['marked_by'] ?? '' }}</span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="hidden md:table-footer-group">
                                    <tr class="border-t border-line bg-surface-sunk font-medium text-ink">
                                        <td colspan="2" class="t-overline px-3 py-3 text-ink-muted">{{ __('Total') }}</td>
                                        <td class="t-num px-3 py-3 text-right">{{ Money::group($d['totals']['fee']) }}</td>
                                        <td class="t-num px-3 py-3 text-right" dusk="rte-detail-claim">{{ Money::group($d['totals']['claim']) }}</td>
                                        <td class="t-num px-3 py-3 text-right">{{ Money::group($d['totals']['shortfall']) }}</td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        <p class="text-sm text-ink-soft md:hidden">{{ __('Total claim: :claim of :fee', ['claim' => Money::rupees($d['totals']['claim']), 'fee' => Money::rupees($d['totals']['fee'])]) }}</p>
                    @endif
                </x-fieldset>

                <x-fieldset :title="__('With the parent')" :columns="1">
                    @if ($d['parent'] === [])
                        <p class="text-body text-ink-muted">{{ __('Nothing - every instalment is on RTE.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[34rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="border-b border-line bg-surface-sunk text-left">
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Fee') }}</th>
                                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Due') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Paid') }}</th>
                                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Due now') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($d['parent'] as $line)
                                        <tr class="border-b border-line-soft" wire:key="rte-par-{{ $loop->index }}">
                                            <td data-cell="identity" class="px-3 py-3 font-medium text-ink">
                                                {{ $line['head'] }}
                                                <span class="t-overline block text-ink-muted">{{ __('Instalment :n', ['n' => $line['seq']]) }}</span>
                                            </td>
                                            <td data-label="{{ __('Due') }}" class="t-num px-3 py-3 whitespace-nowrap">{{ $line['due_date']?->format('d M Y') }}</td>
                                            <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right">{{ Money::group($line['fee']) }}</td>
                                            <td data-label="{{ __('Paid') }}" class="t-num px-3 py-3 text-right">{{ $line['paid'] > 0 ? Money::group($line['paid']) : '—' }}</td>
                                            <td data-label="{{ __('Due now') }}" class="t-num px-3 py-3 text-right">{{ Money::group($line['balance']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot class="hidden md:table-footer-group">
                                    <tr class="border-t border-line bg-surface-sunk font-medium text-ink">
                                        <td colspan="2" class="t-overline px-3 py-3 text-ink-muted">{{ __('Total') }}</td>
                                        <td class="t-num px-3 py-3 text-right">{{ Money::group($d['totals']['parent']) }}</td>
                                        <td></td>
                                        <td class="t-num px-3 py-3 text-right">{{ Money::group($d['totals']['parent_due']) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    @endif
                </x-fieldset>
            </div>

            <x-slot:footer>
                @if ($collectUrl)
                    <x-button :href="$collectUrl" wire:navigate variant="ghost" dusk="rte-open-collect">{{ __('Open in Collect fees') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($undoStudent)
        <x-confirm
            :title="__('Undo this adjustment?')"
            :body="__(':amount adjusted to :name goes back to the money not yet adjusted. The student shows as pending again. Nothing changes in Accounts.', ['amount' => Money::rupees($undoStudent['amount']), 'name' => $undoStudent['name']])"
            :confirm="__('Undo')"
            action="confirmUndo"
            cancel="cancelUndo"
        />
    @endif

    {{-- ---------------------------------------------------------- receipts --}}
    @if ($panel === 'receipts')
        <x-drawer wire:key="rte-panel" close="closePanel" :label="__('Receipts from the government')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="rte-receipts">
                    <p class="t-overline text-ink-muted">{{ __('Claim for :session', ['session' => $sessionModel?->name ?? '—']) }}</p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Receipts from the government') }}</h2>
                    <p class="text-sm text-ink-soft">{{ __('Receipts entered in Accounts on RTE fee income for this session.') }}</p>
                </div>
            </x-slot:header>

            @php $canVoucher = Gate::allows('accounts.view'); @endphp

            <x-fieldset :title="__('Received: :amount', ['amount' => Money::rupees($summary['received'])])" :columns="1">
                @if ($receiptList === [])
                    <p class="text-body text-ink-muted" dusk="rte-receipts-empty">{{ __('Nothing received yet. When the government pays, enter it in Accounts → Vouchers → Receipt on RTE fee income, and pick this session under “RTE claim for session”.') }}</p>
                @else
                    @include('livewire.fees.partials.rte-receipt-table', ['list' => $receiptList, 'canVoucher' => $canVoucher, 'key' => 'rcp'])
                @endif
            </x-fieldset>

            @if ($unlinked > 0)
                <x-fieldset :title="__('Not linked to a session')" :columns="1">
                    <div class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" role="status" dusk="rte-unlinked">
                        {{ __(':amount of RTE receipts are not linked to a session. Open them in Accounts → Day Book, Alter, and pick the session.', ['amount' => Money::rupees($unlinked)]) }}
                    </div>
                    @include('livewire.fees.partials.rte-receipt-table', ['list' => $unlinkedList, 'canVoucher' => $canVoucher, 'key' => 'unl'])
                </x-fieldset>
            @endif
        </x-drawer>
    @endif

    {{-- ---------------------------------------------------- mark submitted --}}
    @if ($panel === 'submit' && $canEdit)
        <x-drawer wire:key="rte-panel" close="closePanel" :label="__('Mark the claim submitted')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="rte-submit">
                    <p class="t-overline text-ink-muted">{{ __('Claim for :session', ['session' => $sessionModel?->name ?? '—']) }}</p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Mark submitted') }}</h2>
                    <p class="text-sm text-ink-soft">{{ __('The day the claim was sent to the government, and the reference the portal gave.') }}</p>
                </div>
            </x-slot:header>

            <form wire:submit="saveSubmitted" id="rte-submit-form" class="grid max-w-2xl grid-cols-1 gap-6 sm:grid-cols-2">
                <x-form.date name="submittedOn" :label="__('Date sent')" :value="$submittedOn" wire:model="submittedOn" range="past" required />
                <x-form.field name="portalRef" :label="__('Portal reference')" :value="$portalRef" wire:model="portalRef" maxlength="60" :helper="__('Optional. Up to 60 letters.')" />
            </form>

            <x-slot:footer>
                <x-button type="submit" form="rte-submit-form" wire:loading.attr="disabled" wire:target="saveSubmitted" dusk="rte-submit-save">
                    <span wire:loading.remove wire:target="saveSubmitted">{{ __('Save') }}</span>
                    <span wire:loading wire:target="saveSubmitted">{{ __('Saving…') }}</span>
                </x-button>
                <x-button wire:click="closePanel" variant="ghost">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------ adjust to students --}}
    @if ($panel === 'adjust' && $canEdit && $proposal)
        @php
            $availablePaise = (int) round($proposal['available'] * 100);
            $studentsWord = __('students');
        @endphp
        <x-drawer wire:key="rte-panel" close="closePanel" :label="__('Adjust to students')">
            <x-slot:header>
                <div class="flex flex-col gap-1" dusk="rte-adjust">
                    <p class="t-overline text-ink-muted">{{ __('Claim for :session', ['session' => $sessionModel?->name ?? '—']) }}</p>
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Adjust to students') }}</h2>
                    <p class="text-sm text-ink-soft">{{ __('Share the money among students in this order, each up to their pending claim. Accounts does not change.') }}</p>
                </div>
            </x-slot:header>

            {{-- The live total is worked out here, in the same order and the
                 same way as the server will on Save (whole paise, top down). --}}
            <div
                class="flex flex-col gap-6"
                x-data="{
                    available: @js($availablePaise),
                    total: 0,
                    count: 0,
                    money(paise) {
                        return '₹' + (paise / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    },
                    recalc() {
                        let left = this.available, sum = 0, n = 0;
                        this.$root.querySelectorAll('input[data-pending]').forEach((el) => {
                            if (! el.checked || left <= 0) return;
                            const give = Math.min(parseInt(el.dataset.pending, 10), left);
                            left -= give; sum += give; n++;
                        });
                        this.total = sum;
                        this.count = n;
                    },
                    tick(mode) {
                        this.$root.querySelectorAll('input[data-pending]').forEach((el) => {
                            const want = mode === 'suggested' && el.dataset.suggested === '1';
                            if (el.checked !== want) {
                                el.checked = want;
                                el.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        });
                        this.recalc();
                    },
                }"
                x-init="$nextTick(() => recalc())"
                x-on:change="recalc()"
            >
                <div class="flex flex-col gap-2 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3">
                    <p class="text-body text-ink">{{ __('Received and not yet adjusted:') }} <span class="t-num font-medium" dusk="rte-adjust-available">{{ Money::rupees($proposal['available']) }}</span></p>
                    <p class="text-lead text-ink" aria-live="polite" dusk="rte-adjust-line">
                        <span class="t-num font-medium" x-text="money(total)">{{ Money::rupees(0) }}</span>
                        {{ __('of :amount will be adjusted', ['amount' => Money::rupees($proposal['available'])]) }}
                        <span class="text-sm text-ink-soft" x-text="'(' + count + ' ' + @js($studentsWord) + ')'"></span>
                    </p>
                </div>

                @if ($summary['over_adjusted'] > 0)
                    <div class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">
                        {{ RteAdjustmentService::overAdjustedMessage($summary['over_adjusted']) }}
                    </div>
                @elseif ($proposal['available'] <= 0)
                    <p class="text-body text-ink-muted" dusk="rte-adjust-nothing">{{ __('There is no received money left to adjust. The accountant enters the government’s payment in Accounts → Vouchers → Receipt first.') }}</p>
                @endif

                @if ($proposal['students'] === [])
                    <p class="text-body text-ink-muted" dusk="rte-adjust-none">{{ __('No student has a claim still pending this session.') }}</p>
                @else
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line-soft pb-3">
                        <p class="t-overline text-ink-muted">{{ trans_choice('{1}1 student with a pending claim|[2,*]:count students with a pending claim', count($proposal['students']), ['count' => count($proposal['students'])]) }}</p>
                        <div class="flex gap-2">
                            <x-button x-on:click="tick('suggested')" variant="ghost" size="sm">{{ __('Tick as suggested') }}</x-button>
                            <x-button x-on:click="tick('none')" variant="ghost" size="sm">{{ __('Unselect all') }}</x-button>
                        </div>
                    </div>

                    <ul class="flex flex-col">
                        @foreach ($proposal['students'] as $p)
                            <li class="border-b border-line-soft last:border-0" wire:key="rte-adj-{{ $p['student_id'] }}">
                                <label class="flex cursor-pointer items-start gap-3 px-1 py-3 hover:bg-surface-tint">
                                    <input
                                        type="checkbox" wire:model="ticked" value="{{ $p['student_id'] }}"
                                        @checked(in_array((string) $p['student_id'], array_map('strval', $ticked), true))
                                        data-pending="{{ (int) round($p['pending'] * 100) }}"
                                        data-suggested="{{ $p['suggested'] > 0 ? '1' : '0' }}"
                                        class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                        dusk="rte-adj-tick-{{ $p['student_id'] }}"
                                    />
                                    <span class="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                        <span class="min-w-0">
                                            <span class="font-medium text-ink">{{ $p['name'] }}</span>
                                            <x-rte-badge :rte="$p['is_rte']" class="ml-1" />
                                            <span class="block text-sm text-ink-muted">
                                                {{ trim($p['class'].' '.$p['section']) }}@if ($p['roll_no'] !== null) · {{ __('Roll :n', ['n' => $p['roll_no']]) }}@endif
                                                · <span class="t-num">{{ $p['admission_no'] }}</span>
                                            </span>
                                        </span>
                                        <span class="t-num shrink-0 text-sm text-ink-soft">
                                            {{ __('Pending :amount', ['amount' => Money::rupees($p['pending'])]) }}
                                            @if ($p['adjusted'] > 0)
                                                · {{ __('received :amount', ['amount' => Money::rupees($p['adjusted'])]) }}
                                            @endif
                                        </span>
                                    </span>
                                </label>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <x-slot:footer>
                @if ($proposal['available'] > 0 && $proposal['students'] !== [])
                    <x-button wire:click="saveAdjustment" wire:loading.attr="disabled" wire:target="saveAdjustment" dusk="rte-adjust-save">
                        <span wire:loading.remove wire:target="saveAdjustment">{{ __('Save') }}</span>
                        <span wire:loading wire:target="saveAdjustment">{{ __('Saving…') }}</span>
                    </x-button>
                @endif
                <x-button wire:click="closePanel" variant="ghost">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
