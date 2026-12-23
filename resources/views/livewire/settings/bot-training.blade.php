{{--
 | Settings -> Bot training (docs/design/chatbot-no-ai.md, section 5). Tabs
 | over TrainingService: what the bot could not answer (read only - the AI
 | teaches it now), the matches it is learning, and the words it reads as
 | other words. A fourth, AI learning, only for the super admin.
 |
 | Record tables follow the app-wide rule: header-filled, horizontal lines
 | only, a card per row below 768 (data-stack).
--}}
@php
    $when = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i') : '—';

    $tabs = [
        'unanswered' => [__('Unanswered'), $unanswered->count()],
        'pending' => [__('Pending'), $pending->count()],
        'synonyms' => [__('Synonyms'), $synonyms->count()],
        'queries' => [__('Saved queries'), $savedQueries],
        'languages' => [__('Languages'), null],
    ];

    if ($superAdmin) {
        $tabs['ai'] = [__('AI learning'), null];
    }

    // Where a learned question came from. Text, not colour alone.
    $sources = [
        'claude' => [__('Claude'), 'bg-amber-fill text-copper-text'],
        'openrouter' => [__('OpenRouter'), 'bg-amber-fill text-copper-text'],
        'ai' => [__('AI'), 'bg-amber-fill text-copper-text'],
        'pack' => [__('Pack'), 'bg-surface-sunk text-ink-soft'],
        'people' => [__('People'), 'bg-success-fill text-success'],
        'answered' => [__('Answered'), 'bg-success-fill text-success'],
    ];
