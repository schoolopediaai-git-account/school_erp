{{--
 | Settings -> Chat log (staff-chat-plan.md 10.3). Read-only by construction:
 | the component has no method that sends, changes or deletes, and the chat
 | rows themselves keep deleted and changed text for exactly this page.
 |
 | The chat list stacks into cards below md (data-stack); an open chat is a
 | drawer, its messages one plain column that wraps at any width.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Chat log')"
        :subtitle="__('Read any staff chat, with deleted and changed messages, files and group changes. Nothing here can be changed. Opening a chat is written in the Activity log.')"
    />

    {{-- ------------------------------------------------------------ filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-start gap-4">
            <div class="w-full sm:w-44">
                <x-form.select
                    name="staff" :label="__('Staff member')" wire:model.live="staff"
                    :options="$staffOptions" :keyed="true"
                    :placeholder="__('Anyone')"
                    :helper="__('Shows every chat they are or were in.')"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select
                    name="group" :label="__('Group')" wire:model.live="group"
                    :options="$groupOptions" :keyed="true"
                    :placeholder="__('Any group')"
                />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" wire:model.live="to" />
            </div>
        </div>

        @if ($staff || $group || $from || $to)
            <div class="mt-5 border-t border-line-soft pt-4">
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------------- chats --}}
    <x-card :lift="false" tone="raised" accent="copper" class="relative min-w-0">
        <div wire:loading.delay wire:target="staff, group, from, to, clearFilters, gotoPage, nextPage, previousPage" class="absolute inset-x-0 top-0 h-0.5 bg-copper" aria-hidden="true"></div>

        @if ($backwards)
            <div class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" role="alert">
                <p class="t-overline text-warning">{{ __('Dates the wrong way round') }}</p>
                <p class="mt-1 text-body text-warning">{{ __('The From date is after the To date. Change one of them.') }}</p>
            </div>
        @elseif ($chats->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No chats found') }}</p>
                <p class="mt-1 text-body text-ink-muted">
                    {{ $staff || $group || $from || $to ? __('Try other dates, or clear the filters.') : __('No staff member has chatted yet.') }}
                </p>
            </div>
        @else
            <p class="t-overline mb-4 text-ink-muted">
                {{ trans_choice('{1}1 chat|[2,*]:count chats', $chats->total(), ['count' => number_format($chats->total())]) }}
            </p>

            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full border-collapse text-body md:min-w-[44rem]" data-stack>
                    <thead>
                        <tr class="border-b border-line">
                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Chat') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('People') }}</th>
                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ $from || $to ? __('Messages in these dates') : __('Messages') }}</th>
                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Last message') }}</th>
                            <th class="px-6 py-3"><span class="sr-only">{{ __('Open') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($chats as $chat)
                            <tr class="border-b border-line-soft align-top" wire:key="chat-log-row-{{ $chat['id'] }}" data-chat-log-row>
                                <td data-cell="identity" class="px-6 py-3">
                                    <span class="block font-medium break-words text-ink">{{ $chat['title'] }}</span>
                                    <span class="t-overline block text-ink-muted">{{ $chat['is_group'] ? __('Group') : __('One-to-one') }}</span>
                                </td>
                                <td data-label="{{ __('People') }}" class="px-4 py-3 text-ink-soft">
                                    @if ($chat['is_group'])
                                        {{ trans_choice('{0}Nobody now|{1}1 person now|[2,*]:count people now', $chat['current_count'], ['count' => $chat['current_count']]) }}
                                        @if (count($chat['people']) > $chat['current_count'])
                                            <span class="block text-sm text-ink-muted">{{ trans_choice('{1}and 1 who left|[2,*]and :count who left', count($chat['people']) - $chat['current_count'], ['count' => count($chat['people']) - $chat['current_count']]) }}</span>
                                        @endif
                                    @else
                                        <span class="break-words">{{ implode(', ', $chat['people']) }}</span>
                                    @endif
                                </td>
                                <td data-label="{{ $from || $to ? __('Messages in these dates') : __('Messages') }}" class="t-num px-4 py-3 text-right text-ink">{{ number_format($chat['message_count']) }}</td>
                                <td data-label="{{ __('Last message') }}" class="t-num px-4 py-3 whitespace-nowrap text-ink-soft">
                                    {{ $chat['last_message_at']?->format('d/m/Y H:i') ?? '—' }}
                                </td>
                                <td data-label="" class="px-6 py-3 text-right">
                                    <x-button size="sm" variant="ghost" wire:click="open({{ $chat['id'] }})" wire:loading.attr="disabled" wire:target="open({{ $chat['id'] }})" data-chat-log-open="{{ $chat['id'] }}">
                                        <span wire:loading.remove wire:target="open({{ $chat['id'] }})">{{ __('Read') }}</span>
                                        <span wire:loading wire:target="open({{ $chat['id'] }})">{{ __('Opening…') }}</span>
                                    </x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($chats->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                    {{ $chats->onEachSide(0)->links() }}
                </div>
            @endif
        @endif
    </x-card>

    {{-- ---------------------------------------------------------- open chat --}}
    @if ($open)
        <x-drawer wire:key="chat-log-drawer" close="close" :label="__('Chat log')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Chat log') }} · {{ $open['is_group'] ? __('Group') : __('One-to-one') }} · {{ __('Read-only') }}</p>
                <h2 class="t-title mt-1 text-xl break-words" data-chat-log-title>{{ $open['title'] }}</h2>
                @if ($rangeFrom || $rangeTo)
                    <p class="t-num mt-1 text-sm text-ink-muted">
                        {{ __('Only :from to :to', [
                            'from' => $rangeFrom?->format('d/m/Y') ?? __('the start'),
                            'to' => $rangeTo?->format('d/m/Y') ?? __('today'),
                        ]) }}
                    </p>
                @endif
            </x-slot:header>

            <div class="flex flex-wrap gap-2" role="tablist" aria-label="{{ __('Show') }}">
                @foreach (['messages' => __('Messages'), 'changes' => __('Changes'), 'people' => __('People')] as $key => $label)
                    <button
                        type="button"
                        role="tab"
                        wire:click="showTab('{{ $key }}')"
                        aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                        @class([
                            't-label rounded-full border px-3 py-1 transition-colors',
                            'border-copper bg-copper text-ink-invert' => $tab === $key,
                            'border-line text-ink-muted hover:text-ink' => $tab !== $key,
                        ])
                        data-chat-log-tab="{{ $key }}"
                    >{{ $label }}</button>
                @endforeach
            </div>

            <div wire:loading.delay wire:target="showTab, gotoPage, nextPage, previousPage" class="text-sm text-ink-muted" role="status">{{ __('Loading…') }}</div>

            {{-- -------------------------------------------------- messages --}}
            @if ($tab === 'messages' && $messages)
                @if ($messages->isEmpty())
                    <p class="py-8 text-center text-body text-ink-muted">{{ __('No messages in these dates.') }}</p>
                @else
                    <p class="t-overline text-ink-muted">
                        {{ __('Messages :first–:last of :total, oldest first', ['first' => number_format($messages->firstItem()), 'last' => number_format($messages->lastItem()), 'total' => number_format($messages->total())]) }}
                    </p>

                    <ol class="flex flex-col" data-chat-log-messages>
                        @php $lastDay = null; @endphp
                        @foreach ($messages as $m)
                            @php $day = $m['at']?->format('d/m/Y'); @endphp
                            @if ($day !== $lastDay)
                                <li class="t-overline py-3 text-center text-ink-muted" wire:key="day-{{ $m['id'] }}">{{ $m['at']?->format('l, d/m/Y') }}</li>
                                @php $lastDay = $day; @endphp
                            @endif

                            @if ($m['system'])
                                <li class="py-2 text-center text-sm text-ink-muted" wire:key="msg-{{ $m['id'] }}" data-chat-log-line>
                                    {{ $m['text'] }} <span class="t-num">· {{ $m['at']?->format('H:i') }}</span>
                                </li>
                            @else
                                <li @class([
                                    'border-b border-line-soft py-3',
                                    'border-l-[3px] border-l-error bg-error-fill pl-3' => $m['deleted_at'],
                                ]) wire:key="msg-{{ $m['id'] }}" data-chat-log-message="{{ $m['id'] }}">
                                    <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                        <span class="font-medium break-words text-ink">{{ $m['sender'] }}</span>
                                        <span class="t-num text-sm text-ink-muted">{{ $m['at']?->format('H:i:s') }}</span>
                                        @if ($m['edited_at'])
                                            <span class="t-overline text-warning" data-chat-log-edited>{{ __('Edited at :time', ['time' => $m['edited_at']->format('d/m/Y H:i')]) }}</span>
                                        @endif
                                    </div>

                                    @if ($m['deleted_at'])
                                        <p class="t-overline mt-1 text-error" data-chat-log-deleted>
                                            {{ __('Deleted by :name at :time', ['name' => $m['deleted_by'] ?? __('Unknown'), 'time' => $m['deleted_at']->format('d/m/Y H:i')]) }}
                                        </p>
                                    @endif

                                    @if ($m['reply'])
                                        <p class="mt-2 border-l-2 border-line-strong pl-3 text-sm text-ink-muted break-words">
                                            {{ __('Reply to :name:', ['name' => $m['reply']['sender']]) }} {{ $m['reply']['text'] }}
                                        </p>
                                    @endif

                                    @if ($m['body'] !== '')
                                        <p class="mt-1 text-body whitespace-pre-line break-words text-ink">{{ $m['body'] }}</p>
                                    @endif

                                    @if ($m['file'])
                                        <div class="mt-2 flex flex-wrap items-center gap-3">
                                            @if ($m['file']['thumb_url'])
                                                <a href="{{ $m['file']['url'] }}" target="_blank" rel="noopener" class="block border border-line">
                                                    <img src="{{ $m['file']['thumb_url'] }}" alt="{{ $m['file']['name'] }}" class="h-24 w-24 object-cover" loading="lazy">
                                                </a>
                                            @endif
                                            <div class="min-w-0">
                                                <p class="text-sm break-all text-ink">{{ $m['file']['name'] }}</p>
                                                <p class="t-num text-sm text-ink-muted">{{ $m['file']['size_label'] }}</p>
                                                <p class="mt-1 flex gap-4">
                                                    <a href="{{ $m['file']['url'] }}" target="_blank" rel="noopener" class="t-label text-copper-text underline-offset-4 hover:underline">{{ __('Open') }}</a>
                                                    <a href="{{ $m['file']['download_url'] }}" class="t-label text-copper-text underline-offset-4 hover:underline" data-chat-log-download>{{ __('Download') }}</a>
                                                </p>
                                            </div>
                                        </div>
                                    @endif

                                    @if ($m['edits'] !== [])
                                        <div class="mt-2 flex flex-col gap-1 border-l-2 border-l-warning pl-3">
                                            @foreach ($m['edits'] as $edit)
                                                <p class="text-sm break-words text-ink-muted">
                                                    <span class="t-overline text-warning">{{ __('Before, till :time', ['time' => $edit['at']?->format('d/m/Y H:i')]) }}</span>
                                                    <span class="block whitespace-pre-line">{{ $edit['old'] }}</span>
                                                </p>
                                            @endforeach
                                        </div>
                                    @endif
                                </li>
                            @endif
                        @endforeach
                    </ol>

                    @if ($messages->hasPages())
                        <div class="overflow-x-auto border-t border-line-soft pt-5">
                            {{ $messages->onEachSide(0)->links() }}
                        </div>
                    @endif
                @endif
            @endif

            {{-- --------------------------------------------------- changes --}}
            @if ($tab === 'changes' && $events)
                @if ($events->isEmpty())
                    <p class="py-8 text-center text-body text-ink-muted">{{ __('No changes in these dates.') }}</p>
                @else
                    <ol class="flex flex-col" data-chat-log-events>
                        @foreach ($events as $e)
                            <li class="grid grid-cols-1 gap-1 border-b border-line-soft py-3 sm:grid-cols-[10rem_minmax(0,1fr)] sm:gap-4" wire:key="ev-{{ $e['id'] }}">
                                <span class="t-num text-sm text-ink-muted">{{ $e['at']?->format('d/m/Y H:i') }}</span>
                                <span class="min-w-0">
                                    <span class="block break-words text-ink">{{ $e['what'] }}</span>
                                    @if ($e['old'] !== null)
                                        <span class="mt-1 block text-sm break-words whitespace-pre-line text-ink-muted">{{ __('It said: :text', ['text' => $e['old']]) }}</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ol>

                    @if ($events->hasPages())
                        <div class="overflow-x-auto border-t border-line-soft pt-5">
                            {{ $events->onEachSide(0)->links() }}
                        </div>
                    @endif
                @endif
            @endif

            {{-- ---------------------------------------------------- people --}}
            @if ($tab === 'people')
                <p class="text-sm text-ink-muted">
                    {{ __('Started by :name on :date.', ['name' => $open['created_by'], 'date' => $open['created_at']?->format('d/m/Y') ?? '—']) }}
                </p>
                <ul class="flex flex-col" data-chat-log-people>
                    @foreach ($open['members'] as $i => $person)
                        <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-line-soft py-3" wire:key="person-{{ $i }}">
                            <span class="min-w-0 break-words text-ink">
                                {{ $person['name'] }}
                                @if ($person['admin'])
                                    <span class="t-overline ml-2 text-copper-text">{{ __('Admin') }}</span>
                                @endif
                            </span>
                            <span class="t-num text-sm text-ink-muted">
                                {{ __('Joined :date', ['date' => $person['joined_at']?->format('d/m/Y') ?? '—']) }}
                                @if ($person['left_at'])
                                    · {{ __('Left :date', ['date' => $person['left_at']->format('d/m/Y')]) }}
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <x-slot:footer>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
