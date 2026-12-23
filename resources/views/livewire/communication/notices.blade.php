<div class="flex flex-col gap-5 sm:gap-8">
    @if ($embedded)
        {{-- Inside Notifications: the page has the heading, this keeps the one
             line that says what the tab is, and the way to the writing screen. --}}
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-body leading-6 text-ink-soft">{{ __('What the school has put up for you — pinned first — and what is coming up. Tap a notice to read all of it.') }}</p>
            @can('notices.manage')
                <x-button variant="ghost" size="sm" :href="route('communication.notices')" wire:navigate class="shrink-0">{{ __('Manage the notice board') }}</x-button>
            @endcan
        </div>
    @else
        <x-page-header
            :title="__('Notices')"
            :subtitle="__('What the school has put up for you — pinned first — and what is coming up. Tap a notice to read all of it.')"
        >
            @can('notices.manage')
                <x-slot:actions>
                    <x-button variant="ghost" :href="route('communication.notices')" wire:navigate>{{ __('Manage the notice board') }}</x-button>
                </x-slot:actions>
            @endcan
        </x-page-header>
    @endif

    @if ($gone)
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-4 text-body text-ink-soft" role="status">
            {{ __('That notice is no longer on the board for you. Everything that is, is below.') }}
        </p>
    @endif

    {{-- Reached from an old link: still theirs to read, but already down. --}}
    @if ($opened)
        <article class="u-lift flex flex-col gap-3 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" aria-label="{{ __('The notice you opened') }}">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <h2 class="t-title text-xl">{{ $opened->title }}</h2>
                <span class="t-label border border-line px-2 py-1 text-ink-soft">{{ $opened->audienceLabel($nameStudents) }}</span>
            </div>
            @if ($opened->whenLabel())
                <p class="t-num text-body text-copper-text">{{ $opened->whenLabel() }}</p>
            @endif
            @if ($opened->body)
                <p class="text-body leading-7 whitespace-pre-line text-ink">{{ $opened->body }}</p>
            @endif
            @include('livewire.communication.partials.notice-material', ['notice' => $opened, 'url' => $fileUrls[$opened->id] ?? null])
            <p class="text-sm text-ink-muted">
                {{ __('Put up by :who on :when', ['who' => $opened->publishedBy?->name ?? __('the office'), 'when' => $opened->published_at?->format('d/m/Y') ?? '—']) }}
                · <span class="text-warning">{{ __('no longer on the board') }}</span>
            </p>
        </article>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        {{-- One card a notice, read rather than scanned (ADR-018). --}}
        <section class="flex flex-col gap-3 xl:col-span-2" aria-label="{{ __('On the board') }}">
            <h2 class="t-overline text-ink-muted">{{ __('On the board') }} <span class="t-num">· {{ $board->count() }}</span></h2>

            @forelse ($board as $notice)
                @php $isOpen = $noticeId === $notice->id; @endphp

                <article wire:key="board-{{ $notice->id }}" @class([
                    'u-row u-hover-shadow border border-line border-l-[3px] bg-surface-raised',
                    'border-l-error' => $notice->is_pinned,
                    'border-l-copper' => ! $notice->is_pinned && $isOpen,
                    'border-l-line' => ! $notice->is_pinned && ! $isOpen,
                ])>
                    <button
                        type="button"
                        wire:click="open({{ $notice->id }})"
                        aria-expanded="{{ $isOpen ? 'true' : 'false' }}"
                        class="flex w-full flex-col gap-1 px-4 py-3 text-left sm:px-5 sm:py-4"
                    >
                        <span class="flex flex-wrap items-center gap-2">
                            @if ($notice->is_pinned)
                                <span class="t-overline bg-error-fill px-1.5 py-0.5 text-error">{{ __('Pinned') }}</span>
                            @endif
                            <span class="text-body-lg leading-6 font-medium text-ink">{{ $notice->title }}</span>
                        </span>
                        <span class="text-sm text-ink-muted">
                            {{ collect([
                                $notice->whenLabel(),
                                $notice->publishedBy?->name,
                                $notice->published_at?->translatedFormat('j M'),
                                // Said before it is opened: "there is a file to read".
                                $notice->attachmentLabel(),
                                $notice->link_url ? __('Link') : null,
                            ])->filter()->implode(' · ') }}
                        </span>
                    </button>

                    @if ($isOpen)
                        <div class="flex flex-col gap-3 border-t border-line-soft px-4 py-4 sm:px-5">
                            @if ($notice->body)
                                <p class="text-body leading-7 whitespace-pre-line text-ink">{{ $notice->body }}</p>
                            @elseif (! $notice->hasAttachment() && ! $notice->link_url)
                                <p class="text-body text-ink-muted">{{ __('Nothing more than the title.') }}</p>
                            @endif
                            @include('livewire.communication.partials.notice-material', ['notice' => $notice, 'url' => $fileUrls[$notice->id] ?? null])
                            <p class="text-sm text-ink-muted">
                                {{ __('For: :who', ['who' => $notice->audienceLabel($nameStudents)]) }}
                                @if ($notice->expires_on)
                                    · {{ __('up until :date', ['date' => $notice->expires_on->format('d/m/Y')]) }}
                                @endif
                            </p>
                        </div>
                    @endif
                </article>
            @empty
                <p class="border border-dashed border-line bg-surface-raised px-4 py-10 text-center text-body text-ink-muted">
                    {{ __('Nothing on the board for you today.') }}
                </p>
            @endforelse
        </section>

        <section class="flex flex-col gap-3" aria-label="{{ __('Coming up') }}">
            <h2 class="t-overline text-ink-muted">{{ __('Coming up') }} <span class="t-num">· {{ $upcoming->count() }}</span></h2>

            <ul class="u-lift flex flex-col gap-3 border border-line bg-surface-raised p-4">
                @forelse ($upcoming as $event)
                    <li wire:key="event-{{ $event->id }}">
                        <button type="button" wire:click="open({{ $event->id }})" class="group flex w-full items-center gap-4 text-left">
                            <span class="flex h-14 w-14 shrink-0 flex-col items-center justify-center bg-amber-fill transition-colors duration-200 group-hover:bg-surface-tint" aria-hidden="true">
                                <span class="text-xl leading-none font-medium text-ink">{{ $event->event_on->format('d') }}</span>
                                <span class="t-overline text-copper-text">{{ $event->event_on->translatedFormat('M') }}</span>
                            </span>
                            <span class="flex min-w-0 flex-col">
                                <span class="text-body font-medium text-ink group-hover:text-copper-text">{{ $event->title }}</span>
                                <span class="text-sm text-ink-muted">
                                    {{ collect([$event->event_time, $event->venue])->filter()->implode(' · ') ?: $event->audienceLabel($nameStudents) }}
                                </span>
                            </span>
                        </button>
                    </li>
                @empty
                    <li class="text-body text-ink-muted">{{ __('Nothing in the diary.') }}</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>
