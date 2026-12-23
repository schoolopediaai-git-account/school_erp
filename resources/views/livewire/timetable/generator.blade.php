@php
    $stats = $draft?->stats ?? [];
    $unplaced = $draft?->unplaced() ?? [];
    $leftOver = collect($unplaced)->sum('periods');
    $placed = (int) ($stats['placed'] ?? 0);
    // Making, starting and deleting all need Edit on Timetable setup; the
    // routine page is read with Timetable view, so the links go with it.
    $canEdit = Gate::allows('timetable.setup:edit');
    $canRead = Gate::allows('timetable.view');

    // Three steps across the top: make it, check it, start using it. Before
    // a draft (and while one is being made) the user is on step 1; once a
    // draft exists, steps 2 and 3 are both open on this page.
    $hasDraft = $draft !== null && ! $running;
    $steps = [
        [
            'title' => __('Make it'),
            'text' => __('The system fills in every period.'),
            'done' => $hasDraft,
            'now' => ! $hasDraft,
        ],
        [
            'title' => __('Check it'),
            'text' => __('Open the new timetable and look it over.'),
            'done' => false,
            'now' => $hasDraft,
        ],
        [
            'title' => __('Start using it'),
            'text' => __('Pick a start date. Teachers and students see it from that day.'),
            'done' => false,
            'now' => $hasDraft,
        ],
    ];
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Make the timetable')"
        :subtitle="__('The system puts every period in place for you. No teacher or room is used twice at the same time.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('timetable.setup')" wire:navigate data-guide="tt-setup">{{ __('Timetable setup') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide :id="$guideId" :steps="$guide" /></div>

    {{-- What is in use now, and what is waiting to start. A link only when
         there is a timetable behind it and the user can read it. --}}
    <p class="flex flex-wrap items-baseline gap-x-4 gap-y-1 text-body text-ink-soft" data-guide="tt-status">
        @if ($current)
            @php $inUse = __('In use now: the timetable from :date', ['date' => $current->effective_from->format('d/m/Y')]); @endphp
            @if ($canRead)
                <a href="{{ route('timetable.routine', ['v' => $current->id]) }}" wire:navigate class="text-ink underline underline-offset-4 hover:text-copper-text">{{ $inUse }}</a>
            @else
                <span class="text-ink">{{ $inUse }}</span>
            @endif
        @else
            <span>{{ __('No timetable in use yet') }}</span>
        @endif

        @if ($upcoming)
            @php $next = __('Next timetable starts on :date', ['date' => $upcoming->effective_from->format('d/m/Y')]); @endphp
            @if ($canRead)
                <a href="{{ route('timetable.routine', ['v' => $upcoming->id]) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ $next }}</a>
            @else
                <span class="text-copper-text">{{ $next }}</span>
            @endif
        @endif
    </p>

    {{-- ------------------------------------------------------ the steps --}}
    <ol class="grid grid-cols-1 gap-3 sm:grid-cols-3" aria-label="{{ __('Steps') }}" data-guide="tt-steps">
        @foreach ($steps as $i => $step)
            <li @class([
                'flex gap-4 border border-t-[3px] bg-surface-raised p-4',
                'border-line border-t-success' => $step['done'],
                'border-line border-t-copper shadow-sm' => $step['now'],
                'border-line-soft border-t-line-strong' => ! $step['done'] && ! $step['now'],
            ]) @if ($step['now']) aria-current="step" @endif>
                <span @class([
                    't-num flex h-9 w-9 shrink-0 items-center justify-center text-body font-medium',
                    'bg-success text-ink-invert' => $step['done'],
                    'bg-copper text-ink-invert' => $step['now'],
                    'bg-surface-sunk text-ink-muted' => ! $step['done'] && ! $step['now'],
                ])>{!! $step['done'] ? '&check;' : $i + 1 !!}</span>
                <span class="flex min-w-0 flex-col gap-1">
                    <span class="font-medium text-ink">{{ $step['title'] }}</span>
                    <span class="text-sm leading-5 text-ink-soft">{{ $step['text'] }}</span>
                    <span @class(['t-overline pt-1 text-sm', 'text-success' => $step['done'], 'text-copper-text' => $step['now'], 'text-ink-muted' => ! $step['done'] && ! $step['now']])>
                        {{ $step['done'] ? __('Done') : ($step['now'] ? __('Now') : __('Waiting')) }}
                    </span>
                </span>
            </li>
        @endforeach
    </ol>

    @if ($running)
        {{-- ------------------------------------------------------ running --}}
        <x-card :title="__('Making the timetable…')" tone="raised" accent="copper" wire:poll.600ms="tick" aria-live="polite" data-guide="tt-running">
            <x-slot:action>
                <p class="t-num text-sm text-ink-soft">{{ round($progress * 100) }}%</p>
            </x-slot:action>

            <div class="flex flex-col gap-4">
                <div class="h-2 w-full bg-surface-sunk" role="presentation">
                    <div class="h-full bg-copper transition-[width] duration-500" style="width: {{ max(2, round($progress * 100)) }}%"></div>
                </div>

                <p class="text-sm text-ink-muted">{{ $doing ? __('Now setting: :what', ['what' => $doing]) : __('Getting ready. Labs and the busiest teachers go first.') }}</p>
                <p class="text-sm text-ink-muted">{{ __('Keep this page open until it reaches 100%.') }}</p>
            </div>
        </x-card>
    @elseif (! $draft)
        {{-- ------------------------------------------------- before a run --}}
        <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-col gap-6" data-guide="tt-readiness">
            @if ($readiness['blockers'])
                <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-5 py-4">
                    <p class="t-overline text-error">{{ __('Fix these first') }}</p>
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
                <p class="border-l-[3px] border-l-success bg-success-fill px-5 py-4 text-body leading-6 text-success">
                    {{ trans_choice('{1}Ready: 1 section, :periods periods a week.|[0,*]Ready: :count sections, :periods periods a week.', $readiness['sections'], ['count' => $readiness['sections'], 'periods' => number_format($readiness['periods'])]) }}
                </p>
            @endif

            @if ($readiness['warnings'])
                <div class="flex flex-col gap-2 border-l-[3px] border-l-warning bg-warning-fill px-5 py-4">
                    <p class="t-overline text-warning">{{ __('Good to know') }}</p>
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

            @if ($canEdit)
                <div data-guide="tt-generate">
                    <x-button wire:click="start" wire:loading.attr="disabled" :disabled="! $readiness['ready']">
                        <span wire:loading.remove wire:target="start">{{ __('Make the timetable') }}</span>
                        <span wire:loading wire:target="start">{{ __('Starting…') }}</span>
                    </x-button>
                    <p class="mt-2 text-sm text-ink-muted">{{ __('You can check it before anyone sees it.') }}</p>
                </div>
            @endif
        </div>
        </x-card>
    @else
        {{-- ------------------------------------------------- the draft --}}
        <section class="u-hover-shadow flex flex-col gap-5 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" data-guide="tt-draft">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 class="t-title text-xl">{{ __('New timetable — not in use yet') }}</h2>
                    <p class="mt-1 text-sm text-ink-soft">
                        <span class="t-num">{{ trans_choice('{1}1 period set|[0,*]:count periods set', $placed, ['count' => number_format($placed)]) }}</span>
                        @if ($leftOver)
                            ·
                            {{-- Opens the list of what did not fit; the plain link
                                 keeps "?left=1" working as a bookmark too. --}}
                            <a href="{{ route('timetable.generate', ['left' => 1]) }}" wire:click.prevent="$set('showUnplaced', true)" class="t-num text-warning underline underline-offset-4">{{ trans_choice('{1}1 could not fit|[2,*]:count could not fit', $leftOver, ['count' => $leftOver]) }}</a>
                        @endif
                    </p>
                </div>

                <div class="flex flex-wrap gap-2">
                    @if ($canRead)
                        <x-button variant="ghost" :href="route('timetable.routine', ['v' => $draft->id])" wire:navigate data-guide="tt-see-routine">{{ __('Open and check') }}</x-button>
                    @endif
                    @if ($canEdit)
                        <x-button variant="ghost" wire:click="start" wire:loading.attr="disabled" data-guide="tt-generate-again">{{ __('Make again') }}</x-button>
                    @endif
                </div>
            </div>

            @if ($clashes && array_sum($clashes) === 0)
                <p class="border-l-[3px] border-l-success bg-success-fill px-4 py-2.5 text-sm text-success" data-guide="tt-clashes">
                    {{ __('Checked: no teacher, room or class is booked twice.') }}
                </p>
            @elseif ($clashes)
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-2.5 text-sm text-error" data-guide="tt-clashes">
                    {{ __('Some periods clash. Press Make again.') }}
                </p>
            @endif

            @if ($unplaced)
                <div class="flex flex-col gap-3 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" data-guide="tt-unplaced">
                    <button type="button" wire:click="$toggle('showUnplaced')" class="flex items-center justify-between gap-3 text-left" aria-expanded="{{ $showUnplaced ? 'true' : 'false' }}">
                        <span class="t-overline text-warning">{{ trans_choice('{1}1 period could not fit|[2,*]:count periods could not fit', $leftOver, ['count' => $leftOver]) }}</span>
                        <span class="t-label text-sm text-copper-text">{{ $showUnplaced ? __('Hide') : __('Show') }}</span>
                    </button>

                    @if ($showUnplaced)
                        <ul class="flex flex-col border-t border-warning/30">
                            @foreach ($unplaced as $row)
                                <li class="flex flex-wrap items-baseline gap-x-2 border-b border-warning/20 py-2 text-sm last:border-0">
                                    <span class="t-num font-medium text-ink">{{ $row['section'] }}</span>
                                    <span class="text-ink">{{ $row['subject'] }}<span class="block font-mono text-sm text-ink-muted">{{ $row['subject_tag'] ?? '' }}</span></span>
                                    <span class="t-num text-ink-muted">{{ trans_choice('{1}1 period|[2,*]:count periods', $row['periods'], ['count' => $row['periods']]) }}</span>
                                    <span class="w-full text-ink-soft sm:w-auto">— {{ $row['reason'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <p class="text-sm text-ink-soft">{{ __('These classes get a free period instead. To fix: give the subject another teacher, raise the teacher\'s limit, or add a room. Then press Make again.') }}</p>
                    @endif
                </div>
            @endif

            {{-- How full each section came out. --}}
            <div class="flex flex-col gap-2" data-guide="tt-sections">
                <p class="t-overline text-ink-muted">{{ __('Periods set out of the week') }}</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($sections as $row)
                        <span @class([
                            't-num border px-2 py-1 text-sm',
                            'border-success/40 bg-success-fill text-success' => $row['free'] === 0,
                            'border-warning/40 bg-warning-fill text-warning' => $row['free'] > 0,
                        ]) title="{{ __(':placed of :capacity periods set', ['placed' => $row['placed'], 'capacity' => $row['capacity']]) }}">
                            {{ $row['label'] }} {{ $row['placed'] }}/{{ $row['capacity'] }}
                        </span>
                    @endforeach
                </div>
            </div>

            {{-- Step 3: start using it. --}}
            @if ($canEdit)
                <div class="flex flex-col gap-4 border-t border-line-soft pt-5 sm:flex-row sm:items-end sm:justify-between">
                    <div class="w-full sm:w-56" wire:key="from-{{ $effectiveFrom }}" data-guide="tt-runs-from">
                        <x-form.date name="effectiveFrom" :label="__('Start date')" :value="$effectiveFrom" range="session" required wire:model="effectiveFrom" />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <x-button wire:click="publish" wire:loading.attr="disabled" data-guide="tt-publish">{{ __('Start using it') }}</x-button>
                        <x-button variant="ghost-danger" wire:click="$set('confirmingDiscard', true)" data-guide="tt-discard">{{ __('Delete') }}</x-button>
                    </div>
                </div>
                @error('effectiveFrom')<p class="text-sm text-error">{{ $message }}</p>@enderror
            @endif
        </section>
    @endif

    {{-- ------------------------------------------------------- versions --}}
    @if ($versions->count() > ($draft ? 1 : 0))
        {{-- Amber: whichever card sits above (running, ready, draft) is copper. --}}
        <x-card :title="__('All timetables')" tone="raised" accent="amber" aria-label="{{ __('All timetables') }}" data-guide="tt-versions">
            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[34rem] border-collapse text-body">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Start date') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Periods') }}</th>
                            <th class="px-6 py-3"><span class="sr-only">{{ __('Open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($versions as $version)
                            @php
                                // Plain words for where each one stands.
                                [$label, $tone] = match (true) {
                                    $version->isDraft() => [__('New, not in use'), 'new'],
                                    $current !== null && $version->id === $current->id => [__('In use'), 'live'],
                                    $version->isPublished() && $version->effective_from?->isFuture() => [__('Waiting to start'), 'new'],
                                    default => [__('Old'), 'old'],
                                };
                            @endphp
                            <tr wire:key="v-{{ $version->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 text-ink">{{ $version->name }}</td>
                                <td class="px-4 py-3">
                                    <span @class([
                                        't-overline px-2 py-1',
                                        'bg-success-fill text-success' => $tone === 'live',
                                        'bg-amber-fill text-copper-text' => $tone === 'new',
                                        'bg-surface-sunk text-ink-muted' => $tone === 'old',
                                    ])>{{ $label }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-ink-soft">{{ $version->effective_from?->format('d/m/Y') ?? '—' }}</td>
                                <td class="t-num px-4 py-3 text-right text-ink-soft">{{ number_format($version->placedCount()) }}</td>
                                <td class="px-6 py-3 text-right">
                                    @if ($canRead)
                                        <a href="{{ route('timetable.routine', ['v' => $version->id]) }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Open') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>
    @endif

    @if ($confirmingDiscard && $canEdit)
        <x-confirm
            :title="__('Delete this new timetable?')"
            :body="__('The timetable in use now is not changed.')"
            :confirm="__('Delete')"
            action="discard"
            cancel="$set('confirmingDiscard', false)"
        >
            <div class="mt-4">
                <x-button @click="$dispatch('guide-start', { id: 'timetable-generate-discard' })" variant="ghost" size="sm" dusk="show-me-how-discard">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide id="timetable-generate-discard" :steps="$discardGuide" :only="true" />
        </x-confirm>
    @endif
</div>