@endphp
<div class="flex flex-col gap-8">
    <x-busy-overlay
        :upload="__('Uploading the file…')"
        :targets="[
            'importPack' => __('Importing the knowledge pack…'),
        ]"
    />
    <x-page-header
        :title="__('Bot training')"
        :subtitle="__('What staff asked the school assistant and it could not answer, the matches it is learning from them, and the words it should read as other words. A few minutes here each day makes it answer more.')"
    />

    <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Bot training') }}">
        @foreach ($tabs as $key => [$label, $count])
            <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="showTab('{{ $key }}')" @class([
                't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                'border-copper text-copper-text' => $tab === $key,
                'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
            ])>{{ $label }}@if ($count !== null) · <span class="t-num">{{ $count }}</span>@endif</button>
        @endforeach
    </div>

    {{-- ------------------------------------------------------- unanswered --}}
    @if ($tab === 'unanswered')
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            @if ($unanswered->isEmpty())
                <div class="px-2 py-12 text-center">
                    <p class="text-lead text-ink">{{ __('Nothing waiting') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('Every question staff asked recently got an answer. New ones the bot cannot answer appear here.') }}</p>
                </div>
            @else
                <p class="mb-5 text-body text-ink-muted">{{ __('The same question asked in different words is one row.') }} {{ __('When an AI key is set, the bot asks the AI about questions like these and learns the answer.') }}</p>
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk">
                                <th class="t-overline px-6 py-3 text-left text-ink-muted">{{ __('Question') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Times asked') }}</th>
                                <th class="t-overline px-6 py-3 text-left text-ink-muted">{{ __('Last asked') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($unanswered as $row)
                                @php $normalized = (string) data_get($row, 'normalized'); @endphp
                                <tr class="border-b border-line-soft align-top" wire:key="unanswered-{{ md5($normalized) }}">
                                    <td data-cell="identity" class="px-6 py-3">
                                        <span class="block break-words text-ink">{{ data_get($row, 'sample') }}</span>
                                    </td>
                                    <td data-label="{{ __('Times asked') }}" class="t-num px-4 py-3 text-right text-ink">{{ number_format((int) data_get($row, 'count')) }}</td>
                                    <td data-label="{{ __('Last asked') }}" class="t-num px-6 py-3 whitespace-nowrap text-ink-soft">{{ $when(data_get($row, 'last_asked_at')) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- ---------------------------------------------------------- pending --}}
    @if ($tab === 'pending')
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            @if ($pending->isEmpty())
                <div class="px-2 py-12 text-center">
                    <p class="text-lead text-ink">{{ __('Nothing to review') }}</p>
                    <p class="mt-1 text-body text-ink-muted">{{ __('When staff pick an answer from “Did you mean…?”, the question waits here until three people agree or you approve it.') }}</p>
                </div>
            @else
                <p class="mb-5 text-body text-ink-muted">{{ __('Three different people picking the same answer approves a question on its own. Approve one sooner, or reject a wrong match.') }}</p>
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk">
                                <th class="t-overline px-6 py-3 text-left text-ink-muted">{{ __('Question') }}</th>
                                <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Matched to') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Confirmed by') }}</th>
                                <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pending as $row)
                                @php $id = (int) data_get($row, 'id'); $confirms = (int) data_get($row, 'confirm_count'); @endphp
                                <tr class="border-b border-line-soft align-top" wire:key="pending-{{ $id }}">
                                    <td data-cell="identity" class="px-6 py-3">
                                        <span class="block break-words text-ink">{{ data_get($row, 'text') }}</span>
                                        @php [$sourceLabel, $sourceTone] = $sources[(string) data_get($row, 'source')] ?? $sources['people']; @endphp
                                        <span @class(['t-overline mt-1 inline-block px-1.5 py-0.5', $sourceTone])>{{ $sourceLabel }}</span>
                                    </td>
                                    <td data-label="{{ __('Matched to') }}" class="px-4 py-3">
                                        <span class="block text-ink-soft">{{ data_get($row, 'answer_label') ?? data_get($row, 'answer_key') }}</span>
                                    </td>
                                    <td data-label="{{ __('Confirmed by') }}" class="t-num px-4 py-3 text-right whitespace-nowrap text-ink">
                                        {{ trans_choice('{1}1 person|[2,*]:count people', max(1, $confirms), ['count' => $confirms]) }}
                                    </td>
                                    <td data-cell="actions" class="px-6 py-3 text-right whitespace-nowrap">
                                        @if ($canEdit)
                                            <div class="inline-flex flex-wrap gap-2">
                                                <x-button size="sm" variant="ghost" wire:click="approve({{ $id }})" wire:loading.attr="disabled">{{ __('Approve') }}</x-button>
                                                <x-button size="sm" variant="ghost-danger" wire:click="reject({{ $id }})" wire:loading.attr="disabled">{{ __('Reject') }}</x-button>
                                            </div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    {{-- --------------------------------------------------------- synonyms --}}
    @if ($tab === 'synonyms')
        <div @class(['grid grid-cols-1 gap-10 lg:gap-x-(--gutter)', 'lg:grid-cols-[minmax(0,1fr)_22rem]' => $canEdit])>
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                @if ($synonyms->isEmpty())
                    <div class="px-2 py-12 text-center">
                        <p class="text-lead text-ink">{{ __('No synonyms yet') }}</p>
                        <p class="mt-1 text-body text-ink-muted">{{ __('Add the words your staff use for things — “hajiri” for attendance, “rokad” for cash.') }}</p>
                    </div>
                @else
                    <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                        <table class="w-full min-w-[32rem] border-collapse text-body" data-stack data-pin="1">
                            <thead>
                                <tr class="border-b border-line bg-surface-sunk">
                                    <th class="t-overline px-6 py-3 text-left text-ink-muted">{{ __('Word') }}</th>
                                    <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Means') }}</th>
                                    <th class="t-overline px-4 py-3 text-left text-ink-muted">{{ __('Language') }}</th>
                                    <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($synonyms as $synonym)
                                    <tr class="border-b border-line-soft" wire:key="synonym-{{ $synonym->id }}">
                                        <td data-cell="identity" class="px-6 py-3 font-medium break-words text-ink">{{ $synonym->word }}</td>
                                        <td data-label="{{ __('Means') }}" class="px-4 py-3 break-words text-ink-soft">{{ $synonym->canonical }}</td>
                                        <td data-label="{{ __('Language') }}" class="t-overline px-4 py-3 text-ink-muted">{{ match ($synonym->language) { 'hg', 'hi' => __('Hinglish'), 'en' => __('English'), default => $synonym->language ?: __('Any') } }}</td>
                                        <td data-cell="actions" class="px-6 py-3 text-right">
                                            @if ($canEdit)
                                                <x-button size="sm" variant="ghost-danger" wire:click="$set('removingSynonym', {{ $synonym->id }})">{{ __('Remove') }}</x-button>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-card>

            {{-- On a phone the form comes first. --}}
            @if ($canEdit)
                <x-card :lift="false" :title="__('Add a synonym')" tone="raised" accent="amber" class="order-first lg:sticky lg:top-24 lg:order-last lg:self-start">
                    <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('The word staff type, and the word the bot already knows. Hindi in Devanagari works too.') }}</p>
                    <form wire:submit="addSynonym" class="flex flex-col gap-6">
                        <x-form.field name="word" :label="__('Word staff use')" :placeholder="__('hajiri')" required wire:model="word" />
                        <x-form.field name="canonical" :label="__('Means')" :placeholder="__('attendance')" required wire:model="canonical" />
                        <div>
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="addSynonym">{{ __('Add synonym') }}</x-button>
                        </div>
                    </form>
                </x-card>
            @endif
        </div>
    @endif

    {{-- ---------------------------------------------------- saved queries --}}
    @if ($tab === 'queries')
        <livewire:settings.bot-training-saved-queries wire:key="bot-training-queries" />
    @endif

    {{-- -------------------------------------------------------- languages --}}
    @if ($tab === 'languages')
        <livewire:settings.bot-training-languages wire:key="bot-training-languages" />
    @endif

    {{-- ------------------------------------------------------ ai learning --}}
    @if ($tab === 'ai' && $superAdmin)
        @php
            $limit = (int) ($usage['limit'] ?? 0);
            $calls = (int) ($usage['calls'] ?? 0);
            $providerLabel = $providers[$provider] ?? $provider;
            $isOpenRouter = $behaviour === \App\Services\Chatbot\Ai\ClassifierDrivers::OPENROUTER;
        @endphp
        <div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,1fr)_24rem] lg:gap-x-(--gutter)">
            <x-card :lift="false" :title="__('AI learning')" tone="raised" accent="copper" class="min-w-0">
                <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('With a key set, the bot asks the AI about a question it cannot answer and keeps the answer, so the next person who asks gets it without the AI. Only the super admin sees this tab.') }}</p>

                <form wire:submit="saveAi" class="flex max-w-xl flex-col gap-6">
                    <x-form.select
                        name="provider"
                        :label="__('Provider')"
                        :options="$providers"
                        :keyed="true"
                        :placeholder="__('Choose a provider')"
                        required
                        wire:model.live="provider"
                    />

                    {{-- Keyed by provider, so switching never carries one provider's field state into the other's. --}}
                    <div class="flex flex-col gap-6" wire:key="provider-fields-{{ $provider }}">
                        <div class="flex flex-col gap-2">
                            <x-form.field
                                name="apiKey"
                                type="password"
                                :label="$isOpenRouter ? __('OpenRouter API key') : __('Claude API key')"
                                :helper="$isOpenRouter ? __('Create one at openrouter.ai → Keys.').' '.__('Leave empty to keep the current key.') : __('Leave empty to keep the current key.')"
                                autocomplete="new-password"
                                spellcheck="false"
                                wire:model="apiKey"
                            />
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                                <p class="t-overline text-ink-muted">
                                    {{ __('Current key') }}:
                                    @if ($maskedKey)
                                        <span class="t-num text-ink">{{ $maskedKey }}</span>
                                    @else
                                        <span class="text-ink">{{ __('No key set') }}</span>
                                    @endif
                                </p>
                                @if ($maskedKey)
                                    <x-button size="sm" variant="ghost-danger" :wire:click="'$set(\'removingKey\', '.\Illuminate\Support\Js::from($provider).')'">{{ __('Remove key') }}</x-button>
                                @endif
                            </div>
                        </div>

                        @unless ($isOpenRouter)
                            <x-form.field
                                name="workspaceId"
                                :label="__('Workspace ID')"
                                :helper="__('Only for a key that is not tied to a workspace. Find it in the Claude Console under Workspaces; it starts with wrkspc_. Leave empty otherwise.')"
                                placeholder="wrkspc_…"
                                spellcheck="false"
                                wire:model="workspaceId"
                            />
                        @endunless

                        <x-form.field
                            name="model"
                            :label="__('Model')"
                            :helper="$isOpenRouter
                                ? __('Free models end in :free — see openrouter.ai/models. Free models have low daily limits.')
                                : __('claude-opus-5-5 is the default. claude-sonnet-5-5 or claude-haiku-4-5 cost less per question.')"
                            :placeholder="$isOpenRouter ? 'meta-llama/llama-3.3-70b-instruct:free' : 'claude-opus-5-5'"
                            spellcheck="false"
                            required
                            wire:model="model"
                        />
                    </div>

                    <x-form.checkbox
                        name="aiEnabled"
                        :label="__('Use AI to learn')"
                        :helper="__('Off: the bot answers only from what it already knows.')"
                        wire:model="aiEnabled"
                    />

                    @unless ($isOpenRouter)
                        <x-form.checkbox
                            name="aiAnswers"
                            :label="__('Claude answers every question')"
                            :helper="__('Claude answers new questions itself, reading only what the asker’s role may see (never Aadhaar). An answer marked 👍 is kept, so the same question is then answered without Claude. Needs Use AI to learn on.')"
                            wire:model="aiAnswers"
                        />

                        <x-form.checkbox
                            name="aiQueries"
                            :label="__('Claude answers with safe queries')"
                            :helper="__('Off by default. For a figures question no fixed answer fits, Claude writes one read-only query; the bot checks it, limits it to the asker’s own classes and shows the table. Claude never sees the rows. Staff only.')"
                            wire:model="aiQueries"
                        />
                    @endunless

                    <x-form.field
                        name="dailyLimit"
                        type="number"
                        min="0"
                        step="1"
                        inputmode="numeric"
                        :label="__('Daily limit')"
                        :helper="__('The most questions the bot sends to the AI in a day. 0 stops it.')"
                        required
                        wire:model="dailyLimit"
                    />

                    <div class="flex flex-col gap-3">
                        <div class="flex flex-wrap gap-3">
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="saveAi">
                                <span wire:loading.remove wire:target="saveAi">{{ __('Save') }}</span>
                                <span wire:loading wire:target="saveAi">{{ __('Saving…') }}</span>
                            </x-button>
                            <x-button variant="ghost" wire:click="testConnection" wire:loading.attr="disabled" wire:target="testConnection">
                                <span wire:loading.remove wire:target="testConnection">{{ __('Test connection') }}</span>
                                <span wire:loading wire:target="testConnection">{{ __('Testing…') }}</span>
                            </x-button>
                        </div>
                        @if ($savedProvider !== null && $savedProvider !== $provider)
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Test connection checks the saved provider, :saved. Save to switch to :chosen.', ['saved' => $providers[$savedProvider] ?? $savedProvider, 'chosen' => $providerLabel]) }}</p>
                        @endif
                    </div>
                </form>
            </x-card>

            <div class="flex min-w-0 flex-col gap-10">
                <x-card :lift="false" :title="__('Usage today')" tone="raised" accent="amber">
                    <dl class="flex flex-col gap-3">
                        <div class="flex items-baseline justify-between gap-4 border-b border-line-soft pb-3">
                            <dt class="t-overline text-ink-muted">{{ __('AI calls') }}</dt>
                            <dd class="t-num text-lead text-ink">{{ number_format($calls) }} / {{ number_format($limit) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 border-b border-line-soft pb-3">
                            <dt class="t-overline text-ink-muted">{{ __('Input tokens') }}</dt>
                            <dd class="t-num text-lead text-ink">{{ number_format((int) ($usage['input_tokens'] ?? 0)) }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-4 border-b border-line-soft pb-3">
                            <dt class="t-overline text-ink-muted">{{ __('Output tokens') }}</dt>
                            <dd class="t-num text-lead text-ink">{{ number_format((int) ($usage['output_tokens'] ?? 0)) }}</dd>
                        </div>
                    </dl>
                    @if ($limit > 0 && $calls >= $limit)
                        <p class="t-overline mt-4 inline-block bg-warning-fill px-2 py-1 text-warning">{{ __('Limit reached - the AI is asked again tomorrow') }}</p>
                    @endif

                    {{-- OpenRouter's own allowance: free models are counted in
                         requests a day, not tokens. When it runs out, a live
                         countdown to the reset (exact once OpenRouter has given
                         it on a 429, else an estimate of 05:30 IST). --}}
                    @if ($quota !== null)
                        <div class="mt-6 border-t border-line pt-4">
                            <p class="t-overline text-ink-muted">{{ __('OpenRouter free allowance') }}</p>
                            <dl class="mt-3 flex flex-col gap-3">
                                <div class="flex items-baseline justify-between gap-4 border-b border-line-soft pb-3">
                                    <dt class="t-overline text-ink-muted">{{ __('Requests today') }}</dt>
                                    <dd class="t-num text-lead text-ink">{{ number_format($quota['used']) }} / {{ number_format($quota['limit']) }}</dd>
                                </div>
                                <div class="flex items-baseline justify-between gap-4 border-b border-line-soft pb-3">
                                    <dt class="t-overline text-ink-muted">{{ __('Remaining') }}</dt>
                                    <dd class="t-num text-lead {{ $quota['reached'] ? 'text-warning' : 'text-ink' }}">{{ number_format($quota['remaining']) }}</dd>
                                </div>
                            </dl>

                            @if ($quota['reached'])
                                <div
                                    class="mt-4 bg-warning-fill px-3 py-2 text-warning"
                                    x-data="{
                                        left: {{ max(0, $quota['resetAt'] - time()) }},
                                        get text() {
                                            const h = Math.floor(this.left / 3600), m = Math.floor(this.left % 3600 / 60), s = this.left % 60;
                                            return [h, m, s].map(n => String(n).padStart(2, '0')).join(':');
                                        },
                                    }"
                                    x-init="const t = setInterval(() => { left > 0 ? left-- : clearInterval(t) }, 1000)"
                                >
                                    <p class="t-overline">{{ __('Daily free limit reached') }}</p>
                                    <p class="mt-1 text-sm">
                                        {{ __('Resets in') }} <span class="t-num font-medium" x-text="text">{{ gmdate('H:i:s', max(0, $quota['resetAt'] - time())) }}</span>
                                        · {{ \Carbon\CarbonImmutable::createFromTimestamp($quota['resetAt'])->setTimezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y h:i A') }}
                                        @unless ($quota['resetKnown'])
                                            ({{ __('estimated') }})
                                        @endunless
                                    </p>
                                </div>
                            @else
                                <p class="mt-3 text-sm leading-5 text-ink-muted">
                                    {{ __('Resets daily, about :time.', ['time' => \Carbon\CarbonImmutable::createFromTimestamp($quota['resetAt'])->setTimezone(config('app.display_timezone', 'Asia/Kolkata'))->format('h:i A')]) }}
                                    {{ __('OpenRouter counts free models in requests a day, not tokens.') }}
                                </p>
                            @endif
                        </div>
                    @endif
                </x-card>

                <x-card :lift="false" :title="__('Knowledge pack')" tone="raised" accent="stone">
                    <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('Copy what this school’s bot has learned into another school’s ERP, so the AI is not paid twice for the same question.') }}</p>

                    {{-- What the pack carries today: every approved question,
                         from answers given, AI, people and earlier packs. --}}
                    <div class="mb-6 flex items-baseline justify-between gap-4 border-b border-line-soft pb-4">
                        <p class="t-overline text-ink-muted">{{ __('Questions in the knowledge base') }}</p>
                        <p class="t-num text-lead text-ink">{{ number_format(array_sum($known)) }}</p>
                    </div>
                    @if ($known !== [])
                        <ul class="-mt-3 mb-6 flex flex-wrap gap-2">
                            @foreach ($known as $source => $count)
                                @php [$sourceLabel, $sourceTone] = $sources[(string) $source] ?? $sources['people']; @endphp
                                <li class="t-label px-2 py-1 text-sm {{ $sourceTone }}">{{ $sourceLabel }} · {{ number_format($count) }}</li>
                            @endforeach
                        </ul>
                    @endif

                    <div class="flex flex-col gap-6">
                        <div>
                            <x-button variant="ghost" wire:click="exportPack" wire:loading.attr="disabled" wire:target="exportPack">{{ __('Export knowledge pack') }}</x-button>
                        </div>

                        <form wire:submit="importPack" class="flex flex-col gap-3">
                            <label for="packFile" class="t-overline text-ink-muted">{{ __('Import knowledge pack') }}</label>
                            <input id="packFile" type="file" accept=".json,application/json" wire:model="packFile" class="min-w-0 text-body text-ink" />
                            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('A .json file, up to :mb MB.', ['mb' => $packMaxMb]) }}</p>
                            <p wire:loading wire:target="packFile" class="t-overline text-ink-muted">{{ __('Uploading…') }}</p>
                            @error('packFile')
                                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                            @enderror
                            <div>
                                <x-button type="submit" wire:loading.attr="disabled" wire:target="packFile,importPack">
                                    <span wire:loading.remove wire:target="importPack">{{ __('Import') }}</span>
                                    <span wire:loading wire:target="importPack">{{ __('Importing…') }}</span>
                                </x-button>
                            </div>
                        </form>
                    </div>
                </x-card>
            </div>
        </div>

        @if ($removingKey !== null && isset($providers[$removingKey]))
            <x-confirm
                :title="__('Remove the :provider API key?', ['provider' => $providers[$removingKey]])"
                :body="__('The bot stops asking :provider about new questions. The other provider’s key and everything the bot has already learned stay.', ['provider' => $providers[$removingKey]])"
                :confirm="__('Remove key')"
                action="removeKey"
                cancel="$set('removingKey', null)"
            />
        @endif
    @endif

    @if ($removing)
        <x-confirm
            :title="__('Remove “:word”?', ['word' => $removing->word])"
            :body="__('The bot stops reading “:word” as “:canonical”. Questions that use it may go unanswered again.', ['word' => $removing->word, 'canonical' => $removing->canonical])"
            :confirm="__('Remove synonym')"
            action="removeSynonym"
            cancel="$set('removingSynonym', null)"
        />
    @endif
</div>
