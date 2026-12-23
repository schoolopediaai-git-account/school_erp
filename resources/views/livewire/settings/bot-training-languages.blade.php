{{--
 | Bot training -> Languages (chatbot-rag-plan.md §8.1, §8.6): the languages
 | the bot keeps phrasings in (English always), and its fixed sentences in
 | each other language, written by Claude with "Make phrases" and corrected
 | here by hand.
--}}
<div>
    <x-busy-overlay :targets="['makePhrases' => __('Claude is writing the phrases…')]" />

<div class="grid grid-cols-1 gap-10 lg:grid-cols-[22rem_minmax(0,1fr)] lg:gap-x-(--gutter)">
    {{-- -------------------------------------------------------- languages --}}
    <x-card :lift="false" :title="__('Languages')" tone="raised" accent="amber" class="lg:sticky lg:top-24 lg:self-start">
        <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('Claude reads a question in any language. For the languages ticked here it also writes other ways of asking, so the next question in that language is answered without Claude.') }}</p>

        <form wire:submit="saveLanguages" class="flex flex-col gap-4">
            <fieldset class="flex flex-col gap-3">
                <legend class="sr-only">{{ __('Languages') }}</legend>
                @foreach ($choices as $code => $label)
                    <label class="flex items-start gap-3 text-body leading-6 text-ink" wire:key="language-{{ $code }}">
                        <input
                            type="checkbox"
                            value="{{ $code }}"
                            wire:model="languages"
                            class="mt-1 h-4 w-4 shrink-0 accent-copper"
                            @if ($code === 'en') checked disabled @endif
                            @disabled(! $canEdit)
                        />
                        <span>
                            {{ __($label) }}
                            @if ($code === 'en')
                                <span class="block font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ __('Always on') }}</span>
                            @endif
                        </span>
                    </label>
                @endforeach
            </fieldset>
            @error('languages')
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
            @enderror

            @if ($canEdit)
                <div>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="saveLanguages">
                        <span wire:loading.remove wire:target="saveLanguages">{{ __('Save') }}</span>
                        <span wire:loading wire:target="saveLanguages">{{ __('Saving…') }}</span>
                    </x-button>
                </div>
            @endif
        </form>
    </x-card>

    {{-- ------------------------------------------------------ bot phrases --}}
    <x-card :lift="false" :title="__('Bot phrases')" tone="raised" accent="copper" class="min-w-0">
        <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('What the bot says when it cannot answer, may not answer, or needs one more detail. A question asked in Hindi gets these in Hindi. A phrase left empty is said in English.') }}</p>

        @if ($others === [])
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('Only English is ticked') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Tick Hinglish or Hindi under Languages and save, then make the phrases for it here.') }}</p>
            </div>
        @else
            <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Bot phrases') }}">
                    @foreach ($others as $code)
                        <button type="button" role="tab" aria-selected="{{ $phraseLanguage === $code ? 'true' : 'false' }}" wire:click="showPhrases('{{ $code }}')" @class([
                            't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                            'border-copper text-copper-text' => $phraseLanguage === $code,
                            'border-transparent text-ink-muted hover:text-ink' => $phraseLanguage !== $code,
                        ])>{{ __($choices[$code] ?? $code) }} · <span class="t-num">{{ $counts[$code] ?? 0 }}/{{ $total }}</span></button>
                    @endforeach
                </div>

                @if ($canEdit)
                    <x-button variant="ghost" wire:click="$set('confirmingMake', true)" wire:loading.attr="disabled" wire:target="makePhrases">{{ __('Make phrases') }}</x-button>
                @endif
            </div>

            <ul class="flex flex-col border-t border-line-soft">
                @foreach ($phrases as $phrase)
                    <li class="flex flex-col gap-2 border-b border-line-soft py-3 sm:flex-row sm:items-start sm:justify-between sm:gap-6" wire:key="phrase-{{ $phraseLanguage }}-{{ $phrase['key'] }}">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm break-words text-ink-muted">{{ $phrase['english'] }}</p>

                            @if ($editingKey === $phrase['key'])
                                <form wire:submit="savePhrase" class="mt-3 flex flex-col gap-3">
                                    <x-form.textarea name="editingText" :label="__('In :language', ['language' => __($choices[$phraseLanguage] ?? $phraseLanguage)])" rows="3" wire:model="editingText" x-init="$el.focus()" />
                                    <div class="flex flex-wrap gap-3">
                                        <x-button type="submit" size="sm" wire:loading.attr="disabled" wire:target="savePhrase">{{ __('Save') }}</x-button>
                                        <x-button size="sm" variant="ghost" wire:click="cancelEdit">{{ __('Cancel') }}</x-button>
                                    </div>
                                </form>
                            @elseif ($phrase['text'] !== null)
                                <p class="mt-1 text-body break-words text-ink" lang="{{ $phraseLanguage === 'hi' ? 'hi' : 'en' }}">{{ $phrase['text'] }}</p>
                            @else
                                <p class="t-overline mt-1 inline-block bg-surface-sunk px-1.5 py-0.5 text-ink-soft">{{ __('Not made yet - said in English') }}</p>
                            @endif
                        </div>
                        @if ($canEdit && $editingKey !== $phrase['key'])
                            <x-button size="sm" variant="ghost" wire:click="edit('{{ $phrase['key'] }}')">{{ __('Edit') }}</x-button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    @if ($confirmingMake && $phraseLanguage !== '')
        <x-confirm
            :title="__('Make the :language phrases?', ['language' => __($choices[$phraseLanguage] ?? $phraseLanguage)])"
            :body="__('Claude writes all :count bot phrases in :language. It counts as one question in today’s AI limit, and it replaces any phrase corrected here before.', ['count' => $total, 'language' => __($choices[$phraseLanguage] ?? $phraseLanguage)])"
            :confirm="__('Make phrases')"
            variant="primary"
            action="makePhrases"
            cancel="$set('confirmingMake', false)"
        />
    @endif
</div>
</div>
