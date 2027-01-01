@php
    /**
     * One student's subjects of one kind: chips, and - for somebody who may
     * change them - a dropdown of tick boxes, each saved as it is ticked.
     *
     * @var \App\Models\Student $student
     * @var \Illuminate\Support\Collection<int, \App\Models\Subject> $subjects  what the dropdown lists
     * @var list<int> $taken  subject ids they take
     * @var bool $editable
     * @var bool $normal  normal subjects (all taken unless unticked), else optional ones
     * @var int $redraw  changes when a tick must be drawn again as it is stored
     */
    $byId = $subjects->keyBy('id');
    $kind = $normal ? 'normal' : 'subjects';
    $label = $normal ? __('Normal subjects') : __('Optional subjects');
    $chip = $normal ? 'border border-line bg-surface-raised px-1.5 py-0.5 text-sm text-ink' : 't-overline bg-copper px-1.5 py-0.5 text-ink-invert';
    $not = $normal ? $subjects->reject(fn ($s) => in_array($s->id, $taken, true)) : collect();
    $empty = $normal ? __('No normal subjects') : ($editable ? __('Choose subjects') : __('Not assigned'));
@endphp

@if ($editable && $subjects->isNotEmpty())
    {{-- The list is fixed to the window, so the table never cuts it off. --}}
    <div class="min-w-48" x-data="{
            open: false, at: '',
            show() {
                const box = this.$refs.trigger.getBoundingClientRect();
                const below = window.innerHeight - box.bottom > 280;
                this.at = `left:${box.left}px;width:${box.width}px;` + (below ? `top:${box.bottom + 4}px` : `bottom:${window.innerHeight - box.top + 4}px`);
                this.open = true;
            },
        }"
        @click.outside="open = false" @keydown.escape.stop="open = false; $refs.trigger.focus()" @scroll.window.passive="open = false" @resize.window="open = false">
        <button type="button" x-ref="trigger" @click="open ? open = false : show()" :aria-expanded="open" aria-haspopup="true"
            aria-label="{{ $normal ? __('Normal subjects of :name', ['name' => $student->fullName()]) : __('Optional subjects of :name', ['name' => $student->fullName()]) }}"
            class="u-input flex h-auto min-h-11 w-full items-center justify-between gap-2 py-1.5 text-left" dusk="{{ $kind }}-{{ $student->id }}">
            <span class="flex min-w-0 flex-wrap gap-1.5">
                @forelse ($taken as $id)
                    <span class="{{ $chip }}">{{ $byId->get($id)?->name }}@unless ($normal)<x-subject-tag :subject="$byId->get($id)" plain />@endunless</span>
                @empty
                    <span class="text-line-strong">{{ $empty }}</span>
                @endforelse
            </span>
            <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true"><path d="M1 1.5 6 6.5l5-5" /></svg>
        </button>
        <div x-show="open" x-cloak :style="at" class="fixed z-40 max-h-64 overflow-y-auto border border-line-strong bg-surface-raised py-1" role="group" aria-label="{{ $label }}">
            @foreach ($subjects as $subject)
                @php $on = in_array($subject->id, $taken, true); @endphp
                <label class="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-body text-ink-soft transition-colors hover:bg-surface-sunk hover:text-ink" wire:key="{{ $kind }}-{{ $student->id }}-{{ $subject->id }}-{{ $on ? 1 : 0 }}-{{ $redraw }}">
                    <input type="checkbox" class="h-4 w-4 shrink-0 accent-copper" @checked($on)
                        wire:click="{{ $normal ? 'setNormal' : 'setSubject' }}({{ $student->id }}, {{ $subject->id }}, $event.target.checked)" dusk="set-{{ $normal ? 'normal-' : '' }}{{ $student->id }}-{{ $subject->id }}">
                    <span>
                        <span class="block">{{ $subject->name }}</span>
                        <x-subject-tag :subject="$subject" />
                        @if (! $normal && filled($subject->pivot->option_group))
                            <span class="block text-sm text-ink-muted">{{ __('Only one from :group', ['group' => $subject->pivot->option_group]) }}</span>
                        @endif
                    </span>
                </label>
            @endforeach
        </div>
    </div>
@else
    <span class="flex flex-wrap gap-1.5">
        @forelse ($taken as $id)
            <span class="{{ $chip }}">{{ $byId->get($id)?->name }}@unless ($normal)<x-subject-tag :subject="$byId->get($id)" plain />@endunless</span>
        @empty
            <span class="text-sm text-ink-muted">{{ $empty }}</span>
        @endforelse
    </span>
@endif

@if ($not->isNotEmpty())
    <p class="mt-1.5 text-sm text-warning" data-not-taking>{{ __('Does not take: :subjects', ['subjects' => $not->pluck('name')->implode(', ')]) }}</p>
@endif
