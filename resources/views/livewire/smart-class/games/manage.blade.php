{{--
 | Smart class -> Manage Games (smart-class-games-plan.md 7, 9.3).
 |
 | Tabs (Class books / General books, only those the person may manage),
 | then Class and Book (two dropdowns in one compact row), then the book's
 | chapters. One chapter is open at a time: under it its whole-chapter games
 | and each topic's games, every level with its own Upload button. A general
 | book also has games on the book itself.
 |
 | Below it, All uploaded games (manage-all): every game with its Class, Book,
 | Chapter and Topic as links that open that place above.
 |
 | Every form is a drawer (manage-drawers); a refused zip, from the browser
 | check or the server, is the centred box at the foot of this file.
--}}
@php
    $chapterName = fn ($chapter) => \App\Livewire\SmartClass\Games\Manage::chapterName($chapter);
    $count = fn (int $n) => trans_choice('{0}no games|{1}1 game|[2,*]:count games', $n, ['count' => $n]);
@endphp

<div class="flex flex-col gap-6">
    <x-busy-overlay :targets="['saveUpload' => __('Saving the games…')]" />

    <x-page-header
        :title="__('Manage Games')"
        :subtitle="__('Upload learning games made on claude.ai. Each game is a zip file with one HTML file in it. Games go on a chapter or a topic, like E-library PDFs.')"
    />

    {{-- Games are played in the phone app only (owner, Q1). --}}
    <div class="flex flex-col gap-1 border border-line border-l-4 border-l-copper bg-surface-raised px-4 py-3 sm:flex-row sm:items-center sm:gap-4" role="note" dusk="app-only-note">
        <p class="t-label text-sm text-copper-text">{{ __('Games play in the phone app') }}</p>
        <p class="text-body text-ink-soft">{{ __('Students and parents play them in the school’s mobile app. Here you can upload, check (Preview) and switch them on or off.') }}
            <span class="t-num whitespace-nowrap text-ink-muted">{{ __('Biggest game zip: :max.', ['max' => $maxLabel]) }}</span></p>
    </div>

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

    {{-- Class and Book: two dropdowns, one compact row. --}}
    <div id="games-pickers" class="flex scroll-mt-20 flex-col gap-4 border border-line bg-surface-raised p-4 sm:flex-row sm:flex-wrap sm:items-end" dusk="pickers">
        @unless ($general)
            <div class="w-full sm:w-56">
                <x-form.select name="class" wire:model.live="class" :label="__('Class')" keyed
                    :options="$classes->mapWithKeys(fn ($c) => [$c->id => $c->name.($c->is_active ? '' : ' ('.__('hidden').')')])->all()"
                    :placeholder="__('Choose a class')" dusk="pick-class" />
            </div>
        @endunless
        <div class="w-full sm:w-64">
            <x-form.select name="book" wire:model.live="book" :label="__('Book')" keyed
                :options="$books->mapWithKeys(fn ($b) => [$b->id => $b->name.($b->is_active ? '' : ' ('.__('hidden').')')])->all()"
                :placeholder="$general || $class ? __('Choose a book') : __('Choose the class first')"
                :disabled="! $general && ! $class" dusk="pick-book" />
        </div>
        <p class="text-sm text-ink-muted sm:pb-3" wire:loading wire:target="class,book,tab,openChapter">{{ __('Loading…') }}</p>
    </div>

    <section class="flex min-w-0 flex-col border border-line bg-surface-raised" aria-label="{{ __('Games of this book') }}"
        wire:loading.class="opacity-60" wire:target="class,book,tab,openChapter">
        @if (! $general && $classes->isEmpty())
            @include('livewire.smart-class.games.manage-empty', [
                'title' => __('No class yet'),
                'body' => __('Games use the classes and books of the E-library. Add them on Manage E-library first.'),
                'link' => true,
            ])
        @elseif (! $general && ! $class)
            @include('livewire.smart-class.games.manage-empty', [
                'title' => __('Choose a class'),
                'body' => __('Pick a class above, then a book, to see and upload its games.'),
            ])
        @elseif ($books->isEmpty())
            @include('livewire.smart-class.games.manage-empty', [
                'title' => __('No book yet'),
                'body' => $general
                    ? __('No general book yet. Add one on Manage E-library first.')
                    : __('This class has no book yet. Add one on Manage E-library first.'),
                'link' => true,
            ])
        @elseif (! $chosenBook)
            @include('livewire.smart-class.games.manage-empty', [
                'title' => __('Choose a book'),
                'body' => __('Pick a book above to see its chapters and games.'),
            ])
        @else
            {{-- A general book's own games, straight on the book. --}}
            @if ($general)
                <div class="border-b border-line" dusk="level-book">
                    @include('livewire.smart-class.games.manage-level', [
                        'heading' => __('On the book itself'),
                        'sub' => $count($counts['book']),
                        'games' => $bookGames,
                        'upload' => 'startUpload(null, null)',
                        'uploadDusk' => 'upload-book',
                    ])
                </div>
            @endif

            @forelse ($chapters as $chapter)
                @php
                    $open = $chapter->id === $this->chapter;
                    $total = ($counts['chapter'][$chapter->id] ?? 0) + $chapter->topics->sum(fn ($t) => $counts['topic'][$t->id] ?? 0);
                @endphp
                <div wire:key="chapter-{{ $chapter->id }}" id="games-chapter-{{ $chapter->id }}" class="scroll-mt-20 border-b border-line last:border-b-0" dusk="chapter-{{ $chapter->id }}">
                    <button type="button" wire:click="openChapter({{ $chapter->id }})" aria-expanded="{{ $open ? 'true' : 'false' }}"
                        class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors duration-150 hover:bg-surface-sunk"
                        dusk="open-chapter-{{ $chapter->id }}">
                        <svg viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"
                            @class(['size-3 shrink-0 text-ink-muted transition-transform duration-150', 'rotate-90' => $open])><path d="M4.5 2.5 8 6l-3.5 3.5" /></svg>
                        <span class="min-w-0 flex-1">
                            <span class="block text-body font-medium break-words text-ink">{{ $chapterName($chapter) }}</span>
                            <span class="t-num block text-sm text-ink-muted">
                                {{ trans_choice('{0}no topics|{1}1 topic|[2,*]:count topics', $chapter->topics->count(), ['count' => $chapter->topics->count()]) }} · {{ $count($total) }}
                                @unless ($chapter->is_active) · {{ __('Hidden in the E-library') }}@endunless
                            </span>
                        </span>
                        <span class="t-label shrink-0 text-sm text-copper-text">{{ $open ? __('Close') : __('Open') }}</span>
                    </button>

                    @if ($open)
                        <div class="flex flex-col border-t border-line-soft bg-surface">
                            @include('livewire.smart-class.games.manage-level', [
                                'heading' => __('Whole chapter'),
                                'sub' => $count($counts['chapter'][$chapter->id] ?? 0),
                                'games' => $chapterGames,
                                'upload' => 'startUpload('.$chapter->id.', null)',
                                'uploadDusk' => 'upload-chapter-'.$chapter->id,
                            ])
                            @foreach ($chapter->topics as $topic)
                                <div wire:key="topic-{{ $topic->id }}" id="games-topic-{{ $topic->id }}" class="scroll-mt-20 border-t border-line-soft" dusk="topic-{{ $topic->id }}">
                                    @include('livewire.smart-class.games.manage-level', [
                                        'heading' => $topic->name,
                                        'sub' => $count($counts['topic'][$topic->id] ?? 0).($topic->is_active ? '' : ' · '.__('Hidden in the E-library')),
                                        'games' => $topicGames->get($topic->id, collect()),
                                        'upload' => 'startUpload('.$chapter->id.', '.$topic->id.')',
                                        'uploadDusk' => 'upload-topic-'.$topic->id,
                                    ])
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                @unless ($general)
                    @include('livewire.smart-class.games.manage-empty', [
                        'title' => __('No chapter yet'),
                        'body' => __('Games go on a chapter or a topic. Add the chapters of this book on Manage E-library first.'),
                        'link' => true,
                    ])
                @endunless
            @endforelse
        @endif
    </section>

    @include('livewire.smart-class.games.manage-all')

    @include('livewire.smart-class.games.manage-drawers')

    {{-- Why a zip (or a save) was refused: in the middle of the screen until Cancel. --}}
    @if ($problem !== null)
        <div wire:key="game-problem" class="relative z-[56]">
            <x-confirm center cancel="closeProblem" dusk="game-problem"
                :title="__('This game cannot be uploaded')" :body="$problem" />
        </div>
    @endif
</div>
