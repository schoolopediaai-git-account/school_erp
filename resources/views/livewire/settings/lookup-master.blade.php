<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Master lists')"
        :subtitle="__('The controlled lists the forms offer — designations, departments, employment types and the rest. One table behind all of them, so a value you add here is available everywhere at once.')"
    >
        <x-slot:actions>
            @unless ($showForm)
                <x-button wire:click="startAdding">{{ __('Add value') }}</x-button>
            @endunless
        </x-slot:actions>
    </x-page-header>

    {{-- The side panel waits for xl: at lg it left the table 570px, which is
         less than its columns need, and Actions fell off the right edge. --}}
    <div class="grid grid-cols-1 gap-10 xl:grid-cols-[minmax(0,1fr)_20rem] xl:gap-x-(--gutter)">

        {{-- Every section is a white card with a coloured top rule (x-card
             tone="raised"): which list, what it holds, and its values are one
             card, the table running to the card's edges. --}}
        <x-card :title="__($label)" tone="raised" accent="copper">
            {{-- Which list. A select rather than a row of tabs: there are twelve of
                 them and a tab strip that scrolls sideways hides the ones nobody knows
                 to drag for (ADR-018). --}}
            <div class="mb-6 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
                <div class="lg:col-span-1">
                    {{-- The group is part of the label rather than an <optgroup>:
                         searching "hol" should find it whether somebody thinks of
                         it as a school list or by its own name. --}}
                    <x-form.select
                        name="type"
                        :label="__('List')"
                        :options="collect($groups)
                            ->flatMap(fn (array $items, string $heading) => collect($items)
                                ->mapWithKeys(fn (string $name, string $value) => [$value => __($heading).' · '.__($name)]))
                            ->all()"
                        keyed
                        required
                        wire:model.live="type"
                    />
                </div>

                <div class="flex items-end lg:col-span-2">
                    <p class="text-sm leading-6 text-ink-muted">
                        {{ trans_choice(
                            '{0}:list has no values yet.|{1}:list has 1 value.|[2,*]:list has :count values.',
                            $values->count(),
                            ['list' => __($label), 'count' => $values->count()],
                        ) }}
                        {{ match ($type) {
                            'subject_kind' => __('Subjects point at these, so renaming a kind updates every subject of that kind. Each kind says which part of the report card its subjects print in.'),
                            'report_card_part' => __('The parts your report card prints. Every subject kind belongs to one; “In use” counts those kinds.'),
                            'subject_source', 'subject_exam_type', 'subject_result' => __('The choices on the subject form. Rename them to your school’s words or add your own — each says how it works, so marks, grades and the transfer certificate keep behaving.'),
                            default => $behaviour
                                ? __('Records point at these, so renaming a value updates every record that holds it. Each value says how it works, so a value you add behaves like the built-in one it names.')
                                : __('Records point at these, so renaming a value updates every record that holds it.'),
                        } }}
                    </p>
                </div>
            </div>

            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Value') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                            @if ($behaviour)
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ $behaviour['label'] }}</th>
                            @endif
                            <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In use') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($values as $value)
                            <tr wire:key="lookup-{{ $value->id }}" class="border-b border-line-soft last:border-0 u-row">
                                <td class="px-6 py-4 align-top" data-cell="identity">
                                    <span @class(['font-medium', 'text-ink' => $value->is_active, 'text-ink-muted' => ! $value->is_active])>
                                        {{ $value->name }}
                                    </span>
                                </td>

                                <td class="t-num px-4 py-4 align-top text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    {{ $value->code }}
                                </td>

                                @if ($behaviour)
                                    <td class="px-4 py-4 align-top text-sm text-ink-soft" data-label="{{ $behaviour['label'] }}">
                                        {{ $behaviour['options'][$value->maps_to] ?? '—' }}
                                    </td>
                                @endif

                                <td class="t-num px-4 py-4 align-top text-ink-muted" data-label="{{ __('In use') }}">
                                    {{ $counts[$value->id] ?? 0 }}
                                </td>

                                <td class="px-4 py-4 align-top" data-label="{{ __('State') }}">
                                    <span class="flex flex-wrap items-center gap-1.5">
                                        @if ($value->is_active)
                                            <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('Active') }}</span>
                                        @else
                                            <span class="t-overline bg-warning-fill px-2 py-1 whitespace-nowrap text-warning">{{ __('Inactive') }}</span>
                                        @endif

                                        @if ($value->isNational())
                                            {{-- Shared with every school: switch it off
                                                 here, but do not change what the word
                                                 means for everybody. --}}
                                            <span class="t-overline bg-surface-sunk px-2 py-1 whitespace-nowrap text-ink-muted">{{ __('Built in') }}</span>
                                        @endif
                                        @if ($value->board_code)
                                            <span class="t-overline border border-line px-2 py-1 whitespace-nowrap text-ink-soft">{{ $value->board_code }}</span>
                                        @endif
                                    </span>
                                </td>

                                <td class="px-6 py-4 align-top" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        {{-- The chip says the state, the item says what
                                             pressing it does. A button labelled with the
                                             state it is already in is the oldest ambiguity
                                             in admin screens. --}}
                                        <x-row-actions :actions="[
                                            (! $value->isNational() || $editableBuiltIns)
                                                ? ['label' => __('Edit'), 'click' => 'edit('.$value->id.')', 'active' => $editing === $value->id]
                                                : null,
                                            ['label' => $value->is_active ? __('Deactivate') : __('Activate'), 'click' => 'toggleActive('.$value->id.')'],
                                            $value->isNational()
                                                ? null
                                                : ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$value->id.')', 'danger' => true],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>

        <aside class="flex flex-col gap-6">
            @if ($showForm)
                @php $editingValue = $editing ? $values->firstWhere('id', $editing) : null; @endphp

                <x-card :lift="false" :title="$editing ? __('Edit value') : __('Add to :list', ['list' => __($label)])" tone="raised" accent="amber">
                    <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">
                        {{ __('It appears on every form that offers this list, straight away.') }}
                    </p>

                    <div class="flex flex-col gap-7">
                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('What people see on the form')" wire:model="form.name" />

                        @if ($editingValue?->isNational())
                            <p class="flex flex-col gap-1">
                                <span class="t-overline text-ink-muted">{{ __('Code') }}</span>
                                <span class="t-num text-body text-ink">{{ $editingValue->code }}</span>
                                <span class="text-sm text-ink-muted">{{ __('Built in — the code stays; the name and the rest are yours') }}</span>
                            </p>
                        @else
                            <x-form.field
                                name="form.code"
                                :label="__('Code')"
                                required
                                :helper="__('Uppercase, no spaces — LAB_ASSISTANT. Reports and imports use this, so it should outlive a rename')"
                                wire:model="form.code"
                            />
                        @endif

                        @if ($behaviour)
                            <x-form.radio-group
                                name="form.maps_to"
                                :label="$behaviour['label']"
                                :options="$behaviour['options']"
                                :helper="$behaviour['helper']"
                                required
                                wire:model="form.maps_to"
                            />

                            {{-- The choices are a list of their own: add one here, or
                                 go and rename them. --}}
                            @if ($optionList)
                                @if ($addingOption)
                                    <div class="-mt-4 flex flex-col gap-5 border-l-[3px] border-l-amber bg-surface-sunk p-4" wire:key="add-option">
                                        <p class="t-overline text-copper-text">{{ __('New :noun', ['noun' => $behaviour['noun'] ?? __('value')]) }}</p>
                                        <x-form.field
                                            name="optionForm.name"
                                            :label="__('Name')"
                                            required
                                            :helper="__('Activities, Additional subjects, Life skills…')"
                                            wire:model="optionForm.name"
                                            wire:keydown.enter.prevent="addOption"
                                        />
                                        @if ($optionBehaviour)
                                            <x-form.radio-group
                                                name="optionForm.maps_to"
                                                :label="$optionBehaviour['label']"
                                                :options="$optionBehaviour['options']"
                                                required
                                                wire:model="optionForm.maps_to"
                                            />
                                        @endif
                                        <div class="flex flex-wrap gap-2">
                                            <x-button size="sm" wire:click="addOption" wire:loading.attr="disabled" wire:target="addOption">{{ __('Add') }}</x-button>
                                            <x-button size="sm" variant="ghost" wire:click="cancelOption">{{ __('Cancel') }}</x-button>
                                        </div>
                                    </div>
                                @else
                                    <div class="-mt-4 flex flex-wrap items-center gap-x-5 gap-y-1">
                                        <button type="button" wire:click="startAddingOption" class="t-label inline-flex items-center gap-1.5 text-copper-text transition-colors hover:text-copper">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 3v10M3 8h10" /></svg>
                                            {{ __('Add a :noun', ['noun' => $behaviour['noun'] ?? __('value')]) }}
                                        </button>
                                        <a href="{{ route('settings.lists', ['type' => $optionList]) }}" wire:navigate class="t-label inline-flex items-center gap-1.5 text-ink-muted transition-colors hover:text-copper">
                                            {{ __('Rename or manage :list', ['list' => mb_strtolower(__($types[$optionList]))]) }}
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4" /></svg>
                                        </a>
                                    </div>
                                @endif
                            @endif
                        @endif

                        <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop offering it on forms — records that hold it keep it')" wire:model="form.is_active" />
                    </div>

                    <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save value') : __('Add value') }}</x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </x-card>
            @else
                <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
                    <p class="t-overline text-copper-text">{{ __('Deactivate, do not delete') }}</p>
                    <p class="mt-2 text-body leading-6 text-ink-soft">
                        {{ __('A value somebody already holds cannot be deleted — the record would point at nothing and a report would quietly stop counting it. Deactivating keeps it readable on old records and stops offering it on new ones.') }}
                    </p>
                    <p class="mt-4 text-body leading-6 text-ink-soft">
                        {{ $editableBuiltIns
                            ? __('Built-in values on this list can be renamed, remapped and switched off to suit your school — only their code stays. Values you add can be edited, and deleted while nothing holds them.')
                            : __('Built-in values ship with the application and are shared, so they can be deactivated but not renamed. Roles are managed separately, because the application itself branches on them.') }}
                    </p>
                    <div class="mt-5">
                        <x-button variant="ghost" size="sm" href="{{ route('settings.roles') }}" wire:navigate>{{ __('Open roles') }}</x-button>
                    </div>
                </div>
            @endif
        </aside>
    </div>

    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="lookup-confirm-title">
                <h2 id="lookup-confirm-title" class="t-title text-xl">{{ __('Remove this value?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('":name" will be removed from :list. This is refused while any record still holds it.', [
                        'name' => $confirming->name,
                        'list' => __($label),
                    ]) }}
                </p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="$set('confirmingDelete', null)">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
