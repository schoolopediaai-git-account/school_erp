{{--
 | The school assistant (docs/design/chatbot-no-ai.md, section 8): a round Help
 | button on every staff page and the chat window it opens.
 |
 | A chat widget, not a drawer - the one deliberate exception to "every side
 | panel is <x-drawer>" (owner, 2026-10-04). A messenger window anchored above
 | the button, about 392px by 600px, rounded and shadowed (u-chat-window); the
 | whole screen below sm, sized with 100dvh so the browser bar and the
 | keyboard never hide the box you type in.
 |
 | Everything the bot says is plain text from ChatReply, drawn escaped with
 | its line breaks kept by white-space: pre-line. A reply that has just
 | arrived types itself out (resources/js/chat-typing.js, textContent only);
 | history from the session is drawn at once. Showing steps one at a time is
 | Alpine's: no server trip to turn a page of a guide.
 |
 | The window's own words are English whatever the app's language. A reply
 | may be in the language asked (chatbot-rag-plan.md §8.6) - its text only;
 | a data answer's table headers stay English. A data answer's table is
 | partials/table: first 50 rows, "Show all" for the rest.
--}}
@php
    $t = fn (string $text, array $replace = []) => __($text, $replace, 'en');

    // A link the engine hands back is one of our own routes. Anything else -
    // a javascript: URL, another site - is not drawn as a link at all.
    $safe = fn (?string $url) => is_string($url) && $url !== ''
        && (str_starts_with($url, '/') && ! str_starts_with($url, '//') || str_starts_with($url, url('/')));
