{{--
 | Front desk -> Gallery (docs/design/gallery-plan.md 3, 7).
 | A square grid of the school's posts, newest first, with the compact
 | filter row on top. A tile opens the post in a drawer (gallery-viewer);
 | New post and Edit share one drawer (gallery-form); Remove asks the app's
 | own confirm box.
--}}
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Gallery')"
        :subtitle="__('Photos and videos from school life. Every post shows on the app for parents, students and staff. Save a post to find it again under Saved.')"
    >
        @if ($canManage)
            <x-slot:actions>
                <x-button wire:click="create" wire:loading.attr="disabled" wire:target="create" dusk="gallery-new">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>
                    {{ __('New post') }}
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- Filters: one wrapping row (dates sm:w-44, search sm:w-64), then All / Saved. --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44" wire:key="gallery-from-{{ $from }}">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44" wire:key="gallery-to-{{ $to }}">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" wire:model.live="to" />
            </div>
            <div class="w-full sm:w-64">
                <x-form.field name="search" type="search" :label="__('Search')" :placeholder="__('Words in the description')"
                    wire:model.live.debounce.400ms="search" />
            </div>
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-4">
            <div class="inline-flex border border-line bg-surface-raised" role="tablist" aria-label="{{ __('Show') }}">
                @php
                    // Lifetime and Ended are for who may post; everybody has All posts and Saved.
                    $tabs = ['all' => [__('All posts'), 'showSaved(false)', ! $savedOnly && $showing === 'showing']]
                        + ($canManage ? [
                            'lifetime' => [__('Lifetime'), "showOnly('lifetime')", ! $savedOnly && $showing === 'lifetime'],
                            'ended' => [__('Ended'), "showOnly('ended')", ! $savedOnly && $showing === 'ended'],
                        ] : [])
                        + ['saved' => [__('Saved'), 'showSaved(true)', $savedOnly]];
                @endphp
                @foreach ($tabs as $tab => [$label, $click, $active])
                    <button type="button" role="tab" wire:click="{{ $click }}"
                        aria-selected="{{ $active ? 'true' : 'false' }}"
                        dusk="gallery-tab-{{ $tab }}"
                        @class([
                            'flex items-center gap-2 px-3 py-2 text-sm font-medium transition-colors duration-200 sm:px-4',
                            'bg-ink text-ink-invert' => $active,
                            'text-ink-soft hover:bg-surface-tint hover:text-ink' => ! $active,
                        ])>
                        @if ($tab === 'saved')
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M4 2.5h8v11L8 10.5l-4 3z"/></svg>
                        @endif
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <p class="t-num text-sm text-ink-muted" role="status">
                    <span wire:loading.remove wire:target="from,to,search,showSaved,showOnly">
                        {{ trans_choice('{0}No posts|{1}1 post|[2,*]:count posts', $total, ['count' => number_format($total)]) }}
                    </span>
                    <span wire:loading wire:target="from,to,search,showSaved,showOnly">{{ __('Loading…') }}</span>
                </p>
                @if ($filtered)
                    <button type="button" wire:click="clearFilters" class="t-label text-sm text-copper-text hover:underline">{{ __('Clear filters') }}</button>
                @endif
            </div>
        </div>
    </x-card>

    {{-- The grid: square tiles, three across on a phone like Instagram. --}}
    @if ($posts->isEmpty())
        <div class="flex flex-col items-center gap-4 border border-dashed border-line bg-surface-raised px-6 py-14 text-center" dusk="gallery-empty">
            <span class="grid h-14 w-14 place-items-center border border-line bg-surface-sunk text-ink-muted" aria-hidden="true">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-7 w-7"><rect x="2.5" y="3.5" width="15" height="13"/><circle cx="7" cy="8" r="1.5"/><path d="m2.5 14.5 4.5-4 3.5 3 2.5-2 4.5 4"/></svg>
            </span>
            @if ($filtered)
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('No post matches these dates or words.') }}</p>
                <x-button size="sm" variant="ghost" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
            @elseif ($savedOnly)
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('Nothing saved yet. Open a post and press Save to keep it here.') }}</p>
                <x-button size="sm" variant="ghost" wire:click="showSaved(false)">{{ __('See all posts') }}</x-button>
            @elseif ($showing === 'ended')
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('No ended posts. A post comes here after its last day.') }}</p>
            @elseif ($showing === 'lifetime')
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('No lifetime posts. Choose “Lifetime” on a post to keep it always.') }}</p>
            @elseif ($canManage)
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('No posts yet. Share the first photos or a video from a school day.') }}</p>
                <x-button size="sm" wire:click="create">{{ __('New post') }}</x-button>
            @else
                <p class="max-w-md text-lead leading-7 text-ink-soft">{{ __('No posts yet. Photos and videos from school will show here.') }}</p>
            @endif
        </div>
    @else
        @if ($showing === 'ended')
            <p class="text-sm text-ink-muted">{{ __('These posts are over and nobody else sees them. To show one again, edit it and choose Lifetime or a later date.') }}</p>
        @elseif ($canManage && $posts->count() > 1)
            <p class="text-sm text-ink-muted">{{ __('Drag a post to change its place. The app shows the posts in this order.') }}</p>
        @endif
        <ul class="grid grid-cols-3 gap-1 sm:gap-2 md:grid-cols-4 xl:grid-cols-5" wire:loading.class="opacity-60" wire:target="from,to,search,showSaved,showOnly,movePosts" dusk="gallery-grid"
            @if ($canManage)
                {{-- Drag to reorder (resources/js/sort-grid.js): mouse, touch
                     (press and hold) and Firefox alike. --}}
                x-data="sortGrid({ method: 'movePosts' })"
            @endif
        >
            @foreach ($posts as $post)
                @php
                    $first = $post->media->first();
                    $isVideo = $post->kind === 'video';
                    $thumb = $first?->thumbUrl();
                @endphp
                <li wire:key="gallery-post-{{ $post->id }}" data-post-id="{{ $post->id }}"
                    @class(['group/tile relative', 'cursor-grab select-none [-webkit-touch-callout:none]' => $canManage])
                    @if ($canManage) data-sort-id="{{ $post->id }}" @endif
                >
                    <button type="button" wire:click="view({{ $post->id }})"
                        class="group relative block aspect-square w-full overflow-hidden bg-surface-sunk focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                        aria-label="{{ $isVideo ? __('Video') : trans_choice('{1}1 photo|[2,*]:count photos', $post->media->count(), ['count' => $post->media->count()]) }}, {{ $post->posted_at?->format('d/m/Y') }}{{ $post->caption ? ': '.\Illuminate\Support\Str::limit($post->caption, 80) : '' }}"
                        dusk="gallery-tile-{{ $post->id }}">
                        @if ($thumb)
                            <img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" draggable="false"
                                class="h-full w-full object-cover transition-transform duration-300 ease-out group-hover:scale-[1.04] motion-reduce:transition-none">
                        @elseif ($first?->isMp4())
                            {{-- No picture of it was taken (some sites do not allow it): its own first second. --}}
                            <video src="{{ $first->url() }}#t=1" muted playsinline preload="metadata" tabindex="-1" aria-hidden="true" class="pointer-events-none h-full w-full object-cover"></video>
                        @endif

                        {{-- Hover: the date and the start of the description. --}}
                        <span class="pointer-events-none absolute inset-0 flex flex-col justify-end bg-linear-to-t from-black/70 via-black/10 to-transparent p-2 text-left opacity-0 transition-opacity duration-200 group-hover:opacity-100 group-focus-visible:opacity-100 sm:p-3" aria-hidden="true">
                            <span class="t-num text-xs text-white/80">{{ $post->posted_at?->format('d M Y') }}</span>
                            @if ($post->title)
                                <span class="line-clamp-2 pt-0.5 text-sm leading-5 font-medium text-white">{{ $post->title }}</span>
                            @elseif ($post->caption)
                                <span class="line-clamp-2 pt-0.5 text-sm leading-5 text-white">{{ $post->caption }}</span>
                            @endif
                        </span>

                        @if ($isVideo)
                            <span class="pointer-events-none absolute inset-0 grid place-items-center" aria-hidden="true">
                                <span class="grid h-10 w-10 place-items-center rounded-full bg-black/60 text-white ring-1 ring-white/30 sm:h-12 sm:w-12">
                                    <svg viewBox="0 0 16 16" fill="currentColor" class="ml-0.5 h-4 w-4 sm:h-5 sm:w-5"><path d="M5 3.2v9.6L12.8 8z"/></svg>
                                </span>
                            </span>
                        @elseif ($post->isGroup())
                            <span class="pointer-events-none absolute top-1.5 right-1.5 text-white drop-shadow-[0_1px_2px_rgba(0,0,0,0.6)] sm:top-2 sm:right-2" aria-hidden="true" data-multiple>
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4 sm:h-5 sm:w-5"><rect x="6.5" y="2.5" width="11" height="11"/><path d="M13.5 13.5v4h-11v-11h4"/></svg>
                            </span>
                        @endif

                        @if ($post->is_saved)
                            <span class="pointer-events-none absolute top-1.5 left-1.5 text-white drop-shadow-[0_1px_2px_rgba(0,0,0,0.6)] sm:top-2 sm:left-2" aria-hidden="true" data-saved>
                                <svg viewBox="0 0 16 16" fill="currentColor" class="h-3.5 w-3.5 sm:h-4 sm:w-4"><path d="M4 2.5h8v11L8 10.5l-4 3z"/></svg>
                            </span>
                        @endif

                        @if ($canManage && $post->show_until)
                            <span class="t-num pointer-events-none absolute bottom-1.5 left-1.5 bg-black/65 px-1.5 py-0.5 text-xs text-white sm:bottom-2 sm:left-2 lg:group-hover:opacity-0" data-show-until>{{ $post->isEnded()
                                ? __('Ended :date', ['date' => $post->show_until->format('d M')])
                                : __('Till :date', ['date' => $post->show_until->format('d M')]) }}</span>
                        @endif
                    </button>

                    @if ($canManage)
                        {{-- Edit and Remove right on the tile (always shown on a
                             touch screen, on hover with a mouse). --}}
                        <div data-sort-ignore class="absolute right-1 bottom-1 flex gap-1 opacity-100 transition-opacity duration-200 sm:right-2 sm:bottom-2 lg:opacity-0 lg:group-hover/tile:opacity-100 lg:focus-within:opacity-100">
                            <button type="button" wire:click="edit({{ $post->id }})"
                                class="grid h-8 w-8 place-items-center bg-white/90 text-ink shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-copper"
                                aria-label="{{ __('Edit post') }}" title="{{ __('Edit') }}" dusk="gallery-tile-edit-{{ $post->id }}">
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M10.5 2.5l3 3L6 13H3v-3z"/></svg>
                            </button>
                            <button type="button" wire:click="askRemove({{ $post->id }})"
                                class="grid h-8 w-8 place-items-center bg-white/90 text-error shadow-sm hover:bg-white focus-visible:outline-2 focus-visible:outline-error"
                                aria-label="{{ __('Remove post') }}" title="{{ __('Remove') }}" dusk="gallery-tile-remove-{{ $post->id }}">
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M3 4.5h10M6.5 4.5V3h3v1.5M4.5 4.5l.5 8.5h6l.5-8.5"/></svg>
                            </button>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>

        {{-- More as the foot of the grid comes into view; the button for
             anybody whose browser does not scroll it in. --}}
        @if ($hasMore)
            <div class="flex justify-center" x-data x-intersect.margin.400px="$wire.loadMore()" wire:key="gallery-more-{{ $limit }}">
                <x-button variant="ghost" wire:click="loadMore" wire:loading.attr="disabled" wire:target="loadMore" dusk="gallery-more">
                    <span wire:loading.remove wire:target="loadMore">{{ __('Load more') }}</span>
                    <span wire:loading wire:target="loadMore">{{ __('Loading…') }}</span>
                </x-button>
            </div>
        @elseif ($total > 12)
            <p class="text-center text-sm text-ink-muted">{{ __('That is every post.') }}</p>
        @endif
    @endif

    @if ($viewing && $editingId === null)
        @include('livewire.communication.gallery-viewer')
    @endif

    @if ($editingId !== null && $canManage)
        @include('livewire.communication.gallery-form')
    @endif

    @if ($removingId)
        <x-confirm
            :title="__('Remove this post?')"
            :body="__('It goes from the Gallery on the website and on the app, and from everybody’s Saved list.')"
            :confirm="__('Remove post')"
            action="confirmRemove"
            cancel="cancelRemove"
            center
        />
    @endif
</div>
