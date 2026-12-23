{{--
 | Smart class -> Manage E-library (smart-class-elibrary-plan.md 3.3, 9.2;
 | E15.1), laid out like a file explorer. Classes, subjects, chapters and
 | topics are folders; PDFs are the files.
 |
 | 1024 px and up: tabs, then an address bar (Up, the path, search), a
 | toolbar that follows the open folder, the folder tree on the left (own
 | scroll) and the open folder's contents on the right.
 | Below 1024 px: no side tree - Back + the path, the open folder's contents,
 | a Folders button that brings the tree up in a drawer, and the main action
 | held at the bottom of the screen.
 |
 | The tree is Alpine's (elibrary-explorer.js, manage-tree); the rest is
 | Livewire's. Every form is a drawer (manage-drawers).
--}}
@php
    $general = $tab === 'general';
    $type = $current['type'] ?? null;
    $may = fn (?string $t) => $t === null || in_array($t, ['class', 'subject'], true) ? $canLists : $canContent;
    $method = fn (string $verb, string $t) => $verb.ucfirst($t);

    // The new-folder action of the open folder.
    $newFolder = match ($type) {
        null => $canLists ? ($general ? ['addSubject', __('New book'), __('Add the first book')] : ['addClass', __('New class'), __('Add the first class')]) : null,
        'class' => $canLists ? ['addSubject', __('New book'), __('Add the first book')] : null,
        'subject' => $canContent ? ['addChapter', __('New chapter'), __('Add the first chapter')] : null,
        'chapter' => $canContent ? ['addTopic', __('New topic'), __('Add the first topic')] : null,
        default => null,
    };
    // PDFs go on a topic, a chapter or a general subject; a book zip also on a class subject itself (Whole book).
    $canUpload = $canUploadPdf;
    $canSelf = $type !== null && $may($type);
    $blocked = $current === null ? null : \App\Livewire\SmartClass\Elibrary\Manage::blockedBy($current, app(\App\Services\SmartClass\SmartClassSubjects::class));
    $questions = [
        'class' => __('Remove the class “:name”? It leaves the E-library list.', ['name' => $current['name'] ?? '']),
        'subject' => __('Remove the book “:name”? It leaves the E-library list.', ['name' => $current['name'] ?? '']),
        'chapter' => __('Remove the chapter “:name”?', ['name' => $current['name'] ?? '']),
        'topic' => __('Remove the topic “:name”?', ['name' => $current['name'] ?? '']),
    ];

    $folderCount = count($folders);
    $bookCount = $docs?->filter(fn ($d) => $d->isBook())->count() ?? 0;
    $pdfCount = ($docs?->count() ?? 0) - $bookCount;
    $isEmpty = $folderCount === 0 && $pdfCount === 0 && $bookCount === 0;
    $stopsHere = $type === 'subject' && ! $canContent;
    $topName = __('E-library');
@endphp

