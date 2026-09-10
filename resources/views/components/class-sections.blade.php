{{-- The prop is not called `class`: Blade reserves that for the HTML
     class attribute and would merge it into the wrapper instead. --}}
@props(['schoolClass', 'sections', 'assigned', 'revision' => 0])

{{--
    The class-section assignment. Shared by the phone card and the desktop
    panel so the two cannot drift - there is one tick list in this app.

    Each row's key carries the revision counter: a refused toggle leaves server
    state unchanged, so without it Livewire finds nothing to patch and the
    checkbox keeps the value the browser gave it, showing the opposite of what
    the database holds.
--}}
<div class="flex flex-col">
    @foreach ($sections as $section)
        @php $isOn = $assigned->has($section->id); @endphp
        <div
            wire:key="assign-{{ $schoolClass->id }}-{{ $section->id }}-{{ $revision }}"
            class="flex flex-wrap items-center justify-between gap-4 border-b border-line-soft py-3 last:border-0"
        >
            <label class="flex items-center gap-3 text-[15px] text-ink">
                <input
                    type="checkbox"
                    class="h-4 w-4 accent-copper"
                    @checked($isOn)
                    @disabled(! $section->is_active && ! $isOn)
                    wire:click="toggleSection({{ $section->id }})"
                />
                <span @class(['text-ink-muted' => ! $section->is_active])>
                    {{ __('Section') }} {{ $section->name }}
                    @unless ($section->is_active)
                        <span class="t-overline ml-2 text-ink-muted">{{ __('Inactive') }}</span>
                    @endunless
                </span>
            </label>

            @if ($isOn)
                <div class="flex items-center gap-3">
                    <span class="t-overline text-ink-muted">{{ __('Seats') }}</span>
                    <input
                        type="text"
                        inputmode="numeric"
                        value="{{ $assigned[$section->id]->pivot->capacity }}"
                        wire:change="setCapacity({{ $section->id }}, $event.target.value)"
                        oninput="this.value = this.value.replace(/\D/g, '').slice(0, 4)"
                        class="u-input w-20 text-right"
                    />
                </div>
            @endif
        </div>
    @endforeach
</div>
