{{--
    Chat (docs/design/staff-chat-plan.md 10.1). The list and the open chat
    are the browser's (resources/js/chat-page.js, wire:ignore): they change
    every few seconds from the poll, and Livewire redrawing them would send
    the whole page each time. Livewire draws only the two drawers below.

    From md up: the list on the left, the chat on the right. Below md: the
    list only; a chat opens over the whole screen under the top bar, with a
    back arrow.
--}}
@php
    $t = [
        'today' => __('Today'),
        'you' => __('You'),
        'deleted' => __('This message was deleted'),
        'youDeleted' => __('You deleted this message'),
        'sentFile' => __('Sent a file'),
        'typing' => __('typing…'),
        'typingMany' => __(':names are typing…'),
        'notSent' => __('Not sent.'),
        'copied' => __('Message copied.'),
        'copyFailed' => __('Could not copy. Select the text and copy it.'),
        'tooLong' => __('A message can be at most :max characters long.', ['max' => number_format(\App\Models\Chat\Message::MAX_LENGTH)]),
        'deleteMeTitle' => __('Delete this message for you?'),
        'deleteMeBody' => __('It goes from your screen only. Others in this chat still see it.'),
        'deleteMeLabel' => __('Delete for me'),
        'deleteAllTitle' => __('Delete this message for everyone?'),
        'deleteAllBody' => __('Everyone in this chat will see “This message was deleted” in its place.'),
        'deleteAllLabel' => __('Delete for everyone'),
        'clearTitle' => __('Clear this chat?'),
        'clearBody' => __('All messages so far go from your screen only. The other person still has them.'),
        'clearLabel' => __('Clear chat'),
        'pending' => __('Sending'),
        'sent' => __('Sent'),
        'delivered' => __('Delivered'),
        'read' => __('Read'),
        'photo' => __('Photo'),
        'tooManyFiles' => __('Up to :max files can be sent at once.'),
        'fileType' => __('“:name” cannot be sent. Allowed file types: :types.'),
        'fileSize' => __('“:name” is too big. A file can be at most :max.'),
        'fileEmpty' => __('“:name” is empty.'),
        'noFiles' => __('You are not allowed to send files in chat.'),
        'leaveTitle' => __('Leave this group?'),
        'leaveBody' => __('You will still see the messages sent up to now, but you cannot send or get new ones.'),
        'leaveAdmin' => __('If you are the only admin, the person who has been in the group longest becomes admin.'),
        'leaveLabel' => __('Leave group'),
    ];
    $fileLimits = $boot['files'] ?? null;
@endphp

