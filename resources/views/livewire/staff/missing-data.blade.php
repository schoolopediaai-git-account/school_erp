{{--
 | Staff incomplete data, one detail: the staff who lack it, each with an
 | input for that detail and nothing else. A cell saves as it changes - text
 | when the clerk leaves it, a list or a date the moment it is picked - and
 | the row turns green with a tick. It stays on the list until the page is
 | opened again, so nothing moves while the clerk works down it. The staff
 | twin of livewire/students/missing-data.
--}}
@php
    $editor = $spec['editor'];
    $columnLabel = $spec['label'];
    $secret = $spec['secret'] ?? false;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Missing data: :detail', ['detail' => $columnLabel])"
        :subtitle="$readOnly
            ? __('Staff on the roll who do not have this detail. You can only read the list. To fill it in you need Edit on Staff incomplete data.')
            : __('Staff on the roll who do not have this detail. Each entry saves by itself when you move to the next. A saved row turns green and stays until you open the page again.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('staff.incomplete', array_filter(['designation' => $designation, 'teaching' => $teaching])) }}" wire:navigate data-guide="all-details">
                {{ __('All details') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide id="staff-missing-data" :steps="$guide" /></div>

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Which detail, which designation - and a name. All in the URL. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 sm:gap-6 lg:w-auto" data-guide="filters">
                <div class="col-span-2 sm:col-span-1" data-guide="detail">
                    <x-form.select
                        name="field"
                        :label="__('Detail')"
                        :options="$fields"
                        keyed
                        required
                        class="lg:w-56"
                        wire:model.live="field"
                    />
                </div>

                <x-form.select
                    name="designation"
                    :label="__('Designation')"
                    :options="$designations"
                    keyed
                    :placeholder="__('All designations')"
                    class="lg:w-44"
                    wire:model.live="designation"
                />

                <x-form.select
                    name="teaching"
                    :label="__('Teaching')"
                    :options="$teachingOptions"
                    keyed
                    :placeholder="__('All staff')"
                    class="lg:w-36"
                    wire:model.live="teaching"
                />

                <div class="col-span-2 sm:col-span-1" data-guide="search">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="__('Name or employee code')"
                        wire:model.live.debounce.300ms="search"
                    />
                </div>
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline whitespace-nowrap text-ink-muted" wire:loading.remove wire:target="field,designation,teaching,search">
                    {{ trans_choice('{0}Nobody missing it|{1}1 member of staff|[2,*]:count staff', $people->total(), ['count' => $people->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="field,designation,teaching,search">{{ __('Searching…') }}</p>

                @if ($designation !== '' || $teaching !== '' || $search !== '')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($people->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-success bg-success-fill px-6 py-10" data-guide="nothing-missing">
                <p class="t-overline text-success">&check; {{ __('Nothing missing') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($search !== '')
                        {{ __('Nobody by that name is missing this detail.') }}
                    @else
                        {{ __('Every member of staff on this list has their :detail filled in. Pick another detail, or go back to all details.', ['detail' => mb_strtolower($columnLabel)]) }}
                    @endif
                </p>
                <x-button variant="ghost" size="sm" href="{{ route('staff.incomplete', array_filter(['designation' => $designation, 'teaching' => $teaching])) }}" wire:navigate>{{ __('All details') }}</x-button>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $people->hasPages()]) data-guide="missing-table">
                {{-- data-stack: a card per person below 768, the input under the name. --}}
                <table
                    class="w-full min-w-[46rem] border-collapse text-body"
                    data-stack
                    data-pin="2"
                    style="--pin-offset: 4rem"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left" data-guide="sort">
                            <th class="t-overline w-16 px-6 py-3 text-right font-medium text-ink-muted">{{ __('No.') }}</th>
                            <x-sort-header column="name" :label="__('Name')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="code" :label="__('Emp. code')" :sort="$sort" :dir="$dir" class="px-4 py-3 whitespace-nowrap text-ink-muted" />
                            <x-sort-header column="designation" :label="__('Designation')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline min-w-[16rem] px-6 py-3 font-medium text-ink">{{ $columnLabel }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($people as $person)
                            @php
                                $id = $person->id;
                                $blank = \App\Support\Staff\MissingStaffFields::isBlank($person, $field);
                                $inputLabel = __(':detail of :name', ['detail' => $columnLabel, 'name' => $person->fullName()]);
                            @endphp
                            {{-- Green once filled, with the word as well as the colour. --}}
                            <tr
                                wire:key="missing-{{ $field }}-{{ $id }}"
                                @if (! $blank) data-done @endif
                                @class([
                                    'border-b border-line-soft last:border-0',
                                    'u-row' => $blank,
                                    'bg-success-fill' => ! $blank,
                                ])
                            >
                                <td class="t-num w-16 px-6 py-3 text-right text-sm text-ink-muted" data-label="{{ __('No.') }}">{{ $people->firstItem() + $loop->index }}</td>

                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="flex items-center gap-3">
                                        <x-person-photo :person="$person" size="sm" />
                                        <span class="min-w-0">
                                            <span class="block font-medium text-ink">{{ $person->fullName() }}</span>
                                            @if (! $blank)
                                                <span class="t-overline text-success">&check; {{ __('Saved') }}</span>
                                            @endif
                                        </span>
                                    </span>
                                </td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Emp. code') }}">{{ $person->employee_code ?: '—' }}</td>
                                <td class="px-4 py-3 text-ink" data-label="{{ __('Designation') }}">{{ $person->lookupLabel('designation_code') ?? '—' }}</td>

                                <td class="px-6 py-2" data-label="{{ $columnLabel }}">
                                    <div @class([
                                        'border-l-[3px] pl-3',
                                        'border-l-error' => $blank,
                                        'border-l-success' => ! $blank,
                                    ])>
                                        @if ($secret && ! $blank)
                                            {{-- Never shown in full on a list (DPDP, 8.9). --}}
                                            <p class="t-num py-2 text-ink">
                                                @switch($field)
                                                    @case('aadhaar') {{ \App\Support\Privacy\Mask::aadhaar($person->aadhaar) }} @break
                                                    @case('pan') {{ \App\Support\Privacy\Mask::pan($person->pan) }} @break
                                                    @default {{ \App\Support\Privacy\Mask::account($person->bank_account_no) }} · {{ $person->bank_ifsc }}
                                                @endswitch
                                            </p>
                                        @elseif ($readOnly)
                                            <p class="py-2 text-sm text-ink-muted">{{ $blank ? __('Missing') : __('Recorded') }}</p>
                                        @elseif ($editor === 'photo')
                                            <div class="flex flex-col gap-2 py-1">
                                                <input
                                                    type="file"
                                                    wire:model="photos.{{ $id }}"
                                                    accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif"
                                                    aria-label="{{ __('Photograph of :name', ['name' => $person->fullName()]) }}"
                                                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
                                                />
                                                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="photos.{{ $id }}">{{ __('Uploading…') }}</p>
                                                @error("photos.{$id}")
                                                    <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        @elseif ($editor === 'select')
                                            <x-form.select
                                                name="values.{{ $id }}.value"
                                                :label="$inputLabel"
                                                hide-label
                                                :options="$options"
                                                keyed
                                                required
                                                wire:model.live="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'date')
                                            <x-form.date
                                                name="values.{{ $id }}.value"
                                                :label="$inputLabel"
                                                hide-label
                                                range="lifetime"
                                                :value="$values[$id]['value'] ?? null"
                                                wire:model.live="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'salary')
                                            <x-form.money
                                                name="values.{{ $id }}.value"
                                                :label="$inputLabel"
                                                hide-label
                                                :placeholder="__('Not set')"
                                                wire:model.blur="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'phone')
                                            <x-form.phone
                                                name="values.{{ $id }}.value"
                                                :label="$inputLabel"
                                                hide-label
                                                wire:model.blur="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'address')
                                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_7rem]">
                                                <x-form.field
                                                    name="values.{{ $id }}.address"
                                                    :label="__('Address of :name', ['name' => $person->fullName()])"
                                                    hide-label
                                                    :placeholder="__('House, street, area')"
                                                    maxlength="500"
                                                    wire:model.blur="values.{{ $id }}.address"
                                                />
                                                <x-form.field
                                                    name="values.{{ $id }}.pin"
                                                    :label="__('PIN code of :name', ['name' => $person->fullName()])"
                                                    hide-label
                                                    :placeholder="__('PIN')"
                                                    inputmode="numeric"
                                                    maxlength="6"
                                                    class="t-num"
                                                    wire:model.blur="values.{{ $id }}.pin"
                                                />
                                            </div>
                                        @elseif ($editor === 'bank')
                                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_9rem]">
                                                @if (filled($person->bank_account_no))
                                                    {{-- Saved: masked, never back in a box. --}}
                                                    <p class="t-num py-2 text-ink">{{ \App\Support\Privacy\Mask::account($person->bank_account_no) }}</p>
                                                @else
                                                    <x-form.field
                                                        name="values.{{ $id }}.account"
                                                        :label="__('Bank account number of :name', ['name' => $person->fullName()])"
                                                        hide-label
                                                        :placeholder="__('Account number')"
                                                        maxlength="30"
                                                        class="t-num"
                                                        wire:model.blur="values.{{ $id }}.account"
                                                    />
                                                @endif
                                                <x-form.field
                                                    name="values.{{ $id }}.ifsc"
                                                    :label="__('IFSC of :name', ['name' => $person->fullName()])"
                                                    hide-label
                                                    :placeholder="__('IFSC')"
                                                    maxlength="11"
                                                    class="t-num uppercase"
                                                    wire:model.blur="values.{{ $id }}.ifsc"
                                                />
                                            </div>
                                        @else
                                            <x-form.field
                                                name="values.{{ $id }}.value"
                                                :label="$inputLabel"
                                                hide-label
                                                :type="$editor === 'email' ? 'email' : 'text'"
                                                :placeholder="match ($field) {
                                                    'aadhaar', 'pf_uan' => __('12 digits'),
                                                    'pan' => __('ABCDE1234F'),
                                                    'email' => __('name@example.com'),
                                                    default => null,
                                                }"
                                                :inputmode="$editor === 'digits' ? 'numeric' : null"
                                                :maxlength="match ($field) { 'aadhaar', 'pf_uan' => 12, 'pan' => 10, 'email' => 255, default => 30 }"
                                                @class(['t-num' => $editor === 'digits', 'uppercase' => $field === 'pan'])
                                                wire:model.blur="values.{{ $id }}.value"
                                            />
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($people->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $people->links() }}</div>
            @endif
        @endif
    </x-card>
</div>
