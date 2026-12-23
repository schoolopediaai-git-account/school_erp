{{--
 | The Give drawer (HandoverDues): one line per item still owed - tick it to
 | give it now, choose the size (each with what the store holds), how many.
 | A size the store has too few of says so on the line; the service refuses
 | the save, never drops the line. "Keep this size" notes the size for later
 | without giving. The store picker shows only when there is more than one.
 | Expects $drawer, $stores, $qty.
--}}
@php
    $student = $drawer['student'];
    $enrolment = $student?->enrollments->first();
    $oneStore = count($stores) < 2;
    $storeName = $stores[(int) ($give['store_id'] ?: 0)] ?? __('the store');
@endphp

<x-drawer wire:key="hd-give-drawer" close="closeGive" :label="__('Give to :name', ['name' => $student?->fullName() ?? ''])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Still to give') }}</p>
        <div class="flex items-center gap-3 pt-1">
            @if ($student)
                <x-student-photo :student="$student" size="xs" />
            @endif
            <h2 class="text-xl leading-7 font-medium text-ink">
                {{ $student?->fullName() }}
                @if ($enrolment) <span class="t-num text-base text-ink-muted">· {{ $enrolment->classLabel() }}</span>@endif
            </h2>
        </div>
    </x-slot:header>

    <form wire:submit="saveGive" id="hd-give-form" class="flex flex-col gap-8">
        <p class="border-l-[3px] border-l-success bg-success-fill px-4 py-3 text-body text-ink">{{ __('Paid in the fees already. No money is asked here.') }}</p>

        @error('give')
            <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="hd-give-refused">{{ $message }}</p>
        @enderror

        <x-fieldset :title="__('When and from where')" :columns="2">
            <x-form.date name="give.entry_date" range="past" :value="$give['entry_date']" :label="__('Date')" wire:model="give.entry_date" required />
            @if (! $oneStore)
                <x-form.select name="give.store_id" :label="__('From store')" :options="$stores" :keyed="true" wire:model.live="give.store_id" required />
            @endif
        </x-fieldset>

        @error('give.store_id')
            @if ($oneStore)
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @endif
        @enderror

        <x-fieldset :title="__('What is given')" :columns="1" :note="__('Untick what is not being given today, or give fewer. The rest stays owed.')">
            @error('give.lines')
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror

            <ul class="flex flex-col divide-y divide-line-soft border border-line-soft" role="list">
                @foreach ($drawer['lines'] as $line)
                    @php
                        $due = $line['due'];
                        $id = (int) $due->id;
                        $state = $give['lines'][$id] ?? ['on' => false, 'variant' => '', 'qty' => ''];
                        $unit = (string) $due->item->unit?->code;
                        $sized = count($line['variants']) > 1 || (($line['variants'][0]['size'] ?? '') !== '');
                        $options = collect($line['variants'])->mapWithKeys(fn ($v) => [
                            $v['id'] => ($v['size'] !== '' ? $v['size'] : __('No size')).' — '.__(':n in stock', ['n' => $qty($v['stock'])]),
                        ])->all();
                        $chosen = collect($line['variants'])->firstWhere('id', (int) ($state['variant'] ?: 0));
                        $want = is_numeric($state['qty'] ?? null) ? (string) $state['qty'] : '0';
                        $short = ($state['on'] ?? false) && $chosen !== null && bccomp($chosen['stock'], $want, 3) < 0;
                        $noted = $due->item_variant_id !== null && (int) $due->item_variant_id === (int) ($state['variant'] ?: 0);
                    @endphp
                    <li wire:key="hd-give-line-{{ $id }}" @class(['flex flex-col gap-4 px-4 py-4', 'bg-surface-sunk' => ! ($state['on'] ?? false)]) data-give-line="{{ $id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <x-form.checkbox name="give.lines.{{ $id }}.on" :label="$due->item->name" wire:model.live="give.lines.{{ $id }}.on" />
                            <p class="t-num text-sm text-ink-muted">
                                {{ $due->kit?->name }} · {{ __(':left :unit left of :due', ['left' => $qty($due->outstanding()), 'unit' => $unit, 'due' => $qty($due->qty_due)]) }}
                            </p>
                        </div>

                        @if ($due->flag)
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-3 py-2 text-sm leading-6 text-warning">{{ $due->flag_note ?: __('Check before giving.') }}</p>
                        @endif

                        <div class="grid grid-cols-1 gap-6 sm:grid-cols-[minmax(0,1fr)_14rem] sm:items-start">
                            <div class="flex flex-col gap-2">
                                @if ($sized)
                                    <x-form.select name="give.lines.{{ $id }}.variant" :label="__('Size')" :options="$options" :keyed="true"
                                        :placeholder="__('Choose the size')" wire:model.live="give.lines.{{ $id }}.variant" :disabled="! ($state['on'] ?? false)" />
                                @else
                                    <p class="t-overline text-ink-muted">{{ __('In stock') }}</p>
                                    <p class="t-num text-ink">{{ $qty($line['variants'][0]['stock'] ?? '0') }} <span class="text-sm text-ink-muted">{{ $unit }}</span></p>
                                    @error("give.lines.{$id}.variant")
                                        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                                    @enderror
                                @endif
                                @if ($sized)
                                    <div class="flex flex-wrap items-center gap-3">
                                        @if ($noted)
                                            <span class="t-overline text-ink-muted">{{ __('Size noted for this child') }}</span>
                                        @elseif (($state['variant'] ?? '') !== '')
                                            <x-button size="sm" variant="ghost" wire:click="keepSize({{ $id }})" wire:loading.attr="disabled" wire:target="keepSize({{ $id }})" dusk="hd-keep-size-{{ $id }}">{{ __('Keep this size for later') }}</x-button>
                                        @endif
                                    </div>
                                @endif
                            </div>

                            <x-form.field name="give.lines.{{ $id }}.qty" type="text" inputmode="decimal" :label="__('How many (:unit)', ['unit' => $unit])"
                                wire:model.blur="give.lines.{{ $id }}.qty" :disabled="! ($state['on'] ?? false)" />
                        </div>

                        @if ($short)
                            <p class="font-mono text-sm leading-5 tracking-[0.06em] text-error" role="alert" data-short="{{ $id }}">
                                {{ bccomp($chosen['stock'], '0', 3) === 0
                                    ? __('There is none of this size in :store. Untick the line to give the rest now.', ['store' => $storeName])
                                    : __('Only :n :unit of this size in :store.', ['n' => $qty($chosen['stock']), 'unit' => $unit, 'store' => $storeName]) }}
                            </p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-fieldset>

        <x-fieldset :title="__('Note')" :columns="1">
            <x-form.textarea name="give.notes" :label="__('Note (optional)')" :rows="2" wire:model="give.notes" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="hd-give-form" wire:loading.attr="disabled" wire:target="saveGive" dusk="hd-give-save">
            <span wire:loading.remove wire:target="saveGive">{{ __('Save') }}</span>
            <span wire:loading wire:target="saveGive">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeGive">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
