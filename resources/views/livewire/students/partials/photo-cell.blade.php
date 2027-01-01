{{--
 | One face on Photographs: the photograph (or the default picture), and
 | under it Add / Change - a file picked saves at once - and Remove.
 |
 | $who student|father|mother, $has a photograph on record, $recorded the
 | person is on record at all (a parent may not be), $name, $shared the
 | parent's photograph is the whole family's, $parent the Guardian or null.
--}}
@php
    $key = "photos.{$student->id}.{$who}";
    $label = match ($who) {
        'father' => __('Father\'s photograph of :name', ['name' => $student->fullName()]),
        'mother' => __('Mother\'s photograph of :name', ['name' => $student->fullName()]),
        default => __('Photograph of :name', ['name' => $student->fullName()]),
    };
@endphp

<div class="flex items-start gap-3" wire:key="cell-{{ $student->id }}-{{ $who }}">
    @if ($who === 'student')
        <x-student-photo :student="$student" size="md" />
    @else
        <x-guardian-photo :guardian="$parent" size="md" />
    @endif

    <div class="flex min-w-0 flex-col gap-1.5">
        @if (! $recorded)
            <p class="text-sm leading-5 text-ink-soft">
                {{ $who === 'father' ? __('No father added.') : __('No mother added.') }}
                @can('parents.view')
                    <a href="{{ route('parents.index', ['parent' => $student->family_id]) }}" wire:navigate class="block text-copper-text underline-offset-4 hover:underline">{{ __('Add on Parents') }}</a>
                @endcan
            </p>
        @else
            @if ($who !== 'student')
                <span class="truncate text-sm text-ink">{{ $name }}</span>
            @endif

            @if ($readOnly)
                <span class="t-overline {{ $has ? 'text-ink-muted' : 'text-error' }}">{{ $has ? __('Recorded') : __('Missing') }}</span>
            @else
                <label class="t-label cursor-pointer self-start border border-line-strong px-2.5 py-1 font-mono text-sm tracking-[0.04em] text-ink capitalize transition-colors hover:border-copper hover:text-copper-text focus-within:outline-2 focus-within:outline-copper">
                    <span wire:loading.remove wire:target="{{ $key }}">{{ $has ? __('Change') : __('Add') }}</span>
                    <span wire:loading wire:target="{{ $key }}">{{ __('Uploading…') }}</span>
                    <input
                        type="file"
                        wire:model="{{ $key }}"
                        accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif"
                        aria-label="{{ $label }}"
                        class="sr-only"
                    />
                </label>

                @if ($has)
                    <button
                        type="button"
                        wire:click="remove({{ $student->id }}, '{{ $who }}')"
                        wire:confirm="{{ $shared ? __('Remove this photograph? It goes from all children of the family.') : __('Remove this photograph?') }}"
                        class="t-label self-start text-sm text-error hover:underline"
                    >{{ __('Remove') }}</button>
                @endif
            @endif

            @if ($shared)
                <span class="text-sm text-ink-muted">{{ __('Shared with brothers and sisters') }}</span>
            @endif

            @error($key)
                <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
            @enderror
        @endif
    </div>
</div>