@endphp
<div>
    @if ($enabled)
        {{-- From lg up the button lives in the top bar beside the bell (owner, 2026-10-05),
             teleported to #topbar-chatbot in the app layout so the logic stays
             here. It opens and closes the window, and looks pressed while the
             window is open. The window sits just under the bar, runs to the
             bottom of the browser, and at z 55 stays over drawers and confirm
             boxes (z 50) - only toasts (z 60) are higher. Escape inside the
             chat closes the chat alone (.stop), so a drawer behind stays open. --}}
        {{-- Below lg the top bar is full (owner, 2026-10-05): the button stays
             where it always was there - round, bottom right, stepping aside
             while the window is open and lifting clear of a drawer's footer. --}}
        <button
            type="button"
            data-chatbot-open="floating"
            wire:click="toggle"
            wire:loading.attr="disabled"
            wire:target="toggle"
            aria-expanded="{{ $open ? 'true' : 'false' }}"
            aria-controls="chatbot-window"
            @class([
                'u-btn fixed right-4 bottom-4 in-[.u-drawer-open]:bottom-24 z-[55] h-14 min-w-14 items-center justify-center gap-2 rounded-full border border-copper bg-copper px-4 text-ink-invert hover:border-copper-deep hover:bg-copper-deep disabled:opacity-60 sm:right-6 sm:bottom-6 sm:in-[.u-drawer-open]:bottom-24 in-[.u-chat-page]:hidden lg:hidden',
                'hidden' => $open,
                'flex' => ! $open,
            ])
            aria-label="{{ __('Help').' — '.__('Open the school assistant') }}"
            title="{{ __('Open the school assistant') }}"
        >
            <x-nav-icon name="chat" class="h-6 w-6" />
            <span class="t-label hidden sm:inline">{{ __('Help') }}</span>
        </button>

        @teleport('#topbar-chatbot')
            <button
                type="button"
                data-chatbot-open="topbar"
                wire:click="toggle"
                wire:loading.attr="disabled"
                wire:target="toggle"
                aria-expanded="{{ $open ? 'true' : 'false' }}"
                aria-controls="chatbot-window"
                @class([
                    'hidden h-9 w-9 shrink-0 place-items-center border transition-colors disabled:opacity-60 lg:grid',
                    'border-copper bg-copper text-ink-invert hover:bg-copper-deep' => $open,
                    'border-line text-copper-text hover:bg-surface-sunk hover:text-ink' => ! $open,
                ])
                aria-label="{{ $open ? __('Close the school assistant') : __('Help').' — '.__('Open the school assistant') }}"
                title="{{ $open ? __('Close the school assistant') : __('School assistant') }}"
            >
                {{-- A small robot: the assistant, not a person. --}}
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" aria-hidden="true">
                    <path d="M12 3.5v2.5" />
                    <circle cx="12" cy="3" r="1" fill="currentColor" stroke="none" />
                    <rect x="4.5" y="6" width="15" height="11.5" rx="3" />
                    <circle cx="9.25" cy="11" r="1.25" fill="currentColor" stroke="none" />
                    <circle cx="14.75" cy="11" r="1.25" fill="currentColor" stroke="none" />
                    <path d="M9.5 14.25h5" />
                    <path d="M2.5 10.5v3M21.5 10.5v3" />
                    <path d="M9 17.5v3M15 17.5v3" />
                </svg>
            </button>
        @endteleport

        @if ($open)
            <section
                id="chatbot-window"
                wire:key="chatbot-window"
                role="dialog"
                aria-modal="false"
                aria-label="{{ $t('School assistant') }}"
                x-data="{
                    pending: '',
                    scroll() {
                        const box = this.$refs.list;
                        if (box) box.scrollTop = box.scrollHeight;
                    },
                }"
                x-init="$nextTick(() => scroll())"
                x-on:keydown.escape.stop="$wire.close()"
                x-on:chatbot-asking.window="pending = $event.detail.text; $nextTick(() => scroll())"
                x-on:chatbot-replied.window="pending = ''; setTimeout(() => scroll(), 30)"
                x-on:chatbot-grew="scroll()"
                class="u-chat-window fixed inset-0 z-[55] flex h-dvh flex-col overflow-hidden bg-surface sm:inset-auto sm:right-(--gutter) sm:top-[calc(var(--navbar-height)+0.5rem)] sm:bottom-4 sm:h-auto sm:in-[.u-drawer-open]:bottom-24 sm:w-[24.5rem] sm:border sm:border-line-strong"
            >
                {{-- ------------------------------------------------------ header --}}
                {{-- One row, centred: the title left; Clear and close right. --}}
                <header class="flex items-center gap-2 border-b border-line bg-surface-raised py-2 pr-2 pl-4">
                    <h2 class="min-w-0 flex-1 truncate text-base leading-6 font-medium text-ink">{{ $t('School assistant') }}</h2>

                        <div class="flex shrink-0 items-center gap-3">
                            @if ($messages !== [])
                                <button type="button" wire:click="clear" class="t-label text-sm text-copper-text underline underline-offset-4 hover:text-ink">
                                    {{ $t('Clear chat') }}
                                </button>
                            @endif
                        </div>

                    <button
                        type="button"
                        wire:click="close"
                        class="flex h-9 w-9 shrink-0 items-center justify-center text-ink-muted transition-colors duration-200 hover:bg-surface-tint hover:text-ink"
                        aria-label="{{ $t('Close') }}"
                    >
                        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-5 w-5" aria-hidden="true"><path d="M5 5l10 10M15 5L5 15" /></svg>
                    </button>
                </header>

                {{-- ------------------------------------------------ the conversation --}}
                <div x-ref="list" class="flex flex-1 flex-col gap-4 overflow-y-auto overscroll-contain px-4 py-4" aria-live="polite">
                    {{-- A short hello by first name, in the bot's own bubble. --}}
                    @if ($messages === [])
                        <div class="flex justify-start">
                            <p class="max-w-[85%] border-l-[3px] border-copper bg-surface-raised px-3.5 py-2.5 text-body leading-6 text-ink">
                                {{ $t('Hi :name! How can I help you today?', ['name' => \Illuminate\Support\Str::of((string) auth()->user()?->name)->trim()->before(' ')->value() ?: $t('there')]) }}
                            </p>
                        </div>
                    @endif

                    @foreach ($messages as $message)
                        @if ($message['from'] === 'user')
                            <div class="flex justify-end" wire:key="chat-{{ $message['id'] }}">
                                <p class="max-w-[85%] border border-line bg-surface-tint px-3.5 py-2 text-body leading-6 break-words text-ink">
                                    <span class="sr-only">{{ $t('You') }}:</span>
                                    {{ $message['text'] }}
                                </p>
                            </div>
                        @else
                            @php
                                $outcome = $message['outcome'];
                                $steps = $message['steps'];
                                $fresh = $message['id'] === $freshId;
                                $links = array_values(array_filter($message['links'], fn ($l) => $safe($l['url'] ?? null)));
                            @endphp
                            <div class="flex justify-start" wire:key="chat-{{ $message['id'] }}" x-data="chatTyping(@js($fresh))">
                                <div @class([
                                    'max-w-[92%] min-w-0 border-l-[3px] px-3.5 py-2.5',
                                    'border-warning bg-warning-fill' => $outcome === 'denied',
                                    'border-line-strong bg-surface-sunk' => $outcome === 'unanswered',
                                    'border-copper bg-surface-raised' => ! in_array($outcome, ['denied', 'unanswered'], true),
                                ])>
                                    <span class="sr-only">{{ $t('Assistant') }}:</span>

                                    @if ($outcome === 'denied')
                                        <p class="t-overline mb-1 text-warning">{{ $t('Not in your role') }}</p>
                                    @endif

                                    {{-- The question as read after a spelling fix, as a search engine shows it. --}}
                                    @if (($message['corrected'] ?? null) !== null)
                                        <p class="mb-1 text-sm break-words text-ink-muted">{{ $t('Showing results for:') }} <span class="text-ink italic">{{ $message['corrected'] }}</span></p>
                                    @endif

                                    {{-- "typing…" before a new reply writes itself out. --}}
                                    <p x-show="typing" x-cloak class="u-typing-dots flex items-center gap-1 py-2 text-ink-muted">
                                        <span></span><span></span><span></span>
                                        <span class="sr-only">{{ $t('Typing…') }}</span>
                                    </p>

                                    {{-- wire:ignore: once typed, the text is the browser's;
                                         a later re-render must not cut a reply mid-word. --}}
                                    <p x-ref="text" x-show="! typing" wire:ignore data-text="{{ $message['text'] }}" lang="{{ ($message['language'] ?? 'en') === 'hi' ? 'hi' : 'en' }}" @class([
                                        'text-body leading-6 break-words whitespace-pre-line',
                                        'text-ink' => $outcome !== 'denied',
                                        'text-ink-soft' => $outcome === 'denied',
                                    ])>{{ $message['text'] }}</p>

                                    {{-- Everything else waits for the text to finish. --}}
                                    <div x-show="done" @if ($fresh) x-cloak @endif>
                                        {{-- A data answer: the summary line is the text above; the
                                             rows here, the first 50, "Show all" for the rest (up to
                                             500). Scrolls sideways in its own box on a phone. --}}
                                        @if (($message['table'] ?? null) !== null)
                                            @php $table = $message['table']; @endphp
                                            <div data-chat-answer-table>
                                                @include('livewire.chatbot.partials.table', ['table' => $table])
                                                <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-2">
                                                    <p class="t-num text-sm text-ink-muted">
                                                        @if (count($table['rows']) < $table['total'])
                                                            {{ $t('Showing :shown of :total rows', ['shown' => number_format(count($table['rows'])), 'total' => number_format($table['total'])]) }}
                                                        @else
                                                            {{ trans_choice('{0}No rows|{1}1 row|[2,*]:count rows', $table['total'], ['count' => number_format($table['total'])], 'en') }}
                                                        @endif
                                                        @if ($table['truncated'])
                                                            · {{ $t('there may be more - ask about one class to see fewer') }}
                                                        @endif
                                                    </p>
                                                    @if ($table['more'])
                                                        <x-button size="sm" variant="ghost" wire:click="showAll('{{ $message['id'] }}')" wire:loading.attr="disabled" wire:target="showAll">
                                                            <span wire:loading.remove wire:target="showAll">{{ $t('Show all') }}</span>
                                                            <span wire:loading wire:target="showAll">{{ $t('Loading…') }}</span>
                                                        </x-button>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif

                                        @if ($outcome === 'unanswered' && $message['logId'] !== null)
                                            <p class="mt-2 text-sm text-ink-muted">{{ $t('I have sent this question to the admin, who can teach me the answer.') }}</p>
                                        @endif

                                        {{-- A guide: one step at a time, or all of them. --}}
                                        @if ($steps !== [])
                                            <div class="mt-3" x-data="{ shown: 1, all: false, total: {{ count($steps) }} }">
                                                <ol class="flex flex-col gap-3">
                                                    @foreach ($steps as $i => $step)
                                                        <li class="flex gap-3" x-show="all || {{ $i }} < shown" @if ($i > 0) x-cloak @endif>
                                                            <span class="t-num flex h-6 w-6 shrink-0 items-center justify-center border border-copper text-sm text-copper-text" aria-hidden="true">{{ $i + 1 }}</span>
                                                            <div class="min-w-0 flex-1">
                                                                <p class="text-body leading-6 break-words whitespace-pre-line text-ink"><span class="sr-only">{{ $t('Step :n', ['n' => $i + 1]) }}: </span>{{ $step['text'] }}</p>
                                                                @if ($safe($step['url'] ?? null))
                                                                    <a href="{{ $step['url'] }}" wire:navigate class="t-label mt-1 inline-block text-sm text-copper-text underline underline-offset-4 hover:text-ink">
                                                                        {{ $t('Open screen') }} →
                                                                    </a>
                                                                @endif
                                                            </div>
                                                        </li>
                                                    @endforeach
                                                </ol>

                                                @if (count($steps) > 1)
                                                    <div class="mt-3 flex flex-wrap items-center gap-2" x-show="! all && shown < total">
                                                        <x-button size="sm" variant="ghost" x-on:click="shown++; $dispatch('chatbot-grew')">{{ $t('Next step') }}</x-button>
                                                        <x-button size="sm" variant="ghost" x-on:click="all = true; $dispatch('chatbot-grew')">{{ $t('Show all steps') }}</x-button>
                                                        <span class="t-num text-sm text-ink-muted" x-text="shown + ' / ' + total"></span>
                                                    </div>
                                                @endif
                                            </div>
                                        @endif

                                        {{-- What can go wrong - after the steps, never before them. --}}
                                        @if (($message['tips'] ?? []) !== [])
                                            <div class="mt-4 border-t border-line pt-3">
                                                <p class="t-overline text-ink-muted">{{ $t('If something goes wrong') }}</p>
                                                <ul class="mt-2 flex flex-col gap-2">
                                                    @foreach ($message['tips'] as $tip)
                                                        <li class="text-sm leading-5 break-words text-ink-soft">• {{ $tip }}</li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif

                                        @if ($links !== [])
                                            <div class="mt-3 flex flex-wrap gap-2">
                                                @foreach ($links as $link)
                                                    <x-button size="sm" variant="ghost" :href="$link['url']" wire:navigate>{{ $link['label'] }}</x-button>
                                                @endforeach
                                            </div>
                                        @endif

                                        {{-- Related answers, like the results under a search engine's
                                             first hit - opening one teaches the bot nothing. --}}
                                        @if (($message['related'] ?? []) !== [])
                                            <div class="mt-4 border-t border-line pt-3">
                                                <p class="t-overline mb-2 text-ink-muted">{{ $t('Related answers') }}</p>
                                                <ul class="flex flex-col gap-1.5">
                                                    @foreach ($message['related'] as $result)
                                                        <li>
                                                            <button
                                                                type="button"
                                                                wire:click="openResult('{{ $message['id'] }}', @js($result['key']))"
                                                                x-on:click="$dispatch('chatbot-asking', { text: @js($result['label']) })"
                                                                wire:loading.attr="disabled"
                                                                class="text-left text-sm break-words text-copper-text underline underline-offset-4 transition-colors duration-200 hover:text-ink"
                                                            >{{ $result['label'] }}</button>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            </div>
                                        @endif

                                        {{-- "Did you mean…?" - choosing one answers it, and teaches the bot. --}}
                                        @if ($message['suggestions'] !== [])
                                            <div class="mt-3">
                                                <p class="t-overline mb-2 text-ink-muted">{{ $t('Did you mean…?') }}</p>
                                                <div class="flex flex-wrap gap-2">
                                                    @foreach ($message['suggestions'] as $suggestion)
                                                        <button
                                                            type="button"
                                                            wire:click="pick('{{ $message['id'] }}', @js($suggestion['key']))"
                                                            x-on:click="$dispatch('chatbot-asking', { text: @js($suggestion['label']) })"
                                                            wire:loading.attr="disabled"
                                                            @disabled($message['picked'])
                                                            class="rounded-full border border-copper bg-surface px-3 py-1.5 text-left text-sm text-copper-text transition-colors duration-200 hover:bg-surface-tint disabled:cursor-default disabled:border-line disabled:text-ink-muted"
                                                        >{{ $suggestion['label'] }}</button>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endif

                                        {{-- Was it any good? Once per answer. --}}
                                        @if ($outcome === 'answered' && $message['logId'] !== null)
                                            <div class="mt-3 flex flex-wrap items-center gap-2 border-t border-line-soft pt-2.5">
                                                @if ($message['vote'] === null)
                                                    <span class="text-sm text-ink-muted">{{ $t('Was this helpful?') }}</span>
                                                    <button type="button" wire:click="feedback('{{ $message['id'] }}', true)" wire:loading.attr="disabled"
                                                        class="flex h-8 w-8 items-center justify-center border border-line text-base hover:border-copper hover:bg-surface-tint"
                                                        aria-label="{{ $t('Yes, helpful') }}" title="{{ $t('Yes, helpful') }}"><span aria-hidden="true">👍</span></button>
                                                    <button type="button" wire:click="feedback('{{ $message['id'] }}', false)" wire:loading.attr="disabled"
                                                        class="flex h-8 w-8 items-center justify-center border border-line text-base hover:border-copper hover:bg-surface-tint"
                                                        aria-label="{{ $t('No, not helpful') }}" title="{{ $t('No, not helpful') }}"><span aria-hidden="true">👎</span></button>
                                                @else
                                                    <span class="text-sm text-ink-muted">
                                                        {{ $message['vote'] === 'up' ? $t('Thanks — glad it helped.') : $t('Thanks — the admin will look at this answer.') }}
                                                    </span>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endforeach

                    {{-- While the answer is on its way: the question at once, and the
                         three dots - never a blank gap. --}}
                    <div wire:loading.flex wire:target="send,ask,pick,openResult,openHint" class="flex-col gap-4">
                        <div class="flex justify-end" x-show="pending" x-cloak>
                            <p class="max-w-[85%] border border-line bg-surface-tint px-3.5 py-2 text-body leading-6 break-words text-ink" x-text="pending"></p>
                        </div>
                        <div class="flex justify-start">
                            <p class="u-typing-dots flex items-center gap-1 border-l-[3px] border-copper bg-surface-raised px-3.5 py-3.5 text-ink-muted">
                                <span></span><span></span><span></span>
                                <span class="sr-only">{{ $t('Typing…') }}</span>
                            </p>
                        </div>
                    </div>

                    {{-- This page's quick questions, under the latest message like a
                         messenger's quick replies: they scroll with the chat, so none is
                         ever cut off, and they step aside while an answer is coming. --}}
                    @if ($quick !== [])
                        {{-- Shown or hidden by the heading; the choice is this browser's own
                             (Alpine $persist), so it holds across pages and replies. --}}
                        <div
                            wire:loading.remove wire:target="send,ask,pick,openResult,openHint"
                            x-data="{ showQuick: $persist(true).as('chatbot-quick-questions') }"
                            class="flex flex-col items-end gap-2"
                            role="group" aria-label="{{ $t('Quick questions') }}"
                        >
                            <button
                                type="button"
                                x-on:click="showQuick = ! showQuick; $nextTick(() => $dispatch('chatbot-grew'))"
                                x-bind:aria-expanded="showQuick"
                                aria-controls="chatbot-quick-list"
                                class="t-overline inline-flex items-center gap-1.5 text-ink-muted transition-colors duration-200 hover:text-copper-text"
                            >
                                <span>{{ $t('Quick questions') }}</span>
                                <span class="t-label text-copper-text underline underline-offset-4" x-text="showQuick ? @js($t('Hide')) : @js($t('Show'))">{{ $t('Hide') }}</span>
                                <svg class="h-3.5 w-3.5 transition-transform duration-200" x-bind:class="showQuick ? '' : '-rotate-90'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" />
                                </svg>
                            </button>

                            <div id="chatbot-quick-list" x-show="showQuick" class="flex w-full flex-col items-end gap-2">
                                @foreach ($quick as $q)
                                    <button
                                        type="button"
                                        wire:key="quick-{{ md5($q['text']) }}"
                                        wire:click="ask(@js($q['text']))"
                                        x-on:click="$dispatch('chatbot-asking', { text: @js($q['text']) })"
                                        class="max-w-[85%] rounded-full border border-copper bg-surface px-3.5 py-1.5 text-left text-sm break-words text-copper-text transition-colors duration-200 hover:bg-surface-tint hover:text-ink"
                                    >{{ $q['label'] }}</button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                {{-- -------------------------------------------------------- the box --}}
                <footer class="flex flex-col gap-3 border-t border-line bg-surface-raised px-4 py-3">
                    {{-- Search as you type: answers for what is in the box so far,
                         only ones this person may open. --}}
                    @if ($hints !== [])
                        <div wire:loading.remove wire:target="send,ask,pick,openResult,openHint" role="group" aria-label="{{ $t('Suggested answers') }}" class="flex flex-col gap-1">
                            <p class="t-overline text-ink-muted">{{ $t('Suggested answers') }}</p>
                            @foreach ($hints as $hint)
                                <button
                                    type="button"
                                    wire:key="hint-{{ md5($hint['key']) }}"
                                    wire:click="openHint(@js($hint['key']))"
                                    x-on:click="$dispatch('chatbot-asking', { text: @js($hint['label']) })"
                                    class="flex min-h-9 items-center gap-2 px-2 text-left text-sm break-words text-ink transition-colors duration-200 hover:bg-surface-tint hover:text-copper-text"
                                >
                                    <svg class="h-3.5 w-3.5 shrink-0 text-ink-muted" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.47 9.77l3.63 3.63a.75.75 0 1 0 1.06-1.06l-3.63-3.63A5.5 5.5 0 0 0 9 3.5ZM5 9a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z" clip-rule="evenodd" /></svg>
                                    <span>{{ $hint['label'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <form wire:submit="send" class="flex w-full items-end gap-3" x-on:submit="$wire.draft.trim() && $dispatch('chatbot-asking', { text: $wire.draft.trim() })">
                        <label for="chatbot-input" class="sr-only">{{ $t('Your question') }}</label>
                        <input
                            id="chatbot-input"
                            type="text"
                            wire:model.live.debounce.300ms="draft"
                            maxlength="300"
                            autocomplete="off"
                            enterkeyhint="send"
                            placeholder="{{ $t('Type your question…') }}"
                            wire:loading.attr="disabled"
                            wire:target="send,ask,pick,openResult,openHint"
                            x-init="setTimeout(() => $el.focus(), 50)"
                            x-on:chatbot-replied.window="setTimeout(() => $el.focus(), 60)"
                            class="u-input h-12 min-w-0 flex-1 bg-transparent text-body text-ink placeholder:text-ink-muted disabled:opacity-60"
                        />
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="send,ask,pick,openResult,openHint">
                            <span wire:loading.remove wire:target="send">{{ $t('Send') }}</span>
                            <span wire:loading wire:target="send">{{ $t('Sending…') }}</span>
                        </x-button>
                    </form>
                </footer>
            </section>
        @endif
    @endif
</div>
