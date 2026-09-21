<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Parents')"
        :subtitle="__('One Parent ID per family. Change a parent or the home address here and every brother and sister has it.')"
    />

    <x-card tone="raised" accent="copper">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-sm lg:flex-1">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Parent ID, parent\'s name or mobile, or a child')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search">
                    {{ trans_choice('{0}No parents|{1}1 parent|[2,*]:count parents', $families->total(), ['count' => $families->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search">{{ __('Searching…') }}</p>

                @if ($search !== '')
                    <x-button variant="ghost" size="sm" wire:click="$set('search', '')">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($families->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No parents found') }}</p>
                <p class="max-w-prose text-body leading-6 text-ink-soft">
                    @if ($search !== '')
                        {{ __('Nothing matches this search. Try the mobile number, or clear it to see every family.') }}
                    @else
                        {{ __('Parents are added with the first child admitted. Admit a student to get started.') }}
                    @endif
                </p>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $families->hasPages()])>
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 9.5rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline w-[9.5rem] px-6 py-3 font-medium text-ink-muted">{{ __('Parent ID') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Father') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Mother') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Children') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($families as $family)
                            <tr
                                wire:key="family-{{ $family->id }}"
                                wire:click="edit({{ $family->id }})"
                                @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $editingId === $family->id,
                                ])
                            >
                                <td class="t-num w-[9.5rem] px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Parent ID') }}">{{ $family->code }}</td>

                                <td class="px-4 py-3" data-cell="identity">
                                    <button type="button" wire:click.stop="edit({{ $family->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                        {{ $family->father?->name ?? __('No father recorded') }}
                                    </button>
                                    @if ($family->father?->mobile)
                                        <span class="t-num block text-sm text-ink-muted">{{ $family->father->mobile }}</span>
                                    @endif
                                </td>

                                <td class="px-4 py-3" data-label="{{ __('Mother') }}">
                                    <span class="text-ink">{{ $family->mother?->name ?? '—' }}</span>
                                    @if ($family->mother?->mobile)
                                        <span class="t-num block text-sm text-ink-muted">{{ $family->mother->mobile }}</span>
                                    @endif
                                </td>

                                <td class="px-4 py-3" data-label="{{ __('Children') }}">
                                    <span class="flex flex-col gap-0.5">
                                        @foreach ($family->students as $child)
                                            <span class="text-sm text-ink-soft">
                                                <span class="text-ink">{{ $child->fullName() }}</span>
                                                · {{ $child->currentEnrollment?->classLabel() ?? __('Not enrolled') }}
                                            </span>
                                        @endforeach
                                    </span>
                                </td>

                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex items-center justify-end">
                                        <x-button variant="ghost" size="sm" wire:click="edit({{ $family->id }})">{{ __('Edit') }}</x-button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($families->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $families->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($editing)
        <x-drawer wire:key="parent-drawer" close="closeEdit" :label="__('Parent :code', ['code' => $editing->code])" :wide="true">
            <x-slot:header>
                <div class="min-w-0">
                    <p class="t-overline text-ink-muted">{{ __('Parent ID') }}</p>
                    <h2 class="t-num truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $editing->code }}</h2>
                    <p class="pt-2 text-sm text-ink-soft">
                        {{ trans_choice('{1}Changes apply to their child.|[2,*]Changes apply to all :count children.', $editing->students->count(), ['count' => $editing->students->count()]) }}
                    </p>
                </div>
            </x-slot:header>

            <form wire:submit.prevent="save" class="flex flex-col gap-10" novalidate>
                <x-fieldset :title="__('Father')" :columns="2">
                    <x-form.field name="form.father_name" :label="__('Full name')" required wire:model="form.father_name" />
                    <x-form.phone name="form.father_mobile" :label="__('Mobile number')" required wire:model="form.father_mobile" />
                    <x-form.field name="form.father_email" type="email" :label="__('Email address')" wire:model="form.father_email" />
                    <x-form.field name="form.father_occupation" :label="__('Occupation')" wire:model="form.father_occupation" />
                    <x-form.field name="form.father_annual_income" :label="__('Annual income (₹)')" inputmode="numeric" wire:model="form.father_annual_income" />
                </x-fieldset>

                <x-fieldset :title="__('Mother')" :columns="2">
                    <x-form.field name="form.mother_name" :label="__('Full name')" required wire:model="form.mother_name" />
                    <x-form.phone name="form.mother_mobile" :label="__('Mobile number')" wire:model="form.mother_mobile" />
                    <x-form.field name="form.mother_email" type="email" :label="__('Email address')" wire:model="form.mother_email" />
                    <x-form.field name="form.mother_occupation" :label="__('Occupation')" wire:model="form.mother_occupation" />
                </x-fieldset>

                <x-fieldset :title="__('Home address')" :note="__('Saved on every child in the family.')" :columns="2">
                    <div class="sm:col-span-2">
                        <x-form.field name="form.permanent_address" :label="__('House / flat number and street')" required wire:model="form.permanent_address" />
                    </div>
                    <x-form.select name="form.permanent_state_code" :label="__('State')" :options="$states" keyed required wire:model="form.permanent_state_code" />
                    <x-form.field name="form.permanent_district" :label="__('District')" required wire:model="form.permanent_district" />
                    <x-form.field name="form.permanent_city" :label="__('City / town / village')" required wire:model="form.permanent_city" />
                    <x-form.field name="form.permanent_pin" :label="__('PIN code')" inputmode="numeric" maxlength="6" required wire:model="form.permanent_pin" />
                </x-fieldset>

                <section class="flex flex-col gap-3">
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Children') }}</h3>
                    @foreach ($editing->students as $child)
                        <a href="{{ route('students.index', ['student' => $child->id]) }}" wire:navigate wire:key="parent-child-{{ $child->id }}"
                           class="group flex items-center justify-between gap-3 border border-line-soft px-4 py-3 transition-colors duration-200 hover:border-copper hover:bg-surface-tint">
                            <span class="min-w-0">
                                <span class="block text-body font-medium text-ink">{{ $child->fullName() }}</span>
                                <span class="block text-sm text-ink-soft">
                                    <span class="t-num">{{ $child->admission_no }}</span>
                                    · {{ $child->currentEnrollment?->classLabel() ?? __('Not enrolled this session') }}
                                </span>
                            </span>
                            <span class="t-label shrink-0 text-sm text-ink-muted group-hover:text-copper-text">{{ __('Open') }} →</span>
                        </a>
                    @endforeach
                </section>
            </form>

            <x-slot:footer>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save for all children') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeEdit">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
