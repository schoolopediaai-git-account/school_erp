{{-- One to-do item. The tick is a real button with a checkbox role, so it
     works from the keyboard and says what it will do. A task somebody gave
     this person says who, carries its status, and offers "Update" instead of
     "Remove" - it was not theirs to drop. --}}
@php $canEditTodo = Gate::allows('todo.use:edit'); @endphp
<li wire:key="todo-{{ $todo->id }}" class="group flex items-start gap-4 border-t border-line-soft px-6 py-4 transition-colors duration-200 first:border-t-0 hover:bg-surface-alt">
    {{-- Without Edit the tick is only a picture of the state, not a button. --}}
    <{{ $canEditTodo ? 'button' : 'span' }}
        @if ($canEditTodo)
            type="button"
            role="checkbox"
            aria-checked="{{ $todo->isDone() ? 'true' : 'false' }}"
            aria-label="{{ $todo->isDone() ? __('Mark “:title” not done', ['title' => $todo->title]) : __('Mark “:title” done', ['title' => $todo->title]) }}"
            wire:click="toggle({{ $todo->id }})"
            wire:loading.attr="disabled"
            wire:target="toggle({{ $todo->id }})"
        @else
            role="img"
            aria-label="{{ $todo->isDone() ? __('Done') : ($todo->isInProgress() ? __('In progress') : __('Not done')) }}"
        @endif
        @class([
            'mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center border-2 transition-colors duration-200',
            'border-copper bg-copper text-ink-invert hover:border-copper-deep hover:bg-copper-deep' => $todo->isDone(),
            'border-amber bg-amber-fill text-transparent hover:border-copper hover:text-copper/40' => $todo->isInProgress(),
            'border-line-strong bg-surface-raised text-transparent hover:border-copper hover:text-copper/40' => ! $todo->isDone() && ! $todo->isInProgress(),
        ])
    >
        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" class="h-3.5 w-3.5" aria-hidden="true">
            <path d="m3 8.5 3.25 3.25L13 5" />
        </svg>
    </{{ $canEditTodo ? 'button' : 'span' }}>

    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <p @class([
            'text-body leading-6',
            'text-ink-muted line-through decoration-line-strong' => $todo->isDone(),
            'text-ink' => ! $todo->isDone(),
        ])>{{ $todo->title }}</p>

        <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
            @if ($todo->isAssigned())
                <span class="t-overline bg-surface-sunk px-2 py-0.5 text-ink-soft">{{ __('From :name', ['name' => app(\App\Services\TaskService::class)->nameOf($todo->assigner)]) }}</span>
            @endif

            @if ($todo->isDone())
                <span>{{ __('Done :when', ['when' => $todo->completed_at->isToday() ? $todo->completed_at->format('H:i') : $todo->completed_at->translatedFormat('j M, H:i')]) }}</span>
            @elseif ($todo->due_on)
                <span class="t-num text-sm">
                    {{ $todo->due_on->isToday() ? __('Today') : ($todo->due_on->isTomorrow() ? __('Tomorrow') : $todo->due_on->translatedFormat('D, j M')) }}@if ($todo->time()) · {{ $todo->time() }}@endif
                </span>
            @endif

            @if ($todo->note)
                <span class="min-w-0 truncate">{{ $todo->note }}</span>
            @endif

            @if ($todo->isInProgress())
                <span class="t-overline bg-amber-fill px-2 py-0.5 text-copper-text">{{ __('In progress') }}</span>
            @endif

            @if ($todo->isOverdue())
                <span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Late') }}</span>
            @endif
        </p>

        @if ($todo->isAssigned() && $todo->status_note)
            <p class="border-l-2 border-line-strong pl-3 text-sm leading-5 text-ink-soft">{{ __('Your note: :note', ['note' => $todo->status_note]) }}</p>
        @endif
    </div>

    @if ($todo->isAssigned() && $canEditTodo)
        <button
            type="button"
            wire:click="editStatus({{ $todo->id }})"
            class="t-label shrink-0 border border-line px-2 py-1 text-sm text-ink transition-colors duration-200 hover:border-copper hover:text-copper"
            aria-label="{{ __('Update the status of “:title”', ['title' => $todo->title]) }}"
        >{{ __('Update') }}</button>
    @elseif (! $todo->isAssigned() && Gate::allows('todo.use:delete'))
        <button
            type="button"
            wire:click="$set('confirmingDelete', {{ $todo->id }})"
            class="t-label shrink-0 px-2 py-1 text-sm text-ink-muted transition-colors duration-200 hover:text-error lg:opacity-0 lg:group-hover:opacity-100 lg:focus-visible:opacity-100"
            aria-label="{{ __('Remove “:title”', ['title' => $todo->title]) }}"
        >{{ __('Remove') }}</button>
    @endif
</li>
