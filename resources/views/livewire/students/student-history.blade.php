{{--
 | Students -> Student history (owner, 2026-12-06).
 |
 | Find a student of any year, then read their time in the school a year at
 | a time, newest first: class and what happened at the end of it, results,
 | fees, attendance and certificates. Nothing here changes anything; each
 | print link opens the page that already prints it, for whoever may.
 | Data from StudentHistory::render() / StudentHistoryService.
--}}
@php
    use App\Support\Fees\Money;

    $tones = [
        'ok' => 'bg-success-fill text-success',
        'warn' => 'bg-warning-fill text-warning',
        'error' => 'bg-error-fill text-error',
        'neutral' => 'bg-surface-alt text-ink-muted',
    ];
    $lookups = app(\App\Support\Lookups\LookupCatalogue::class);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Student history')"
        :subtitle="__('One student\'s whole time in the school, year by year: class, results, fees, attendance and certificates. The search looks in every year, students who have left too.')"
    >
        @if ($student)
            <x-slot:actions>
                <x-button wire:click="clear" wire:loading.attr="disabled" wire:target="clear" variant="ghost" size="sm" dusk="find-another">{{ __('Find another student') }}</x-button>
                <x-button href="{{ route('students.history.print', $student) }}" target="_blank" variant="secondary" size="sm" dusk="print-history">{{ __('Print') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if (! $student)
        {{-- ------------------------------------------------- find the student --}}
        <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-col gap-5">
                <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
                    <div class="lg:col-span-6">
                        <x-form.field
                            name="search"
                            :label="__('Student')"
                            :helper="__('Type a name, admission number or Parent ID.')"
                            wire:model.live.debounce.350ms="search"
                            placeholder="{{ __('Start typing…') }}"
                            autofocus
                            dusk="history-search"
                        />
                    </div>
                </div>

                <p wire:loading.delay wire:target="search" class="text-body text-ink-muted" role="status">{{ __('Searching…') }}</p>

                <div wire:loading.remove wire:target="search">
                    @if ($matches->isNotEmpty())
                        <ul class="flex flex-col border-t border-line-soft" dusk="history-matches">
                            @foreach ($matches as $match)
                                @php
                                    $latest = $match->getAttribute('latestEnrollment');
                                    $statusLabel = $lookups->label($match->status_id);
                                @endphp
                                <li wire:key="match-{{ $match->id }}" class="border-b border-line-soft transition-colors hover:bg-surface-alt">
                                    <button type="button" wire:click="choose({{ $match->id }})" wire:loading.attr="disabled" wire:target="choose({{ $match->id }})"
                                        class="flex w-full min-w-0 items-center gap-4 px-2 py-3 text-left" dusk="history-match-{{ $match->id }}">
                                        <x-person-photo :person="$match" size="sm" />
                                        <span class="min-w-0 flex-1">
                                            <span class="block font-medium text-ink">
                                                {{ $match->fullName() }} <x-rte-badge :student="$match" class="ml-1" />
                                                <x-lwtc-badge :lwtc="$latest?->status === \App\Services\LwtcService::STATUS" class="ml-1" />
                                                @if ($statusLabel && $match->status_code !== 'ACTIVE' && $latest?->status !== \App\Services\LwtcService::STATUS)
                                                    <span class="t-overline ml-1 inline-block bg-surface-sunk px-2 py-0.5 align-middle text-ink-muted">{{ $statusLabel }}</span>
                                                @endif
                                            </span>
                                            <span class="t-num block text-sm text-ink-muted">
                                                {{ $match->admission_no }}
                                                @if ($match->family?->code)
                                                    · {{ __('Parent ID') }} {{ $match->family->code }}
                                                @endif
                                                @if ($latest)
                                                    · {{ $latest->classLabel() }} · {{ $latest->academicSession?->name }}
                                                @endif
                                            </span>
                                        </span>
                                        <span class="t-label hidden shrink-0 text-sm text-ink-muted sm:inline">{{ __('History') }} →</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        @if ($matches->count() >= \App\Services\StudentHistoryService::SEARCH_LIMIT)
                            <p class="pt-3 text-sm text-ink-muted">{{ __('Showing the first :n. Type more of the name to find the student.', ['n' => \App\Services\StudentHistoryService::SEARCH_LIMIT]) }}</p>
                        @endif
                    @elseif (mb_strlen(trim($search)) >= 2)
                        <p class="border-t border-line-soft pt-4 text-body text-ink-muted" dusk="history-nobody">{{ __('Nobody matches “:term”.', ['term' => $search]) }}</p>
                    @else
                        <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('Type at least two letters to find a student.') }}</p>
                    @endif
                </div>
            </div>
        </x-card>
    @else
        @php $summary = $history['summary']; @endphp

        {{-- ------------------------------------------------------- who --}}
        <div class="flex min-w-0 items-center gap-4" dusk="history-student">
            <x-person-photo :person="$student" size="md" />
            <div class="min-w-0">
                <p class="text-xl leading-7 font-medium text-ink">
                    {{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" />
                    <x-lwtc-badge :lwtc="$summary['lwtc']" class="ml-1" />
                </p>
                <p class="t-num text-sm text-ink-muted">
                    {{ __('Adm. no') }} {{ $student->admission_no }}
                    @if ($student->family?->code)
                        · {{ __('Parent ID') }} {{ $student->family->code }}
                    @endif
                    @if ($summary['status'])
                        · {{ $summary['status'] }}
                    @endif
                </p>
            </div>
        </div>

        {{-- ---------------------------------------------------- summary --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-12" dusk="history-summary">
            <x-stat class="lg:col-span-3" :index="0" :label="__('Joined')"
                :value="$summary['admitted_on']?->format('d/m/Y') ?? '—'"
                :meta="$summary['admission_class'] ? __('in :class', ['class' => $summary['admission_class']]) : null"
                :note="__('The day this student joined the school.')" />
            <x-stat class="lg:col-span-3" :index="1" :label="__('Class now')"
                :value="$summary['current_class'] ?? '—'"
                :meta="$summary['current_session']"
                :note="__('The class this student is in now.')" />
            <x-stat class="lg:col-span-3" :index="2" :label="__('Years in school')"
                :value="(string) $summary['years']"
                :meta="$summary['first_year'] ? __('since :year', ['year' => $summary['first_year']]) : null"
                :note="__('School years this student has studied here.')" />
            @if ($showFees)
                <x-stat class="lg:col-span-3" :index="3" :label="__('Fees still due')"
                    :value="Money::rupees($summary['due'])"
                    :status="$summary['due'] > 0.004 ? 'danger' : 'ok'"
                    :meta="$summary['due'] > 0.004 ? ($summary['lwtc_due'] > 0.004 ? __('all years, LWTC :amount included', ['amount' => Money::rupees($summary['lwtc_due'])]) : __('all years together')) : __('nothing due')"
                    :note="__('Fees not paid yet, from every year added up.')" />
            @endif
        </div>

        {{-- ------------------------------------------------- year by year --}}
        @forelse ($history['years'] as $year)
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" wire:key="year-{{ $year['session_id'] }}" dusk="year-{{ $year['session_id'] }}">
                <div class="flex flex-wrap items-start justify-between gap-3 border-b border-line-soft pb-4">
                    <div class="min-w-0">
                        <h2 class="t-title text-xl">
                            {{ $year['session']?->name ?? '—' }} · {{ $year['class'] }}@if ($year['section']) / {{ $year['section'] }}@endif
                        </h2>
                        <p class="t-num mt-1 text-sm text-ink-muted">
                            {{ __('Roll no') }} {{ $year['roll_no'] ?: '—' }}
                            @if ($year['change'])
                                · <span dusk="change-{{ $year['session_id'] }}">{{ $year['change'] }}</span>
                            @endif
                        </p>
                    </div>
                    <span class="t-overline inline-block px-2 py-1 {{ $tones[$year['outcome']['tone']] ?? $tones['neutral'] }}" dusk="outcome-{{ $year['session_id'] }}">{{ $year['outcome']['label'] }}</span>
                </div>

                <div class="mt-5 grid grid-cols-1 gap-8 lg:grid-cols-12">
                    {{-- Results --}}
                    @if ($showResults)
                        <section class="min-w-0 lg:col-span-8" dusk="results-{{ $year['session_id'] }}">
                            <h3 class="t-overline mb-3 text-ink-muted">{{ __('Results') }}</h3>
                            @if ($year['results']->isEmpty())
                                <p class="text-body text-ink-muted">{{ __('No result made this year.') }}</p>
                            @else
                                <div class="overflow-x-auto">
                                    <table class="w-full border-collapse text-body" data-stack>
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Result') }}</th>
                                                <th class="t-overline px-2 py-2 text-right text-ink-muted">{{ __('Marks') }}</th>
                                                <th class="t-overline px-2 py-2 text-right text-ink-muted">%</th>
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Grade') }}</th>
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Outcome') }}</th>
                                                <th class="px-2 py-2"><span class="sr-only">{{ __('Print') }}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($year['results'] as $result)
                                                <tr class="border-b border-line-soft" wire:key="result-{{ $result->id }}">
                                                    <td data-cell="identity" class="px-2 py-2 font-medium text-ink">{{ $result->setup?->title() ?? '—' }}</td>
                                                    <td data-label="{{ __('Marks') }}" class="t-num px-2 py-2 text-right text-ink">{{ rtrim(rtrim(number_format((float) $result->obtained, 2, '.', ''), '0'), '.') }} / {{ rtrim(rtrim(number_format((float) $result->max, 2, '.', ''), '0'), '.') }}</td>
                                                    <td data-label="%" class="t-num px-2 py-2 text-right text-ink">{{ $result->percent !== null ? number_format((float) $result->percent, 2) : '—' }}</td>
                                                    <td data-label="{{ __('Grade') }}" class="px-2 py-2 text-ink">{{ $result->grade ?: '—' }}</td>
                                                    <td data-label="{{ __('Outcome') }}" class="px-2 py-2 text-ink-soft">{{ \App\Models\Result::statusLabels()[$result->status] ?? $result->status }}</td>
                                                    <td data-cell="actions" class="px-2 py-2 text-right whitespace-nowrap">
                                                        @if ($canCard($result, $year['session_id']))
                                                            <x-button href="{{ route('exams.results.card', $result) }}" target="_blank" variant="ghost" size="sm" dusk="card-{{ $result->id }}">{{ __('Print') }}</x-button>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </section>
                    @endif

                    {{-- Attendance --}}
                    @if ($showAttendance)
                        <section class="min-w-0 lg:col-span-4" dusk="attendance-{{ $year['session_id'] }}">
                            <h3 class="t-overline mb-3 text-ink-muted">{{ __('Attendance') }}</h3>
                            @php $a = $year['attendance']; @endphp
                            @if ($a === null)
                                <p class="text-body text-ink-muted">{{ __('No attendance marked this year.') }}</p>
                            @else
                                <p class="t-num text-2xl font-medium text-ink">{{ number_format((float) $a['percent'], 1) }}%</p>
                                <div class="mt-2 h-2 bg-surface-sunk" aria-hidden="true">
                                    <div class="u-grow-x h-2 bg-copper" style="width: {{ min(100, (float) $a['percent']) }}%; --i: 0;"></div>
                                </div>
                                <p class="t-num mt-2 text-sm text-ink-soft">
                                    {{ __('Present :present of :days days', ['present' => rtrim(rtrim(number_format($a['present'], 1, '.', ''), '0'), '.'), 'days' => $a['days']]) }}
                                </p>
                                <p class="t-num text-sm text-ink-muted">{{ trans_choice('{0}No days absent|{1}Absent 1 day|[2,*]Absent :count days', $a['absent'], ['count' => $a['absent']]) }}</p>
                            @endif
                        </section>
                    @endif

                    {{-- Fees --}}
                    @if ($showFees)
                        @php $f = $year['fees']; @endphp
                        <section class="min-w-0 lg:col-span-8" dusk="fees-{{ $year['session_id'] }}">
                            <h3 class="t-overline mb-3 text-ink-muted">{{ __('Fees') }}</h3>
                            <dl class="grid grid-cols-1 gap-x-8 sm:grid-cols-2">
                                @php
                                    // Fees, late fee, concession and waive off make Payable
                                    // (FeeStandingFigures - the same figure as every fee page).
                                    $lines = [[__('Fees'), $f['billed'], 'billed']];
                                    foreach ($f['carried_in'] as $c) {
                                        $lines[] = [__('Carried from previous year (:year)', ['year' => $c['for_year']]), $c['amount'], 'carried-in'];
                                    }
                                    if ($f['fine'] > 0.004) { $lines[] = [__('Late fee'), $f['fine'], 'fine']; }
                                    $lines[] = [__('Concession'), $f['concession'], 'concession'];
                                    $lines[] = [__('Waive off'), $f['waiver'], 'waiver'];
                                    $lines[] = [__('Payable'), $f['payable'], 'payable'];
                                    if ($f['tc'] > 0.004) { $lines[] = [__('Adjusted on TC'), $f['tc'], 'tc']; }
                                    if ($f['rte'] > 0.004) { $lines[] = [__('RTE claim'), $f['rte'], 'rte']; }
                                    if ($f['adjusted'] > 0.004) { $lines[] = [__('Other adjustments'), $f['adjusted'], 'adjusted']; }
                                    $lines[] = [__('Paid'), $f['paid'], 'paid'];
                                    if ($f['refunded'] > 0.004) { $lines[] = [__('Refunded'), $f['refunded'], 'refunded']; }
                                    if ($f['carried_out'] > 0.004) { $lines[] = [__('Moved to next year'), $f['carried_out'], 'carried-out']; }
                                @endphp
                                @foreach ($lines as [$label, $amount, $key])
                                    <div @class(['flex flex-wrap items-baseline justify-between gap-x-3 border-b border-line-soft py-2', 'bg-surface-sunk px-2' => $key === 'payable'])>
                                        <dt @class(['text-body', 'font-medium text-ink' => $key === 'payable', 'text-ink-soft' => $key !== 'payable'])>{{ $label }}</dt>
                                        <dd @class(['t-num text-ink', 'font-medium' => $key === 'payable']) dusk="fee-{{ $key }}-{{ $year['session_id'] }}">{{ Money::rupees($amount) }}</dd>
                                        @if ($key === 'payable')
                                            <span class="w-full text-sm text-ink-muted">{{ \App\Services\FeeStandingFigures::note('payable') }}</span>
                                        @endif
                                    </div>
                                @endforeach
                                <div class="flex items-baseline justify-between gap-3 border-b-2 border-ink py-2 sm:col-span-2">
                                    <dt class="font-medium text-ink">{{ __('Still due') }}</dt>
                                    <dd class="t-num font-medium {{ $f['balance'] > 0.004 ? 'text-error' : 'text-ink' }}" dusk="fee-balance-{{ $year['session_id'] }}">
                                        {{ Money::rupees($f['balance']) }}
                                        <span class="t-overline ml-1 text-ink-muted">{{ $f['balance'] > 0.004 ? __('Due') : __('Clear') }}</span>
                                    </dd>
                                </div>
                            </dl>

                            @if ($f['receipts']->isNotEmpty())
                                <div class="mt-5 overflow-x-auto">
                                    <table class="w-full border-collapse text-body" data-stack>
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Receipt') }}</th>
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Date') }}</th>
                                                <th class="t-overline px-2 py-2 text-left text-ink-muted">{{ __('Mode') }}</th>
                                                <th class="t-overline px-2 py-2 text-right text-ink-muted">{{ __('Amount') }}</th>
                                                <th class="px-2 py-2"><span class="sr-only">{{ __('Print') }}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($f['receipts'] as $receipt)
                                                <tr class="border-b border-line-soft" wire:key="receipt-{{ $receipt->id }}">
                                                    <td data-cell="identity" class="t-num px-2 py-2 text-ink">
                                                        {{ $receipt->receipt_no }}
                                                        @if ($receipt->isCancelled())
                                                            <span class="t-overline ml-1 inline-block bg-error-fill px-2 py-0.5 align-middle text-error">{{ __('Cancelled') }}</span>
                                                        @endif
                                                    </td>
                                                    <td data-label="{{ __('Date') }}" class="t-num px-2 py-2 text-ink-soft">{{ $receipt->receipt_date?->format('d/m/Y') }}</td>
                                                    <td data-label="{{ __('Mode') }}" class="px-2 py-2 text-ink-soft">{{ $receipt->mode?->name ?? '—' }}</td>
                                                    <td data-label="{{ __('Amount') }}" @class(['t-num px-2 py-2 text-right', 'text-ink-muted line-through' => $receipt->isCancelled(), 'text-ink' => ! $receipt->isCancelled()])>{{ Money::rupees((float) $receipt->total_amount) }}</td>
                                                    <td data-cell="actions" class="px-2 py-2 text-right whitespace-nowrap">
                                                        @if ($canReceipt && ! $receipt->isCancelled())
                                                            <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm" dusk="receipt-{{ $receipt->id }}">{{ __('Print') }}</x-button>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @else
                                <p class="mt-3 text-sm text-ink-muted">{{ __('No receipts this year.') }}</p>
                            @endif
                        </section>
                    @endif

                    {{-- Certificates --}}
                    @if ($showCertificates)
                        <section class="min-w-0 lg:col-span-4" dusk="certificates-{{ $year['session_id'] }}">
                            <h3 class="t-overline mb-3 text-ink-muted">{{ __('Certificates') }}</h3>
                            @if ($year['tcs']->isEmpty() && $year['certificates']->isEmpty())
                                <p class="text-body text-ink-muted">{{ __('No certificate issued this year.') }}</p>
                            @else
                                <ul class="flex flex-col">
                                    @foreach ($year['tcs'] as $tc)
                                        <li class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft py-2" wire:key="tc-{{ $tc->id }}">
                                            <span class="min-w-0">
                                                <span class="block text-ink">{{ __('Transfer certificate') }} <span class="t-num">{{ $tc->number }}</span></span>
                                                <span class="t-num block text-sm text-ink-muted">
                                                    {{ $tc->issue_date?->format('d/m/Y') }}
                                                    @if ($tc->isCancelled()) · <span class="text-error">{{ __('Cancelled') }}</span> @endif
                                                </span>
                                            </span>
                                            @if ($canTc && $tc->isIssued())
                                                <x-button href="{{ route('students.tc.print', $tc) }}" target="_blank" variant="ghost" size="sm" dusk="tc-{{ $tc->id }}">{{ __('Print') }}</x-button>
                                            @endif
                                        </li>
                                    @endforeach
                                    @foreach ($year['certificates'] as $cc)
                                        <li class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft py-2" wire:key="cc-{{ $cc->id }}">
                                            <span class="min-w-0">
                                                <span class="block text-ink">{{ __('Character certificate') }} <span class="t-num">{{ $cc->number }}</span></span>
                                                <span class="t-num block text-sm text-ink-muted">
                                                    {{ $cc->issue_date?->format('d/m/Y') }}
                                                    @if ($cc->isCancelled()) · <span class="text-error">{{ __('Cancelled') }}</span> @endif
                                                </span>
                                            </span>
                                            @if ($canCc && $cc->isIssued())
                                                <x-button href="{{ route('students.character.print', $cc) }}" target="_blank" variant="ghost" size="sm" dusk="cc-{{ $cc->id }}">{{ __('Print') }}</x-button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </section>
                    @endif
                </div>
            </x-card>
        @empty
            <x-card :lift="false" tone="raised" accent="copper">
                <p class="text-body text-ink-muted">{{ __('This student is not in any class in any year yet.') }}</p>
            </x-card>
        @endforelse
    @endif
</div>
