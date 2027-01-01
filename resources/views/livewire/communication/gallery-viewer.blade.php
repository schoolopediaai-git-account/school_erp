{{--
 | Gallery: one post in a drawer. Photos slide (arrows, dots, "2/5", swipe
 | and the arrow keys); a video plays here - embedded from YouTube, or an MP4. Save is
 | everybody's; Edit and a red, separate Remove are gallery.manage's.
--}}
@php
    $images = $viewing->media->where('type', 'image')->values();
    $video = $viewing->media->first(fn ($m) => $m->isYoutube() || $m->isMp4());
    $count = $images->count();
    $poster = $viewing->poster();
@endphp

<x-drawer wire:key="gallery-viewer" close="closeViewer" :label="__('Gallery post')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">
            {{ $viewing->kind === 'video' ? __('Video') : trans_choice('{1}1 photo|[2,*]:count photos', $count, ['count' => $count]) }}
        </p>
        <h2 class="t-num pt-1 text-xl leading-7 font-medium text-ink">{{ $viewing->posted_at?->format('d M Y') }}</h2>
    </x-slot:header>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1.7fr)_minmax(18rem,1fr)] lg:gap-8" dusk="gallery-viewer">
        {{-- ------------------------------------------------------ media --}}
        <div class="min-w-0">
            @if ($video)
                @php
                    // The video's own shape: a Short stands tall (kept under
                    // 75% of the screen height), a normal video is wide.
                    $ratio = ($video->width > 0 && $video->height > 0) ? $video->width / $video->height : 16 / 9;
                    $ratio = max(9 / 16, min(1.91, $ratio));
                @endphp
                <div class="relative mx-auto w-full overflow-hidden bg-surface-dark"
                    style="aspect-ratio: {{ round($ratio, 4) }}; max-width: calc(75vh * {{ round($ratio, 4) }})">
                    @if ($video->isMp4())
                        <video src="{{ $video->url() }}" @if ($video->thumbUrl()) poster="{{ $video->thumbUrl() }}" @endif
                            controls playsinline preload="metadata" class="absolute inset-0 h-full w-full object-contain" dusk="gallery-mp4"></video>
                    @else
                    <iframe
                        src="https://www.youtube-nocookie.com/embed/{{ $video->youtube_id }}?rel=0&modestbranding=1&iv_load_policy=3&cc_load_policy=0&fs=0&disablekb=1&playsinline=1"
                        title="{{ __('YouTube video') }}"
                        class="absolute inset-0 h-full w-full"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                        referrerpolicy="strict-origin-when-cross-origin"
                        loading="lazy"
                    ></iframe>
                    @endif
                </div>
            @elseif ($count > 0)
                <div
                    x-data="{
                        i: 0,
                        n: {{ $count }},
                        startX: null,
                        go(k) { this.i = (k + this.n) % this.n },
                        swipeEnd(x) {
                            if (this.startX === null) return;
                            const d = x - this.startX;
                            if (Math.abs(d) > 40) this.go(this.i + (d < 0 ? 1 : -1));
                            this.startX = null;
                        },
                    }"
                    x-on:keydown.arrow-left.prevent="go(i - 1)"
                    x-on:keydown.arrow-right.prevent="go(i + 1)"
                    x-on:touchstart.passive="startX = $event.touches[0].clientX"
                    x-on:touchend="swipeEnd($event.changedTouches[0].clientX)"
                    tabindex="0"
                    role="region"
                    aria-roledescription="{{ __('carousel') }}"
                    aria-label="{{ __('Photos') }}"
                    class="relative h-[min(70vh,40rem)] min-h-64 w-full overflow-hidden bg-surface-dark select-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                    dusk="gallery-slider"
                >
                    <div class="flex h-full transition-transform duration-300 ease-out motion-reduce:transition-none" x-bind:style="'transform: translateX(-' + (i * 100) + '%)'">
                        @foreach ($images as $n => $image)
                            <div class="grid h-full w-full shrink-0 place-items-center" wire:key="slide-{{ $image->id }}"
                                role="group" aria-roledescription="{{ __('slide') }}" aria-label="{{ ($n + 1).' / '.$count }}"
                                x-bind:aria-hidden="i !== {{ $n }}">
                                <img src="{{ $image->url() }}" alt="{{ __('Photo :n of :count', ['n' => $n + 1, 'count' => $count]) }}"
                                    @if ($n > 0) loading="lazy" @endif decoding="async" draggable="false"
                                    class="max-h-full max-w-full object-contain">
                            </div>
                        @endforeach
                    </div>

                    @if ($count > 1)
                        <span class="t-num pointer-events-none absolute top-3 right-3 bg-black/60 px-2 py-1 text-xs text-white" aria-live="polite" x-text="(i + 1) + '/' + n">1/{{ $count }}</span>

                        <button type="button" x-on:click="go(i - 1)" aria-label="{{ __('Previous photo') }}"
                            class="absolute top-1/2 left-3 grid h-10 w-10 -translate-y-1/2 place-items-center bg-surface-raised/85 text-ink shadow-sm transition-colors hover:bg-surface-raised">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M10 3 5 8l5 5"/></svg>
                        </button>
                        <button type="button" x-on:click="go(i + 1)" aria-label="{{ __('Next photo') }}"
                            class="absolute top-1/2 right-3 grid h-10 w-10 -translate-y-1/2 place-items-center bg-surface-raised/85 text-ink shadow-sm transition-colors hover:bg-surface-raised">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="m6 3 5 5-5 5"/></svg>
                        </button>

                        <div class="absolute inset-x-0 bottom-3 flex justify-center gap-1.5">
                            @for ($d = 0; $d < $count; $d++)
                                <button type="button" x-on:click="go({{ $d }})" aria-label="{{ __('Photo :n', ['n' => $d + 1]) }}"
                                    x-bind:aria-current="i === {{ $d }} ? 'true' : 'false'"
                                    class="h-2 w-2 rounded-full transition-all duration-200"
                                    x-bind:class="i === {{ $d }} ? 'bg-white w-4' : 'bg-white/50 hover:bg-white/80'"></button>
                            @endfor
                        </div>
                    @endif
                </div>
            @else
                <p class="border border-dashed border-line px-4 py-10 text-center text-body text-ink-muted">{{ __('This post has no photos.') }}</p>
            @endif
        </div>

        {{-- ---------------------------------------------------- details --}}
        <div class="flex min-w-0 flex-col gap-6">
            <div class="flex flex-wrap items-center gap-3">
                <x-button :variant="$viewingSaved ? 'copper' : 'ghost'" :active="null" wire:click="toggleSave({{ $viewing->id }})"
                    wire:loading.attr="disabled" wire:target="toggleSave" aria-pressed="{{ $viewingSaved ? 'true' : 'false' }}" dusk="gallery-save">
                    <svg viewBox="0 0 16 16" @class(['h-4 w-4']) fill="{{ $viewingSaved ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 2.5h8v11L8 10.5l-4 3z"/></svg>
                    {{ $viewingSaved ? __('Saved') : __('Save') }}
                </x-button>
                <span class="text-sm text-ink-muted">{{ $viewingSaved ? __('In your Saved list. Only you see it.') : __('Keep it in your Saved list.') }}</span>
            </div>

            @if ($viewing->title)
                <h3 class="border-t border-line-soft pt-5 text-lg leading-7 font-medium break-words text-ink" dusk="gallery-view-title">{{ $viewing->title }}</h3>
            @endif

            @if ($viewing->caption)
                <p class="border-t border-line-soft pt-5 text-body leading-7 break-words whitespace-pre-line text-ink">{{ $viewing->caption }}</p>
            @else
                <p class="border-t border-line-soft pt-5 text-body text-ink-muted">{{ __('No description.') }}</p>
            @endif

            <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 border-t border-line-soft pt-5 text-sm">
                <dt class="t-overline text-ink-muted">{{ __('Post date') }}</dt>
                <dd class="t-num text-ink-soft">{{ $viewing->posted_at?->format('d/m/Y') }}</dd>
                @if ($canManage)
                    <dt class="t-overline text-ink-muted">{{ __('Stays') }}</dt>
                    <dd class="t-num text-ink-soft" dusk="gallery-view-keep">{{ match (true) {
                        $viewing->show_until === null => __('Lifetime'),
                        $viewing->isEnded() => __('Ended on :date', ['date' => $viewing->show_until->format('d/m/Y')]),
                        default => __('Until :date', ['date' => $viewing->show_until->format('d/m/Y')]),
                    } }}</dd>
                @endif
                @if ($poster)
                    <dt class="t-overline text-ink-muted">{{ __('Posted by') }}</dt>
                    <dd class="text-ink-soft">{{ $poster->name }}</dd>
                @endif
            </dl>
        </div>
    </div>

    @if ($canManage)
        <x-slot:footer>
            <div class="flex w-full flex-wrap items-center gap-3">
                <x-button variant="ghost" wire:click="edit({{ $viewing->id }})" wire:loading.attr="disabled" wire:target="edit" dusk="gallery-edit">{{ __('Edit') }}</x-button>
                <x-button variant="ghost" wire:click="closeViewer">{{ __('Cancel') }}</x-button>
                {{-- Remove sits at the far end, red and named. --}}
                <x-button variant="ghost-danger" class="sm:ml-auto" wire:click="askRemove({{ $viewing->id }})" dusk="gallery-remove">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg>
                    {{ __('Remove post') }}
                </x-button>
            </div>
        </x-slot:footer>
    @endif
</x-drawer>