<div class="flex flex-col gap-6" x-data="elibraryExplorer" x-on:elibrary-tree.window="setTree($event.detail.tree)">
    {{-- "Saving the PDFs…" while Upload saves them (the upload box shows its own progress bar before that). --}}
    <x-busy-overlay :targets="['saveUpload' => __('Saving the PDFs…')]" />

    @if ($tree !== null)
        <script type="application/json" data-elibrary-tree>@json($tree)</script>
    @endif

    <x-page-header
        :title="__('Manage E-library')"
        :subtitle="$general
            ? __('General books like Novel or Story book have no class. Every book, chapter and topic is a folder. PDFs and flip book zips can go on the book itself, on a chapter or on a topic.')
            : __('Every class, book, chapter and topic is a folder. Open a chapter or a topic to upload its PDFs. A flip book zip can also go on the book itself.')"
    />

    @if ($canClass && $canGeneral)
        <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Kind of book') }}">
            @foreach (['class' => __('Class books'), 'general' => __('General books')] as $key => $label)
                <button type="button" role="tab" dusk="tab-{{ $key }}"
                    aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                    wire:click="$set('tab', '{{ $key }}')"
                    @class([
                        't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                        'border-copper text-copper-text' => $tab === $key,
                        'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                    ])>{{ $label }}</button>
            @endforeach
        </div>
    @endif

    <section class="flex min-w-0 flex-col border border-line bg-surface-raised" aria-label="{{ __('E-library folders') }}">
        {{-- Address bar: Up (Back on a phone), where we are, search. --}}
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line px-2 py-2 lg:flex-nowrap lg:px-3">
            <button type="button" wire:click="openUp" @disabled($type === null) dusk="go-up"
                class="flex size-10 shrink-0 items-center justify-center text-ink transition-colors duration-150 hover:bg-surface-tint hover:text-copper-text disabled:opacity-30 disabled:hover:bg-transparent"
                aria-label="{{ __('Back to the folder above') }}" title="{{ __('Back to the folder above') }}">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="size-5" aria-hidden="true">
                    <path d="M16 10H4m5-5-5 5 5 5" class="lg:hidden" />
                    <path d="M10 16V4m-5 5 5-5 5 5" class="hidden lg:block" />
                </svg>
            </button>

            <nav aria-label="{{ __('Where you are') }}" dusk="address-bar"
                class="flex min-w-0 flex-1 items-center gap-2 lg:min-h-10 lg:border lg:border-line lg:bg-surface lg:px-3">
                <svg viewBox="0 0 20 20" class="hidden size-4 shrink-0 text-copper lg:block" aria-hidden="true">
                    <path fill="currentColor" opacity=".7" d="M2 4h6l2 2h8v10H2z" /><path fill="currentColor" d="M2 8h16v8H2z" />
                </svg>
                <ol class="flex min-w-0 flex-wrap items-center gap-x-1 gap-y-0.5 py-1 text-sm">
                    <li class="flex items-center">
                        @if ($type === null)
                            <span class="font-medium text-ink" aria-current="location">{{ $topName }}</span>
                        @else
                            <button type="button" wire:click="openTop" class="text-ink-soft hover:text-copper-text hover:underline" dusk="crumb-top">{{ $topName }}</button>
                        @endif
                    </li>
                    @foreach ($path as $node)
                        <li class="flex min-w-0 items-center gap-x-1">
                            <svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" class="size-3 shrink-0 text-ink-muted" aria-hidden="true"><path d="M4.5 2.5 8 6l-3.5 3.5" /></svg>
                            @if ($loop->last)
                                <span class="font-medium break-words text-ink" aria-current="location">{{ $node['name'] }}</span>
                            @else
                                <button type="button" wire:click="open('{{ $node['type'] }}', {{ $node['id'] }})" dusk="crumb-{{ $node['k'] }}"
                                    class="text-left break-words text-ink-soft hover:text-copper-text hover:underline">{{ $node['name'] }}</button>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </nav>

            <div class="relative hidden w-72 shrink-0 lg:block" wire:ignore>
                <label for="elibrary-search" class="sr-only">{{ __('Search folders by name') }}</label>
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="pointer-events-none absolute top-1/2 left-0 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true">
                    <circle cx="8.5" cy="8.5" r="5.5" /><path d="m13 13 4 4" />
                </svg>
                <input id="elibrary-search" type="search" x-model="query" autocomplete="off" dusk="tree-search"
                    x-on:keydown.escape="query = ''"
                    placeholder="{{ __('Search folders') }}" class="u-input w-full pl-6" />
            </div>
        </div>

        {{-- Toolbar (1024 px and up): what can be done in the open folder. --}}
        <div class="hidden flex-wrap items-center gap-2 border-b border-line px-3 py-2 lg:flex" role="toolbar" aria-label="{{ __('Folder actions') }}" dusk="toolbar">
            @if ($newFolder)
                <x-button size="sm" :variant="$canUpload || $canUploadBook ? 'ghost' : 'primary'" wire:click="{{ $newFolder[0] }}" dusk="new-folder">{{ $newFolder[1] }}</x-button>
            @endif
            @if ($canUpload)
                <x-button size="sm" wire:click="startUpload" dusk="upload-pdf">{{ __('Upload PDF') }}</x-button>
            @endif
            @if ($canUploadBook)
                <x-button size="sm" :variant="$canUpload ? 'copper' : 'primary'" wire:click="startBook" dusk="upload-book">{{ __('Upload flip book zip') }}</x-button>
            @endif
            @if ($canUpload)
                <x-button size="sm" variant="ghost" wire:click="uploadSettings" dusk="upload-settings">{{ __('Upload settings') }}</x-button>
            @endif
            @if ($canSelf)
                @if ($newFolder || $canUpload || $canUploadBook)
                    <span class="mx-1 h-6 border-l border-line" aria-hidden="true"></span>
                @endif
                <x-button size="sm" variant="ghost" wire:click="{{ $method('edit', $type) }}({{ $current['id'] }})" dusk="edit-open">{{ __('Edit') }}</x-button>
                {{-- Something still inside: no question - the "no" (and what to remove first) comes straight back. --}}
                @if ($blocked === null)
                    <x-button size="sm" variant="ghost-danger" wire:click="{{ $method('remove', $type) }}({{ $current['id'] }})"
                        wire:confirm="{{ $questions[$type] }}" data-confirm-danger data-confirm-label="{{ __('Remove') }}" dusk="remove-open">{{ __('Remove') }}</x-button>
                @else
                    <x-button size="sm" variant="ghost-danger" wire:click="{{ $method('remove', $type) }}({{ $current['id'] }})" dusk="remove-open">{{ __('Remove') }}</x-button>
                @endif
            @endif
            <p class="t-num ml-auto text-sm text-ink-muted" role="status">
                {{ collect([
                    $folderCount > 0 ? trans_choice('{1}1 folder|[2,*]:count folders', $folderCount, ['count' => $folderCount]) : null,
                    $docs !== null && ($canUpload || $pdfCount > 0) ? trans_choice('{0}no PDFs|{1}1 PDF|[2,*]:count PDFs', $pdfCount, ['count' => $pdfCount]) : null,
                    $bookCount > 0 ? trans_choice('{1}1 flip book|[2,*]:count flip books', $bookCount, ['count' => $bookCount]) : null,
                ])->filter()->implode(' · ') }}
            </p>
        </div>

        <div class="grid min-w-0 grid-cols-1 lg:grid-cols-[18.75rem_minmax(0,1fr)]">
            {{-- The tree (1024 px and up). --}}
            <div class="hidden border-r border-line lg:block">
                <div class="sticky top-(--navbar-height) max-h-[calc(100vh-var(--navbar-height))] overflow-y-auto overscroll-contain py-2" wire:ignore>
                    @include('livewire.smart-class.elibrary.manage-tree')
                </div>
            </div>

            <div class="flex min-w-0 flex-col">
                {{-- Below 1024 px: the open folder's name, its own menu, and Folders. --}}
                <div class="flex items-center gap-2 border-b border-line px-3 py-2 lg:hidden">
                    <h2 class="min-w-0 flex-1 text-lg leading-6 font-medium break-words text-ink">{{ $current['name'] ?? $topName }}</h2>
                    @if ($canSelf)
                        <x-row-actions dots menu :label="__('More for :name', ['name' => $current['name']])" dusk="menu-open" :actions="[
                            ['label' => __('Edit'), 'click' => $method('edit', $type).'('.$current['id'].')'],
                            ['label' => $current['on'] ? __('Hide from readers') : __('Show to readers'), 'click' => $method('toggle', $type).'('.$current['id'].')'],
                            ['label' => __('Remove'), 'click' => $method('remove', $type).'('.$current['id'].')', 'danger' => true,
                                'confirm' => $blocked === null ? $questions[$type] : null],
                        ]" />
                    @endif
                    <x-button size="sm" variant="ghost" x-on:click="foldersOpen = true" dusk="open-folders">{{ __('Folders') }}</x-button>
                </div>

                @if ($stopsHere)
                    @include('livewire.smart-class.elibrary.manage-empty', [
                        'title' => __('Chapters and PDFs'),
                        'body' => __('You can add and change classes and books here. Chapters, topics and PDFs need the tick for managing this kind of book.'),
                    ])
                @elseif ($isEmpty)
                    @php
                        $emptyBody = match ($type) {
                            null => $general
                                ? ($canLists ? __('No general book yet. Add one, like Novel or Story book.') : __('No book yet. Ask the office to add them.'))
                                : ($canLists ? __('No class yet. Add the first one, like Class V.') : __('No class yet. Ask the office to add the E-library classes.')),
                            'class' => $canLists ? __('No book in this class yet. Add one, like Mathematics.') : __('No book yet. Ask the office to add them.'),
                            'subject' => $general ? __('Nothing here yet. Upload PDFs straight into this book, or add chapters first.') : __('No chapter yet. Add the first chapter, then its topics and PDFs.'),
                            'chapter' => __('Nothing here yet. Upload PDFs for the whole chapter, or add topics first.'),
                            default => __('No PDF here yet. Upload the first one.'),
                        };
                    @endphp
                    @include('livewire.smart-class.elibrary.manage-empty', [
                        'title' => __('This folder is empty'),
                        'body' => $emptyBody,
                        'primary' => $canUpload ? ['startUpload', __('Upload the first PDF')] : ($newFolder ? [$newFolder[0], $newFolder[2]] : null),
                        'secondary' => $canUploadBook ? ['startBook', __('Upload flip book zip')] : ($canUpload && $newFolder ? [$newFolder[0], $newFolder[1]] : null),
                    ])
                @else
                    @include('livewire.smart-class.elibrary.manage-list')
                @endif

                {{-- Below 1024 px: the main action, always in reach. --}}
                @if ($newFolder || $canUpload || $canUploadBook)
                    {{-- pr-20 keeps the buttons clear of the round chat button in the corner; three buttons wrap to two lines. --}}
                    <div class="sticky bottom-0 z-10 flex flex-wrap gap-2 border-t border-line bg-surface-raised py-3 pr-20 pl-3 lg:hidden">
                        @if ($newFolder)
                            <x-button :variant="$canUpload || $canUploadBook ? 'ghost' : 'primary'" class="min-w-32 flex-1" wire:click="{{ $newFolder[0] }}" dusk="new-folder-phone">{{ $newFolder[1] }}</x-button>
                        @endif
                        @if ($canUpload)
                            <x-button class="min-w-32 flex-1" wire:click="startUpload" dusk="upload-pdf-phone">{{ __('Upload PDF') }}</x-button>
                        @endif
                        @if ($canUploadBook)
                            <x-button :variant="$canUpload ? 'copper' : 'primary'" class="min-w-32 flex-1" wire:click="startBook" dusk="upload-book-phone">{{ __('Upload flip book zip') }}</x-button>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </section>

    {{-- Below 1024 px: the tree in a drawer, to jump anywhere. --}}
    <div wire:ignore class="lg:hidden">
        <template x-if="foldersOpen">
            <x-drawer on-close="foldersOpen = false" :label="__('Folders')">
                <x-slot:header>
                    <p class="t-overline text-ink-muted">{{ __('Jump to a folder') }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Folders') }}</h2>
                </x-slot:header>

                <div class="relative">
                    <label for="elibrary-search-phone" class="sr-only">{{ __('Search folders by name') }}</label>
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="pointer-events-none absolute top-1/2 left-0 size-4 -translate-y-1/2 text-ink-muted" aria-hidden="true">
                        <circle cx="8.5" cy="8.5" r="5.5" /><path d="m13 13 4 4" />
                    </svg>
                    <input id="elibrary-search-phone" type="search" x-model="query" autocomplete="off"
                        placeholder="{{ __('Search folders') }}" class="u-input w-full pl-6" />
                </div>
                <div class="-mx-6">
                    @include('livewire.smart-class.elibrary.manage-tree')
                </div>

                <x-slot:footer>
                    <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
                </x-slot:footer>
            </x-drawer>
        </template>
    </div>

    @include('livewire.smart-class.elibrary.manage-drawers')
    @include('livewire.smart-class.elibrary.manage-book-drawers')
</div>
