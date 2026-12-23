<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Staff ID cards')"
        :subtitle="__('Everyone’s cards at once, one department’s, or one person’s. One side, portrait, with the photograph — anyone without one is named and left out until it is added.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-id-cards" :steps="$guide" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)] lg:items-start">
        <div class="flex flex-col gap-5">
            {{-- Whose cards --}}
            <div class="flex w-full border border-line-strong bg-surface-raised sm:w-fit" role="tablist" data-guide="card-mode">
                @foreach (['all' => __('All staff'), 'one' => __('One person')] as $key => $text)
                    <button type="button" role="tab" wire:click="setMode('{{ $key }}')" aria-selected="{{ $mode === $key ? 'true' : 'false' }}"
                        @class([
                            't-label flex h-11 flex-1 items-center justify-center px-5 transition-colors sm:flex-none',
                            'bg-copper text-ink-invert' => $mode === $key,
                            'text-ink-muted hover:bg-surface-tint hover:text-ink' => $mode !== $key,
                        ])>{{ $text }}</button>
                @endforeach
            </div>

            <x-card :lift="false" tone="raised" accent="copper" :title="$mode === 'one' ? __('Who') : __('Whose cards')" data-guide="card-which">
                <div class="flex flex-col gap-5">
                    @if ($mode === 'all')
                        <div class="sm:w-72">
                            <x-form.select name="departmentId" wire:model.live="departmentId" keyed :label="__('Department')" :placeholder="__('All departments')"
                                :options="$departments" />
                        </div>

                        @if ($roster)
                            <p class="text-body text-ink-soft">
                                <span class="t-num text-heading text-ink">{{ $roster['ready']->count() }}</span>
                                {{ trans_choice('{0}cards to print|{1}card to print|[2,*]cards to print', $roster['ready']->count()) }}
                                @if ($roster['ready']->isNotEmpty())
                                    <span class="text-sm text-ink-muted">· {{ trans_choice('{1}1 A4 sheet|[2,*]:count A4 sheets', (int) ceil($roster['ready']->count() / 9), ['count' => (int) ceil($roster['ready']->count() / 9)]) }}</span>
                                @endif
                            </p>
                        @endif
                    @else
                        <x-form.field name="search" wire:model.live.debounce.300ms="search" :label="__('Find a member of staff')" :helper="__('Name, employee code or mobile')" autocomplete="off" />
                        @if ($found->isNotEmpty())
                            <ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
                                @foreach ($found as $m)
                                    <li wire:key="found-{{ $m->id }}">
                                        <button type="button" wire:click="pick({{ $m->id }})" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left hover:bg-surface-tint">
                                            <span class="min-w-0 truncate text-ink">{{ $m->fullName() }}</span>
                                            <span class="t-num shrink-0 text-sm text-ink-muted">{{ $m->employee_code }}</span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        @elseif (mb_strlen(trim($search)) >= 2)
                            <p class="text-sm text-ink-muted">{{ __('Nobody on the staff roll matches that.') }}</p>
                        @endif
                        @if ($picked)
                            <p class="text-body text-ink">{{ __('Card for :name', ['name' => $picked->fullName()]) }}</p>
                        @endif
                        @if ($problem)
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-warning">
                                {{ $problem }}
                                @if ($picked)
                                    <a href="{{ route('staff.edit', $picked) }}" wire:navigate class="t-label ml-1 underline">{{ __('Open the record') }}</a>
                                @endif
                            </p>
                        @endif
                    @endif

                    {{-- How to print --}}
                    <div class="flex flex-col gap-3 border-t border-line-soft pt-4 sm:flex-row sm:items-end sm:justify-between">
                        <div class="sm:w-72" data-guide="card-print-on">
                            <x-form.select name="format" wire:model.live="format" keyed :label="__('Print on')" :options="[
                                'sheet' => __('A4 sheet — 9 cards to cut'),
                                'card' => __('Card printer — one card a page'),
                            ]" />
                        </div>
                        @if ($printUrl)
                            <x-button :href="$printUrl" target="_blank" data-guide="card-print">
                                {{ trans_choice('{1}Print the card|[2,*]Print :count cards', $count, ['count' => $count]) }} ↗
                            </x-button>
                        @endif
                    </div>
                </div>
            </x-card>

            {{-- Who is left out --}}
            @if ($roster && $roster['missing']->isNotEmpty())
                <x-card :lift="false" tone="raised" accent="amber" :title="trans_choice('{1}1 person has no photograph|[2,*]:count people have no photograph', $roster['missing']->count(), ['count' => $roster['missing']->count()])" data-guide="card-missing">
                    <div class="flex flex-col gap-3">
                        <p class="-mt-2 text-sm text-ink-muted">{{ __('Their cards are not printed. Add the photo on the staff record, then print again — or print just them from One person.') }}</p>
                        <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                            @foreach ($roster['missing'] as $m)
                                <li class="flex items-center justify-between gap-3 py-2" wire:key="missing-{{ $m->id }}">
                                    <span class="min-w-0 truncate text-ink">{{ $m->fullName() }} <span class="t-num text-sm text-ink-muted">{{ $m->employee_code }}</span></span>
                                    <a href="{{ route('staff.edit', $m) }}" wire:navigate class="t-label shrink-0 text-sm text-copper-text hover:text-copper">{{ __('Add photo') }} ›</a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </x-card>
            @endif
        </div>

        <div class="flex flex-col gap-5 lg:sticky lg:top-24">
            <div data-guide="card-preview">
            @include('livewire.id-cards.partials.preview', [
                'empty' => $mode === 'one' ? __('Find a member of staff to see their card.') : __('Nobody on the staff roll has a photograph yet.'),
            ])
            </div>
            <div class="flex flex-col gap-3" data-guide="card-design">
                {{-- The design panel's own walk-through, while it is open. --}}
                @if ($designOpen && Gate::allows('staff.id-cards:edit'))
                    <div class="flex justify-end">
                        <x-button @click="$dispatch('guide-start', { id: 'staff-id-cards-design' })" variant="ghost" size="sm" dusk="show-me-how-staff-id-cards-design">{{ __('Show me how') }}</x-button>
                    </div>
                    <x-guide id="staff-id-cards-design" :steps="$designGuide" :only="true" />
                @endif
                @include('livewire.id-cards.partials.design')
            </div>
        </div>
    </div>
</div>
