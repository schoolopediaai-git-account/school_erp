{{-- A parent's "done" for one homework: one line per child of theirs in the
     section it was set to. Not done is a button; done is a word (colour never
     alone), and in the side panel also when and by whom, with Undo.

     $item   the homework, its completions already loaded (HomeworkService::query)
     $kids   the children from HomeworkService::children() sitting in its section
     $full   true in the side panel --}}
@php $full ??= false; @endphp

<div @class(['flex flex-col', 'gap-2' => ! $full, 'gap-0' => $full])>
    @foreach ($kids as $kid)
        @php $mark = $item->completions->firstWhere('student_id', $kid['id']); @endphp

        <div wire:key="done-{{ $item->id }}-{{ $kid['id'] }}" @class([
            'flex flex-wrap items-center gap-x-3 gap-y-1',
            'border-b border-line-soft py-3 last:border-b-0' => $full,
        ])>
            @if ($full || count($kids) > 1)
                <span class="min-w-0 text-ink {{ $full ? 'w-full sm:w-auto sm:flex-1' : 'text-sm' }}">{{ $full ? $kid['name'] : \Illuminate\Support\Str::before($kid['name'], ' ') }}</span>
            @endif

            @if ($mark)
                <span class="t-overline inline-flex items-center gap-1 bg-success-fill px-1.5 py-0.5 text-success">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" class="h-3 w-3" aria-hidden="true"><path d="m3 8.5 3.25 3.25L13 5" /></svg>
                    {{ __('Done') }}
                </span>

                @if ($full)
                    <span class="t-num text-sm text-ink-muted">
                        {{ $mark->markedAtLabel() }}@if ($mark->markedBy) · {{ __('by :name', ['name' => $mark->markedBy->name]) }}@endif
                    </span>
                    <button
                        type="button"
                        wire:click="undoDone({{ $item->id }}, {{ $kid['id'] }})"
                        wire:loading.attr="disabled"
                        wire:target="undoDone({{ $item->id }}, {{ $kid['id'] }})"
                        class="t-label text-sm text-ink-muted underline-offset-4 transition-colors hover:text-copper-text hover:underline disabled:opacity-50"
                        aria-label="{{ __('Undo done for :name', ['name' => $kid['name']]) }}"
                    >{{ __('Undo') }}</button>
                @endif
            @else
                <x-button
                    variant="ghost"
                    size="sm"
                    wire:click="markDone({{ $item->id }}, {{ $kid['id'] }})"
                    wire:loading.attr="disabled"
                    wire:target="markDone({{ $item->id }}, {{ $kid['id'] }})"
                    aria-label="{{ __('Mark as done for :name', ['name' => $kid['name']]) }}"
                >
                    <span wire:loading.remove wire:target="markDone({{ $item->id }}, {{ $kid['id'] }})">{{ __('Mark as done') }}</span>
                    <span wire:loading wire:target="markDone({{ $item->id }}, {{ $kid['id'] }})">{{ __('Saving…') }}</span>
                </x-button>
            @endif
        </div>
    @endforeach
</div>
