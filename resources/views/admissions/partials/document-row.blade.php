{{--
    One row of an application's document checklist, with its upload. Used by
    the public form and by staff on the review screen.

    $doc       the requirement: code, label, required, images_only, rule
    $attached  the AdmissionDocument uploaded for it, or null
    $url       where its thumbnail / file is read from, or null
    $editable  whether this person may upload or remove it now

    Status is a word as well as a colour: Required / Optional / Uploaded /
    Missing, never a red or green dot alone.
--}}
@php
    $code = $doc['code'];
    $inputId = 'doc-'.$code;
    $accept = $doc['images_only'] ? 'image/*' : 'image/*,application/pdf';
@endphp

<div wire:key="document-{{ $code }}" class="flex flex-col gap-3 border-b border-line-soft py-4 last:border-0 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
    <div class="flex min-w-0 items-start gap-4">
        @if ($attached && $attached->isImage() && $url)
            <img src="{{ $url }}" alt="{{ $doc['label'] }}" class="h-16 w-16 shrink-0 border border-line bg-surface-sunk object-cover" loading="lazy">
        @else
            <span class="t-overline grid h-16 w-16 shrink-0 place-items-center border border-line bg-surface-sunk text-center text-ink-muted">
                {{ $attached ? strtoupper($attached->extension) : ($doc['images_only'] ? __('Photo') : __('File')) }}
            </span>
        @endif

        <div class="flex min-w-0 flex-col gap-1">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-body leading-6 text-ink">{{ $doc['label'] }}</span>
                @if ($attached)
                    <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Uploaded') }}</span>
                @elseif ($doc['required'])
                    <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('Required') }}</span>
                @else
                    <span class="t-overline px-2 py-1 text-ink-muted">{{ __('Optional') }}</span>
                @endif
            </div>
            <p class="text-sm leading-5 text-ink-muted">{{ $doc['rule'] }}</p>
            @if ($attached)
                <p class="truncate font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ $attached->original_name }} &middot; {{ \App\Services\OnlineAdmissionService::size((int) $attached->bytes) }}
                </p>
            @else
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ $doc['images_only'] ? __('Photo only — JPG or PNG, up to 5 MB') : __('Photo up to 5 MB, or PDF up to 1 MB') }}
                </p>
            @endif
            @error('documents.'.$code)
                <p class="font-mono text-sm leading-5 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror
            <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="files.{{ $code }}">{{ __('Uploading…') }}</p>
        </div>
    </div>

    @if ($editable)
        <div class="flex shrink-0 items-center gap-3">
            @if ($attached && $url)
                <x-button variant="ghost" size="sm" href="{{ $url }}" target="_blank">{{ __('View') }}</x-button>
            @endif

            {{-- Two ways in. "Camera" carries `capture`, so a phone opens its
                 camera straight away; but capture also hides the gallery on
                 Android, and a parent's photographs are usually already in
                 it - so "Choose" is the same input without it. --}}
            <label for="{{ $inputId }}-camera" class="u-btn u-btn-light t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text sm:hidden">
                {{ __('Camera') }}
            </label>
            <input id="{{ $inputId }}-camera" type="file" accept="image/*" capture="environment" class="sr-only" wire:model="files.{{ $code }}" />

            <label for="{{ $inputId }}" class="u-btn u-btn-light t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text">
                {{ $attached ? __('Replace') : __('Choose') }}
            </label>
            <input id="{{ $inputId }}" type="file" accept="{{ $accept }}" class="sr-only" wire:model="files.{{ $code }}" />

            @if ($attached)
                <x-button variant="ghost-danger" size="sm" wire:click="removeDocument({{ $attached->id }})" wire:confirm="{{ __('Remove :name?', ['name' => $doc['label']]) }}">{{ __('Remove') }}</x-button>
            @endif
        </div>
    @elseif ($attached && $url)
        <x-button variant="ghost" size="sm" href="{{ $url }}" target="_blank">{{ __('View') }}</x-button>
    @endif
</div>
