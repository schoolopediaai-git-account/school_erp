{{--
 | E-library, the read screen (smart-class-elibrary-plan.md 3.3, 9.3; E7.1-E7.4, E7.8, E13.7).
 |
 | Tabs -> (Class) and Search -> where you are -> one shelf at a time:
 | subject cards, a subject's chapters (and a general subject's own PDFs as
 | a cover grid), a chapter's PDFs by topic. A PDF opens in the full page viewer.
 | The Class list is the E-library's own classes, the same for everybody.
 | One column on a phone; cards go two, three, four across as room allows.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('E-library')"
        :subtitle="__('Books and notes put up by the school. Pick a book, then open a PDF to read it.')"
    />

    <div class="flex w-full border border-line-strong bg-surface-raised sm:w-fit" role="tablist" aria-label="{{ __('Kind of book') }}">
        @foreach (['class' => __('Class books'), 'general' => __('General books')] as $key => $text)
            <button type="button" role="tab" wire:click="setTab('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" dusk="tab-{{ $key }}"
                @class([
                    't-label flex h-11 flex-1 items-center justify-center px-5 transition-colors sm:flex-none',
                    'bg-copper text-ink-invert' => $tab === $key,
                    'text-ink-muted hover:bg-surface-tint hover:text-ink' => $tab !== $key,
                ])>{{ $text }}</button>
        @endforeach
    </div>

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @unless ($general)
                <x-form.select name="classId" wire:model.live="classId" keyed :label="__('Class')" :placeholder="__('Choose a class')"
                    :options="collect($picker['options'])->pluck('label', 'id')->all()" dusk="class" />
            @endunless

            <div @class(['sm:col-span-2 lg:col-span-1' => ! $general, 'sm:col-span-2' => $general])>
                <x-form.field
                    name="search"
                    type="search"
                    :label="__('Search')"
                    :placeholder="__('Type a few letters of the title')"
                    wire:model.live.debounce.400ms="search"
                    dusk="search"
                />
            </div>
        </div>
    </x-card>

    {{-- Where the reader is; each earlier step is a button back to it. --}}
    @if ($trail !== [] && ! $searching)
        <nav aria-label="{{ __('Where you are') }}" class="-mt-2">
            <ol class="flex flex-wrap items-center gap-x-2 gap-y-1 text-body">
                @foreach ($trail as $i => $step)
                    @if ($i > 0)
                        <li aria-hidden="true" class="text-ink-muted">/</li>
                    @endif
                    <li>
                        @if ($step['back'])
                            <button type="button" wire:click="backTo('{{ $step['back'] }}')" class="text-copper-text underline-offset-4 hover:underline">{{ $step['label'] }}</button>
                        @else
                            <span class="font-medium text-ink" aria-current="page">{{ $step['label'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </nav>
    @endif

    <div class="relative" wire:loading.class="opacity-60" wire:target="setTab,classId,openSubject,openChapter,backTo,search,clearSearch">
        @if ($searching)
            {{-- Search: the titles on this tab (and this class) that have the words. --}}
            @if (! $general && $currentClassId === null)
                <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Choose a class first') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Pick a class above to search its books.') }}</p>
                </div>
            @elseif ($results->isEmpty())
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('Nothing found') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No PDF has these words in its title. Type fewer letters, or check the spelling.') }}</p>
                    <x-button variant="ghost" size="sm" wire:click="clearSearch">{{ __('Clear search') }}</x-button>
                </div>
            @else
                <p class="t-overline mb-4 text-ink-muted">
                    {{ trans_choice('{1}1 PDF found|[2,*]:count PDFs found', $results->count(), ['count' => $results->count()]) }}
                    @if ($results->count() >= \App\Services\SmartClass\ElibraryShelf::SEARCH_LIMIT)
                        · {{ __('Type more letters to see fewer') }}
                    @endif
                </p>
                <ul class="flex flex-col border-t border-line-soft" dusk="search-results">
                    @foreach ($results as $doc)
                        <li wire:key="found-{{ $doc->id }}" class="border-b border-line-soft">
                            @include('livewire.smart-class.partials.elibrary-pdf-row', [
                                'doc' => $doc,
                                'where' => collect([$doc->subject?->name, $doc->chapter?->label(), $doc->topic?->name])->filter()->implode(' / '),
                            ])
                        </li>
                    @endforeach
                </ul>
            @endif
        @elseif (! $general && $currentClassId === null)
            <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-10">
                <p class="t-overline text-ink-muted">{{ $picker['options'] === [] ? __('No class yet') : __('Choose a class') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    {{ $picker['options'] === []
                        ? __('The school has not added any E-library class yet. General books are open to everybody - see the General books tab.')
                        : __('Pick a class above to see its books.') }}
                </p>
            </div>
        @elseif ($subject === null)
            {{-- Subject cards. --}}
            @if ($subjects->isEmpty())
                <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('No books yet') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">
                        {{ $general ? __('No general book has a PDF for you yet.') : __('No book of this class has a PDF for you yet.') }}
                    </p>
                </div>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4" dusk="subjects">
                    @foreach ($subjects as $item)
                        @php($colour = \App\Services\SmartClass\ElibraryShelf::colour($item->colour))
                        <button type="button" wire:key="subject-{{ $item->id }}" wire:click="openSubject({{ $item->id }})"
                            class="u-lift flex min-h-28 items-center gap-4 border-t-[3px] border-t-copper bg-surface-sunk p-5 text-left focus-visible:outline-2 focus-visible:outline-copper"
                            @if ($colour) style="border-top-color: {{ $colour }}" @endif
                            data-subject="{{ $item->name }}">
                            <x-elibrary.subject-icon :subject="$item" class="size-14" />
                            <span class="flex min-w-0 flex-col items-start gap-3">
                                <span class="t-title text-xl break-words text-ink">{{ $item->name }}</span>
                                <span class="t-overline text-ink-muted">{{ trans_choice('{1}1 PDF|[2,*]:count PDFs', $item->documents_count, ['count' => $item->documents_count]) }}</span>
                            </span>
                        </button>
                    @endforeach
                </div>
            @endif
        @elseif ($chapter === null)
            {{-- A subject: its chapters, then (a general subject) its own PDFs as a cover grid. --}}
            @if ($chapters->isEmpty() && $books->isEmpty())
                <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('No PDFs yet') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('This book has no PDF for you yet.') }}</p>
                    <x-button variant="ghost" size="sm" wire:click="backTo('subjects')">{{ __('All books') }}</x-button>
                </div>
            @else
                <div class="flex flex-col gap-10">
                    @if ($chapters->isNotEmpty())
                        <section class="flex flex-col gap-3">
                            @if ($books->isNotEmpty())
                                <h2 class="t-title text-xl">{{ __('Chapters') }}</h2>
                            @endif
                            <ul class="flex flex-col border-t border-line-soft" dusk="chapters">
                                @foreach ($chapters as $item)
                                    <li wire:key="chapter-{{ $item->id }}" class="border-b border-line-soft">
                                        <button type="button" wire:click="openChapter({{ $item->id }})" class="u-row flex w-full items-center gap-4 px-2 py-4 text-left sm:px-4" data-chapter="{{ $item->name }}">
                                            @if ($item->number !== null && $item->number !== '')
                                                <span class="t-num w-14 shrink-0 text-copper-text">{{ __('Ch :number', ['number' => $item->number]) }}</span>
                                            @endif
                                            <span class="min-w-0 flex-1 text-body font-medium text-ink">{{ $item->name }}</span>
                                            <span class="t-overline shrink-0 text-ink-muted">{{ trans_choice('{1}1 PDF|[2,*]:count PDFs', $item->documents_count, ['count' => $item->documents_count]) }}</span>
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true"><path d="m6 3.5 4.5 4.5L6 12.5"/></svg>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif

                    @if ($books->isNotEmpty())
                        <section class="flex flex-col gap-4">
                            @if ($chapters->isNotEmpty())
                                <h2 class="t-title text-xl">{{ $general ? __('PDFs of this book') : __('Flip books') }}</h2>
                            @endif
                            <ul class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-6" dusk="covers">
                                @foreach ($books as $doc)
                                    <li wire:key="book-{{ $doc->id }}">
                                        @if ($doc->isBook())
                                            @include('livewire.smart-class.partials.elibrary-app-only-cover', ['doc' => $doc])
                                        @else
                                        <a href="{{ route('smartclass.elibrary.document', $doc) }}" class="group flex h-full flex-col gap-3 focus-visible:outline-2 focus-visible:outline-copper" data-book="{{ $doc->title }}">
                                            <span class="relative block aspect-3/4 w-full overflow-hidden border border-line bg-surface-sunk">
                                                @if ($doc->cover_path)
                                                    <img src="{{ route('smartclass.elibrary.cover', $doc) }}" alt="" loading="lazy" class="h-full w-full object-cover transition-transform group-hover:scale-[1.02]">
                                                @else
                                                    <span class="flex h-full w-full flex-col items-center justify-center gap-3 text-ink-muted">
                                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.25" class="h-12 w-12" aria-hidden="true"><path d="M6 2.75h8.5L19 7.25v14H6z"/><path d="M14.5 2.75v4.5H19"/></svg>
                                                        <span class="t-label">PDF</span>
                                                    </span>
                                                @endif
                                            </span>
                                            <span class="flex flex-col gap-1">
                                                <span class="text-body font-medium leading-5 text-ink group-hover:text-copper-text">{{ $doc->title }}</span>
                                                @if ($doc->author)
                                                    <span class="text-sm text-ink-muted">{{ $doc->author }}</span>
                                                @endif
                                            </span>
                                        </a>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                </div>
            @endif
        @else
            {{-- A chapter: whole-chapter PDFs first, then each topic with its PDFs. --}}
            @if ($shelf['whole']->isEmpty() && $shelf['topics'] === [])
                <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-10">
                    <p class="t-overline text-ink-muted">{{ __('No PDFs yet') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('This chapter has no PDF for you yet.') }}</p>
                    <x-button variant="ghost" size="sm" wire:click="backTo('chapters')">{{ __('All chapters') }}</x-button>
                </div>
            @else
                <div class="flex flex-col gap-8" dusk="chapter-shelf">
                    @if ($shelf['whole']->isNotEmpty())
                        <section class="flex flex-col gap-3">
                            <h2 class="t-title text-xl">{{ __('Whole chapter') }}</h2>
                            <ul class="flex flex-col border-t border-line-soft">
                                @foreach ($shelf['whole'] as $doc)
                                    <li wire:key="whole-{{ $doc->id }}" class="border-b border-line-soft">
                                        @include('livewire.smart-class.partials.elibrary-pdf-row', ['doc' => $doc, 'where' => null])
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif

                    @foreach ($shelf['topics'] as $row)
                        @php($focused = $focusTopicId === $row['topic']->id)
                        {{-- The topic a notification pointed at is marked and scrolled into view. --}}
                        <section wire:key="topic-{{ $row['topic']->id }}" id="topic-{{ $row['topic']->id }}"
                            @class(['flex scroll-mt-24 flex-col gap-3', 'border-l-[3px] border-l-copper pl-4' => $focused])
                            @if ($focused) x-data x-init="$el.scrollIntoView({ block: 'start' })" data-focused-topic @endif>
                            <h2 class="t-title text-xl">{{ $row['topic']->name }}</h2>
                            <ul class="flex flex-col border-t border-line-soft">
                                @foreach ($row['documents'] as $doc)
                                    <li wire:key="doc-{{ $doc->id }}" class="border-b border-line-soft">
                                        @include('livewire.smart-class.partials.elibrary-pdf-row', ['doc' => $doc, 'where' => null])
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                </div>
            @endif
        @endif
    </div>
</div>
