@props([
    'steps',
    'current',
    'action' => 'goToStep',
    // Step numbers whose rules have passed (TracksFormSteps). Without it a
    // step counts as done just for being behind the current one.
    'passed' => null,
])

@php
    /*
     | Step navigation for a long form, in two presentations of one list.
     |
     | Below lg the labels do not fit, and a row that scrolls sideways hides
     | half the steps behind an edge nobody knows to drag - so the small screen
     | gets numbered segments that always fit, with the current step named
     | underneath. From lg the full list stands beside the form.
     |
     | Both sit in one white card with the brand top rule, like the form card
     | beside it (owner, 2026-09-14: every section a card). A header says how far
     | the form has got; on desktop a rail joins the steps and fills behind you.
     |
     | A step that failed validation says so in both, because the whole point of
     | this control is knowing where the problem is without hunting.
     */
    $total = count($steps);

    $passedSteps = $passed === null ? null : array_map('intval', $passed);

    $state = collect($steps)->map(function (array $item, int $index) use ($current, $errors, $passedSteps) {
        $number = $index + 1;
        // Done means its rules passed - not merely that it is behind you.
        $isPassed = $passedSteps === null ? $number < $current : in_array($number, $passedSteps, true);

        return [
            'number' => $number,
            'label' => $item['label'],
            'caption' => $item['caption'] ?? '',
            'isCurrent' => $number === $current,
            'isPassed' => $isPassed,
            // The tick; the step you are on keeps its own copper look.
            'isDone' => $isPassed && $number !== $current,
            'hasError' => collect($item['fields'] ?? [])->contains(fn ($f) => $errors->has("form.{$f}")),
        ];
    });

    $now = $state->firstWhere('isCurrent') ?? $state->first();
    $done = $state->where('isPassed', true)->count();
    $percent = (int) round($done / max(1, $total) * 100);
@endphp

