{{--
    The card design panel (EditsIdCardDesign): which details print and in what
    order, the colour, the validity line, who signs and their signature.
    Saved as it changes. Needs $design, $fieldLabels, $maxFields.

    Changing the design is the card page's Edit, taking the signature off its
    Delete (Settings -> Permissions). Without Edit the panel is the summary
    only - nothing to open, nothing to change.
--}}
@php
    $designPage = $cardType === \App\Models\IdCardSetting::STAFF ? 'staff.id-cards' : 'students.id-cards';
    $canEditDesign = Gate::allows($designPage.':edit');
@endphp
<x-card :lift="false" tone="raised" :title="__('Card design')">
    @if ($canEditDesign)
        <x-slot:action>
            <button type="button" wire:click="$toggle('designOpen')" data-guide="design-open" aria-expanded="{{ $designOpen ? 'true' : 'false' }}"
                class="t-label text-sm text-copper-text hover:text-copper">{{ $designOpen ? __('Close') : __('Change size & design') }}</button>
        </x-slot:action>
    @endif

    @if (! $designOpen || ! $canEditDesign)
        <div class="-mt-2 flex flex-col gap-2">
            {{-- The sizes in view even when the panel is shut: they are what people look for. --}}
            <p class="flex flex-wrap gap-2">
                <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ __('Details :size pt', ['size' => $design['detail_size']]) }}</span>
                <span class="t-label bg-surface-sunk px-2 py-1 text-ink-soft">{{ __('Name :size pt', ['size' => $design['name_size']]) }}</span>
            </p>
            <p class="text-sm leading-6 text-ink-muted">
                {{ __('Prints: :list.', ['list' => collect($design['fields'])->map(fn ($f) => $fieldLabels[$f])->implode(', ') ?: __('the name only')]) }}
                @if ($canEditDesign)
                    {{ __('Changes apply to every card from now on.') }}
                @endif
            </p>
        </div>
    @else
        <div class="flex flex-col gap-5">
            <div class="flex flex-col gap-2" data-guide="design-fields">
                <p class="t-overline text-ink-muted">{{ __('Details under the name — up to :n lines', ['n' => $maxFields]) }}</p>
                <ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
                    @foreach ($design['fields'] as $at => $field)
                        <li class="flex items-center gap-2 px-3 py-1.5" wire:key="f-on-{{ $field }}">
                            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-body text-ink">
                                <input type="checkbox" checked wire:click="toggleField('{{ $field }}')" class="h-4 w-4 shrink-0 accent-copper" />
                                <span class="truncate">{{ $fieldLabels[$field] }}</span>
                            </label>
                            <button type="button" wire:click="moveField('{{ $field }}', -1)" @disabled($at === 0)
                                class="flex h-8 w-8 items-center justify-center text-ink-muted hover:text-copper disabled:opacity-30"
                                aria-label="{{ __('Move :what up', ['what' => $fieldLabels[$field]]) }}">↑</button>
                            <button type="button" wire:click="moveField('{{ $field }}', 1)" @disabled($at === count($design['fields']) - 1)
                                class="flex h-8 w-8 items-center justify-center text-ink-muted hover:text-copper disabled:opacity-30"
                                aria-label="{{ __('Move :what down', ['what' => $fieldLabels[$field]]) }}">↓</button>
                        </li>
                    @endforeach
                    @foreach (array_diff(array_keys($fieldLabels), $design['fields']) as $field)
                        <li class="flex items-center gap-2 px-3 py-1.5" wire:key="f-off-{{ $field }}">
                            <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-body text-ink-muted">
                                <input type="checkbox" wire:click="toggleField('{{ $field }}')" class="h-4 w-4 shrink-0 accent-copper" />
                                <span class="truncate">{{ $fieldLabels[$field] }}</span>
                            </label>
                        </li>
                    @endforeach
                </ul>
            </div>

            {{-- Text sizes: larger reads better and fits fewer detail lines. --}}
            <div class="grid gap-4 sm:grid-cols-2" data-guide="design-sizes">
                <x-form.select name="design.detail_size" wire:model.live="design.detail_size" keyed :label="__('Details text size')" :options="$detailSizes"
                    :helper="__('Larger reads better; fewer lines fit.')" />
                <x-form.select name="design.name_size" wire:model.live="design.name_size" keyed :label="__('Name text size')" :options="$nameSizes" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2" data-guide="design-look">
                <div class="flex flex-col gap-1">
                    <label for="card-accent" class="t-overline text-ink-muted">{{ __('Colour') }}</label>
                    <span class="flex items-center gap-3">
                        <input id="card-accent" type="color" wire:model.live.debounce.400ms="design.accent" class="h-10 w-14 cursor-pointer border border-line bg-transparent" />
                        <span class="t-num text-sm text-ink-muted">{{ $design['accent'] }}</span>
                    </span>
                </div>
                <x-form.field name="design.signatory" wire:model.live.debounce.600ms="design.signatory" :label="__('Signed by')" :helper="__('Principal, Headmistress')" />
                <div class="sm:col-span-2">
                    <x-form.field name="design.validity" wire:model.live.debounce.600ms="design.validity" :label="__('Validity line')"
                        :helper="$cardType === 'STUDENT' ? __('Empty prints “Session 2026-27”. Valid till March 2027, say.') : __('Valid till March 2027, say. Empty prints nothing.')" />
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3" data-guide="design-signature">
                @if ($design['signature'])
                    <span class="t-label bg-success-fill px-2 py-1 text-success">{{ __('Signature added') }}</span>
                    @can($designPage.':delete')
                        <button type="button" wire:click="dropSignature" class="t-label text-sm text-ink-muted hover:text-error">{{ __('Remove signature') }}</button>
                    @endcan
                @else
                    <label class="t-label cursor-pointer text-sm text-copper-text hover:text-copper">
                        {{ __('Add a scanned signature') }}
                        <input type="file" accept="image/png,image/jpeg" class="sr-only" wire:model="signature" />
                    </label>
                    <span wire:loading wire:target="signature" class="text-sm text-ink-muted">{{ __('Uploading…') }}</span>
                @endif
                @error('signature') <p class="w-full text-sm text-error">{{ $message }}</p> @enderror
            </div>
        </div>
    @endif
</x-card>
