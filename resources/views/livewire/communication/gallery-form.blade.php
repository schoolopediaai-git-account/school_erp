{{--
 | Gallery: New post and Edit post, one drawer. Photos (1 to 10, dragged
 | or moved with the arrows into order; the first is the cover) or one
 | video: a YouTube link (the server finds the video in it and shows its
 | picture), a link to an MP4, or an MP4 file (resources/js/mp4-picker.js). Description up to 2,000 characters; post date, today at first.
--}}
@php
    $isNew = $editingId === 0;
    $kind = $form['kind'] ?? 'photos';
    $captionLength = mb_strlen((string) ($form['caption'] ?? ''));
    $heading = $isNew ? __('New post') : __('Edit post');
@endphp

<x-drawer wire:key="gallery-form" close="closeForm" :label="$heading">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Gallery') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $heading }}</h2>
    </x-slot:header>

    <form wire:submit="savePost" id="gallery-form" class="flex max-w-4xl flex-col gap-8" dusk="gallery-form">
        {{-- ------------------------------------------------- type --}}
        @if ($isNew)
            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-3 text-ink-muted">{{ __('What are you posting?') }}</legend>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" role="radiogroup">
                    @foreach (['photos' => [__('Photos'), __('1 to :max photos. More than one makes a slider.', ['max' => $maxPhotos])], 'video' => [__('Video'), __('A YouTube link, an MP4 link or an MP4 file. It plays inside the app.')]] as $value => [$title, $note])
                        <button type="button" role="radio" aria-checked="{{ $kind === $value ? 'true' : 'false' }}"
                            wire:click="setKind('{{ $value }}')" dusk="gallery-kind-{{ $value }}"
                            @class([
                                'flex items-start gap-4 border p-4 text-left transition-colors duration-200',
                                'border-copper bg-surface-tint' => $kind === $value,
                                'border-line bg-surface-raised hover:border-copper' => $kind !== $value,
                            ])>
                            <span @class(['grid h-10 w-10 shrink-0 place-items-center border', 'border-copper bg-copper text-ink-invert' => $kind === $value, 'border-line text-ink-muted' => $kind !== $value]) aria-hidden="true">
                                @if ($value === 'photos')
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5"><rect x="2.5" y="3.5" width="15" height="13"/><circle cx="7" cy="8" r="1.5"/><path d="m2.5 14.5 4.5-4 3.5 3 2.5-2 4.5 4"/></svg>
                                @else
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5"><rect x="2" y="4.5" width="16" height="11"/><path d="M8.5 7.75v4.5l4-2.25z" fill="currentColor"/></svg>
                                @endif
                            </span>
                            <span class="flex min-w-0 flex-col gap-1">
                                <span class="text-body font-medium text-ink">{{ $title }}</span>
                                <span class="text-sm leading-5 text-ink-muted">{{ $note }}</span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </fieldset>
        @endif

        {{-- ------------------------------------------------ title --}}
        <div class="w-full sm:max-w-xl">
            <x-form.field
                name="form.title"
                wire:model="form.title"
                :label="__('Title')"
                maxlength="{{ $maxTitle }}"
                :placeholder="__('For example: Annual Sports Day 2026')"
                :helper="__('Optional. The event this post is about, shown above it.')"
                dusk="gallery-title"
            />
        </div>

        {{-- ----------------------------------------------- photos --}}
        @if ($kind === 'photos')
            <section class="flex flex-col gap-4" aria-labelledby="gallery-photos-label">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 id="gallery-photos-label" class="t-overline text-ink-muted">{{ __('Photos') }} <span class="text-error" aria-hidden="true">*</span></h3>
                    <span class="t-num text-sm text-ink-muted">{{ count($order) }} / {{ $maxPhotos }}</span>
                </div>

                @if (count($order) > 0)
                    <ol class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5"
                        x-data="sortGrid({ method: 'reorder' })"
                        aria-describedby="gallery-photos-help"
                        dusk="gallery-photo-list">
                        @foreach ($order as $position => $token)
                            @php
                                $src = null;
                                if (str_starts_with($token, 'm')) {
                                    $src = $editingMedia[$token]?->thumbUrl();
                                } elseif (isset($newPhotos[$token])) {
                                    try { $src = $newPhotos[$token]->temporaryUrl(); } catch (\Throwable) { $src = null; }
                                }
                            @endphp
                            <li wire:key="gallery-photo-{{ $token }}" data-sort-id="{{ $token }}"
                                class="group relative flex cursor-grab select-none flex-col border border-line bg-surface-raised [-webkit-touch-callout:none] active:cursor-grabbing">
                                <div class="relative aspect-square w-full overflow-hidden bg-surface-sunk">
                                    @if ($src)
                                        <img src="{{ $src }}" alt="{{ __('Photo :n', ['n' => $position + 1]) }}" class="h-full w-full object-cover" draggable="false">
                                    @endif
                                    <span class="t-num absolute top-1.5 left-1.5 bg-black/60 px-1.5 py-0.5 text-xs text-white">{{ $position + 1 }}</span>
                                    @if ($position === 0)
                                        <span class="t-overline absolute bottom-1.5 left-1.5 bg-copper px-1.5 py-0.5 text-[10px] text-ink-invert">{{ __('Cover') }}</span>
                                    @endif
                                    <button type="button" data-sort-ignore wire:click="dropPhoto('{{ $token }}')" aria-label="{{ __('Take out photo :n', ['n' => $position + 1]) }}"
                                        class="absolute top-1.5 right-1.5 grid h-8 w-8 place-items-center bg-surface-raised/90 text-error transition-colors hover:bg-error-fill"
                                        dusk="gallery-photo-drop-{{ $position }}">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg>
                                    </button>
                                </div>
                                {{-- The arrows: for a keyboard, or anybody who would rather not drag. --}}
                                <div data-sort-ignore class="flex items-center justify-between border-t border-line-soft">
                                    <button type="button" wire:click="move('{{ $token }}', -1)" @disabled($position === 0)
                                        aria-label="{{ __('Move photo :n earlier', ['n' => $position + 1]) }}"
                                        class="grid h-9 flex-1 place-items-center text-ink-soft transition-colors hover:bg-surface-tint hover:text-ink disabled:opacity-30 disabled:hover:bg-transparent">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M10 3 5 8l5 5"/></svg>
                                    </button>
                                    <span class="h-5 w-px bg-line-soft" aria-hidden="true"></span>
                                    <button type="button" wire:click="move('{{ $token }}', 1)" @disabled($position === count($order) - 1)
                                        aria-label="{{ __('Move photo :n later', ['n' => $position + 1]) }}"
                                        class="grid h-9 flex-1 place-items-center text-ink-soft transition-colors hover:bg-surface-tint hover:text-ink disabled:opacity-30 disabled:hover:bg-transparent">
                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
                                    </button>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif

                @if (count($order) < $maxPhotos)
                    <label for="gallery-uploads"
                        x-data="{ uploading: false, progress: 0, over: false }"
                        x-on:livewire-upload-start="uploading = true; progress = 0"
                        x-on:livewire-upload-finish="uploading = false"
                        x-on:livewire-upload-cancel="uploading = false"
                        x-on:livewire-upload-error="uploading = false"
                        x-on:livewire-upload-progress="progress = $event.detail.progress"
                        x-on:dragover.prevent="over = true"
                        x-on:dragleave="over = false"
                        x-on:drop="over = false"
                        x-bind:class="over ? 'border-copper bg-surface-tint' : 'border-line-strong bg-surface-alt hover:border-copper hover:bg-surface-tint'"
                        class="relative flex cursor-pointer flex-col items-center gap-2 border border-dashed px-4 py-8 text-center transition-colors duration-200">
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-7 w-7 text-copper-text" aria-hidden="true"><path d="M10 13V3.5M6 7l4-4 4 4M3.5 12.5v4h13v-4"/></svg>
                        <span class="text-body font-medium text-ink">{{ count($order) ? __('Add more photos') : __('Choose photos') }}</span>
                        <span id="gallery-photos-help" class="text-sm text-ink-muted">
                            {{ __('JPG, PNG or WebP, up to :size MB each. Drag the photos to change their order; the first one is the cover.', ['size' => (int) round($maxPhotoBytes / 1048576)]) }}
                        </span>
                        <input id="gallery-uploads" type="file" wire:model="uploads" multiple accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            data-image-max-bytes="{{ $maxPhotoBytes }}"
                            data-image-too-big="{{ __(':name is :size. A photo can be at most :max MB. Please choose a smaller photo.', ['max' => (int) round($maxPhotoBytes / 1048576)]) }}"
                            class="absolute inset-0 h-full w-full cursor-pointer opacity-0" dusk="gallery-uploads">
                        <div x-show="uploading" x-cloak class="mt-2 flex w-full max-w-xs flex-col gap-1" role="status" aria-live="polite">
                            <div class="h-1.5 w-full overflow-hidden bg-surface-sunk">
                                <div class="h-full bg-copper transition-[width] duration-200" x-bind:style="'width: ' + progress + '%'"></div>
                            </div>
                            <span class="t-num text-xs text-ink-muted"><span>{{ __('Uploading…') }}</span> <span x-text="progress + '%'"></span></span>
                        </div>
                    </label>
                @endif

                @error('photos') <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p> @enderror
                @error('uploads') <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p> @enderror
                @foreach ($errors->get('uploads.*') as $messages)
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $messages[0] }}</p>
                    @break
                @endforeach
            </section>
        @else
            {{-- ------------------------------------------------- video --}}
            @php $from = $form['video_from'] ?? 'youtube'; @endphp
            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline pb-3 text-ink-muted">{{ __('Where is the video?') }}</legend>
                <div class="flex flex-wrap gap-2" role="radiogroup">
                    @foreach (['youtube' => __('YouTube Link'), 'link' => __('MP4 Link'), 'upload' => __('Upload MP4')] as $value => $name)
                        <button type="button" role="radio" aria-checked="{{ $from === $value ? 'true' : 'false' }}"
                            wire:click="setVideoFrom('{{ $value }}')" dusk="gallery-from-{{ $value }}"
                            @class([
                                'min-h-11 border px-4 text-body transition-colors duration-200',
                                'border-copper bg-surface-tint font-medium text-ink' => $from === $value,
                                'border-line bg-surface-raised text-ink-soft hover:border-copper' => $from !== $value,
                            ])>{{ $name }}</button>
                    @endforeach
                </div>
            </fieldset>

            @if ($from !== 'youtube')
                @include('livewire.communication.gallery-form-mp4')
            @else
            <section class="grid grid-cols-1 gap-6 sm:grid-cols-[minmax(0,1fr)_16rem] sm:items-start">
                <x-form.field
                    name="form.youtube_url"
                    type="url"
                    inputmode="url"
                    :label="__('YouTube link')"
                    :placeholder="__('https://youtu.be/…')"
                    :helper="__('Watch, youtu.be, Shorts and embed links all work.')"
                    wire:model.live.debounce.500ms="form.youtube_url"
                    required
                    dusk="gallery-youtube"
                />

                <div class="flex flex-col gap-2">
                    <span class="t-overline text-ink-muted">{{ __('Preview') }}</span>
                    <div class="relative aspect-video w-full overflow-hidden border border-line bg-surface-sunk">
                        @if ($youtubeId)
                            <img src="{{ \App\Support\Gallery\YoutubeLink::thumbnailUrl($youtubeId) }}" alt="{{ __('Video picture') }}" class="h-full w-full object-cover" dusk="gallery-youtube-preview">
                            <span class="pointer-events-none absolute inset-0 grid place-items-center" aria-hidden="true">
                                <span class="grid h-11 w-11 place-items-center rounded-full bg-black/60 text-white ring-1 ring-white/30">
                                    <svg viewBox="0 0 16 16" fill="currentColor" class="ml-0.5 h-5 w-5"><path d="M5 3.2v9.6L12.8 8z"/></svg>
                                </span>
                            </span>
                        @else
                            <span class="absolute inset-0 grid place-items-center px-4 text-center text-sm text-ink-muted">{{ __('The video’s picture shows here.') }}</span>
                        @endif
                        <span wire:loading.flex wire:target="form.youtube_url" class="absolute inset-0 items-center justify-center bg-surface-raised/70 text-sm text-ink-soft">{{ __('Checking…') }}</span>
                    </div>
                </div>
            </section>
            @endif
        @endif

        {{-- ------------------------------------------ description --}}
        <div class="flex flex-col gap-2" x-data="{ n: {{ $captionLength }}, max: {{ $maxCaption }} }">
            <x-form.textarea
                name="form.caption"
                wire:model="form.caption"
                :label="__('Description')"
                rows="5"
                maxlength="{{ $maxCaption }}"
                x-on:input="n = $event.target.value.length"
                :placeholder="__('What happened? For example: Annual sports day, Class 5 relay race.')"
                dusk="gallery-caption"
            />
            <div class="flex items-center justify-between gap-3">
                <span class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Optional.') }}</span>
                <span class="t-num text-sm" x-bind:class="n >= max ? 'text-error' : (n > max * 0.9 ? 'text-warning' : 'text-ink-muted')"
                    aria-live="polite"><span x-text="n.toLocaleString()">{{ number_format($captionLength) }}</span> / {{ number_format($maxCaption) }}</span>
            </div>
        </div>

        {{-- ------------------------------------------------- date --}}
        <div class="w-full sm:w-44" wire:key="gallery-date-{{ $editingId }}">
            <x-form.date name="form.posted_at" :label="__('Post date')" :value="$form['posted_at'] ?? null" range="past" required wire:model="form.posted_at" />
        </div>

        {{-- ---------------------------------------- how long it stays --}}
        @php $keep = $form['keep'] ?? 'lifetime'; @endphp
        <fieldset class="flex flex-col gap-4">
            <legend class="t-overline pb-3 text-ink-muted">{{ __('How long should this post stay?') }}</legend>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" role="radiogroup">
                @foreach (['lifetime' => [__('Lifetime'), __('It stays in the Gallery always.')], 'date' => [__('Until a date'), __('After that day it is hidden by itself. It is not deleted.')]] as $value => [$title, $note])
                    <button type="button" role="radio" aria-checked="{{ $keep === $value ? 'true' : 'false' }}"
                        wire:click="setKeep('{{ $value }}')" dusk="gallery-keep-{{ $value }}"
                        @class([
                            'flex flex-col gap-1 border p-4 text-left transition-colors duration-200',
                            'border-copper bg-surface-tint' => $keep === $value,
                            'border-line bg-surface-raised hover:border-copper' => $keep !== $value,
                        ])>
                        <span class="text-body font-medium text-ink">{{ $title }}</span>
                        <span class="text-sm leading-5 text-ink-muted">{{ $note }}</span>
                    </button>
                @endforeach
            </div>
            @if ($keep === 'date')
                <div class="w-full sm:w-44" wire:key="gallery-until-{{ $editingId }}">
                    <x-form.date name="form.show_until" :label="__('Last day')" :value="$form['show_until'] ?? null" range="future" required wire:model="form.show_until" />
                </div>
            @endif
        </fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="gallery-form" wire:loading.attr="disabled" wire:target="savePost,uploads,mp4,mp4Poster" dusk="gallery-save-post">
            <span wire:loading.remove wire:target="savePost">{{ $isNew ? __('Post') : __('Save post') }}</span>
            <span wire:loading wire:target="savePost">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeForm" dusk="gallery-cancel">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
