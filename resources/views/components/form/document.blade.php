@props([
    'name',
    'label',
    'note' => null,
    'required' => false,
    'conditional' => null,
])

{{--
    One row of the document checklist. Status colour always ships with a text
    label - "Required" / "Optional" / "Attached" are words, not just colours.

    Nothing is uploaded in this build. When wired: private disk, signed
    short-lived URLs, MIME sniffing rather than trusting the extension (8.7).
--}}
<div
    class="flex flex-col gap-3 border-b border-line-soft py-4 last:border-0 sm:flex-row sm:items-center sm:justify-between sm:gap-6"
    x-data="{ fileName: null }"
>
    <div class="flex min-w-0 flex-col gap-1">
        <div class="flex flex-wrap items-center gap-3">
            <span class="text-[15px] leading-6 text-ink">{{ $label }}</span>

            @if ($required)
                <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('Required') }}</span>
            @elseif ($conditional)
                <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('If applicable') }}</span>
            @else
                <span class="t-overline px-2 py-1 text-ink-muted">{{ __('Optional') }}</span>
            @endif

            <template x-if="fileName">
                <span class="t-overline bg-success-fill px-2 py-1 text-success" x-cloak>{{ __('Attached') }}</span>
            </template>
        </div>

        @if ($note)
            <p class="text-sm leading-5 text-ink-muted">{{ $note }}</p>
        @endif

        <p class="truncate font-mono text-[10px] tracking-[0.06em] text-ink-muted" x-show="fileName" x-cloak x-text="fileName"></p>
    </div>

    <div class="flex shrink-0 items-center gap-3">
        <label
            for="{{ $name }}"
            class="t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:bg-surface-sunk"
        >
            <span x-text="fileName ? '{{ __('Replace') }}' : '{{ __('Upload') }}'"></span>
        </label>

        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="file"
            accept="application/pdf,image/jpeg,image/png"
            class="sr-only"
            @change="fileName = $event.target.files[0]?.name ?? null"
        />

        <button
            type="button"
            x-show="fileName"
            x-cloak
            @click="fileName = null; document.getElementById('{{ $name }}').value = ''"
            class="t-overline text-error"
        >{{ __('Remove') }}</button>
    </div>
</div>
