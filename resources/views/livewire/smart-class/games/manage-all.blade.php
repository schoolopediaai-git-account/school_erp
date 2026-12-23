{{--
 | Manage Games -> All uploaded games: every game this person may manage,
 | newest first, 25 a page, with a search box.
 |
 | Each row: cover and name (who uploaded it, when), then its Class, Book,
 | Chapter and Topic - each a link that opens that place in the tree above
 | (Manage::goTo) - who can play it, On / Off, and Preview. A general book has
 | no class; a game on the book itself has no chapter; a whole-chapter game
 | has no topic: those cells say so in grey, not as a link. Below 768 px the
 | table stacks (data-stack).
 |
 | $allGames   the page of games, with subject.elibraryClass, chapter, topic
 | $uploaders  user id => name
--}}
@use('App\Livewire\SmartClass\Games\Manage')

@php
    $chapterName = fn ($chapter) => Manage::chapterName($chapter);
    $total = $allGames->total();
@endphp

<section class="flex min-w-0 flex-col border border-line bg-surface-raised" aria-labelledby="all-games-heading" dusk="all-games">
    <div class="flex flex-col gap-3 border-b border-line px-4 py-3 sm:flex-row sm:flex-wrap sm:items-end">
        <div class="min-w-0 flex-1">
            <h2 id="all-games-heading" class="text-lg leading-7 font-medium text-ink">{{ __('All uploaded games') }}</h2>
            <p class="t-num text-sm text-ink-muted">
                @if ($search !== '')
                    {{ trans_choice('{0}No game matches|{1}1 game matches|[2,*]:count games match', $total, ['count' => number_format($total)]) }}
                @else
                    {{ trans_choice('{0}No game uploaded yet|{1}1 game uploaded|[2,*]:count games uploaded', $total, ['count' => number_format($total)]) }}
                @endif
                · {{ __('Click a class, book, chapter or topic to open it above.') }}
            </p>
        </div>
        <div class="w-full sm:w-64">
            <x-form.field name="search" :label="__('Search')" :placeholder="__('Game, class, book, chapter or topic')"
                wire:model.live.debounce.400ms="search" dusk="all-games-search" />
        </div>
    </div>

    <div wire:loading.class="opacity-60" wire:target="search,gotoPage,nextPage,previousPage">
        @if ($allGames->isEmpty())
            <p class="px-4 py-6 text-body text-ink-muted" dusk="all-games-empty">
                {{ $search !== '' ? __('No game matches your search. Try another word.') : __('No game uploaded yet. Pick a class and a book above, then press Upload game.') }}
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[60rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Game') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Book') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Chapter') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Topic') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Who can play') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Shown') }}</th>
                            <th class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($allGames as $game)
                            @php
                                $book = $game->subject;
                                $class = $book?->elibraryClass;
                                $general = $book !== null && $book->sc_class_id === null;
                                $words = preg_split('/\s+/', trim($game->title)) ?: [];
                                $initials = mb_strtoupper(collect($words)->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode(''));
                                $link = 'text-left text-copper-text underline-offset-2 hover:underline focus-visible:underline break-words';
                            @endphp
                            <tr wire:key="all-game-{{ $game->id }}" class="border-t border-line-soft align-top" dusk="all-game-{{ $game->id }}">
                                <td class="min-w-[14rem] px-4 py-3" data-cell="identity">
                                    <div class="flex items-center gap-3">
                                        @if ($game->cover_path)
                                            <img src="{{ route('smartclass.games.manage.cover', ['game' => $game->id, 'v' => $game->updated_at?->getTimestamp()]) }}" alt="" loading="lazy"
                                                class="size-10 shrink-0 border border-line object-cover">
                                        @else
                                            <span class="t-label flex size-10 shrink-0 items-center justify-center bg-copper text-sm text-ink-invert" aria-hidden="true">{{ $initials !== '' ? $initials : 'G' }}</span>
                                        @endif
                                        <div class="flex min-w-0 flex-col">
                                            <span class="font-medium break-words text-ink">{{ $game->title }}</span>
                                            <span class="t-num text-sm text-ink-muted">{{ __('By :name on :date', ['name' => $uploaders[$game->uploaded_by] ?? __('Unknown'), 'date' => $game->created_at?->format('d/m/Y')]) }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Class') }}">
                                    @if ($general)
                                        <span class="text-ink-muted">{{ __('General book') }}</span>
                                    @elseif ($class)
                                        <button type="button" class="{{ $link }}" wire:click="goTo({{ $game->id }}, 'class')" dusk="all-game-{{ $game->id }}-class">{{ $class->name }}</button>
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Book') }}">
                                    @if ($book)
                                        <button type="button" class="{{ $link }}" wire:click="goTo({{ $game->id }}, 'book')" dusk="all-game-{{ $game->id }}-book">{{ $book->name }}</button>
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Chapter') }}">
                                    @if ($game->chapter)
                                        <button type="button" class="{{ $link }}" wire:click="goTo({{ $game->id }}, 'chapter')" dusk="all-game-{{ $game->id }}-chapter">{{ $chapterName($game->chapter) }}</button>
                                    @else
                                        <span class="text-ink-muted">{{ $game->chapter_id === null ? __('On the book itself') : '—' }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Topic') }}">
                                    @if ($game->topic)
                                        <button type="button" class="{{ $link }}" wire:click="goTo({{ $game->id }}, 'topic')" dusk="all-game-{{ $game->id }}-topic">{{ $game->topic->name }}</button>
                                    @else
                                        <span class="text-ink-muted">{{ $game->topic_id !== null ? '—' : ($game->chapter_id !== null ? __('Whole chapter') : '—') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Who can play') }}">{{ implode(', ', Manage::playersOf($game)) }}</td>
                                <td class="px-4 py-3" data-label="{{ __('Shown') }}">
                                    <span @class(['t-label text-sm', 'text-success' => $game->is_active, 'text-ink-muted' => ! $game->is_active])>{{ $game->is_active ? __('On') : __('Off') }}</span>
                                </td>
                                <td class="px-4 py-3 text-right" data-label="{{ __('Actions') }}">
                                    <x-button size="sm" variant="ghost" wire:click="preview({{ $game->id }})" dusk="all-preview-game-{{ $game->id }}">{{ __('Preview') }}</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($allGames->hasPages())
                <div class="border-t border-line-soft px-4 py-4">{{ $allGames->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </div>
</section>
