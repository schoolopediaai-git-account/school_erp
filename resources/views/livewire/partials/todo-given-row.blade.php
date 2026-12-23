{{-- A task this person handed to somebody: who has it, where it stands, and
     what they said about it. Read-only apart from taking it back - the status
     belongs to the person doing the work. --}}
@php
    $tone = match (true) {
        $todo->isDone() => 'bg-success-fill text-success',
        $todo->isInProgress() => 'bg-amber-fill text-copper-text',
        default => 'bg-surface-sunk text-ink-muted',
    };
@endphp

<li wire:key="given-{{ $todo->id }}" class="group flex items-start gap-4 border-t border-line-soft px-6 py-4 transition-colors duration-200 first:border-t-0 hover:bg-surface-alt">
    <span class="mt-0.5 grid h-9 w-9 shrink-0 place-items-center bg-surface-dark text-sm font-medium text-on-dark" aria-hidden="true">
        {{ collect(explode(' ', $tasks->holderOf($todo)))->filter()->take(2)->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))->implode('') }}
    </span>

    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <p @class([
            'text-body leading-6',
            'text-ink-muted line-through decoration-line-strong' => $todo->isDone(),
            'text-ink' => ! $todo->isDone(),
        ])>{{ $todo->title }}</p>

        <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
            <span class="font-medium text-ink-soft">{{ $tasks->holderOf($todo) }}</span>
            <span class="t-overline px-2 py-0.5 {{ $tone }}">{{ \App\Models\Todo::statusLabel($todo->status) }}</span>

            @unless ($todo->user_id)
                <span class="t-overline bg-surface-sunk px-2 py-0.5 text-ink-muted" title="{{ __('It waits on their list until they are given a login.') }}">{{ __('No login yet') }}</span>
            @endunless

            @if ($todo->isDone())
                <span>{{ __('Done :when', ['when' => $todo->completed_at->isToday() ? $todo->completed_at->format('H:i') : $todo->completed_at->translatedFormat('j M, H:i')]) }}</span>
            @elseif ($todo->due_on)
                <span class="t-num text-sm">
                    {{ $todo->due_on->isToday() ? __('Today') : ($todo->due_on->isTomorrow() ? __('Tomorrow') : $todo->due_on->translatedFormat('D, j M')) }}@if ($todo->time()) · {{ $todo->time() }}@endif
                </span>
            @else
                <span>{{ __('No date') }}</span>
            @endif

            @if ($todo->isOverdue())
                <span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Late') }}</span>
            @endif
        </p>

        @if ($todo->note)
            <p class="truncate text-sm text-ink-muted">{{ $todo->note }}</p>
        @endif

        @if ($todo->status_note)
            <p class="border-l-2 border-copper pl-3 text-sm leading-5 text-ink-soft">
                “{{ $todo->status_note }}”
                @if ($todo->status_changed_at)
                    <span class="t-num text-ink-muted">· {{ $todo->status_changed_at->diffForHumans() }}</span>
                @endif
            </p>
        @endif
    </div>

    @can('todo.use:delete')
    <button
        type="button"
        wire:click="$set('confirmingWithdraw', {{ $todo->id }})"
        class="t-label shrink-0 px-2 py-1 text-sm text-ink-muted transition-colors duration-200 hover:text-error lg:opacity-0 lg:group-hover:opacity-100 lg:focus-visible:opacity-100"
        aria-label="{{ __('Take back “:title” from :name', ['title' => $todo->title, 'name' => $tasks->holderOf($todo)]) }}"
    >{{ $todo->isDone() ? __('Remove') : __('Take back') }}</button>
    @endcan
</li>
