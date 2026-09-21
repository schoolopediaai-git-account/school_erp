<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Notifications')"
        :subtitle="__('Everything the school has told you, and the notice board. Unread notifications also wait in the bell at the top; once read, they are kept here.')"
    >
        <x-slot:actions>
            @if ($unread && $show !== 'notices')
                <x-button variant="ghost" wire:click="markAllRead" wire:loading.attr="disabled">{{ __('Mark all read') }}</x-button>
            @endif
            @if ($total > $unread && $show !== 'notices')
                <x-button variant="ghost" wire:click="$set('confirmingClear', true)">{{ __('Clear read') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- Buttons, not links: the filter is state on this screen and in the URL. --}}
    <nav class="-mb-px flex overflow-x-auto border-b border-line [scrollbar-width:none]" aria-label="{{ __('What to show') }}">
        @foreach (array_filter([
            'all' => [__('All'), $total],
            'unread' => [__('Unread'), $unread],
            'notices' => $canReadNotices ? [__('Notices'), $onBoard] : null,
        ]) as $key => [$label, $count])
            <button
                type="button"
                wire:click="filter('{{ $key }}')"
                aria-pressed="{{ $show === $key ? 'true' : 'false' }}"
                @class([
                    't-label u-sheen u-sheen-light flex shrink-0 items-center gap-2 border-b-[3px] px-3 py-3 whitespace-nowrap transition-colors duration-200 sm:px-4',
                    'border-b-copper text-ink' => $show === $key,
                    'border-b-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $show !== $key,
                ])
            >
                {{ $label }}
                @if ($count)
                    <span @class([
                        't-num px-1.5 text-sm',
                        'bg-copper text-ink-invert' => $key === 'unread',
                        'bg-surface-sunk text-ink-muted' => $key !== 'unread',
                    ])>{{ $count }}</span>
                @endif
            </button>
        @endforeach
    </nav>

    @if ($show === 'notices')
        {{-- The notice board as this person may read it: the same component
             that used to be its own page, so who-sees-what is answered once. --}}
        <livewire:communication.notices :embedded="true" :key="'notices-tab'" />
    @else
    @forelse ($days as $day => $notices)
        <x-card :title="\App\Livewire\NotificationCenter::dayLabel(\Illuminate\Support\Carbon::parse($day))" tone="raised" :accent="$loop->first ? 'copper' : 'stone'" :lift="false">
            <x-slot:action>
                <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ $notices->count() }}</span>
            </x-slot:action>

            <ol class="-mx-6 flex flex-col">
                @foreach ($notices as $notice)
                    @php
                        $data = $notice->data;
                        $isUnread = $notice->read_at === null;
                        $url = $data['url'] ?? null;
                        $accents = ['amber' => 'bg-amber', 'success' => 'bg-success', 'error' => 'bg-error', 'stone' => 'bg-stone'];
                    @endphp

                    <li wire:key="center-{{ $notice->id }}" @class([
                        'group flex flex-col gap-3 border-t border-line-soft px-6 py-4 transition-colors duration-200 first:border-t-0 sm:flex-row sm:items-start sm:gap-4',
                        'bg-surface-tint' => $isUnread,
                        'hover:bg-surface-alt' => ! $isUnread,
                    ])>
                        <div class="flex min-w-0 flex-1 items-start gap-3">
                            {{-- Unread is a bar, not only a tint. --}}
                            <span class="mt-2 h-2 w-2 shrink-0 {{ $isUnread ? ($accents[$data['accent'] ?? 'amber'] ?? 'bg-amber') : 'bg-line' }}" aria-hidden="true"></span>

                            <div class="min-w-0 flex-1">
                                @if ($url)
                                    <button type="button" wire:click="open('{{ $notice->id }}')" class="text-left">
                                        <span @class([
                                            'text-body leading-6 underline-offset-4 hover:underline',
                                            'font-medium text-ink' => $isUnread,
                                            'text-ink-soft' => ! $isUnread,
                                        ])>{{ $data['title'] ?? __('Something happened') }}</span>
                                    </button>
                                @else
                                    <p @class(['text-body leading-6', 'font-medium text-ink' => $isUnread, 'text-ink-soft' => ! $isUnread])>
                                        {{ $data['title'] ?? __('Something happened') }}
                                    </p>
                                @endif

                                @if (! empty($data['body']))
                                    <p class="mt-0.5 text-sm leading-5 text-ink-muted">{{ $data['body'] }}</p>
                                @endif

                                <p class="t-num mt-1 text-sm text-ink-muted">
                                    {{ $notice->created_at->format('H:i') }} · {{ $notice->created_at->diffForHumans() }}
                                    @if ($isUnread)
                                        · <span class="t-overline text-copper-text">{{ __('Unread') }}</span>
                                    @endif
                                </p>
                            </div>
                        </div>

                        <div class="flex shrink-0 flex-wrap items-center gap-1 pl-5 sm:pl-0">
                            @if ($url)
                                <button type="button" wire:click="open('{{ $notice->id }}')" class="t-label border border-line px-2 py-1 text-sm text-ink transition-colors hover:border-copper hover:text-copper">
                                    {{ __('Open') }}
                                </button>
                            @endif

                            @if ($isUnread)
                                <button type="button" wire:click="markRead('{{ $notice->id }}')" class="t-label px-2 py-1 text-sm text-ink-muted transition-colors hover:text-copper">
                                    {{ __('Mark read') }}
                                </button>
                            @else
                                <button type="button" wire:click="markUnread('{{ $notice->id }}')" class="t-label px-2 py-1 text-sm text-ink-muted transition-colors hover:text-copper">
                                    {{ __('Mark unread') }}
                                </button>
                            @endif

                            <button
                                type="button"
                                wire:click="delete('{{ $notice->id }}')"
                                class="t-label px-2 py-1 text-sm text-ink-muted transition-colors hover:text-error lg:opacity-0 lg:group-hover:opacity-100 lg:focus-visible:opacity-100"
                                aria-label="{{ __('Remove “:title”', ['title' => $data['title'] ?? __('this notification')]) }}"
                            >{{ __('Remove') }}</button>
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-card>
    @empty
        {{-- Empty states say what happens next. --}}
        <x-card :title="$show === 'unread' ? __('You are all caught up') : __('No notifications yet')" tone="raised" accent="copper" :lift="false">
            <p class="-mt-2 max-w-prose text-body leading-6 text-ink-soft">
                {{ $show === 'unread'
                    ? __('Nothing is waiting to be read. Everything you have read is under All.')
                    : __('When a notice goes up, a leave is decided or somebody gives you a task, it appears here and in the bell.') }}
            </p>
        </x-card>
    @endforelse

    @if ($page->hasPages())
        <div class="border-t border-line-soft pt-5">{{ $page->links() }}</div>
    @endif
    @endif

    @if ($confirmingClear)
        <x-confirm
            :title="__('Clear read notifications?')"
            :body="trans_choice('{1}The 1 notification you have already read is removed. Unread ones stay.|[2,*]The :count notifications you have already read are removed. Unread ones stay.', $total - $unread, ['count' => $total - $unread])"
            :confirm="__('Clear read')"
            action="clearRead"
            cancel="$set('confirmingClear', false)"
        />
    @endif
</div>
