{{--
 | The Give drawer (Requests): who asked and what, then a Stock out already
 | filled with every line still to give - the shared line editor, no money.
 | Lower a number or remove a line to give part now; the rest stays waiting.
 | Expects $open (the request's row), $stores, $form.
--}}
<x-drawer wire:key="requests-give-drawer" close="closeGive" :label="__('Give :number', ['number' => $open['number']])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Asked for') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Give :number', ['number' => $open['number']]) }}</h2>
    </x-slot:header>

    <form wire:submit="save" id="requests-give-form" class="flex flex-col gap-8">
        {{-- Who asked, and what - read before handing anything over. --}}
        <section class="flex flex-col gap-3 border border-line-soft bg-surface-sunk px-4 py-4 sm:px-5" aria-label="{{ __('The request') }}">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="font-medium text-ink">{{ $open['asker'] ?: '—' }}</p>
                    <p class="t-overline text-ink-muted">
                        {{ $open['department'] ?? __('For themselves') }}
                        @if ($open['needed_by'])
                            · {{ __('Needed by :date', ['date' => $open['needed_by']->format('d/m/Y')]) }}
                        @endif
                    </p>
                </div>
                <span class="t-overline bg-surface-raised px-2 py-1 whitespace-nowrap text-ink-muted">{{ $open['status_label'] }}</span>
            </div>
            <ul class="flex flex-col gap-1 text-body text-ink-soft" role="list">
                @foreach ($open['lines'] as $line)
                    <li class="flex flex-wrap justify-between gap-x-4">
                        <span class="min-w-0">{{ $line['label'] }}</span>
                        <span class="t-num whitespace-nowrap">
                            {{ __('asked :qty', ['qty' => $line['asked']]) }}
                            @if ($line['any_given'])
                                <span class="text-ink-muted">· {{ __('given :qty', ['qty' => $line['given']]) }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @if ($open['note'])
                <p class="text-body text-ink-muted">{{ __('Note: :note', ['note' => $open['note']]) }}</p>
            @endif
        </section>

        {{-- Who it goes to comes from the request; a refusal on it shows here. --}}
        @foreach (['form.department_code', 'form.staff_id'] as $field)
            @error($field)
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
        @endforeach

        <x-fieldset :title="__('Given from')" :columns="2">
            <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
            @if (count($stores) > 1)
                <x-form.select name="form.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
            @endif
        </x-fieldset>

        @if (count($stores) < 2)
            @error('form.store_id')
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror
        @endif

        <x-fieldset :title="__('Items')" :columns="1" :note="__('Give less now if the store is short - the rest stays waiting. Remove a line to give none of it now.')">
            @include('livewire.inventory.partials.stock-lines')
        </x-fieldset>

        <x-fieldset :title="__('Note')" :columns="1">
            <x-form.textarea name="form.notes" :label="__('Note (optional)')" :rows="2" wire:model="form.notes" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="requests-give-form" wire:loading.attr="disabled" wire:target="save" dusk="requests-give-save">
            <span wire:loading.remove wire:target="save">{{ __('Give') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost-danger" wire:click="askRefuse({{ $open['id'] }})" dusk="requests-give-refuse">{{ __('Refuse') }}</x-button>
        <x-button variant="ghost" wire:click="closeGive">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
