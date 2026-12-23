{{--
 | One book (made from a book zip) in the open folder of Manage E-library
 | (elibrary-flipbook-plan.md 5.2). A "Book" badge, where it stands -
 | Uploading, Check contents, Ready - and what can be done in that state.
 | A book is read in the mobile app only, so there is no Open here.
 |
 | $book   the Document (format book)
 | $grid, $status, $names, $loop, $bookMissing   from manage-list / Manage
--}}
@use('App\Livewire\SmartClass\Elibrary\Manage')
@use('App\Models\SmartClass\Document')

@php
    // Pages still to come - a new book, or the next part of a ready one: Continue upload.
    $missing = (int) ($bookMissing[$book->id] ?? 0);
    $state = $missing > 0 ? Document::BOOK_UPLOADING : $book->book_status;
    $stateWord = match ($state) {
        Document::BOOK_UPLOADING => __('Uploading'),
        Document::BOOK_REVIEW => __('Check contents'),
        default => __('Ready'),
    };
    $stateBadge = match ($state) {
        Document::BOOK_UPLOADING, Document::BOOK_REVIEW => '<span class="t-label inline-flex bg-warning-fill px-1.5 py-0.5 text-xs text-warning">'.e($stateWord).'</span>',
        default => $status($book->is_active),
    };
    $pages = $book->page_count ? trans_choice('{1}1 page|[2,*]:count pages', $book->page_count, ['count' => $book->page_count]) : null;
    $about = collect([
        collect([$book->author, $book->language])->filter()->implode(' · '),
        $book->isWholeBook() ? __('On the book itself') : null,
        __('For :who', ['who' => Manage::readersOf($book)->implode(', ')]),
        __('Uploaded by :name on :date', ['name' => $names[$book->uploaded_by] ?? __('Unknown'), 'date' => $book->created_at?->format('d/m/Y')]),
    ])->filter()->implode(' · ');
    $ready = $state === Document::BOOK_READY;
    $readyNow = $book->book_status === Document::BOOK_READY;

    $actions = [
        $state === Document::BOOK_UPLOADING ? ['label' => __('Continue upload'), 'click' => 'continueBook('.$book->id.')', 'dusk' => 'continue-book-'.$book->id] : null,
        $state === Document::BOOK_REVIEW ? ['label' => __('Check contents'), 'click' => 'checkContents('.$book->id.')', 'dusk' => 'check-book-'.$book->id] : null,
        ['label' => __('Edit details'), 'click' => 'editDocument('.$book->id.')', 'dusk' => 'edit-book-'.$book->id],
        $readyNow ? ['label' => __('Edit contents'), 'click' => 'checkContents('.$book->id.')', 'dusk' => 'contents-book-'.$book->id] : null,
        $state !== Document::BOOK_UPLOADING ? ['label' => __('Add pages'), 'click' => 'addBookPages('.$book->id.')', 'dusk' => 'part-book-'.$book->id] : null,
        $loop->first ? null : ['label' => __('Move up'), 'click' => 'moveDocument('.$book->id.', -1)', 'dusk' => 'up-book-'.$book->id],
        $loop->last ? null : ['label' => __('Move down'), 'click' => 'moveDocument('.$book->id.', 1)', 'dusk' => 'down-book-'.$book->id],
        $readyNow ? ['label' => $book->is_active ? __('Hide from readers') : __('Show to readers'), 'click' => 'toggleActive('.$book->id.')', 'dusk' => 'toggle-book-'.$book->id] : null,
        ['label' => __('Remove'), 'click' => 'removeDocument('.$book->id.')', 'danger' => true, 'dusk' => 'remove-book-'.$book->id,
            'confirm' => __('Remove the flip book “:title”? Readers will no longer see it.', ['title' => $book->title])],
    ];
@endphp

<div role="row" wire:key="book-{{ $book->id }}" dusk="book-{{ $book->id }}"
    class="{{ $grid }} border-b border-line-soft px-3 py-2 transition-colors duration-150 hover:bg-surface-sunk lg:px-4">
    <div role="cell" class="flex min-w-0 items-center gap-3 py-1">
        @if ($book->cover_path)
            <img src="{{ route('smartclass.elibrary.manage.cover', $book->id) }}" alt="" loading="lazy"
                class="h-10 w-8 shrink-0 border border-line object-cover">
        @else
            <span class="flex h-10 w-8 shrink-0 items-end justify-center border border-line-strong bg-surface-sunk pb-1" aria-hidden="true">
                <span class="t-label bg-ink px-0.5 text-center text-[0.5625rem] leading-3 text-ink-invert">{{ __('Flip book') }}</span>
            </span>
        @endif
        <span class="flex min-w-0 flex-col gap-0.5">
            <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                <span class="text-body font-medium break-words text-ink">{{ $book->title }}</span>
                <span class="t-label inline-flex border border-line-strong px-1.5 py-0.5 text-xs text-ink-soft" dusk="book-badge-{{ $book->id }}">{{ __('Flip book') }}</span>
                <span class="t-label inline-flex px-1.5 py-0.5 text-xs text-ink-muted">{{ __('App only') }}</span>
            </span>
            <span class="t-num text-sm text-ink-muted xl:hidden">
                {{ collect([$pages, $stateWord, $missing > 0 ? trans_choice('{1}1 page to send|[2,*]:count pages to send', $missing, ['count' => $missing]) : null])->filter()->implode(' · ') }}
                @if ($ready && ! $book->is_active)· <span class="text-ink-soft">{{ __('Hidden') }}</span>@endif
            </span>
            <span class="text-sm break-words text-ink-muted">{{ $about }}</span>
            @if ($state === Document::BOOK_UPLOADING)
                <span class="pt-1">
                    <x-button size="sm" variant="copper" wire:click="continueBook({{ $book->id }})" dusk="continue-upload-{{ $book->id }}">{{ __('Continue upload') }}</x-button>
                </span>
            @elseif ($state === Document::BOOK_REVIEW)
                <span class="pt-1">
                    <x-button size="sm" variant="copper" wire:click="checkContents({{ $book->id }})" dusk="check-contents-{{ $book->id }}">{{ __('Check contents') }}</x-button>
                </span>
            @endif
        </span>
    </div>
    <span role="cell" class="hidden text-sm text-ink-soft xl:block">{{ __('Flip book') }}</span>
    <span role="cell" class="t-num hidden text-sm whitespace-nowrap text-ink-soft xl:block">{{ $pages }}</span>
    <span role="cell" class="hidden xl:block" dusk="book-status-{{ $book->id }}">{!! $stateBadge !!}</span>
    <span role="cell" class="flex justify-end">
        <x-row-actions dots menu :label="__('More for :name', ['name' => $book->title])" dusk="menu-book-{{ $book->id }}" :actions="$actions" />
    </span>
</div>
