@props([
    'steps',
    'current',
    'action' => 'goToStep',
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
     | A step that failed validation says so in both, because the whole point of
     | this control is knowing where the problem is without hunting.
     */
    $total = count($steps);

    $state = collect($steps)->map(function (array $item, int $index) use ($current, $errors) {
        $number = $index + 1;

        return [
            'number' => $number,
            'label' => $item['label'],
            'caption' => $item['caption'] ?? '',
            'isCurrent' => $number === $current,
            'isDone' => $number < $current,
            'hasError' => collect($item['fields'] ?? [])->contains(fn ($f) => $errors->has("form.{$f}")),
        ];
    });

    $now = $state->firstWhere('isCurrent') ?? $state->first();
    $done = $state->where('isDone', true)->count();
@endphp

<nav {{ $attributes->merge(['class' => 'lg:sticky lg:top-24 lg:self-start']) }} aria-label="{{ __('Form steps') }}">

    {{-- ------------------------------------------------- phone and tablet --}}
    <div class="lg:hidden">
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
                            'border-b-copper bg-surface-sunk text-ink' => $item['isCurrent'] && ! $item['hasError'],
                            'border-b-ink bg-surface-sunk text-ink-soft' => $item['isDone'] && ! $item['isCurrent'] && ! $item['hasError'],
                            'border-b-line text-ink-muted' => ! $item['isCurrent'] && ! $item['isDone'] && ! $item['hasError'],
                        ])
                    >
                        <span class="t-label">{{ $item['hasError'] ? '!' : ($item['isDone'] ? '✓' : $item['number']) }}</span>
                    </button>
                </li>
            @endforeach
        </ol>

        {{-- The number row cannot carry names at this width, so the step you are
             actually on is named in full right under it. --}}
        <div class="mt-4">
            <p class="t-overline text-ink-muted">
                {{ __('Step :number of :total', ['number' => $now['number'], 'total' => $total]) }}
                @if ($done > 0)
                    &middot; {{ trans_choice('{1}1 done|[2,*]:count done', $done, ['count' => $done]) }}
                @endif
            </p>
            <p class="mt-1 text-[17px] leading-6 font-medium text-ink">{{ $now['label'] }}</p>
            @if ($now['caption'])
                <p class="mt-0.5 text-sm leading-5 text-ink-muted">{{ $now['caption'] }}</p>
            @endif
        </div>
    </div>

    {{-- ------------------------------------------------------- desktop --}}
    <ol class="hidden lg:flex lg:flex-col">
        @foreach ($state as $item)
            <li>
                <button
                    type="button"
                    wire:click="{{ $action }}({{ $item['number'] }})"
                    @if ($item['isCurrent']) aria-current="step" @endif
                    @class([
                        'flex w-full items-center gap-3 border-l-[3px] px-3 py-3 text-left transition-colors',
                        'border-l-copper bg-surface-sunk' => $item['isCurrent'],
                        'border-l-error' => ! $item['isCurrent'] && $item['hasError'],
                        'border-l-transparent hover:bg-surface-sunk' => ! $item['isCurrent'] && ! $item['hasError'],
                    ])
                >
                    <span @class([
                        't-overline grid h-6 w-6 shrink-0 place-items-center',
                        'bg-error text-ink-invert' => $item['hasError'],
                        'bg-copper text-ink-invert' => $item['isCurrent'] && ! $item['hasError'],
                        'bg-ink text-ink-invert' => $item['isDone'] && ! $item['isCurrent'] && ! $item['hasError'],
                        'bg-surface-sunk text-ink-muted' => ! $item['isCurrent'] && ! $item['isDone'] && ! $item['hasError'],
                    ])>{{ $item['hasError'] ? '!' : ($item['isDone'] ? '✓' : $item['number']) }}</span>

                    <span class="min-w-0">
                        <span @class([
                            'block text-[15px] leading-5',
                            'font-medium text-ink' => $item['isCurrent'],
                            'text-error' => ! $item['isCurrent'] && $item['hasError'],
                            'text-ink-soft' => ! $item['isCurrent'] && ! $item['hasError'],
                        ])>{{ $item['label'] }}</span>
                        <span class="block text-xs leading-4 text-ink-muted">{{ $item['caption'] }}</span>
                    </span>
                </button>
            </li>
        @endforeach
    </ol>
</nav>
