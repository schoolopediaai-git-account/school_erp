{{--
 | The Stock out drawer's form (StockOut). Give: who it is for (a department,
 | or a member of staff found by name), the date and the store. Move: from
 | one store to another. Then the shared line editor and a note.
--}}
@php
    $moving = $form['kind'] === 'move';
    $oneStore = count($stores) < 2;
@endphp

<form wire:submit="save" id="stock-out-form" class="flex flex-col gap-8">
    {{-- The two kinds, as two big buttons: the first thing to decide. --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" role="group" aria-label="{{ __('What are you doing?') }}">
        <x-button variant="ghost" :block="true" :active="! $moving" wire:click="choose('give')" dusk="stock-out-kind-give">
            {{ __('Give to department / staff') }}
        </x-button>
        <x-button variant="ghost" :block="true" :active="$moving" wire:click="choose('move')" :disabled="$oneStore" dusk="stock-out-kind-move">
            {{ __('Move to another store') }}
        </x-button>
        @if ($oneStore)
            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted sm:col-span-2">{{ __('Moving needs a second store. Add one on Store setup.') }}</p>
        @endif
    </div>

    @if ($moving)
        <x-fieldset :title="__('Stores')" :columns="2">
            <x-form.select name="form.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            <x-form.select name="form.to_store_id" :label="__('To store')" :options="$toStores" :keyed="true" :placeholder="__('Choose the store')" wire:model="form.to_store_id" required />
            <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
        </x-fieldset>
    @else
        <x-fieldset :title="__('Given to')" :columns="2">
            <div class="sm:col-span-2">
                <x-form.radio-group name="form.to" :label="__('Who gets it')" :options="['department' => __('A department'), 'staff' => __('A member of staff')]" wire:model.live="form.to" />
            </div>

            @if ($form['to'] === 'staff')
                <div class="flex flex-col gap-2 sm:col-span-2">
                    @if ($staffName !== null)
                        <p class="t-overline text-ink-muted">{{ __('Member of staff') }}</p>
                        <div class="flex flex-wrap items-center justify-between gap-3 border border-line-soft bg-surface-sunk px-4 py-3">
                            <p class="min-w-0 font-medium text-ink">{{ $staffName }}</p>
                            <x-button size="sm" variant="ghost" wire:click="clearStaff" dusk="stock-out-staff-change">{{ __('Change') }}</x-button>
                        </div>
                    @else
                        <label for="form.staff_id" class="t-overline text-ink-muted">{{ __('Member of staff') }}<span class="text-error" aria-hidden="true">*</span></label>
                        <input
                            id="form.staff_id"
                            type="text"
                            inputmode="search"
                            role="searchbox"
                            autocomplete="off"
                            wire:model.live.debounce.300ms="staffSearch"
                            placeholder="{{ __('Type two letters of the name…') }}"
                            x-on:keydown.down.prevent="$el.closest('div').querySelector('[data-staff]')?.focus()"
                            x-on:keydown.enter.prevent="$el.closest('div').querySelector('[data-staff]')?.click()"
                            @error('form.staff_id') aria-invalid="true" @enderror
                            class="u-input"
                            dusk="stock-out-staff-search"
                        />
                        @if (mb_strlen(trim($staffSearch)) >= 2)
                            <div class="border border-line-soft" wire:loading.class="opacity-60" wire:target="staffSearch">
                                @if ($staffMatches !== [])
                                    <ul class="flex max-h-60 flex-col overflow-y-auto" role="list">
                                        @foreach ($staffMatches as $id => $name)
                                            <li wire:key="staff-match-{{ $id }}" class="border-b border-line-soft last:border-b-0">
                                                <button
                                                    type="button"
                                                    data-staff
                                                    wire:click="pickStaff({{ $id }})"
                                                    x-on:keydown.down.prevent="$el.closest('li').nextElementSibling?.querySelector('button')?.focus()"
                                                    x-on:keydown.up.prevent="($el.closest('li').previousElementSibling?.querySelector('button') ?? document.getElementById('form.staff_id')).focus()"
                                                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                                                >
                                                    <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ $name }}</span>
                                                    <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">{{ __('Choose') }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <p class="px-3 py-3 text-body text-ink-muted">{{ __('No member of staff matches “:term”.', ['term' => trim($staffSearch)]) }}</p>
                                @endif
                            </div>
                        @endif
                    @endif
                    @error('form.staff_id')
                        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
            @else
                <x-form.select name="form.department_code" :label="__('Department')" :options="$departments" :keyed="true" :placeholder="__('Choose the department')" wire:model="form.department_code" lookup="department" required />
            @endif

            <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />

            @if (! $oneStore)
                <x-form.select name="form.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            @endif

            @if ($companies !== [])
                {{-- Multi-company: whose accounts the use is booked in. --}}
                <x-form.select name="form.account_company_id" :label="__('School accounts')" :options="$companies" :keyed="true" :helper="__('Whose accounts the cost of these things goes in.')" wire:model="form.account_company_id" required />
            @endif
        </x-fieldset>
    @endif

    @error('form.store_id')
        @if ($oneStore && ! $moving)
            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
        @endif
    @enderror

    <x-fieldset :title="__('Items')" :columns="1" :note="$moving ? null : __('For things that come back (lab or sports items) put the date they are due back.')">
        @include('livewire.inventory.partials.stock-lines')
    </x-fieldset>

    <x-fieldset :title="__('Note')" :columns="1">
        <x-form.textarea name="form.notes" :label="__('Note (optional)')" :rows="2" wire:model="form.notes" />
    </x-fieldset>
</form>
