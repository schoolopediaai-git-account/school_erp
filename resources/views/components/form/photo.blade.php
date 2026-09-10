@props([
    'name',
    'label',
    'helper' => null,
    'required' => false,
    'ratio' => 'aspect-[3/4]',
])

{{--
    Passport-size photograph with a live preview. Alpine reads the chosen file
    locally - nothing is uploaded here, and nothing is stored (UI-only build).
    When this is wired up, uploads go to a private disk behind signed URLs (8.7),
    never to public/.
--}}
<div
    class="flex w-full flex-col gap-2"
    x-data="{
        preview: null,
        fileName: null,
        pick(event) {
            const file = event.target.files[0];
            if (! file) { this.preview = null; this.fileName = null; return; }
            this.fileName = file.name;
            this.preview = URL.createObjectURL(file);
        },
    }"
>
    <span class="t-overline text-ink-muted">
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </span>

    <div class="flex items-start gap-5">
        <div class="{{ $ratio }} w-28 shrink-0 border border-line bg-surface-sunk">
            <template x-if="preview">
                <img :src="preview" alt="" class="h-full w-full object-cover">
            </template>
            <template x-if="! preview">
                <span class="t-overline flex h-full w-full items-center justify-center px-2 text-center text-ink-muted">
                    {{ __('No photo') }}
                </span>
            </template>
        </div>

        <div class="flex min-w-0 flex-col gap-3 pt-1">
            <label
                for="{{ $name }}"
                class="t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:bg-surface-sunk"
            >{{ __('Choose photo') }}</label>

            <input
                id="{{ $name }}"
                name="{{ $name }}"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                class="sr-only"
                @change="pick($event)"
                @if ($required) required @endif
            />

            <p class="font-mono text-[10px] leading-4 tracking-[0.06em] break-all text-ink-muted" x-text="fileName || '{{ $helper ?? __('JPG or PNG, up to 2 MB') }}'"></p>

            <button
                type="button"
                x-show="preview"
                x-cloak
                @click="preview = null; fileName = null; $refs.input && ($refs.input.value = '')"
                class="t-overline w-fit text-error"
            >{{ __('Remove') }}</button>
        </div>
    </div>

    @error($name)
        <p class="font-mono text-[10px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
