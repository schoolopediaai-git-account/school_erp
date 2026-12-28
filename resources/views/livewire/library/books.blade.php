{{--
 | Books (L-09) and the sticker chooser (L-11).
 |
 | The current library's books as one card: filters, the table, the pages.
 | One drawer over it - a book and its copies, the add / edit form, or the
 | sticker chooser. Removing asks in the app's own dialog.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Books')"
        :subtitle="__('All the books in this library. Click a book to see its copies and their book numbers.')"
    >
        <x-slot:actions>
            {{-- The header keeps its actions from shrinking; held to a width here,
                 they wrap onto a second line on a tablet instead of running off. --}}
            <div class="flex flex-wrap items-center gap-3 sm:max-w-[34rem] sm:justify-end 2xl:max-w-none">
                <livewire:library.library-switcher />
                @if ($library)
                    @if ($hasBooks)
                        <x-button variant="ghost" wire:click="openStickers" wire:loading.attr="disabled" wire:target="openStickers" dusk="open-stickers">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 3v10M5 3v10M7 3v10M10 3v10M12 3v10M13.5 3v10"/></svg>
                            {{ __('Print stickers') }}
                        </x-button>
                    @endif
                    @can('library.books:add')
                        <x-button variant="ghost" href="{{ route('library.import') }}" wire:navigate dusk="import-books">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 10.5v-8M4.5 6 8 2.5 11.5 6M2.5 13.5h11"/></svg>
                            {{ __('Add books from Excel') }}
                        </x-button>
                        <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding" dusk="add-book">{{ __('Add book') }}</x-button>
                    @endcan
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <p class="text-body leading-6 text-ink-soft">{{ __('There is no library for you yet. Ask the admin to add one on the Library setup page.') }}</p>
        </x-card>
    @elseif (! $hasBooks)
        {{-- A new library: the quickest way in is the school's own list. --}}
        <x-card :title="__('No books yet')" tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-6">
                <ol class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="flex gap-3"><span class="t-num text-copper-text">1</span><span>{{ __('Download the sample Excel file. Type your books into it, or paste your old list.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">2</span><span>{{ __('Upload the file. We check every line and show you any mistakes before saving.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">3</span><span>{{ __('Print the stickers and stick one on each book.') }}</span></li>
                </ol>
                @can('library.books:add')
                    <div class="flex flex-wrap gap-3">
                        <x-button href="{{ route('library.import') }}" wire:navigate>{{ __('Add books from Excel') }}</x-button>
                        <x-button variant="ghost" wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Add one book') }}</x-button>
                    </div>
                @else
                    <p class="text-body text-ink-muted">{{ __('Ask the librarian or the admin to add books.') }}</p>
                @endcan
            </div>
        </x-card>
    @else
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
                    <x-form.field
                        name="search"
                        type="search"
                        :label="__('Search')"
                        :placeholder="__('Title, author, ISBN or book number')"
                        wire:model.live.debounce.400ms="search"
                    />
                    <x-form.select name="category" :label="__('Category')" :options="$categories" keyed :placeholder="__('All categories')" wire:model.live="category" />
                    <x-form.select name="language" :label="__('Language')" :options="$languages" keyed :placeholder="__('All languages')" wire:model.live="language" />
                    <x-form.select name="status" :label="__('Copy status')" :options="$statuses" keyed :placeholder="__('Any')" wire:model.live="status" />
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4">
                    <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="search,category,language,status">
                        {{ trans_choice('{0}No books|{1}1 book|[2,*]:count books', $books->total(), ['count' => number_format($books->total())]) }}
                    </p>
                    @if ($this->hasFilters())
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                    @endif
                </div>

                @if ($picked !== [])
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 sm:flex-row sm:items-center sm:justify-between" role="status">
                        <p class="text-body text-ink">{{ trans_choice('{1}1 book selected|[2,*]:count books selected', count($picked), ['count' => count($picked)]) }}</p>
                        <div class="flex flex-wrap gap-3">
                            <x-button size="sm" wire:click="openStickers('books')" dusk="print-picked">{{ __('Print stickers for these') }}</x-button>
                            <x-button size="sm" variant="ghost" wire:click="clearPicked">{{ __('Unselect all') }}</x-button>
                        </div>
                    </div>
                @endif
            </div>

            @if ($books->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No book found. Type fewer letters, or clear the filters.') }}</p>
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                </div>
            @else
                <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $books->hasPages()])>
                    <table class="w-full min-w-208 border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 3.5rem">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-14 px-6 py-3"><span class="sr-only">{{ __('Tick to print stickers') }}</span></th>
                                <th class="t-overline w-[20rem] px-4 py-3 font-medium text-ink-muted">{{ __('Title') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Author') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Category') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Copies') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Shelf') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($books as $book)
                                <tr wire:key="book-{{ $book->id }}" wire:click="view({{ $book->id }})" data-book="{{ $book->title }}"
                                    @class(['u-row cursor-pointer border-b border-line-soft last:border-0', 'bg-surface-tint' => $viewingId === $book->id])>
                                    <td class="w-14 px-6 py-3" data-label="{{ __('Stickers') }}" x-on:click.stop>
                                        <input type="checkbox" value="{{ $book->id }}" wire:model.live="picked" class="h-4 w-4 accent-copper" aria-label="{{ __('Tick :title for stickers', ['title' => $book->title]) }}" />
                                    </td>
                                    <td class="w-[20rem] px-4 py-3" data-cell="identity">
                                        <button type="button" wire:click.stop="view({{ $book->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $book->title }}</button>
                                        @if ($book->edition || $book->published_year)
                                            <span class="block text-sm text-ink-muted">{{ collect([$book->edition, $book->published_year])->filter()->implode(' · ') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Author') }}">{{ $book->author }}</td>
                                    <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Category') }}">{{ $categories[$book->category_code] ?? '' }}</td>
                                    <td class="t-num px-4 py-3 text-right whitespace-nowrap" data-label="{{ __('Copies') }}" title="{{ __('On the shelf / all copies') }}">
                                        <span><span @class(['text-ink' => $book->available_count > 0, 'text-error' => $book->available_count === 0 && $book->copies_count > 0, 'text-ink-muted' => $book->copies_count === 0])>{{ $book->available_count }}</span><span class="text-ink-muted"> / {{ $book->copies_count }}</span>
                                        @if ($book->copies_count > 0 && $book->available_count === 0)
                                            <span class="t-overline block text-error">{{ __('All given out') }}</span>
                                        @endif
                                        </span>
                                    </td>
                                    <td class="t-num px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Shelf') }}">{{ $book->rack }}</td>
                                    <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                        <div class="flex items-center justify-end">
                                            <x-row-actions :actions="[
                                                ['label' => __('Copies'), 'click' => 'view('.$book->id.')'],
                                                ['label' => __('Edit'), 'click' => 'edit('.$book->id.')', 'can' => 'library.books:edit'],
                                                ['label' => __('Remove'), 'click' => 'confirmRemoveBook('.$book->id.')', 'danger' => true, 'can' => 'library.books:delete'],
                                            ]" />
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($books->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $books->links() }}</div>
                @endif
            @endif
        </x-card>
    @endif

    {{-- ============================================================ drawer --}}
    @if ($showForm)
        <x-drawer wire:key="books-drawer" close="closeDrawer" :label="$editingId ? __('Edit book') : __('Add book')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $library?->name }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit :title', ['title' => $form['title']]) : __('Add book') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="book-form" class="flex flex-col gap-10">
                <x-fieldset :title="__('The book')" :note="__('Only the title is needed. You can fill in the rest later.')" :columns="2">
                    <div class="sm:col-span-2">
                        <x-form.field name="form.title" :label="__('Title')" wire:model="form.title" required autofocus maxlength="255" />
                    </div>
                    <x-form.field name="form.author" :label="__('Author')" wire:model="form.author" maxlength="191" />
                    <x-form.field name="form.publisher" :label="__('Publisher')" wire:model="form.publisher" maxlength="191" />
                    <x-form.field name="form.edition" :label="__('Edition')" :helper="__('Like 3rd, or Revised')" wire:model="form.edition" maxlength="60" />
                    <x-form.field name="form.published_year" :label="__('Year')" inputmode="numeric" maxlength="4" wire:model="form.published_year" />
                    <x-form.select name="form.category_code" :label="__('Category')" :options="$categories" keyed lookup="library_category" wire:model="form.category_code" />
                    <x-form.select name="form.language_code" :label="__('Language')" :options="$languages" keyed lookup="library_language" wire:model="form.language_code" />
                    <x-form.field name="form.isbn" :label="__('ISBN')" :helper="__('The number printed above the barcode on the back cover')" wire:model="form.isbn" maxlength="20" />
                    <x-form.field name="form.rack" :label="__('Shelf')" :helper="__('Where the book is kept, like Shelf 2 or R-3')" wire:model="form.rack" maxlength="60" />
                    <x-form.field name="form.price" :label="__('Price (₹)')" inputmode="decimal" :helper="__('Used to charge for the book if it is lost')" wire:model="form.price" />
                    <div class="sm:col-span-2">
                        <x-form.textarea name="form.notes" :label="__('Notes')" rows="2" wire:model="form.notes" />
                    </div>
                </x-fieldset>

                @unless ($editingId)
                    <x-fieldset :title="__('Copies')" :note="__('Each copy gets its own book number, printed on its sticker.')" :columns="2">
                        <x-form.field name="copies" :label="__('How many copies')" inputmode="numeric" wire:model="copies" required />
                        <x-form.field name="bookNumbers" :label="__('Your own book numbers (optional)')"
                            :helper="__('Type the numbers from your register, with commas between them. Leave it empty and we number them from :next.', ['next' => $nextNumber ?? ''])"
                            wire:model="bookNumbers" />
                    </x-fieldset>
                @endunless
            </form>

            <x-slot:footer>
                <x-button type="submit" form="book-form" wire:loading.attr="disabled" wire:target="save" dusk="save-book">
                    <span wire:loading.remove wire:target="save">{{ $editingId ? __('Save changes') : __('Add book') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($viewing)
        <x-drawer wire:key="books-drawer" close="closeDrawer" :label="$viewing->title">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $viewing->library?->name }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $viewing->title }}</h2>
                @if ($viewing->author)
                    <p class="pt-1 text-body text-ink-soft">{{ $viewing->author }}</p>
                @endif
            </x-slot:header>

            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3 lg:grid-cols-4">
                @foreach ([
                    __('Category') => $categories[$viewing->category_code] ?? null,
                    __('Language') => $languages[$viewing->language_code] ?? null,
                    __('Publisher') => $viewing->publisher,
                    __('Edition') => $viewing->edition,
                    __('Year') => $viewing->published_year,
                    __('ISBN') => $viewing->isbn,
                    __('Shelf') => $viewing->rack,
                    __('Price') => $viewing->price !== null ? \App\Support\Fees\Money::rupees((float) $viewing->price) : null,
                ] as $label => $value)
                    <div class="min-w-0">
                        <dt class="t-overline text-ink-muted">{{ $label }}</dt>
                        <dd @class(['pt-1 text-body break-words', 'text-ink' => filled($value), 'text-ink-muted' => blank($value)])>{{ filled($value) ? $value : '—' }}</dd>
                    </div>
                @endforeach
                @if ($viewing->notes)
                    <div class="col-span-2 sm:col-span-3 lg:col-span-4">
                        <dt class="t-overline text-ink-muted">{{ __('Notes') }}</dt>
                        <dd class="pt-1 text-body text-ink">{{ $viewing->notes }}</dd>
                    </div>
                @endif
            </dl>

            <section class="flex flex-col gap-4">
                <div class="flex flex-wrap items-baseline justify-between gap-3 border-b border-line pb-2">
                    <h3 class="t-title text-lg">{{ __('Copies') }}</h3>
                    <p class="t-overline text-ink-muted">
                        {{ __(':in on the shelf of :all', ['in' => $copyRows->where('status', 'available')->count(), 'all' => $copyRows->count()]) }}
                    </p>
                </div>

                @if ($copyRows->isEmpty())
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('No copies yet. Add them below. Each copy gets its own book number.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-160 border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Book number') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Where it is') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Change') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($copyRows as $copy)
                                    @php $issue = $openIssues->get($copy->id); @endphp
                                    <tr wire:key="copy-{{ $copy->id }}" class="border-b border-line-soft last:border-0" data-copy="{{ $copy->accession_no }}">
                                        <td class="t-num px-4 py-3 font-medium text-ink" data-cell="identity">{{ $copy->accession_no }}</td>
                                        <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                            <span><span @class([
                                                't-overline px-2 py-1 whitespace-nowrap',
                                                'bg-success-fill text-success' => $copy->status === 'available',
                                                'bg-warning-fill text-warning' => $copy->status === 'issued',
                                                'bg-error-fill text-error' => in_array($copy->status, ['lost', 'damaged'], true),
                                                'bg-surface-sunk text-ink-muted' => $copy->status === 'withdrawn',
                                            ])>{{ \App\Models\Library\LibraryCopy::statusLabel($copy->status) }}</span></span>
                                        </td>
                                        <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Where it is') }}">
                                            @if ($issue)
                                                {{ __('With :name, return by :date', ['name' => $issue->member?->name() ?: __('a member'), 'date' => $issue->due_on?->format('d/m/Y')]) }}
                                            @elseif ($copy->status === 'available')
                                                {{ $viewing->rack ? __('On shelf :rack', ['rack' => $viewing->rack]) : __('On the shelf') }}
                                            @else
                                                {{ __('Not given out') }}
                                            @endif
                                        </td>
                                        <td class="px-4 py-3" data-cell="actions">
                                            <div class="flex flex-wrap items-center justify-end gap-2">
                                                @if ($copy->status !== 'issued')
                                                    @can('library.books:edit')
                                                        <x-row-actions :label="__('Mark')" :actions="collect(['available' => __('Put back on the shelf'), 'lost' => __('Mark as lost'), 'damaged' => __('Mark as damaged'), 'withdrawn' => __('Remove from library (keep record)')])
                                                            ->except($copy->status)
                                                            ->map(fn ($label, $status) => ['label' => $label, 'click' => 'setCopyStatus('.$copy->id.', \''.$status.'\')'])
                                                            ->values()->all()" />
                                                    @endcan
                                                    @can('library.books:delete')
                                                        <x-button size="sm" variant="ghost-danger" wire:click="confirmRemoveCopy({{ $copy->id }})" dusk="remove-copy-{{ $copy->id }}">{{ __('Remove') }}</x-button>
                                                    @endcan
                                                @else
                                                    <span class="text-sm text-ink-muted">{{ __('Take it back at the Counter first') }}</span>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @can('library.books:add')
                    <form wire:submit="addCopies" class="flex flex-col gap-4 border border-line-soft bg-surface-sunk p-5">
                        <p class="t-overline text-ink-muted">{{ __('Add copies') }}</p>
                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-[10rem_minmax(0,1fr)]">
                            <x-form.field name="addCount" :label="__('How many')" inputmode="numeric" wire:model="addCount" />
                            <x-form.field name="addNumbers" :label="__('Your own book numbers (optional)')"
                                :helper="__('Put commas between them. Leave it empty and we number them from :next.', ['next' => $nextNumber ?? ''])" wire:model="addNumbers" />
                        </div>
                        <div>
                            <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="addCopies" dusk="add-copies">
                                <span wire:loading.remove wire:target="addCopies">{{ __('Add copies') }}</span>
                                <span wire:loading wire:target="addCopies">{{ __('Adding…') }}</span>
                            </x-button>
                        </div>
                    </form>
                @endcan
            </section>

            <x-slot:footer>
                @can('library.books:edit')
                    <x-button wire:click="edit({{ $viewing->id }})" wire:loading.attr="disabled" wire:target="edit">{{ __('Edit book') }}</x-button>
                @endcan
                @if ($copyRows->isNotEmpty())
                    <x-button variant="ghost" target="_blank" href="{{ route('library.stickers', ['library' => $viewing->library_id, 'mode' => 'books', 'books' => [$viewing->id]]) }}">{{ __('Print its stickers') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="closeDrawer">{{ __('Close') }}</x-button>
                @can('library.books:delete')
                    <x-button variant="ghost-danger" class="sm:ml-auto" wire:click="confirmRemoveBook({{ $viewing->id }})">{{ __('Remove book') }}</x-button>
                @endcan
            </x-slot:footer>
        </x-drawer>
    @elseif ($showStickers && $stickers !== null)
        <x-drawer wire:key="books-drawer" close="closeDrawer" :label="__('Print stickers')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $library?->name }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Print stickers') }}</h2>
            </x-slot:header>

            <p class="text-body leading-6 text-ink-soft">{{ __('Prints on an A4 sheet of 24 stickers (3 across, 8 down, size 70 × 37 mm). Each sticker shows the book number, its barcode, the title and the library name. You can also print on plain paper and cut along the dotted lines.') }}</p>

            <x-fieldset :title="__('Which books to print')" :columns="1">
                <div class="flex flex-col gap-3" role="radiogroup">
                    @foreach ([
                        'today' => __('Copies added today'),
                        'range' => __('A range of book numbers'),
                        'books' => trans_choice('{0}The books ticked on the list (none ticked)|{1}The book ticked on the list|[2,*]The :count books ticked on the list', count($picked), ['count' => count($picked)]),
                    ] as $mode => $label)
                        <label class="flex items-start gap-3 text-body leading-6 text-ink">
                            <input type="radio" value="{{ $mode }}" wire:model.live="stickerMode" class="mt-1 h-4 w-4 shrink-0 accent-copper" @disabled($mode === 'books' && $picked === []) />
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>

                @if ($stickerMode === 'range')
                    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:max-w-xl">
                        <x-form.field name="stickerFrom" :label="__('From book number')" :placeholder="$library?->code.'-0001'" wire:model.live.debounce.500ms="stickerFrom" />
                        <x-form.field name="stickerTo" :label="__('To book number')" :placeholder="$library?->code.'-0024'" wire:model.live.debounce.500ms="stickerTo" />
                    </div>
                @endif
            </x-fieldset>

            <x-fieldset :title="__('Sheet')" :columns="2">
                <x-form.field name="stickerStart" :label="__('Start at sticker number')" inputmode="numeric" :helper="__('Type 1 for a new sheet. If 5 stickers on the sheet are already used, type 6.')" wire:model.live.debounce.500ms="stickerStart" />
            </x-fieldset>

            <div @class([
                'border-l-[3px] px-5 py-4 text-body',
                'border-l-copper bg-surface-tint text-ink' => $stickers['count'] > 0,
                'border-l-line-strong bg-surface-sunk text-ink-soft' => $stickers['count'] === 0 && ! $stickers['error'],
                'border-l-error bg-error-fill text-error' => $stickers['error'],
            ]) role="status" wire:loading.class="opacity-50">
                @if ($stickers['error'])
                    {{ $stickers['error'] }}
                @elseif ($stickers['count'] > 0)
                    @php $sheets = (int) ceil(($stickers['count'] + max((int) $stickerStart, 1) - 1) / 24); @endphp
                    {{ trans_choice('{1}1 sticker|[2,*]:count stickers', $stickers['count'], ['count' => $stickers['count']]) }},
                    {{ trans_choice('{1}on 1 sheet.|[2,*]on :count sheets.', $sheets, ['count' => $sheets]) }}
                @else
                    {{ __('No books match yet, so there is nothing to print.') }}
                @endif
            </div>

            <x-slot:footer>
                @if ($stickers['url'])
                    <x-button target="_blank" href="{{ $stickers['url'] }}" dusk="print-stickers">{{ __('Open the sheet to print') }}</x-button>
                @else
                    <x-button disabled>{{ __('Open the sheet to print') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="closeDrawer">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ========================================================= confirms --}}
    @if ($confirmCopy)
        <x-confirm
            :title="__('Remove book :no?', ['no' => $confirmCopy->accession_no])"
            :body="__('This copy of “:title” will be taken off the list and its sticker will stop working. Its number will not be used again. To keep a record of it, choose “Remove from library (keep record)” instead.', ['title' => $viewing?->title])"
            :confirm="__('Remove copy')"
            action="removeCopy"
            cancel="$set('confirmingCopy', null)"
        />
    @endif

    @if ($confirmBook)
        <x-confirm
            :title="__('Remove “:title”?', ['title' => $confirmBook->title])"
            :body="trans_choice('{0}The book will be taken off the list.|{1}The book and its 1 copy will be taken off the list.|[2,*]The book and all :count copies will be taken off the list.', $confirmBook->copies()->count(), ['count' => $confirmBook->copies()->count()]).' '.__('The record of who took it is kept. You cannot remove a book while a copy is given out.')"
            :confirm="__('Remove book')"
            action="removeBook"
            cancel="$set('confirmingBook', null)"
        />
    @endif
</div>
