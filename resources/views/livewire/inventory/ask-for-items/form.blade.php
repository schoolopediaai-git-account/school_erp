{{--
 | The "Ask for items" drawer's form (AskForItems). Find each item by name,
 | say how many (and the size, if known), then optionally the department,
 | the date it is needed by and a note. No stock figures, no money.
--}}
<form
    wire:submit="send"
    id="ask-form"
    class="flex flex-col gap-8"
    x-data
    x-on:ask-line-added.window="setTimeout(() => document.getElementById('askLines.' + $event.detail.index + '.qty')?.select(), 60)"
>
    <x-fieldset :title="__('Items')" :columns="1">
        <div class="flex flex-col gap-4">
            @error('askLines')
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror

            @if ($askLines !== [])
                <ul class="flex flex-col border-t border-line-soft" role="list" dusk="ask-lines">
                    @foreach ($askLines as $i => $line)
                        <li wire:key="ask-line-{{ $line['key'] }}" class="grid grid-cols-2 gap-x-4 gap-y-3 border-b border-line-soft py-4 sm:grid-cols-12 sm:items-end">
                            <div class="col-span-2 flex items-start justify-between gap-3 sm:col-span-5 sm:self-center">
                                <p class="min-w-0 font-medium text-ink">{{ $line['name'] }}</p>
                                <x-button size="sm" variant="ghost-danger" class="sm:hidden" wire:click="removeLine({{ $i }})" :aria-label="__('Remove :item', ['item' => $line['name']])">{{ __('Remove') }}</x-button>
                            </div>

                            <div class="col-span-1 sm:col-span-3">
                                <x-form.field
                                    name="askLines.{{ $i }}.qty"
                                    :label="__('How many (:unit)', ['unit' => $line['unit']])"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    wire:model.blur="askLines.{{ $i }}.qty"
                                    class="t-num"
                                    required
                                />
                            </div>

                            <div class="col-span-1 sm:col-span-3">
                                @if ($line['sizes'] !== [])
                                    <x-form.select
                                        name="askLines.{{ $i }}.item_variant_id"
                                        :label="__('Size')"
                                        :options="$line['sizes']"
                                        :keyed="true"
                                        :placeholder="__('Not sure')"
                                        wire:model="askLines.{{ $i }}.item_variant_id"
                                    />
                                @endif
                            </div>

                            <div class="hidden sm:col-span-1 sm:flex sm:justify-end">
                                <x-button size="sm" variant="ghost-danger" wire:click="removeLine({{ $i }})" :aria-label="__('Remove :item', ['item' => $line['name']])">×</x-button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif

            {{-- Adding an item: two letters, then tap it. --}}
            <div class="flex flex-col gap-3">
                <label for="ask-item-search" class="t-overline text-ink-muted">{{ $askLines === [] ? __('Find an item') : __('Add another item') }}</label>
                <input
                    id="ask-item-search"
                    type="text"
                    inputmode="search"
                    role="searchbox"
                    autocomplete="off"
                    wire:model.live.debounce.300ms="itemSearch"
                    placeholder="{{ __('Type two letters of the name…') }}"
                    x-on:keydown.enter.prevent="$el.parentElement.querySelector('[data-ask-match]')?.click()"
                    x-on:keydown.down.prevent="$el.parentElement.querySelector('[data-ask-match]')?.focus()"
                    class="u-input"
                    dusk="ask-item-search"
                />

                @if (mb_strlen(trim($itemSearch)) >= 2)
                    <div class="border border-line-soft" wire:loading.class="opacity-60" wire:target="itemSearch">
                        @if ($matches !== [])
                            <ul class="flex max-h-72 flex-col overflow-y-auto" role="list">
                                @foreach ($matches as $match)
                                    <li wire:key="ask-match-{{ $match['id'] }}" class="border-b border-line-soft last:border-b-0">
                                        <button
                                            type="button"
                                            data-ask-match
                                            wire:click="addItem({{ $match['id'] }})"
                                            x-on:keydown.down.prevent="$el.closest('li').nextElementSibling?.querySelector('button')?.focus()"
                                            x-on:keydown.up.prevent="($el.closest('li').previousElementSibling?.querySelector('button') ?? document.getElementById('ask-item-search')).focus()"
                                            class="flex w-full items-center gap-3 px-3 py-3 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                                        >
                                            <span class="min-w-0 flex-1">
                                                <span class="block truncate font-medium text-ink">{{ $match['name'] }}</span>
                                                @if ($match['sizes'] !== [])
                                                    <span class="block truncate text-sm text-ink-muted">{{ __('Sizes: :sizes', ['sizes' => implode(', ', $match['sizes'])]) }}</span>
                                                @endif
                                            </span>
                                            <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">+ {{ __('Add') }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="px-3 py-3 text-body text-ink-muted">{{ __('No item matches “:term”. Try another word, or write it in the note.', ['term' => trim($itemSearch)]) }}</p>
                        @endif
                    </div>
                @elseif ($askLines === [])
                    <p class="text-body text-ink-muted">{{ __('For example: chalk, register, beaker.') }}</p>
                @endif
            </div>
        </div>
    </x-fieldset>

    <x-fieldset :title="__('More details')" :columns="2">
        <x-form.select
            name="form.department_code"
            :label="__('For which department')"
            :options="$departments"
            :keyed="true"
            :placeholder="$forMyself ? __('Just for me') : __('Choose the department')"
            :helper="$forMyself ? __('Leave it blank if the items are for you alone.') : null"
            wire:model="form.department_code"
            :required="! $forMyself"
        />
        <x-form.date name="form.needed_by" range="future" :value="$form['needed_by']" :label="__('Needed by (optional)')" wire:model="form.needed_by" />
        <div class="sm:col-span-2">
            <x-form.textarea name="form.note" :label="__('Note (optional)')" :rows="2" :helper="__('Anything the store should know.')" wire:model="form.note" />
        </div>
    </x-fieldset>
</form>
