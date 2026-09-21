@php
    $tile = 'u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4';
    $stats = $draft?->stats ?? [];
    $unplaced = $draft?->unplaced() ?? [];
    $leftOver = collect($unplaced)->sum('periods');
    $placed = (int) ($stats['placed'] ?? 0);
    $asked = $placed + $leftOver;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Generate the timetable')"
        :subtitle="__('Builds a draft that breaks no rule: nobody in two places at once, every teacher inside their limits, every lab free when it is needed. Read it, then publish it from a date.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('timetable.setup')" wire:navigate>{{ __('Timetable setup') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- What is running now. --}}
    <section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('Where things stand') }}">
        <x-stat :class="$tile" accent="copper" icon="timetable" :label="__('Running now')" :value="$current ? $current->effective_from->format('d M') : '—'"
            :meta="$current ? __('In force since :date', ['date' => $current->effective_from->format('d/m/Y')]) : __('No routine published yet')" />
        <x-stat :class="$tile" accent="amber" icon="sessions" :label="__('Periods a week')" :value="$current ? number_format($current->placedCount()) : ($placed ? number_format($placed) : '—')"
            :meta="$draft ? __('In the draft below') : __('Across every section')" :index="1" />
        <x-stat :class="$tile" accent="stone" icon="check" :label="__('Draft')" :value="$draft ? ($asked ? round($placed / max(1, $asked) * 100).'%' : '0%') : '—'"
            :meta="$draft ? ($leftOver ? trans_choice('{1}1 period left over|[2,*]:count periods left over', $leftOver, ['count' => $leftOver]) : __('Everything fitted')) : __('None yet')"
            :status="$leftOver ? 'warn' : null" />
        <x-stat :class="$tile" accent="ink" icon="load" :label="__('Starts')" :value="$upcoming ? $upcoming->effective_from->format('d M') : '—'"
            :meta="$upcoming ? __('Published, waiting to start') : __('Nothing waiting')" />
    </section>

    @if ($running)
        {{-- ------------------------------------------------------ running --}}
        <x-card :title="__('Building the routine…')" tone="raised" accent="copper" wire:poll.600ms="tick" aria-live="polite">
            <x-slot:action>
                <p class="t-num text-sm text-ink-soft">{{ round($progress * 100) }}%</p>
            </x-slot:action>

            <div class="flex flex-col gap-4">
                <div class="h-2 w-full bg-surface-sunk" role="presentation">
                    <div class="h-full bg-copper transition-[width] duration-500" style="width: {{ max(2, round($progress * 100)) }}%"></div>
                </div>

                <p class="text-sm text-ink-muted">{{ $doing ? __('Placing :what', ['what' => $doing]) : __('Working out the order — the scarce labs and the fullest teachers go first.') }}</p>
            </div>
        </x-card>
    @elseif (! $draft)
        {{-- ------------------------------------------------- before a run --}}
        <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-6">
            @if ($readiness['blockers'])
                <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-5 py-4">
                    <p class="t-overline text-error">{{ trans_choice('{1}1 thing is in the way|[2,*]:count things are in the way', count($readiness['blockers']), ['count' => count($readiness['blockers'])]) }}</p>
                    <ul class="flex flex-col gap-1.5">
                        @foreach (array_slice($readiness['blockers'], 0, 12) as $blocker)
                            <li class="text-body leading-6 text-ink">
                                <span class="font-medium">{{ $blocker['what'] }}</span> — {{ $blocker['message'] }}
                            </li>
                        @endforeach
                        @if (count($readiness['blockers']) > 12)
                            <li class="text-sm text-ink-soft">{{ __('…and :n more.', ['n' => count($readiness['blockers']) - 12]) }}</li>
                        @endif
                    </ul>
                    <a href="{{ route('timetable.setup') }}" wire:navigate class="t-label w-fit text-sm text-copper-text underline underline-offset-4">{{ __('Open timetable setup') }}</a>
                </div>
            @else
                <div class="flex flex-col gap-2 border-l-[3px] border-l-success bg-success-fill px-5 py-4">
                    <p class="t-overline text-success">{{ __('Ready') }}</p>
                    <p class="text-body leading-6 text-success">
                        {{ __(':sections sections, :periods periods a week to place.', ['sections' => $readiness['sections'], 'periods' => number_format($readiness['periods'])]) }}
                    </p>
                </div>
            @endif

            @if ($readiness['warnings'])
                <div class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-5 py-4">
                    <p class="t-overline text-warning">{{ __('Worth knowing') }}</p>
                    <ul class="flex flex-col gap-1">
                        @foreach (array_slice($readiness['warnings'], 0, 8) as $warning)
                            <li class="text-sm leading-6 text-ink-soft"><span class="font-medium text-ink">{{ $warning['what'] }}</span> — {{ $warning['message'] }}</li>
                        @endforeach
                        @if (count($readiness['warnings']) > 8)
                            <li class="text-sm text-ink-muted">{{ __('…and :n more.', ['n' => count($readiness['warnings']) - 8]) }}</li>
                        @endif
                    </ul>
                </div>
            @endif

            <div>
                <x-button wire:click="start" wire:loading.attr="disabled" :disabled="! $readiness['ready']">{{ __('Generate the timetable') }}</x-button>
                <p class="mt-2 text-sm text-ink-muted">{{ __('It writes a draft. Nothing changes for teachers until you publish it.') }}</p>
            </div>
        </div>
        </x-card>
    @else
        {{-- ------------------------------------------------- the draft --}}
        <section class="u-hover-shadow flex flex-col gap-5 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p class="t-overline text-ink-muted">{{ __('Draft') }}</p>
                    <h2 class="t-title text-xl">{{ $draft->name }}</h2>
                    <p class="mt-1 text-sm text-ink-soft">
                        {{ __(':placed periods placed', ['placed' => number_format($placed)]) }}
                        @if ($leftOver)
                            · <span class="text-warning">{{ trans_choice('{1}1 left over|[2,*]:count left over', $leftOver, ['count' => $leftOver]) }}</span>
                        @endif
                        · {{ __(':n seconds', ['n' => $stats['seconds'] ?? 0]) }}
                        @if (($stats['moved'] ?? 0) > 0)
                            · {{ trans_choice('{1}1 period shuffled to make room|[2,*]:count periods shuffled to make room', $stats['moved'], ['count' => $stats['moved']]) }}
                        @endif
                    </p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-button variant="ghost" :href="route('timetable.routine', ['v' => $draft->id])" wire:navigate>{{ __('See the routine') }}</x-button>
                    <x-button variant="ghost" wire:click="start">{{ __('Generate again') }}</x-button>
                </div>
            </div>

            @if ($clashes && array_sum($clashes) === 0)
                <p class="border-l-[3px] border-l-success bg-success-fill px-4 py-2.5 text-sm text-success">
                    {{ __('Checked: no teacher, room or class is in two places at once.') }}
                </p>
            @elseif ($clashes)
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-2.5 text-sm text-error">
                    {{ __('Clashes found: :teacher teacher, :room room, :section class. Generate again.', ['teacher' => $clashes['teacher'], 'room' => $clashes['room'], 'section' => $clashes['section']]) }}
                </p>
            @endif

            @if ($unplaced)
                <div class="flex flex-col gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3">
                    <button type="button" wire:click="$toggle('showUnplaced')" class="flex items-center justify-between gap-3 text-left">
                        <span class="t-overline text-warning">{{ trans_choice('{1}1 period could not be placed|[2,*]:count periods could not be placed', $leftOver, ['count' => $leftOver]) }}</span>
                        <span class="t-label text-sm text-copper-text">{{ $showUnplaced ? __('Hide') : __('Show') }}</span>
                    </button>

                    @if ($showUnplaced)
                        <ul class="flex flex-col border-t border-warning/30">
                            @foreach ($unplaced as $row)
                                <li class="flex flex-wrap items-baseline gap-x-2 border-b border-warning/20 py-2 text-sm last:border-0">
                                    <span class="t-num font-medium text-ink">{{ $row['section'] }}</span>
                                    <span class="text-ink">{{ $row['subject'] }}</span>
                                    <span class="t-num text-ink-muted">{{ trans_choice('{1}1 period|[2,*]:count periods', $row['periods'], ['count' => $row['periods']]) }}</span>
                                    <span class="w-full text-ink-soft sm:w-auto">— {{ $row['reason'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-sm text-ink-soft">{{ __('These sections keep a free period instead. Give the subject another teacher, raise that teacher\'s limit, or add a room, then generate again.') }}</p>
                    @endif
                </div>
            @endif

            {{-- How full each section came out. --}}
            <div class="flex flex-wrap gap-1.5">
                @foreach ($sections as $row)
                    <span @class([
                        't-num border px-2 py-1 text-sm',
                        'border-success/40 bg-success-fill text-success' => $row['free'] === 0,
                        'border-warning/40 bg-warning-fill text-warning' => $row['free'] > 0,
                    ]) title="{{ __(':placed of :capacity periods', ['placed' => $row['placed'], 'capacity' => $row['capacity']]) }}">
                        {{ $row['label'] }} {{ $row['placed'] }}/{{ $row['capacity'] }}
                    </span>
                @endforeach
            </div>

            {{-- Publish. --}}
            <div class="flex flex-col gap-4 border-t border-line-soft pt-5 sm:flex-row sm:items-end sm:justify-between">
                <div class="w-full sm:w-56" wire:key="from-{{ $effectiveFrom }}">
                    <x-form.date name="effectiveFrom" :label="__('Runs from')" :value="$effectiveFrom" range="session" required wire:model="effectiveFrom" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-button wire:click="publish" wire:loading.attr="disabled">{{ __('Publish this routine') }}</x-button>
                    <x-button variant="ghost-danger" wire:click="$set('confirmingDiscard', true)">{{ __('Throw it away') }}</x-button>
                </div>
            </div>
            @error('effectiveFrom')<p class="text-sm text-error">{{ $message }}</p>@enderror
        </section>
    @endif

    {{-- ------------------------------------------------------- versions --}}
    @if ($versions->count() > ($draft ? 1 : 0))
        {{-- Amber: whichever card sits above (running, ready, draft) is copper. --}}
        <x-card :title="__('Versions')" tone="raised" accent="amber" aria-label="{{ __('Versions') }}">
            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[34rem] border-collapse text-body">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Routine') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Runs from') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Periods') }}</th>
                            <th class="px-6 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($versions as $version)
                            <tr wire:key="v-{{ $version->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 text-ink">{{ $version->name }}</td>
                                <td class="px-4 py-3">
                                    <span @class([
                                        't-overline px-2 py-1',
                                        'bg-success-fill text-success' => $version->isPublished(),
                                        'bg-amber-fill text-copper-text' => $version->isDraft(),
                                        'bg-surface-sunk text-ink-muted' => ! $version->isPublished() && ! $version->isDraft(),
                                    ])>{{ $version->statusLabel() }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-ink-soft">{{ $version->effective_from?->format('d/m/Y') ?? '—' }}</td>
                                <td class="t-num px-4 py-3 text-right text-ink-soft">{{ number_format($version->placedCount()) }}</td>
                                <td class="px-6 py-3 text-right">
                                    <a href="{{ route('timetable.routine', ['v' => $version->id]) }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Open') }}</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>
    @endif

    @if ($confirmingDiscard)
        <x-confirm
            :title="__('Throw away this draft?')"
            :body="__('It goes for good. The routine running now is not touched.')"
            :confirm="__('Throw it away')"
            action="discard"
            cancel="$set('confirmingDiscard', false)"
        />
    @endif
</div>
