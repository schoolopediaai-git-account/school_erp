{{--
 | Gallery form: the MP4 of a video post - a link to one, or a file. The
 | browser shows it, reads its size and takes a frame as its picture
 | (resources/js/mp4-picker.js). wire:key starts it afresh for the other kind.
--}}
@php
    $isUpload = $from === 'upload';
    $maxVideoMb = intdiv($maxVideoBytes, 1048576);
    $now = $editingVideo?->isMp4() && $editingVideo->isLink() !== $isUpload ? $editingVideo->url() : null;
    $linkNow = ! $isUpload && $mp4LinkOk ? trim((string) ($form['mp4_url'] ?? '')) : null;
@endphp

<section class="grid grid-cols-1 gap-6 sm:grid-cols-[minmax(0,1fr)_16rem] sm:items-start"
    wire:key="gallery-mp4-{{ $from }}-{{ $editingId }}"
    x-data="mp4Picker({
        saved: @js($isUpload ? $now : null),
        bad: @js(__('This video does not play. Save it as MP4 (H.264) and choose it again.')),
        badLink: @js(__('This link does not play here. Open it in a new tab to check it.')),
    })"
    dusk="gallery-mp4-form">
    @if ($isUpload)
        <div class="flex flex-col gap-3">
            <label for="gallery-mp4"
                class="relative flex cursor-pointer flex-col items-center gap-2 border border-dashed border-line-strong bg-surface-alt px-4 py-8 text-center transition-colors duration-200 hover:border-copper hover:bg-surface-tint">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-7 w-7 text-copper-text" aria-hidden="true"><path d="M10 13V3.5M6 7l4-4 4 4M3.5 12.5v4h13v-4"/></svg>
                <span class="text-body font-medium text-ink">{{ $now || $mp4 ? __('Choose another video') : __('Choose the video') }}</span>
                <span class="text-sm text-ink-muted">{{ __('MP4, up to :size MB.', ['size' => $maxVideoMb]) }}</span>
                <input id="gallery-mp4" type="file" accept=".mp4,video/mp4" x-on:change="pick($event)"
                    data-video-max-bytes="{{ $maxVideoBytes }}"
                    data-video-too-big="{{ __(':name is :size. A video can be at most :max MB. Please choose a smaller video.', ['max' => $maxVideoMb]) }}"
                    class="absolute inset-0 h-full w-full cursor-pointer opacity-0" dusk="gallery-mp4">
                <span x-show="uploading" x-cloak class="mt-2 flex w-full max-w-xs flex-col gap-1" role="status" aria-live="polite">
                    <span class="block h-1.5 w-full overflow-hidden bg-surface-sunk">
                        <span class="block h-full bg-copper transition-[width] duration-200" x-bind:style="'width: ' + progress + '%'"></span>
                    </span>
                    <span class="t-num text-xs text-ink-muted"><span>{{ __('Uploading…') }}</span> <span x-text="progress + '%'"></span></span>
                </span>
            </label>
            @error('mp4') <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p> @enderror
        </div>
    @else
        <div>
            <x-form.field
                name="form.mp4_url"
                type="url"
                inputmode="url"
                :label="__('MP4 link')"
                placeholder="https://…/video.mp4"
                :helper="__('A link straight to the video file. It must end with .mp4')"
                wire:model.live.debounce.500ms="form.mp4_url"
                required
                dusk="gallery-mp4-url"
            />
            {{-- A new link makes this span again, which shows the new video. --}}
            <span wire:key="gallery-mp4-link-{{ md5((string) $linkNow) }}" data-url="{{ $linkNow }}" x-init="link($el.dataset.url)" hidden></span>
        </div>
    @endif

    <div class="flex flex-col gap-2">
        <span class="t-overline text-ink-muted">{{ __('Preview') }}</span>
        <div class="relative aspect-video w-full overflow-hidden border border-line bg-surface-sunk" wire:ignore>
            <video x-show="src" x-cloak x-bind:src="src" x-on:error="failed()" controls muted playsinline preload="metadata" class="h-full w-full bg-surface-dark object-contain"></video>
            <span x-show="! src" class="absolute inset-0 grid place-items-center px-4 text-center text-sm text-ink-muted">{{ __('The video shows here.') }}</span>
        </div>
        <p x-show="problem" x-cloak x-text="problem" class="text-sm text-error" role="alert"></p>
    </div>
</section>
