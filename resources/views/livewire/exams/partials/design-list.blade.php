{{--
    A block's list - student fields, marks columns, summary boxes: tick what
    goes on the card, and move what is ticked into the order it prints in.
    Needs $i (the block), $list (fields | columns | items), $chosen, $labels.
--}}
@php $others = array_diff(array_keys($labels), $chosen); @endphp

<ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
    @foreach ($chosen as $at => $value)
        <li class="flex items-center gap-2 px-3 py-1.5" wire:key="dl-{{ $i }}-{{ $list }}-{{ $value }}">
            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-body text-ink">
                <input type="checkbox" checked wire:click="pick({{ $i }}, '{{ $list }}', '{{ $value }}')" class="h-4 w-4 shrink-0 accent-copper" />
                <span class="truncate">{{ $labels[$value] }}</span>
            </label>
            <button type="button" wire:click="shift({{ $i }}, '{{ $list }}', '{{ $value }}', -1)" @disabled($at === 0)
                class="flex h-8 w-8 items-center justify-center text-ink-muted transition-colors hover:text-copper disabled:opacity-30"
                aria-label="{{ __('Move :what up', ['what' => $labels[$value]]) }}">↑</button>
            <button type="button" wire:click="shift({{ $i }}, '{{ $list }}', '{{ $value }}', 1)" @disabled($at === count($chosen) - 1)
                class="flex h-8 w-8 items-center justify-center text-ink-muted transition-colors hover:text-copper disabled:opacity-30"
                aria-label="{{ __('Move :what down', ['what' => $labels[$value]]) }}">↓</button>
        </li>
    @endforeach
    @foreach ($others as $value)
        <li class="flex items-center gap-2 px-3 py-1.5" wire:key="dl-{{ $i }}-{{ $list }}-{{ $value }}">
            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-body text-ink-muted">
                <input type="checkbox" wire:click="pick({{ $i }}, '{{ $list }}', '{{ $value }}')" class="h-4 w-4 shrink-0 accent-copper" />
                <span class="truncate">{{ $labels[$value] }}</span>
            </label>
        </li>
    @endforeach
</ul>
