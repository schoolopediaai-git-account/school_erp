{{--
 | Bot training -> Saved queries (chatbot-rag-plan.md §10). The list, and a
 | drawer for one query: the summary, the SQL (read only), its phrasings by
 | language, any clash in a red box, its learnt follow-ups, and "Run as me".
 |
 | Record table as on every other tab: header-filled, horizontal lines only,
 | a card per row below 768 (data-stack).
--}}
@php
    $when = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i') : '—';

    // Text with the colour, never colour alone.
    $statuses = [
        'approved' => [__('On'), 'bg-success-fill text-success'],
        'pending' => [__('Waiting for 👍'), 'bg-amber-fill text-copper-text'],
        'off' => [__('Off'), 'bg-surface-sunk text-ink-soft'],
    ];
    $languages = \App\Services\Chatbot\Training\LanguageAdmin::LANGUAGES;
    $sources = ['claude' => __('From Claude'), 'asked' => __('Asked by staff'), 'admin' => __('Added here')];
    $datasets = fn ($q) => collect(is_array($q->datasets) ? $q->datasets : [])
        ->map(fn ($d) => \Illuminate\Support\Str::of((string) $d)->after('ds_')->replace('_', ' ')->ucfirst()->value())
        ->implode(', ');
@endphp
<div class="flex flex-col gap-8">
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <p class="mb-5 text-body text-ink-muted">{{ __('When Claude answers a question with figures from the records, the bot keeps the query. The next time someone asks the same thing - in any of its phrasings - the bot runs the query again by itself, for that person’s own classes, without Claude.') }}</p>

        {{-- One compact row: status, then search. --}}
        <div class="mb-5 flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.select
                    name="status" :label="__('Status')" wire:model.live="status" :keyed="true"
                    :options="['approved' => __('On'), 'pending' => __('Waiting for 👍'), 'off' => __('Off')]"
                    :placeholder="__('All')"
                />
            </div>
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('A word from the question')" wire:model.live.debounce.300ms="search" />
            </div>
            <p class="t-overline pb-3 text-ink-muted" wire:loading wire:target="search,status">{{ __('Loading…') }}</p>
        </div>

        @if ($page->isEmpty())
            <div class="px-2 py-12 text-center">
                @if ($search !== '' || $status !== '')
                    <p class="text-lead text-ink">{{ __('No saved query matches') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Try another word, or choose All in Status.') }}</p>
                @else
                    <p class="text-lead text-ink">{{ __('No saved queries yet') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('They appear here once Claude answers a question with figures and the person marks the answer 👍. Switch on “Claude answers with safe queries” on AI learning first.') }}</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk">
                            <th class="t-overline px-6 py-3 text-left text-ink-muted">{{ __('Question pattern') }}</th>
                            <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Role') }}</th>
                            <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Reads') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Times used') }}</th>
                            <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($page->items() as $row)
                            @php
                                $id = (int) $row->id;
                                [$statusLabel, $statusTone] = $statuses[(string) $row->status] ?? $statuses['pending'];
                                $on = (string) $row->status === 'approved';
                            @endphp
                            <tr class="border-b border-line-soft align-top" wire:key="saved-query-{{ $id }}">
                                <td data-cell="identity" class="px-6 py-3">
                                    <button type="button" wire:click="open({{ $id }})" class="block text-left break-words text-copper-text underline-offset-4 hover:underline">{{ $row->pattern }}</button>
                                    <span class="mt-1 block text-sm break-words text-ink-muted">{{ trans_choice('{0}No phrasings|{1}1 phrasing|[2,*]:count phrasings', (int) $row->phrasings_on, ['count' => (int) $row->phrasings_on]) }}</span>
                                    @if (in_array($id, $clashing, true))
                                        <span class="t-overline mt-1 inline-block bg-error-fill px-1.5 py-0.5 text-error">{{ __('Clash') }}</span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Role') }}" class="px-4 py-3 break-words text-ink-soft">{{ $roles[(string) $row->role_key] ?? $row->role_key }}</td>
                                <td data-label="{{ __('Reads') }}" class="px-4 py-3 break-words text-ink-soft">{{ $datasets($row) ?: '—' }}</td>
                                <td data-label="{{ __('Times used') }}" class="t-num px-4 py-3 text-right whitespace-nowrap text-ink">
                                    {{ number_format((int) $row->uses_count) }}
                                    <span class="block text-sm text-ink-muted">{{ $when($row->last_used_at) }}</span>
                                </td>
                                <td data-label="{{ __('Status') }}" class="px-4 py-3">
                                    <span @class(['t-overline inline-block px-1.5 py-0.5 whitespace-nowrap', $statusTone])>{{ $statusLabel }}</span>
                                </td>
                                <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                    <div class="inline-flex flex-wrap justify-end gap-2">
                                        <x-button size="sm" variant="ghost" wire:click="open({{ $id }})">{{ __('Open') }}</x-button>
                                        @if ($canEdit)
                                            <x-button size="sm" :variant="$on ? 'ghost-danger' : 'ghost'" wire:click="switch({{ $id }}, {{ $on ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:target="switch">
                                                {{ $on ? __('Switch off') : __('Switch on') }}
                                            </x-button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($page->hasPages())
                <div class="mt-8 md:mt-10">{{ $page->links() }}</div>
            @endif
        @endif
    </x-card>

    {{-- ------------------------------------------------------------ drawer --}}
    @if ($open)
        @php
            [$statusLabel, $statusTone] = $statuses[(string) $open->status] ?? $statuses['pending'];
            $on = (string) $open->status === 'approved';
        @endphp
        <x-drawer wire:key="saved-query-drawer" close="close" :label="__('Saved query')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Saved query') }} · {{ $roles[(string) $open->role_key] ?? $open->role_key }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" data-drawer-title>{{ $open->pattern }}</h2>
                <p class="pt-2 text-sm text-ink-soft">
                    <span @class(['t-overline mr-2 inline-block px-1.5 py-0.5', $statusTone])>{{ $statusLabel }}</span>
                    <span class="t-num">{{ trans_choice('{0}Not used yet|{1}Used once|[2,*]Used :count times', (int) $open->uses_count, ['count' => number_format((int) $open->uses_count)]) }}</span>
                </p>
            </x-slot:header>

            {{-- Clashes first: they are what needs fixing. --}}
            @if ($clashes !== [])
                <section class="border-l-[3px] border-error bg-error-fill px-4 py-3" data-section="clashes" role="alert">
                    <p class="t-overline text-error">{{ __('Clash with another saved query') }}</p>
                    <p class="mt-1 text-sm leading-5 text-ink">{{ __('These phrasings belong to two saved queries, so the bot cannot tell which one is meant. A phrasing marked “Not used” is already switched off: for it, the bot asks Claude. Remove a used one from the query it does not fit.') }}</p>
                    <ul class="mt-3 flex flex-col gap-2">
                        @foreach ($clashes as $clash)
                            <li class="text-sm leading-5 break-words text-ink">
                                “{{ $clash['text'] }}” <span class="t-overline text-ink-muted">{{ $languages[$clash['language']] ?? $clash['language'] }}</span>
                                — {{ __('also in') }}
                                <button type="button" wire:click="open({{ $clash['other_id'] }})" class="text-copper-text underline underline-offset-4 hover:text-ink">{{ $clash['other_pattern'] }}</button>
                                @if (! $clash['on'])
                                    <span class="t-overline ml-1 inline-block bg-surface-sunk px-1.5 py-0.5 text-ink-soft">{{ __('Not used') }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="flex flex-col gap-3" data-section="about">
                <h3 class="t-overline text-ink-muted">{{ __('First asked as') }}</h3>
                <p class="text-body break-words text-ink">{{ $open->english_question ?: '—' }}</p>
                @if ($summary !== '')
                    <h3 class="t-overline mt-2 text-ink-muted">{{ __('Summary line') }}</h3>
                    <p class="text-body break-words text-ink-soft">{{ $summary }}</p>
                @endif
            </section>

            <section class="flex flex-col gap-3" data-section="sql">
                <h3 class="t-overline text-ink-muted">{{ __('The query (read only)') }}</h3>
                <p class="text-sm text-ink-muted">{{ __('Before it runs, the bot limits it to the person’s own school, session and classes. It can only read, never change anything.') }}</p>
                <pre class="max-h-80 overflow-auto border border-line bg-surface-sunk p-4 font-mono text-sm leading-6 whitespace-pre-wrap break-words text-ink" data-sql>{{ $open->sql }}</pre>
            </section>

            <section class="flex flex-col gap-4" data-section="phrasings">
                <h3 class="t-overline text-ink-muted">{{ __('Other ways of asking it') }}</h3>
                @if ($phrasings === [])
                    <p class="text-body text-ink-muted">{{ __('No phrasings. Only the question pattern above is matched.') }}</p>
                @else
                    @foreach ($phrasings as $language => $lines)
                        <div wire:key="phrasings-{{ $language }}">
                            <p class="t-label mb-2 text-sm text-ink">{{ $languages[$language] ?? $language }} · <span class="t-num">{{ count($lines) }}</span></p>
                            <ul class="flex flex-col border-t border-line-soft">
                                @foreach ($lines as $line)
                                    <li class="flex items-start justify-between gap-3 border-b border-line-soft py-2" wire:key="phrasing-{{ $line['id'] }}">
                                        <div class="min-w-0">
                                            <p class="text-body break-words text-ink">{{ $line['text'] }}</p>
                                            <p class="text-sm text-ink-muted">{{ $sources[$line['source']] ?? $line['source'] }}@if ($line['uses'] > 0) · <span class="t-num">{{ trans_choice('{1}used once|[2,*]used :count times', $line['uses'], ['count' => $line['uses']]) }}</span>@endif</p>
                                        </div>
                                        @if ($canEdit)
                                            <x-button size="sm" variant="ghost-danger" wire:click="$set('removingPhrasing', {{ $line['id'] }})">{{ __('Remove') }}</x-button>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                @endif
            </section>

            {{-- Learnt follow-ups (plan §9.4): asked right after this one, they lead to another saved query. --}}
            <section class="flex flex-col gap-3" data-section="followups">
                <h3 class="t-overline text-ink-muted">{{ __('Follow-ups') }}</h3>
                <p class="text-sm text-ink-muted">{{ __('Short questions people ask right after this one, like “girls kitni hain?” after “total number of students?”. The bot answers them with the saved query after the arrow, without Claude.') }}</p>
                @if ($followups === [])
                    <p class="text-body text-ink-muted">{{ __('No follow-ups yet. One is kept when a follow-up answer gets 👍.') }}</p>
                @else
                    <ul class="flex flex-col border-t border-line-soft">
                        @foreach ($followups as $followup)
                            <li class="flex items-start justify-between gap-3 border-b border-line-soft py-2" wire:key="followup-{{ $followup['id'] }}">
                                <div class="min-w-0">
                                    <p class="text-body break-words text-ink">
                                        “{{ $followup['text'] }}”
                                        <span class="t-overline ml-1 text-ink-muted">{{ $languages[$followup['language']] ?? $followup['language'] }}</span>
                                    </p>
                                    <p class="text-sm break-words text-ink-soft">
                                        <span aria-hidden="true">→</span><span class="sr-only">{{ __('leads to') }}</span>
                                        <button type="button" wire:click="open({{ $followup['to_id'] }})" class="text-copper-text underline underline-offset-4 hover:text-ink">{{ $followup['to_pattern'] }}</button>
                                    </p>
                                    <p class="text-sm text-ink-muted">
                                        <span @class(['t-overline mr-1 inline-block px-1.5 py-0.5', $followup['on'] ? 'bg-success-fill text-success' : 'bg-surface-sunk text-ink-soft'])>{{ $followup['on'] ? __('On') : __('Removed') }}</span>
                                        <span class="t-num">{{ trans_choice('{0}not used yet|{1}used once|[2,*]used :count times', $followup['uses'], ['count' => number_format($followup['uses'])]) }}</span>
                                    </p>
                                </div>
                                @if ($canEdit && $followup['on'])
                                    <x-button size="sm" variant="ghost-danger" wire:click="$set('removingFollowup', {{ $followup['id'] }})">{{ __('Remove') }}</x-button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            {{-- Run as me: the same walls as the chat, under this person's own scope. --}}
            <section class="flex flex-col gap-4 border-t border-line pt-6" data-section="run">
                <h3 class="t-overline text-ink-muted">{{ __('Run as me') }}</h3>
                <p class="text-sm text-ink-muted">{{ __('Runs the query for you, with your own classes, and shows what the chat would show you.') }}</p>

                @if ($needed !== [])
                    <div class="flex flex-wrap items-end gap-4">
                        @if (in_array('class_id', $needed, true))
                            <div class="w-full sm:w-44"><x-form.select name="runClass" :label="__('Class')" :options="$classes" :keyed="true" :placeholder="__('Choose a class')" wire:model.live="runClass" /></div>
                        @endif
                        @if (in_array('section_id', $needed, true))
                            <div class="w-full sm:w-44"><x-form.select name="runSection" :label="__('Section')" :options="$sections" :keyed="true" :placeholder="$runClass ? __('Choose a section') : __('Choose a class first')" :disabled="! $runClass" wire:model="runSection" /></div>
                        @endif
                        @if (in_array('date', $needed, true))
                            <div class="w-full sm:w-44"><x-form.date name="runDate" :label="__('Date')" :value="$runDate" wire:model="runDate" /></div>
                        @endif
                        @if (in_array('from', $needed, true))
                            <div class="w-full sm:w-44"><x-form.date name="runFrom" :label="__('From')" :value="$runFrom" wire:model="runFrom" /></div>
                        @endif
                        @if (in_array('to', $needed, true))
                            <div class="w-full sm:w-44"><x-form.date name="runTo" :label="__('To')" :value="$runTo" wire:model="runTo" /></div>
                        @endif
                        @if (in_array('month', $needed, true))
                            <div class="w-full sm:w-44"><x-form.field name="runMonth" type="month" :label="__('Month')" wire:model="runMonth" /></div>
                        @endif
                        @if (in_array('gender', $needed, true))
                            <div class="w-full sm:w-44"><x-form.select name="runGender" :label="__('Gender')" :options="$genders" :keyed="true" :placeholder="__('Choose')" wire:model="runGender" /></div>
                        @endif
                        @if (in_array('number', $needed, true))
                            <div class="w-full sm:w-44"><x-form.field name="runNumber" type="number" inputmode="decimal" :label="__('Number')" wire:model="runNumber" /></div>
                        @endif
                    </div>
                @endif

                <div>
                    <x-button variant="ghost" wire:click="runAsMe" wire:loading.attr="disabled" wire:target="runAsMe">
                        <span wire:loading.remove wire:target="runAsMe">{{ __('Run as me') }}</span>
                        <span wire:loading wire:target="runAsMe">{{ __('Running…') }}</span>
                    </x-button>
                </div>

                @if ($result !== null)
                    <div data-run-result>
                        @if (! $result['ok'])
                            <p class="border-l-[3px] border-error bg-error-fill px-4 py-3 text-sm text-ink">
                                <span class="t-overline block text-error">{{ __('It did not run') }}</span>
                                {{ $result['error'] ?: __('The query could not run.') }}
                            </p>
                        @else
                            <p class="t-num text-sm text-ink">
                                {{ trans_choice('{0}No rows for you|{1}1 row|[2,*]:count rows', $result['total'], ['count' => number_format($result['total'])]) }}@if ($result['truncated']) · {{ __('there may be more') }}@endif
                                @if ($result['total'] > count($result['rows']))
                                    · {{ __('showing the first :n', ['n' => count($result['rows'])]) }}
                                @endif
                            </p>
                            @if ($result['rows'] !== [])
                                @include('livewire.chatbot.partials.table', ['table' => $result])
                            @endif
                        @endif
                    </div>
                @endif
            </section>

            @if ($canEdit)
                <x-slot:footer>
                    <x-button :variant="$on ? 'ghost-danger' : 'primary'" wire:click="switch({{ (int) $open->id }}, {{ $on ? 'false' : 'true' }})" wire:loading.attr="disabled" wire:target="switch">
                        {{ $on ? __('Switch off') : __('Switch on') }}
                    </x-button>
                    <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
                </x-slot:footer>
            @endif
        </x-drawer>

        @if ($removingPhrasing !== null)
            @php $removing = collect($phrasings)->flatten(1)->firstWhere('id', $removingPhrasing); @endphp
            @if ($removing)
                <x-confirm
                    :title="__('Remove this phrasing?')"
                    :body="__('“:text” stops leading to this saved query. When someone asks it this way, the bot asks Claude again.', ['text' => $removing['text']])"
                    :confirm="__('Remove phrasing')"
                    action="removePhrasing"
                    cancel="$set('removingPhrasing', null)"
                />
            @endif
        @endif

        @if ($canEdit && $removingFollowup !== null)
            @php $removingF = collect($followups)->firstWhere('id', $removingFollowup); @endphp
            @if ($removingF && $removingF['on'])
                <x-confirm
                    :title="__('Remove this follow-up?')"
                    :body="__('When someone asks “:text” right after this question, the bot no longer goes straight to “:target”. Claude answers it again.', ['text' => $removingF['text'], 'target' => $removingF['to_pattern']])"
                    :confirm="__('Remove follow-up')"
                    action="removeFollowup"
                    cancel="$set('removingFollowup', null)"
                />
            @endif
        @endif
    @endif
</div>
