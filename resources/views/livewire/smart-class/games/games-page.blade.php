{{--
 | Smart class -> Games on the website (smart-class-games-plan.md 7 Q1, 9.3).
 | Games are played only in the phone app: before a game is there for this
 | person, the Coming soon message (the same as before); after, a short
 | read-only list of their games, book by book. A link to Manage Games for
 | whoever may manage them. Nothing here plays a game.
--}}
@php
    $chapterName = fn ($chapter) => \App\Livewire\SmartClass\Games\Manage::chapterName($chapter);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header :title="$item['label']">
        @if ($canManage)
            <x-slot:actions>
                <x-button :href="route('smartclass.games.manage')" wire:navigate dusk="open-manage-games">{{ __('Manage Games') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @unless ($ready)
        <x-card tone="raised" accent="amber" :lift="false">
            <div class="flex flex-col items-start gap-4 py-4" data-coming-soon="{{ $item['code'] }}">
                <span class="t-overline bg-amber-fill px-2 py-1 text-copper-text">{{ $item['badge'] ?? __('Coming soon') }}</span>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ $item['message'] ?? __('Coming soon') }}</p>
            </div>
        </x-card>
    @else
        <div class="flex flex-col gap-2 border border-line border-l-4 border-l-copper bg-surface-raised px-4 py-4" role="note" dusk="games-app-only">
            <p class="t-label text-sm text-copper-text">{{ __('Games play in the phone app') }}</p>
            <p class="text-body text-ink-soft">{{ __('Open the school’s mobile app, go to Smart class, then Games. Pick the class and the book, then tap a game to play it. Games do not play on the website.') }}</p>
        </div>

        <section class="flex flex-col gap-4" aria-labelledby="games-list-heading">
            <h2 id="games-list-heading" class="t-title text-xl">{{ __('Games you can play in the app') }}</h2>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($books as $games)
                    @php
                        $book = $games->first()->subject;
                        $className = $book?->elibraryClass?->name;
                    @endphp
                    <div wire:key="book-{{ $games->first()->subject_id }}" class="flex flex-col border border-line bg-surface-raised" dusk="games-book-{{ $games->first()->subject_id }}">
                        <div class="border-b border-line px-4 py-3">
                            <p class="t-overline text-ink-muted">{{ $className ?? __('General book') }}</p>
                            <p class="text-body font-medium break-words text-ink">{{ $book?->name }}</p>
                        </div>
                        <ul class="flex flex-col" role="list">
                            @foreach ($games as $game)
                                <li class="flex flex-col border-b border-line-soft px-4 py-2 last:border-b-0">
                                    <span class="text-body break-words text-ink">{{ $game->title }}</span>
                                    <span class="text-sm break-words text-ink-muted">
                                        {{ collect([$game->chapter ? $chapterName($game->chapter) : __('Whole book'), $game->topic?->name ?? ($game->chapter ? __('Whole chapter') : null)])->filter()->implode(' · ') }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            @if ($more)
                <p class="text-sm text-ink-muted">{{ __('Only the first :count games are listed here. The app shows all of them.', ['count' => \App\Livewire\SmartClass\Games\GamesPage::LIMIT]) }}</p>
            @endif
        </section>
    @endunless
</div>