{{-- A form panel: the hover shadow without the rise (u-hover-shadow). --}}
<nav {{ $attributes->merge(['class' => 'u-hover-shadow border border-line-soft border-t-[3px] border-t-copper bg-surface-raised lg:sticky lg:top-24 lg:self-start']) }} aria-label="{{ __('Form steps') }}">

    {{-- ---------------------------------------------- where it stands --}}
    <div class="flex flex-col gap-3 border-b border-line-soft px-4 py-4 lg:px-5">
        <div class="flex items-baseline justify-between gap-3">
            {{-- The phone names the step here, because its numbered row cannot.
                 The desktop list already names every step, so a "Step 3 of 7"
                 there would say it twice (tests/Browser/FormStepsTest). --}}
            <p class="t-overline text-ink lg:hidden">{{ __('Step :number of :total', ['number' => $now['number'], 'total' => $total]) }}</p>
            <p class="t-overline hidden text-ink lg:block">{{ __('Progress') }}</p>
            <p class="t-num text-sm text-ink-muted">{{ __(':done/:total done', ['done' => $done, 'total' => $total]) }}</p>
        </div>
        <div class="h-1.5 w-full bg-surface-sunk" role="img" aria-label="{{ __(':percent% of the form done', ['percent' => $percent]) }}">
            <div class="u-grow-x h-full bg-copper" style="width: {{ $percent }}%"></div>
        </div>
    </div>

    {{-- ------------------------------------------------- phone and tablet --}}
    <div class="px-4 py-4 lg:hidden">
        <ol class="flex gap-1.5">
            @foreach ($state as $item)
                <li class="flex-1">
                    <button
                        type="button"
                        wire:click="{{ $action }}({{ $item['number'] }})"
                        aria-label="{{ __('Step :number, :label', ['number' => $item['number'], 'label' => $item['label']]) }}"
                        title="{{ $item['label'] }}"
                        @if ($item['isCurrent']) aria-current="step" @endif
                        @class([
                            'flex h-11 w-full items-center justify-center border-b-[3px] transition-colors',
                            'border-b-error bg-error-fill text-error' => $item['hasError'],
                            'border-b-copper bg-copper text-ink-invert' => $item['isCurrent'] && ! $item['hasError'],
                            'border-b-copper bg-surface-tint text-copper-text' => $item['isDone'] && ! $item['isCurrent'] && ! $item['hasError'],
                            'border-b-line bg-surface-sunk text-ink-muted' => ! $item['isCurrent'] && ! $item['isDone'] && ! $item['hasError'],
                        ])
                    >
                        @if ($item['hasError'])
                            <span class="t-label">!</span>
                        @elseif ($item['isDone'])
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="square" class="h-4 w-4" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7"/></svg>
                        @else
                            <span class="t-num text-sm font-medium">{{ $item['number'] }}</span>
                        @endif
                    </button>
                </li>
            @endforeach
        </ol>

        {{-- The number row cannot carry names at this width, so the step you are
             actually on is named in full right under it. --}}
        <div class="mt-4">
            <p class="text-lead leading-6 font-medium text-ink">{{ $now['label'] }}</p>
            @if ($now['caption'])
                <p class="mt-0.5 text-sm leading-5 text-ink-muted">{{ $now['caption'] }}</p>
            @endif
        </div>
    </div>

    {{-- ------------------------------------------------------- desktop --}}
    <ol class="hidden py-2 lg:flex lg:flex-col">
        @foreach ($state as $item)
            @php $upcoming = ! $item['isCurrent'] && ! $item['isDone'] && ! $item['hasError']; @endphp
            <li class="relative">
                {{-- The rail down to the next step: centred under the badge, and
                     copper once this step is behind you. --}}
                @unless ($loop->last)
                    <span aria-hidden="true" @class([
                        'absolute top-[46px] bottom-[-10px] left-[37px] w-px',
                        'bg-copper' => $item['isPassed'],
                        'bg-line' => ! $item['isPassed'],
                    ])></span>
                @endunless

                <button
                    type="button"
                    wire:click="{{ $action }}({{ $item['number'] }})"
                    @if ($item['isCurrent']) aria-current="step" @endif
                    @class([
                        'group flex w-full items-start gap-3.5 border-l-[3px] px-5 py-3.5 text-left transition-colors',
                        'border-l-copper bg-surface-tint' => $item['isCurrent'],
                        'border-l-error' => ! $item['isCurrent'] && $item['hasError'],
                        'border-l-transparent hover:bg-surface-alt' => ! $item['isCurrent'] && ! $item['hasError'],
                    ])
                >
                    <span @class([
                        'relative grid h-7 w-7 shrink-0 place-items-center border transition-colors',
                        'border-error bg-error text-ink-invert' => $item['hasError'],
                        'border-copper bg-copper text-ink-invert' => $item['isCurrent'] && ! $item['hasError'],
                        'border-copper bg-surface-raised text-copper-text' => $item['isDone'] && ! $item['isCurrent'] && ! $item['hasError'],
                        'border-line-strong bg-surface-raised text-ink-muted group-hover:border-copper group-hover:text-copper-text' => $upcoming,
                    ])>
                        @if ($item['hasError'])
                            <span class="t-label">!</span>
                        @elseif ($item['isDone'])
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="square" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7"/></svg>
                        @else
                            <span class="t-num text-sm font-medium">{{ $item['number'] }}</span>
                        @endif
                    </span>

                    <span class="min-w-0 pt-0.5">
                        <span @class([
                            'block text-body leading-5',
                            'font-medium text-ink' => $item['isCurrent'],
                            'font-medium text-error' => ! $item['isCurrent'] && $item['hasError'],
                            'text-ink' => $item['isDone'] && ! $item['isCurrent'] && ! $item['hasError'],
                            'text-ink-soft group-hover:text-ink' => $upcoming,
                        ])>{{ $item['label'] }}</span>
                        @if ($item['caption'])
                            <span class="mt-0.5 block text-sm leading-5 text-ink-muted">{{ $item['caption'] }}</span>
                        @endif
                        @if ($item['hasError'])
                            <span class="t-overline mt-1 block text-error">{{ __('Needs attention') }}</span>
                        @endif
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
</nav>
