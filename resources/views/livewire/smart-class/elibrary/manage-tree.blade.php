{{--
 | Manage E-library's folder tree (E15.1), drawn by Alpine from the tree the
 | server sent (resources/js/elibrary-explorer.js). Shown in the left pane on
 | a wide screen and in the Folders drawer below 1024 px - one partial, so
 | both look and work the same. Lives inside wire:ignore: Livewire never
 | redraws it; the elibrary-tree event does.
--}}
<div class="flex min-h-0 flex-col" role="tree" aria-label="{{ __('Folders') }}" x-on:keydown="keydown($event)" dusk="elibrary-tree">
    <template x-for="row in rows" :key="row.k">
        <div role="treeitem"
            :data-key="row.k"
            :aria-level="row.level"
            :aria-selected="row.k === selectedKey ? 'true' : 'false'"
            :aria-expanded="hasKids(row.n) && row.k !== 'top' ? String(isOpen(row.k)) : null"
            :aria-busy="row.n.loading ? 'true' : null"
            :tabindex="row.k === tabKey ? 0 : -1"
            x-on:click="choose(row)"
            x-on:focus="focusKey = row.k"
            :style="{ paddingLeft: ((row.level - 1) * 18 + 4) + 'px' }"
            class="flex min-h-9 cursor-pointer items-center gap-1.5 border-l-[3px] pr-2 text-sm outline-none select-none focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
            :class="row.k === selectedKey
                ? 'border-l-copper bg-surface-tint font-medium text-copper-text'
                : 'border-l-transparent text-ink hover:bg-surface-sunk'">
            {{-- The arrow: only on a folder with folders inside. --}}
            <span class="flex size-6 shrink-0 items-center justify-center text-ink-muted hover:text-ink" aria-hidden="true"
                :class="hasKids(row.n) && row.k !== 'top' ? (row.n.loading ? 'animate-pulse' : '') : 'invisible'"
                x-on:click.stop="toggle(row.k)">
                <svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.6" class="size-3 transition-transform duration-150 motion-reduce:transition-none"
                    :class="isOpen(row.k) ? 'rotate-90' : ''">
                    <path d="M4.5 2.5 8 6l-3.5 3.5" />
                </svg>
            </span>

            {{-- The icon: the E-library itself, a subject's own, or a folder (open while unfolded). --}}
            <template x-if="row.k === 'top'">
                <svg viewBox="0 0 20 20" class="size-5 shrink-0 text-copper" aria-hidden="true">
                    <path fill="currentColor" opacity=".6" d="M2 3h4v14H2zM7 5h4v12H7z" />
                    <path fill="currentColor" d="m12 5.4 3.4-.9 3.1 11.7-3.4.9z" />
                </svg>
            </template>
            {{-- A subject: its logo, or the flat book in its paints (as <x-elibrary.subject-icon> draws it). --}}
            <template x-if="row.n.icon && row.n.icon.src">
                <img :src="row.n.icon.src" alt="" aria-hidden="true" loading="lazy" decoding="async" class="size-5 shrink-0 object-contain">
            </template>
            <template x-if="row.n.icon && ! row.n.icon.src">
                <svg viewBox="0 0 {{ \App\Services\SmartClass\SubjectIcons::GRID }} {{ \App\Services\SmartClass\SubjectIcons::GRID }}" class="size-5 shrink-0" aria-hidden="true" focusable="false">
                    @foreach (\App\Services\SmartClass\SubjectIcons::SHAPES as [$x, $y, $w, $h, $kind])
                        <rect x="{{ $x }}" y="{{ $y }}" width="{{ $w }}" height="{{ $h }}"
                            @if ($kind === 'paper') style="fill: {{ \App\Services\SmartClass\SubjectIcons::PAPER }}" @else :style="'fill: ' + row.n.icon.{{ $kind }}" @endif />
                    @endforeach
                </svg>
            </template>
            <template x-if="row.k !== 'top' && ! row.n.icon">
                <span class="flex shrink-0 text-copper" aria-hidden="true">
                    <svg viewBox="0 0 20 20" class="size-5" x-show="! isOpen(row.k) || ! hasKids(row.n)">
                        <path fill="currentColor" opacity=".7" d="M2 4h6l2 2h8v10H2z" />
                        <path fill="currentColor" d="M2 8h16v8H2z" />
                    </svg>
                    <svg viewBox="0 0 20 20" class="size-5" x-show="isOpen(row.k) && hasKids(row.n)">
                        <path fill="currentColor" opacity=".55" d="M2 4h6l2 2h7v3H2z" />
                        <path fill="currentColor" d="M4.5 9H19l-2.5 7H2z" />
                    </svg>
                </span>
            </template>

            <span class="min-w-0 flex-1 truncate" :title="row.k === 'top' ? null : row.n.name"
                x-text="row.k === 'top' ? @js(__('E-library')) : row.n.name"></span>

            <template x-if="! row.n.on">
                <span class="t-label shrink-0 bg-surface-sunk px-1 text-xs text-ink-muted">{{ __('Hidden') }}</span>
            </template>
            <span class="t-num shrink-0 text-xs text-ink-muted" x-show="row.n.pdfs > 0" x-text="row.n.pdfs"
                :title="row.n.pdfs === 1 ? @js(__('1 PDF inside')) : @js(__(':count PDFs inside')).replace(':count', row.n.pdfs)"></span>
        </div>
    </template>

    <p class="px-3 py-4 text-sm text-ink-muted" x-show="searching && matchCount === 0" x-cloak role="status">
        {{ __('No folder has these words in its name.') }}
    </p>
    <p class="px-3 py-4 text-sm text-ink-muted" x-show="! searching && nodes.length === 0" x-cloak>
        {{ __('No folders yet.') }}
    </p>
</div>