<div data-chat-page>
    <div wire:ignore>
        @if ($boot !== null)
            <div
                x-data="chatPage(@js($boot), @js($t))"
                x-on:chat-start.window="started($event.detail.id)"
                x-on:chat-changed.window="changed()"
                x-on:keydown.escape="menuFor = null; chatMenu = false"
                class="flex h-[calc(100dvh-var(--navbar-height)-6rem)] min-h-[26rem] overflow-hidden border border-line bg-surface-raised"
            >
                {{-- ------------------------------------------------ chat list --}}
                <aside
                    class="flex w-full min-w-0 flex-col border-line md:w-80 md:shrink-0 md:border-r lg:w-96"
                    aria-label="{{ __('Chats') }}"
                >
                    <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
                        <h1 class="t-title text-xl">{{ __('Chat') }}</h1>
                        {{-- Outlined brand button: Send is this page's one primary. --}}
                        <x-button variant="copper" size="sm" class="!gap-2" wire:click="startNew" wire:loading.attr="disabled" wire:target="startNew" data-chat-new>
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>
                            {{ __('New') }}
                        </x-button>
                    </div>

                    <div class="flex flex-col gap-3 border-b border-line px-4 pt-2 pb-3">
                        <label class="block">
                            <span class="sr-only">{{ __('Search chats') }}</span>
                            <input
                                type="search"
                                x-model.debounce.150ms="search"
                                placeholder="{{ __('Search chats') }}"
                                autocomplete="off"
                                class="u-input h-10 w-full bg-transparent text-body text-ink placeholder:text-ink-muted"
                                data-chat-search
                            />
                        </label>

                        <div class="flex gap-2" role="group" aria-label="{{ __('Show') }}">
                            @foreach (['all' => __('All'), 'unread' => __('Unread'), 'groups' => __('Groups')] as $key => $label)
                                {{-- Same look as <x-button variant="ghost" size="sm" :active>; the
                                     choice lives in Alpine here, so the two states swap client-side. --}}
                                <button
                                    type="button"
                                    x-on:click="filter = @js($key)"
                                    x-bind:aria-pressed="(filter === @js($key)).toString()"
                                    x-bind:class="filter === @js($key)
                                        ? 'u-btn-brand bg-copper text-ink-invert border-copper hover:bg-copper-deep hover:border-copper-deep'
                                        : 'u-btn-light bg-transparent text-ink border-line-strong hover:bg-surface-tint hover:border-copper hover:text-copper-text'"
                                    class="u-btn t-label inline-flex h-9 items-center justify-center border px-3"
                                >{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>

                    <ul class="min-h-0 flex-1 overflow-y-auto overscroll-contain" data-chat-list>
                        <template x-for="c in shown" :key="c.id">
                            <li class="border-b border-line-soft">
                                <button
                                    type="button"
                                    x-on:click="openChat(c.id)"
                                    x-bind:aria-current="openId === c.id ? 'true' : null"
                                    x-bind:class="openId === c.id ? 'bg-surface-tint' : 'hover:bg-surface-sunk'"
                                    class="flex w-full items-center gap-3 px-4 py-3 text-left transition-colors"
                                    data-chat-row
                                >
                                    <span class="grid h-11 w-11 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-body text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                                        <template x-if="c.photo_url">
                                            <img :src="c.photo_url" alt="" class="h-full w-full object-cover" loading="lazy" />
                                        </template>
                                        <template x-if="! c.photo_url">
                                            <span x-text="c.initials"></span>
                                        </template>
                                    </span>

                                    <span class="min-w-0 flex-1">
                                        <span class="flex items-baseline justify-between gap-2">
                                            <span class="truncate text-body text-ink" x-bind:class="isUnread(c) ? 'font-semibold' : ''" x-text="c.title"></span>
                                            <span class="t-num shrink-0 text-sm" x-bind:class="c.unread > 0 ? 'text-success font-medium' : 'text-ink-muted'" x-text="c.time"></span>
                                        </span>
                                        <span class="mt-0.5 flex items-center justify-between gap-2">
                                            <span class="flex min-w-0 items-center gap-1 text-sm text-ink-muted">
                                                <template x-if="c.last && c.last.mine && ! c.last.deleted && c.last.type !== 'system'">
                                                    <span class="shrink-0" x-html="tickIcon(tickOf(c.last.id, c.ticks))"></span>
                                                </template>
                                                <span class="truncate" x-bind:class="isUnread(c) ? 'text-ink' : ''" x-text="preview(c)"></span>
                                            </span>
                                            <span class="flex shrink-0 items-center gap-1.5">
                                                <template x-if="c.muted">
                                                    <span class="text-ink-muted" title="{{ __('Muted') }}">
                                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M2 6h2.5L8 3v10L4.5 10H2zM11 6l4 4M15 6l-4 4" /></svg>
                                                        <span class="sr-only">{{ __('Muted') }}</span>
                                                    </span>
                                                </template>
                                                <template x-if="c.pinned">
                                                    <span class="text-ink-muted" title="{{ __('Pinned') }}">
                                                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M6 2h4l-.5 4 2.5 2.5H4L6.5 6zM8 8.5V14" /></svg>
                                                        <span class="sr-only">{{ __('Pinned') }}</span>
                                                    </span>
                                                </template>
                                                {{-- The count says "unread" to a screen reader; green is only the reinforcement. --}}
                                                <template x-if="c.unread > 0">
                                                    <span class="t-num grid h-5 min-w-5 place-items-center rounded-full bg-success px-1.5 text-sm leading-none font-medium text-ink-invert">
                                                        <span x-text="c.unread > 99 ? '99+' : c.unread"></span>
                                                        <span class="sr-only">{{ __('unread') }}</span>
                                                    </span>
                                                </template>
                                                <template x-if="c.unread === 0 && c.marked">
                                                    <span class="h-3 w-3 rounded-full bg-success" title="{{ __('Marked as unread') }}">
                                                        <span class="sr-only">{{ __('Marked as unread') }}</span>
                                                    </span>
                                                </template>
                                            </span>
                                        </span>
                                    </span>
                                </button>
                            </li>
                        </template>

                        <template x-if="convs.length === 0">
                            <li class="px-6 py-12 text-center">
                                <p class="text-body text-ink">{{ __('No chats yet.') }}</p>
                                <p class="mt-1 text-sm text-ink-muted">{{ __('Press + New to start a chat with another staff member.') }}</p>
                            </li>
                        </template>
                        <template x-if="convs.length > 0 && shown.length === 0">
                            <li class="px-6 py-12 text-center">
                                <p class="text-body text-ink" x-show="search !== ''">{{ __('No chat matches your search.') }}</p>
                                <p class="text-body text-ink" x-show="search === '' && filter === 'unread'">{{ __('You have read everything.') }}</p>
                                <p class="text-body text-ink" x-show="search === '' && filter === 'groups'">{{ __('You are not in any group yet.') }}</p>
                            </li>
                        </template>
                    </ul>

                    {{-- Staff are told the school can read chats (staff-chat-plan.md 14 Q3, C7.3). --}}
                    <p class="border-t border-line px-4 py-2 text-sm leading-5 text-ink-muted" data-chat-saved-notice>{{ __('Chats are saved and may be checked by the school.') }}</p>
                </aside>

                {{-- ------------------------------------------------ open chat --}}
                <section
                    x-bind:class="openId ? 'flex' : 'hidden md:flex'"
                    class="fixed inset-x-0 top-(--navbar-height) bottom-0 z-30 min-w-0 flex-1 flex-col bg-surface md:static md:z-auto"
                    aria-label="{{ __('Messages') }}"
                    data-chat-thread
                >
                    {{-- Nothing open yet (from md up). --}}
                    <template x-if="! openId">
                        <div class="grid flex-1 place-items-center px-6 text-center">
                            <div>
                                <p class="text-body text-ink">{{ __('Pick a chat on the left to read it.') }}</p>
                                <p class="mt-1 text-sm text-ink-muted">{{ __('Or press + New to start a chat with another staff member.') }}</p>
                            </div>
                        </div>
                    </template>

                    <template x-if="openId">
                        <div class="flex min-h-0 flex-1 flex-col">
                            <header class="flex items-center gap-3 border-b border-line bg-surface-raised px-3 py-2.5 md:px-4">
                                <button type="button" x-on:click="back()" class="grid h-10 w-10 shrink-0 place-items-center text-ink md:hidden" aria-label="{{ __('Back to chats') }}" data-chat-back>
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-5 w-5" aria-hidden="true"><path d="M12.5 4.5 7 10l5.5 5.5" /></svg>
                                </button>
                                <button
                                    type="button"
                                    x-on:click="groupInfo()"
                                    x-bind:disabled="! conv || conv.type !== 'group'"
                                    class="flex min-w-0 flex-1 items-center gap-3 text-left disabled:cursor-default"
                                    x-bind:aria-label="conv && conv.type === 'group' ? @js(__('Group info')) : null"
                                    data-chat-heading
                                >
                                    <span class="grid h-10 w-10 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-body text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                                        <template x-if="conv && conv.photo_url"><img :src="conv.photo_url" alt="" class="h-full w-full object-cover" /></template>
                                        <template x-if="! conv || ! conv.photo_url"><span x-text="conv ? conv.initials : ''"></span></template>
                                    </span>
                                    <span class="block min-w-0 flex-1">
                                        <span class="block truncate text-body font-medium text-ink" role="heading" aria-level="2" x-text="conv ? conv.title : ''" data-chat-title></span>
                                        <span class="block truncate text-sm text-ink-muted" aria-live="polite">
                                            <span x-show="typingNames.length" class="text-success" x-text="typingLabel()"></span>
                                            <span x-show="! typingNames.length && conv && conv.type === 'group'" class="t-num" x-text="conv ? (conv.members === 1 ? @js(__('1 person')) : @js(__(':count people')).replace(':count', conv.members)) : ''"></span>
                                            <span x-show="! typingNames.length && conv && conv.type === 'group' && conv.muted"> · {{ __('Muted') }}</span>
                                            <span x-show="! typingNames.length && conv && conv.type !== 'group' && conv.muted">{{ __('Muted') }}</span>
                                        </span>
                                    </span>
                                </button>

                                <template x-if="conv && conv.type === 'group'">
                                    <button type="button" x-on:click="groupInfo()" class="t-label hidden h-10 items-center gap-2 px-3 text-ink-muted transition-colors hover:bg-surface-sunk hover:text-ink sm:inline-flex" data-group-info>
                                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5" aria-hidden="true"><circle cx="7.5" cy="7" r="2.75" /><path d="M2.5 16c.6-2.8 2.6-4.25 5-4.25s4.4 1.45 5 4.25" /><circle cx="14" cy="7.5" r="2.25" /><path d="M13.25 11.8c2 .1 3.6 1.4 4.25 4.2" /></svg>
                                        {{ __('Info') }}
                                    </button>
                                </template>

                                {{-- The chat's own menu. --}}
                                <div class="relative" x-on:click.outside="chatMenu = false">
                                    <button
                                        type="button"
                                        x-on:click="chatMenu = ! chatMenu"
                                        x-bind:aria-expanded="chatMenu.toString()"
                                        aria-haspopup="menu"
                                        class="grid h-10 w-10 place-items-center text-ink-muted transition-colors hover:bg-surface-sunk hover:text-ink"
                                        aria-label="{{ __('Chat options') }}"
                                        data-chat-menu
                                    >
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5" aria-hidden="true"><circle cx="10" cy="4.5" r="1.5" /><circle cx="10" cy="10" r="1.5" /><circle cx="10" cy="15.5" r="1.5" /></svg>
                                    </button>
                                    <div x-cloak x-show="chatMenu" x-transition.opacity.duration.100ms class="absolute top-full right-0 z-20 mt-1 w-56 border border-line bg-surface-raised py-1" style="box-shadow: var(--shadow-navbar);" role="menu">
                                        <button type="button" role="menuitem" x-on:click="toggleMute()" class="block w-full px-4 py-2.5 text-left text-body text-ink hover:bg-surface-tint" x-text="conv && conv.muted ? @js(__('Unmute')) : @js(__('Mute'))"></button>
                                        <button type="button" role="menuitem" x-on:click="togglePin()" class="block w-full px-4 py-2.5 text-left text-body text-ink hover:bg-surface-tint" x-text="conv && conv.pinned ? @js(__('Unpin')) : @js(__('Pin to top'))"></button>
                                        <button type="button" role="menuitem" x-on:click="markUnread()" class="block w-full px-4 py-2.5 text-left text-body text-ink hover:bg-surface-tint">{{ __('Mark as unread') }}</button>
                                        <template x-if="conv && conv.type === 'group'">
                                            <button type="button" role="menuitem" x-on:click="groupInfo()" class="block w-full px-4 py-2.5 text-left text-body text-ink hover:bg-surface-tint">{{ __('Group info') }}</button>
                                        </template>
                                        <button type="button" role="menuitem" x-on:click="clearChat()" class="block w-full px-4 py-2.5 text-left text-body text-error hover:bg-surface-tint" data-chat-clear>{{ __('Clear chat') }}</button>
                                        <template x-if="conv && conv.type === 'group' && conv.current">
                                            <button type="button" role="menuitem" x-on:click="leaveGroup()" class="block w-full px-4 py-2.5 text-left text-body text-error hover:bg-surface-tint" data-leave-group>{{ __('Leave group') }}</button>
                                        </template>
                                    </div>
                                </div>
                            </header>

                            {{-- The messages. --}}
                            <div class="relative min-h-0 flex-1">
                                <div
                                    x-ref="scroller"
                                    x-on:scroll.passive="scrolled()"
                                    class="absolute inset-0 overflow-y-auto overscroll-contain px-3 py-4 md:px-6"
                                    role="log"
                                    aria-live="polite"
                                    data-chat-messages
                                >
                                    <div class="flex justify-center pb-3" x-show="hasMore">
                                        <button type="button" x-on:click="loadOlder()" class="t-label text-copper hover:text-copper-deep" x-bind:disabled="loadingOlder">
                                            <span x-show="! loadingOlder">{{ __('Load older messages') }}</span>
                                            <span x-show="loadingOlder">{{ __('Loading…') }}</span>
                                        </button>
                                    </div>

                                    {{-- Loading a chat: grey lines in the shape of messages. --}}
                                    <div x-show="loadingChat" class="flex flex-col gap-3" aria-hidden="true">
                                        <div class="h-10 w-2/3 animate-pulse bg-surface-sunk"></div>
                                        <div class="ml-auto h-10 w-1/2 animate-pulse bg-surface-sunk"></div>
                                        <div class="h-14 w-3/5 animate-pulse bg-surface-sunk"></div>
                                    </div>

                                    <p x-show="! loadingChat && messages.length === 0" class="py-10 text-center text-sm text-ink-muted">{{ __('No messages yet. Say hello!') }}</p>

                                    <ol class="flex flex-col gap-1.5">
                                        <template x-for="row in rows" :key="row.key">
                                            <li>
                                                <template x-if="row.kind === 'day'">
                                                    <div class="my-3 flex items-center gap-3" role="separator">
                                                        <span class="h-px flex-1 bg-line-soft"></span>
                                                        <span class="t-overline text-ink-muted" x-text="row.label"></span>
                                                        <span class="h-px flex-1 bg-line-soft"></span>
                                                    </div>
                                                </template>

                                                <template x-if="row.kind === 'line'">
                                                    <div class="my-2 flex justify-center" x-bind:data-message-id="row.m.id" data-chat-line>
                                                        <p class="max-w-[90%] bg-surface-sunk px-3 py-1 text-center text-sm leading-5 text-ink-muted" x-text="row.m.body"></p>
                                                    </div>
                                                </template>

                                                <template x-if="row.kind === 'msg'">
                                                    <div class="group flex" x-bind:class="row.m.mine ? 'justify-end' : 'justify-start'" x-bind:data-message-id="row.m.id">
                                                        <div class="relative max-w-[85%] min-w-0 md:max-w-[70%]">
                                                            <div
                                                                class="border px-3 py-2"
                                                                x-bind:class="row.m.mine ? 'border-line bg-surface-tint' : 'border-line-soft bg-surface-raised'"
                                                            >
                                                                <p x-show="! row.m.mine && conv && conv.type === 'group'" class="mb-0.5 text-sm font-medium text-copper-text" x-text="row.m.sender_name"></p>

                                                                <template x-if="row.m.reply">
                                                                    <button type="button" x-on:click="jumpTo(row.m.reply.id)" class="mb-1.5 block w-full border-l-[3px] border-copper bg-surface-sunk px-2 py-1 text-left">
                                                                        <span class="block text-sm font-medium text-copper-text" x-text="row.m.reply.sender_name"></span>
                                                                        <span class="block truncate text-sm text-ink-muted" x-text="row.m.reply.deleted ? t.deleted : row.m.reply.body"></span>
                                                                    </button>
                                                                </template>

                                                                <p x-show="row.m.deleted" class="text-body text-ink-muted italic" x-text="row.m.mine ? t.youDeleted : t.deleted"></p>

                                                                {{-- A photo: its preview; tap for full size. --}}
                                                                <template x-if="row.m.file && row.m.file.is_image">
                                                                    <button type="button" x-on:click="view(row.m)" class="block" x-bind:disabled="! row.m.file.url" x-bind:aria-label="@js(__('Open photo')) + ' ' + row.m.file.name" data-chat-photo>
                                                                        <img
                                                                            x-bind:src="row.m.file.thumb_url"
                                                                            alt=""
                                                                            loading="lazy"
                                                                            x-on:load="if (atBottom) toBottom(false)"
                                                                            class="block max-h-72 w-auto max-w-full border border-line-soft bg-surface-sunk object-contain"
                                                                            x-bind:style="photoStyle(row.m.file)"
                                                                        />
                                                                    </button>
                                                                </template>

                                                                {{-- Any other file: its type, name and size; tap to download. --}}
                                                                <template x-if="row.m.file && ! row.m.file.is_image">
                                                                    <a
                                                                        x-bind:href="row.m.file.url || null"
                                                                        class="flex w-52 min-w-0 items-center gap-3 border border-line-soft bg-surface-sunk px-3 py-2 transition-colors hover:border-copper"
                                                                        x-bind:aria-label="@js(__('Download')) + ' ' + row.m.file.name"
                                                                        data-chat-file
                                                                    >
                                                                        <span class="t-label grid h-10 w-12 shrink-0 place-items-center border border-line bg-surface-raised text-sm text-copper-text" x-text="row.m.file.extension" aria-hidden="true"></span>
                                                                        <span class="min-w-0 flex-1">
                                                                            <span class="block truncate text-body text-ink" x-text="row.m.file.name" x-bind:title="row.m.file.name"></span>
                                                                            <span class="t-num block text-sm text-ink-muted" x-text="row.m.file.size_label"></span>
                                                                        </span>
                                                                        <svg x-show="row.m.file.url" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5 shrink-0 text-ink-muted" aria-hidden="true"><path d="M10 3v10m0 0-4-4m4 4 4-4M4 16h12" /></svg>
                                                                    </a>
                                                                </template>

                                                                {{-- Going up: how far. --}}
                                                                <template x-if="row.m.file && row.m.pending">
                                                                    <div class="mt-1.5 h-1 w-full bg-surface-sunk" role="progressbar" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="row.m.progress || 0" aria-label="{{ __('Uploading') }}">
                                                                        <div class="h-full bg-copper transition-[width] duration-200" x-bind:style="`width: ${row.m.progress || 0}%`"></div>
                                                                    </div>
                                                                </template>

                                                                <p x-show="! row.m.deleted && row.m.body" class="text-body leading-6 break-words whitespace-pre-line text-ink" x-text="row.m.body"></p>

                                                                <p class="mt-0.5 flex items-center justify-end gap-1.5 text-sm text-ink-muted">
                                                                    <span x-show="row.m.edited">{{ __('Edited') }}</span>
                                                                    <span class="t-num" x-text="row.m.time"></span>
                                                                    <template x-if="row.m.mine && ! row.m.deleted">
                                                                        <span x-html="tickIcon(tickOf(row.m.id, ticks, row.m))"></span>
                                                                    </template>
                                                                </p>

                                                                <template x-if="row.m.failed">
                                                                    <p class="mt-1 flex flex-wrap items-center justify-end gap-2 text-sm text-error" role="alert">
                                                                        <span x-text="row.m.error || t.notSent"></span>
                                                                        <button type="button" x-show="row.m.retry" x-on:click="retry(row.m)" class="t-label underline">{{ __('Try again') }}</button>
                                                                        <button type="button" x-on:click="discard(row.m)" class="t-label underline">{{ __('Remove') }}</button>
                                                                    </p>
                                                                </template>
                                                            </div>

                                                            {{-- The message's menu: on hover or focus with a mouse, always on a touch screen. --}}
                                                            <template x-if="row.m.id && ! row.m.deleted">
                                                                <div class="absolute top-0" x-bind:class="row.m.mine ? 'right-full mr-1' : 'left-full ml-1'" x-on:click.outside="if (menuFor === row.m.id) menuFor = null">
                                                                    <button
                                                                        type="button"
                                                                        x-on:click="openMenu(row.m, $event)"
                                                                        class="grid h-8 w-8 place-items-center text-ink-muted opacity-100 transition-opacity hover:text-ink focus:opacity-100 md:opacity-0 md:group-hover:opacity-100"
                                                                        x-bind:class="menuFor === row.m.id ? 'md:opacity-100' : ''"
                                                                        x-bind:aria-expanded="(menuFor === row.m.id).toString()"
                                                                        aria-haspopup="menu"
                                                                        aria-label="{{ __('Message options') }}"
                                                                        data-message-menu
                                                                    >
                                                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true"><circle cx="10" cy="4.5" r="1.5" /><circle cx="10" cy="10" r="1.5" /><circle cx="10" cy="15.5" r="1.5" /></svg>
                                                                    </button>
                                                                    <div
                                                                        x-show="menuFor === row.m.id"
                                                                        x-transition.opacity.duration.100ms
                                                                        class="absolute z-20 w-52 border border-line bg-surface-raised py-1"
                                                                        x-bind:class="[menuSide === 'right' ? 'right-0' : 'left-0', menuUp ? 'bottom-full mb-1' : 'top-full mt-1']"
                                                                        style="box-shadow: var(--shadow-navbar);"
                                                                        role="menu"
                                                                    >
                                                                        <button type="button" role="menuitem" x-show="conv && conv.can_send" x-on:click="reply(row.m)" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint">{{ __('Reply') }}</button>
                                                                        <button type="button" role="menuitem" x-show="row.m.body" x-on:click="copy(row.m)" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint">{{ __('Copy') }}</button>
                                                                        <template x-if="row.m.file && row.m.file.url">
                                                                            <a role="menuitem" x-bind:href="row.m.file.url + '?download=1'" x-on:click="menuFor = null" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint">{{ __('Download') }}</a>
                                                                        </template>
                                                                        <button type="button" role="menuitem" x-show="canMessagePrivately(row.m)" x-on:click="messagePrivately(row.m)" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint" data-message-privately>{{ __('Message privately') }}</button>
                                                                        <button type="button" role="menuitem" x-show="row.m.mine" x-on:click="info(row.m)" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint" data-message-info>{{ __('Info') }}</button>
                                                                        <button type="button" role="menuitem" x-show="canEdit(row.m)" x-on:click="startEdit(row.m)" class="block w-full px-4 py-2 text-left text-body text-ink hover:bg-surface-tint" data-message-edit>{{ __('Edit') }}</button>
                                                                        <button type="button" role="menuitem" x-on:click="deleteForMe(row.m)" class="block w-full px-4 py-2 text-left text-body text-error hover:bg-surface-tint">{{ __('Delete for me') }}</button>
                                                                        <button type="button" role="menuitem" x-show="canDelete(row.m)" x-on:click="deleteForEveryone(row.m)" class="block w-full px-4 py-2 text-left text-body text-error hover:bg-surface-tint" data-delete-everyone>{{ __('Delete for everyone') }}</button>
                                                                    </div>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                            </li>
                                        </template>
                                    </ol>
                                </div>

                                {{-- New messages arrived below while reading older ones. --}}
                                <button
                                    type="button"
                                    x-cloak
                                    x-show="newBelow > 0"
                                    x-on:click="toBottom(true)"
                                    class="t-label absolute right-4 bottom-3 border border-copper bg-surface-raised px-3 py-1.5 text-copper"
                                    style="box-shadow: var(--shadow-navbar);"
                                >
                                    <span x-text="newBelow"></span> {{ __('new') }} &darr;
                                </button>
                            </div>

                            {{-- Writing. --}}
                            <footer class="border-t border-line bg-surface-raised px-3 py-2.5 md:px-4">
                                <template x-if="conv && ! conv.can_send">
                                    <p class="py-2 text-center text-sm text-ink-muted" x-text="conv.why_not"></p>
                                </template>

                                <template x-if="conv && conv.can_send">
                                    <div>
                                        <template x-if="replyTo || editing">
                                            <div class="mb-2 flex items-start gap-3 border-l-[3px] border-copper bg-surface-sunk px-3 py-1.5">
                                                <div class="min-w-0 flex-1">
                                                    <p class="text-sm font-medium text-copper-text" x-text="editing ? @js(__('Edit message')) : @js(__('Replying to')) + ' ' + replyTo.sender_name"></p>
                                                    <p class="truncate text-sm text-ink-muted" x-text="editing ? editing.original : (replyTo.body || '')"></p>
                                                </div>
                                                <button type="button" x-on:click="cancelCompose()" class="t-label shrink-0 text-ink-muted hover:text-ink">{{ __('Cancel') }}</button>
                                            </div>
                                        </template>

                                        {{-- Files chosen, waiting for Send. --}}
                                        <template x-if="attachments.length">
                                            <ul class="mb-2 flex gap-2 overflow-x-auto pb-1" aria-label="{{ __('Files to send') }}" data-chat-tray>
                                                <template x-for="a in attachments" :key="a.key">
                                                    <li class="flex w-44 shrink-0 items-center gap-2 border border-line bg-surface-sunk py-1.5 pr-1 pl-2">
                                                        <template x-if="a.preview"><img :src="a.preview" alt="" class="h-9 w-9 shrink-0 border border-line object-cover" /></template>
                                                        <template x-if="! a.preview"><span class="t-label grid h-9 w-9 shrink-0 place-items-center border border-line bg-surface-raised text-sm text-copper-text" x-text="a.ext"></span></template>
                                                        <span class="min-w-0 flex-1">
                                                            <span class="block truncate text-sm text-ink" x-text="a.name"></span>
                                                            <span class="t-num block text-sm text-ink-muted" x-text="a.sizeLabel"></span>
                                                        </span>
                                                        <button type="button" x-on:click="removeAttachment(a.key)" class="grid h-8 w-8 shrink-0 place-items-center text-ink-muted hover:bg-error-fill hover:text-error" x-bind:aria-label="@js(__('Remove')) + ' ' + a.name">&times;</button>
                                                    </li>
                                                </template>
                                            </ul>
                                        </template>

                                        <form x-on:submit.prevent="submit()" class="flex items-end gap-2 md:gap-3">
                                            @if ($fileLimits && $fileLimits['can'])
                                                <label
                                                    class="grid h-10 w-10 shrink-0 cursor-pointer place-items-center text-ink-muted transition-colors hover:bg-surface-sunk hover:text-ink focus-within:outline-2 focus-within:outline-copper"
                                                    x-show="! editing"
                                                    title="{{ __('Attach files (up to :count, :size each)', ['count' => $fileLimits['max_per_send'], 'size' => $fileLimits['max_label']]) }}"
                                                    data-chat-attach
                                                >
                                                    <span class="sr-only">{{ __('Attach files (up to :count, :size each)', ['count' => $fileLimits['max_per_send'], 'size' => $fileLimits['max_label']]) }}</span>
                                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="h-5 w-5" aria-hidden="true"><path d="M15.5 9.5 10 15a3.5 3.5 0 0 1-5-5l6-6a2.25 2.25 0 0 1 3.2 3.2l-6 6a1 1 0 0 1-1.45-1.45L12 6.5" /></svg>
                                                    <input
                                                        type="file"
                                                        multiple
                                                        class="sr-only"
                                                        accept="{{ collect($fileLimits['extensions'])->map(fn ($e) => '.'.$e)->push(in_array('jpg', $fileLimits['extensions'], true) ? '.jpeg' : null)->filter()->implode(',') }}"
                                                        x-on:change="pickFiles($event)"
                                                        data-chat-file-input
                                                    />
                                                </label>
                                            @endif
                                            <label class="min-w-0 flex-1">
                                                <span class="sr-only">{{ __('Type a message') }}</span>
                                                <textarea
                                                    x-ref="composer"
                                                    x-model="draft"
                                                    x-on:input="typed()"
                                                    x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); submit(); }"
                                                    rows="1"
                                                    x-bind:maxlength="boot.maxLength"
                                                    placeholder="{{ __('Type a message') }}"
                                                    class="u-input block max-h-36 min-h-10 w-full resize-none bg-transparent py-2 text-body leading-6 text-ink placeholder:text-ink-muted"
                                                    enterkeyhint="send"
                                                    data-chat-composer
                                                ></textarea>
                                            </label>
                                            <x-button type="submit" x-bind:disabled="! draft.trim() && ! attachments.length" data-chat-send>
                                                <span x-text="editing ? @js(__('Save')) : @js(__('Send'))"></span>
                                            </x-button>
                                        </form>
                                        <p x-show="draft.length > boot.maxLength - 200" class="t-num mt-1 text-right text-sm text-ink-muted" x-text="draft.length + ' / ' + boot.maxLength"></p>
                                    </div>
                                </template>
                            </footer>
                        </div>
                    </template>
                </section>

                {{-- A photo at full size. --}}
                <template x-if="viewer">
                    <div
                        class="fixed inset-0 z-[60] flex flex-col"
                        style="background-color: var(--overlay-scrim);"
                        role="dialog"
                        aria-modal="true"
                        aria-label="{{ __('Photo') }}"
                        x-on:keydown.escape.window="viewer = null"
                        data-chat-viewer
                    >
                        <div class="flex items-center justify-between gap-3 bg-surface-raised px-4 py-2.5">
                            <p class="min-w-0 truncate text-body text-ink" x-text="viewer.name"></p>
                            <div class="flex shrink-0 gap-2">
                                <a x-bind:href="viewer.download" class="u-btn u-btn-light t-label inline-flex h-9 items-center justify-center border border-line-strong bg-transparent px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text">{{ __('Download') }}</a>
                                <x-button size="sm" variant="ghost" x-on:click="viewer = null" x-init="$nextTick(() => $el.focus())">{{ __('Cancel') }}</x-button>
                            </div>
                        </div>
                        <div class="grid min-h-0 flex-1 place-items-center p-4" x-on:click.self="viewer = null">
                            <img :src="viewer.url" alt="" class="max-h-full max-w-full object-contain" />
                        </div>
                    </div>
                </template>
            </div>
        @endif
    </div>

    {{-- ------------------------------------------------ + New: a person, or a new group --}}
    @if ($picker !== null)
        @php $makingGroup = $pickMode === 'group' && $canCreateGroup; @endphp
        <x-drawer close="closePicker" :label="$makingGroup ? __('New group') : __('New chat')" wire:key="chat-picker">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Chat') }}</p>
                <h2 class="t-title mt-1 text-xl">{{ $makingGroup ? __('New group') : __('New chat') }}</h2>
                <p class="mt-1 text-sm text-ink-muted">
                    {{ $makingGroup
                        ? __('Give the group a name and pick the staff in it. You will be its admin.')
                        : __('Pick a staff member to chat with. Only staff who may use chat are listed.') }}
                </p>
                @if ($canCreateGroup)
                    <div class="mt-4 flex gap-2" role="group" aria-label="{{ __('Start') }}">
                        @foreach (['chat' => __('New chat'), 'group' => __('New group')] as $mode => $label)
                            {{-- The app's own toggle button: the chosen one wears the copper fill. --}}
                            <x-button
                                variant="ghost"
                                size="sm"
                                :active="$pickMode === $mode"
                                wire:click="switchPick('{{ $mode }}')"
                                data-pick-mode="{{ $mode }}"
                            >{{ $label }}</x-button>
                        @endforeach
                    </div>
                @endif
            </x-slot:header>

            @if ($makingGroup)
                <div class="grid max-w-3xl gap-6 md:grid-cols-[minmax(0,1fr)_auto]">
                    <x-form.field name="groupTitle" :label="__('Group name')" wire:model.blur="groupTitle" maxlength="{{ \App\Services\Chat\GroupService::MAX_TITLE }}" autocomplete="off" required autofocus data-group-title />

                    <div class="flex items-end gap-3">
                        <span class="grid h-14 w-14 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-sm text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                            @if ($groupPhoto && ! $errors->has('groupPhoto'))
                                <img src="{{ $groupPhoto->temporaryUrl() }}" alt="" class="h-full w-full object-cover" />
                            @else
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-6 w-6" aria-hidden="true"><circle cx="7.5" cy="7" r="2.75" /><path d="M2.5 16c.6-2.8 2.6-4.25 5-4.25s4.4 1.45 5 4.25" /><circle cx="14" cy="7.5" r="2.25" /><path d="M13.25 11.8c2 .1 3.6 1.4 4.25 4.2" /></svg>
                            @endif
                        </span>
                        <div class="flex flex-col gap-1">
                            <label class="t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:bg-surface-sunk focus-within:outline-2 focus-within:outline-copper">
                                {{ $groupPhoto ? __('Change photo') : __('Add photo') }}
                                <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" wire:model="groupPhoto" />
                            </label>
                            <span wire:loading wire:target="groupPhoto" class="t-label text-sm text-ink-muted">{{ __('Loading…') }}</span>
                        </div>
                    </div>
                </div>
                @error('groupPhoto')
                    <p class="-mt-6 font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                @enderror

                <x-form.checkbox
                    name="groupAdminsOnly"
                    wire:model="groupAdminsOnly"
                    :label="__('Only admins can send messages')"
                    :helper="__('For notice-type groups. Everybody else can read but not write. You can change this later in Group info.')"
                />

                {{-- Who is in it so far. --}}
                <section class="flex flex-col gap-3" aria-labelledby="group-picked-heading">
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 id="group-picked-heading" class="t-overline text-ink-muted">{{ __('People in the group') }}</h3>
                        <p class="t-num text-sm text-ink-muted">{{ __(':count picked, you as well', ['count' => count($picked)]) }}</p>
                    </div>
                    @if ($picked === [])
                        <p class="text-sm text-ink-muted">{{ __('Nobody picked yet. Press a name below to add them.') }}</p>
                    @else
                        <ul class="flex flex-wrap gap-2" data-group-chips>
                            @foreach ($picked as $person)
                                <li wire:key="chip-{{ $person['user_id'] }}" class="inline-flex max-w-full items-center border border-line bg-surface-sunk text-sm text-ink">
                                    <span class="min-w-0 truncate py-1 pl-2.5">{{ $person['name'] }}</span>
                                    <button type="button" wire:click="togglePicked({{ $person['user_id'] }})" class="flex h-8 w-8 shrink-0 items-center justify-center text-ink-muted transition-colors hover:bg-error-fill hover:text-error" aria-label="{{ __('Remove :name', ['name' => $person['name']]) }}">&times;</button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @error('groupPicked')
                        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                    @enderror
                </section>
            @endif

            <div class="grid gap-6 md:grid-cols-2">
                <x-form.field name="pickSearch" :label="__('Search by name')" wire:model.live.debounce.300ms="pickSearch" autocomplete="off" :autofocus="! $makingGroup" />
                <x-form.select name="pickRole" :label="__('Role')" keyed :options="$roles" :placeholder="__('All roles')" wire:model.live="pickRole" />
            </div>

            <div class="relative">
                <div wire:loading.flex wire:target="pickSearch,pickRole" class="absolute inset-0 z-10 items-start justify-center bg-surface/70 pt-6">
                    <span class="t-label text-ink-muted">{{ __('Loading…') }}</span>
                </div>

                @if ($picker['people'] === [])
                    <div class="py-10 text-center">
                        <p class="text-body text-ink">{{ __('Nobody found.') }}</p>
                        <p class="mt-1 text-sm text-ink-muted">{{ $pickSearch !== '' || $pickRole !== '' ? __('Try another name or role.') : __('No other staff member may use chat yet. The admin can give Chat on Settings → Permissions.') }}</p>
                    </div>
                @else
                    <ul class="grid gap-x-6 sm:grid-cols-2 xl:grid-cols-3" data-chat-picker>
                        @foreach ($picker['people'] as $person)
                            @php $chosen = $makingGroup && in_array($person['user_id'], $groupPicked, true); @endphp
                            <li wire:key="pick-{{ $person['user_id'] }}" class="border-b border-line-soft">
                                <button
                                    type="button"
                                    @if ($makingGroup)
                                        wire:click="togglePicked({{ $person['user_id'] }})"
                                        aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                    @else
                                        wire:click="startChat({{ $person['user_id'] }})"
                                        wire:loading.attr="disabled"
                                        wire:target="startChat"
                                    @endif
                                    data-pick="{{ $person['user_id'] }}"
                                    @class([
                                        'flex w-full items-center gap-3 px-2 py-3 text-left transition-colors',
                                        'bg-surface-tint' => $chosen,
                                        'hover:bg-surface-tint' => ! $chosen,
                                    ])
                                >
                                    <span class="grid h-10 w-10 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-body text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                                        @if ($person['photo_url'])
                                            <img src="{{ $person['photo_url'] }}" alt="" class="h-full w-full object-cover" loading="lazy" />
                                        @else
                                            {{ $person['initials'] }}
                                        @endif
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-body text-ink">{{ $person['name'] }}</span>
                                        <span class="block truncate text-sm text-ink-muted">{{ $person['role'] }}</span>
                                    </span>
                                    @if ($makingGroup)
                                        <span @class(['t-label shrink-0 text-sm', 'text-success' => $chosen, 'text-copper-text' => ! $chosen])>
                                            {{ $chosen ? __('Added') : '+ '.__('Add') }}
                                        </span>
                                    @endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    @if ($picker['more'])
                        <p class="mt-4 text-sm text-ink-muted">{{ __('More staff match. Type more of the name to find the right person.') }}</p>
                    @endif
                @endif
            </div>

            @if ($makingGroup)
                <x-slot:footer>
                    <x-button wire:click="createGroup" wire:loading.attr="disabled" wire:target="createGroup,groupPhoto" data-group-create>
                        <span wire:loading.remove wire:target="createGroup">{{ __('Make group') }}</span>
                        <span wire:loading wire:target="createGroup">{{ __('Making…') }}</span>
                    </x-button>
                    <x-button variant="ghost" wire:click="closePicker">{{ __('Cancel') }}</x-button>
                </x-slot:footer>
            @endif
        </x-drawer>
    @endif

    {{-- ------------------------------------------------ Group info --}}
    @if ($group !== null)
        @php
            $isAdmin = $group['me']['admin'];
            $count = count($group['members']);
        @endphp
        <x-drawer close="closeGroup" :label="__('Group info')" wire:key="chat-group">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Group info') }}</p>
                <h2 class="t-title mt-1 text-xl break-words" data-group-name>{{ $group['title'] }}</h2>
                <p class="t-num mt-1 text-sm text-ink-muted">
                    {{ trans_choice('{1}1 person|[2,*]:count people', $count, ['count' => $count]) }}
                    · {{ __('Made by :name on :date', ['name' => $group['created_by_name'], 'date' => \Illuminate\Support\Carbon::parse($group['created_at'])->format('d/m/Y')]) }}
                </p>
            </x-slot:header>

            @unless ($group['me']['current'])
                <p class="max-w-prose border-l-[3px] border-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-muted">{{ __('You are no longer in this group. You can read the messages sent up to when you left.') }}</p>
            @endunless

            {{-- Photo and name. --}}
            <section class="flex max-w-3xl flex-wrap items-start gap-6">
                <span class="grid h-24 w-24 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-2xl text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                    @if ($group['has_photo'])
                        <img src="{{ $group['photo_url'] }}" alt="" class="h-full w-full object-cover" />
                    @else
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.25" class="h-10 w-10" aria-hidden="true"><circle cx="7.5" cy="7" r="2.75" /><path d="M2.5 16c.6-2.8 2.6-4.25 5-4.25s4.4 1.45 5 4.25" /><circle cx="14" cy="7.5" r="2.25" /><path d="M13.25 11.8c2 .1 3.6 1.4 4.25 4.2" /></svg>
                    @endif
                </span>

                <div class="flex min-w-0 flex-1 flex-col gap-3">
                    @if ($isAdmin && $renaming)
                        <form wire:submit="saveRename" class="flex flex-col gap-3">
                            <x-form.field name="renameTo" :label="__('Group name')" wire:model="renameTo" maxlength="{{ \App\Services\Chat\GroupService::MAX_TITLE }}" autocomplete="off" autofocus data-group-rename-input />
                            <div class="flex flex-wrap gap-3">
                                <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveRename">{{ __('Save') }}</x-button>
                                <x-button size="sm" variant="ghost" wire:click="cancelRename">{{ __('Cancel') }}</x-button>
                            </div>
                        </form>
                    @elseif ($isAdmin)
                        <div class="flex flex-wrap gap-3">
                            <x-button size="sm" variant="ghost" wire:click="startRename" data-group-rename>{{ __('Change name') }}</x-button>
                            <label class="u-btn u-btn-light t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text focus-within:outline-2 focus-within:outline-copper">
                                <span wire:loading.remove wire:target="newGroupPhoto">{{ $group['has_photo'] ? __('Change photo') : __('Add photo') }}</span>
                                <span wire:loading wire:target="newGroupPhoto">{{ __('Loading…') }}</span>
                                <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" wire:model="newGroupPhoto" data-group-photo-input />
                            </label>
                            @if ($group['has_photo'])
                                <x-button size="sm" variant="ghost-danger"
                                    x-on:click="appConfirm({ title: @js(__('Remove the group photo?')), message: @js(__('The group will show its icon instead.')), confirmLabel: @js(__('Remove photo')), danger: true }).then((ok) => ok && $wire.removeGroupPhoto())">
                                    {{ __('Remove photo') }}
                                </x-button>
                            @endif
                        </div>
                        @error('newGroupPhoto')
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                        @enderror
                    @endif

                    {{-- Who may write. --}}
                    @if ($isAdmin)
                        <label class="flex max-w-prose items-start gap-3 text-body leading-6 text-ink">
                            <input
                                type="checkbox"
                                class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                @checked($group['only_admins_send'])
                                x-on:change="$wire.setAdminsOnly($event.target.checked)"
                                data-group-admins-only
                            />
                            <span>
                                {{ __('Only admins can send messages') }}
                                <span class="block font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Everybody else can read but not write.') }}</span>
                            </span>
                        </label>
                    @elseif ($group['only_admins_send'])
                        <p class="text-body text-ink-muted">{{ __('Only admins can send messages in this group.') }}</p>
                    @endif
                </div>
            </section>

            {{-- The people in it. --}}
            <section class="flex max-w-3xl flex-col" aria-labelledby="group-people-heading">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 id="group-people-heading" class="t-overline text-ink-muted">
                        {{ __('People') }} <span class="t-num">({{ $count }} / {{ $group['max_members'] }})</span>
                    </h3>
                    @if ($isAdmin && ! $adding)
                        <x-button size="sm" variant="copper" wire:click="startAdding" data-group-add>+ {{ __('Add people') }}</x-button>
                    @endif
                </div>
                <div class="mt-2 border-t border-line"></div>

                @if ($isAdmin && $adding && $addable !== null)
                    <div class="flex flex-col gap-4 border-b border-line bg-surface-sunk px-4 py-4" data-group-adding>
                        <div class="grid gap-6 md:grid-cols-2">
                            <x-form.field name="addSearch" :label="__('Search by name')" wire:model.live.debounce.300ms="addSearch" autocomplete="off" autofocus />
                            <x-form.select name="addRole" :label="__('Role')" keyed :options="app(\App\Services\Chat\ChatDirectory::class)->roleOptions()" :placeholder="__('All roles')" wire:model.live="addRole" />
                        </div>

                        @if ($addable['people'] === [])
                            <p class="py-3 text-sm text-ink-muted">{{ $addSearch !== '' || $addRole !== '' ? __('Nobody else matches. Try another name or role.') : __('Everybody who may use chat is in this group already.') }}</p>
                        @else
                            <ul class="grid max-h-80 gap-x-6 overflow-y-auto sm:grid-cols-2" data-group-candidates>
                                @foreach ($addable['people'] as $person)
                                    @php $chosen = in_array($person['user_id'], $addPicked, true); @endphp
                                    <li wire:key="add-{{ $person['user_id'] }}" class="border-b border-line-soft">
                                        <button
                                            type="button"
                                            wire:click="toggleAdd({{ $person['user_id'] }})"
                                            aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                            data-add="{{ $person['user_id'] }}"
                                            @class(['flex w-full items-center gap-3 px-2 py-2.5 text-left transition-colors', 'bg-surface-tint' => $chosen, 'hover:bg-surface-tint' => ! $chosen])
                                        >
                                            <span class="min-w-0 flex-1">
                                                <span class="block truncate text-body text-ink">{{ $person['name'] }}</span>
                                                <span class="block truncate text-sm text-ink-muted">{{ $person['role'] }}</span>
                                            </span>
                                            <span @class(['t-label shrink-0 text-sm', 'text-success' => $chosen, 'text-copper-text' => ! $chosen])>{{ $chosen ? __('Added') : '+ '.__('Add') }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <div class="flex flex-wrap gap-3">
                            <x-button size="sm" wire:click="addPeople" wire:loading.attr="disabled" wire:target="addPeople" :disabled="$addPicked === []" data-group-add-save>
                                {{ $addPicked === [] ? __('Add') : trans_choice('{1}Add 1 person|[2,*]Add :count people', count($addPicked), ['count' => count($addPicked)]) }}
                            </x-button>
                            <x-button size="sm" variant="ghost" wire:click="stopAdding">{{ __('Cancel') }}</x-button>
                        </div>
                    </div>
                @endif

                <ul data-group-members>
                    @foreach ($group['members'] as $member)
                        <li wire:key="member-{{ $member['user_id'] }}" class="flex flex-wrap items-center gap-3 border-b border-line-soft py-3" data-member="{{ $member['user_id'] }}">
                            <span class="grid h-10 w-10 shrink-0 place-items-center overflow-hidden border border-line bg-surface-sunk text-body text-ink-muted" style="border-radius: var(--radius-avatar);" aria-hidden="true">
                                @if ($member['photo_url'])
                                    <img src="{{ $member['photo_url'] }}" alt="" class="h-full w-full object-cover" loading="lazy" />
                                @else
                                    {{ $member['initials'] }}
                                @endif
                            </span>
                            <span class="min-w-0 flex-1 basis-40">
                                <span class="block truncate text-body text-ink">{{ $member['me'] ? __('You') : $member['label'] }}</span>
                                @if ($member['admin'])
                                    <span class="t-label text-sm text-copper-text">{{ __('Group admin') }}</span>
                                @endif
                            </span>
                            @unless ($member['me'])
                                <span class="flex shrink-0 flex-wrap items-center gap-2">
                                    @if ($member['has_chat'] && ! $member['left'])
                                        <x-button size="sm" variant="copper" wire:click="messageMember({{ $member['user_id'] }})" wire:loading.attr="disabled" wire:target="messageMember({{ $member['user_id'] }})" data-message-member="{{ $member['user_id'] }}">{{ __('Message') }}</x-button>
                                    @else
                                        <span class="t-label text-sm text-ink-muted" data-no-chat="{{ $member['user_id'] }}">{{ __('Cannot use chat') }}</span>
                                    @endif
                                    @if ($isAdmin)
                                        @if ($member['admin'])
                                            <x-button size="sm" variant="ghost" wire:click="removeAdmin({{ $member['user_id'] }})" wire:loading.attr="disabled" data-unadmin="{{ $member['user_id'] }}">{{ __('Remove as admin') }}</x-button>
                                        @else
                                            <x-button size="sm" variant="ghost" wire:click="makeAdmin({{ $member['user_id'] }})" wire:loading.attr="disabled" data-admin="{{ $member['user_id'] }}">{{ __('Make admin') }}</x-button>
                                        @endif
                                        <x-button size="sm" variant="ghost-danger" data-remove="{{ $member['user_id'] }}"
                                            x-on:click="appConfirm({ title: @js(__('Remove :name from the group?', ['name' => $member['name']])), message: @js(__('They keep the messages sent up to now, but cannot send or get new ones.')), confirmLabel: @js(__('Remove')), danger: true }).then((ok) => ok && $wire.removePerson({{ $member['user_id'] }}))">
                                            {{ __('Remove') }}
                                        </x-button>
                                    @endif
                                </span>
                            @endunless
                        </li>
                    @endforeach
                </ul>
            </section>

            <x-slot:footer>
                @if ($group['me']['current'])
                    <x-button variant="ghost-danger" data-group-leave
                        x-on:click="appConfirm({ title: @js(__('Leave this group?')), message: @js($isAdmin ? __('You will still see the messages sent up to now, but you cannot send or get new ones.').' '.__('If you are the only admin, the person who has been in the group longest becomes admin.') : __('You will still see the messages sent up to now, but you cannot send or get new ones.')), confirmLabel: @js(__('Leave group')), danger: true }).then((ok) => ok && $wire.leaveGroup())">
                        {{ __('Leave group') }}
                    </x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------ Message info --}}
    @if ($info !== null)
        <x-drawer close="closeInfo" :label="__('Message info')" wire:key="chat-info">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Chat') }}</p>
                <h2 class="t-title mt-1 text-xl">{{ __('Message info') }}</h2>
                <p class="t-num mt-1 text-sm text-ink-muted">{{ __('Sent :time', ['time' => $info['sent']]) }}</p>
            </x-slot:header>

            <div class="max-w-prose border-l-[3px] border-copper bg-surface-tint px-4 py-3">
                <p class="text-body leading-6 break-words whitespace-pre-line text-ink">{{ $info['body'] ?? __('This message was deleted') }}</p>
            </div>

            @foreach ([
                'read' => [__('Read by'), __('Nobody has read it yet.')],
                'delivered' => [__('Delivered to'), __('It has not reached anybody yet.')],
                'waiting' => [__('Not delivered yet'), null],
            ] as $key => [$heading, $none])
                @if ($info[$key] !== [] || $none !== null)
                    <section class="max-w-2xl" data-info-{{ $key }}>
                        <h3 class="t-overline text-ink-muted">{{ $heading }}</h3>
                        <div class="mt-2 border-t border-line"></div>
                        @if ($info[$key] === [])
                            <p class="py-3 text-sm text-ink-muted">{{ $none }}</p>
                        @else
                            <ul>
                                @foreach ($info[$key] as $row)
                                    <li class="flex items-center justify-between gap-4 border-b border-line-soft py-3">
                                        <span class="truncate text-body text-ink">{{ $row['name'] }}</span>
                                        <span class="t-num shrink-0 text-sm text-ink-muted">{{ $row['at'] ?? '' }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endif
            @endforeach
        </x-drawer>
    @endif
</div>
