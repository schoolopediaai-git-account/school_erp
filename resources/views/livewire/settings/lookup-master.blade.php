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

    {{-- Which list. A select rather than a row of tabs: there are twelve of
         them and a tab strip that scrolls sideways hides the ones nobody knows
         to drag for (ADR-018). --}}
    <div class="grid grid-cols-1 gap-6 border-b border-line pb-6 sm:grid-cols-2 lg:grid-cols-3">
        <div class="lg:col-span-1">
            <label for="type" class="t-overline text-ink-muted">{{ __('List') }}</label>
            <select id="type" wire:model.live="type" class="u-input u-select mt-2">
                @foreach ($groups as $heading => $items)
                    <optgroup label="{{ __($heading) }}">
                        @foreach ($items as $value => $name)
                            <option value="{{ $value }}">{{ __($name) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </div>

        <div class="flex items-end lg:col-span-2">
            <p class="text-[15px] leading-6 text-ink-soft">
                {{ trans_choice(
                    '{0}:list has no values yet.|{1}:list has 1 value.|[2,*]:list has :count values.',
                    $values->count(),
                    ['list' => __($label), 'count' => $values->count()],
                ) }}
                {{ __('Staff and student records point at these by a foreign key, so renaming a value updates every record that holds it.') }}
            </p>
        </div>
    </div>

    {{-- The side panel waits for xl: at lg it left the table 570px, which is
         less than its columns need, and Actions fell off the right edge. --}}
    <div class="grid grid-cols-1 gap-10 xl:grid-cols-[minmax(0,1fr)_20rem] xl:gap-10">

        <section class="flex flex-col gap-6">
            <div class="overflow-x-auto border-t-[3px] border-t-ink">
                <table class="w-full min-w-[36rem] border-collapse text-[15px]" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Value') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                            <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In use') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($values as $value)
                            <tr wire:key="lookup-{{ $value->id }}" class="border-b border-line-soft last:border-0 hover:bg-surface-alt">
                                <td class="px-4 py-4 align-top" data-cell="identity">
                                    <span @class(['font-medium', 'text-ink' => $value->is_active, 'text-ink-muted' => ! $value->is_active])>
                                        {{ $value->name }}
                                    </span>
                                </td>

                                <td class="t-num px-4 py-4 align-top text-xs whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    {{ $value->code }}
                                </td>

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
                                    </span>
                                </td>

                                <td class="px-4 py-4 align-top" data-cell="actions">
                                    <div class="flex flex-wrap items-center justify-end gap-2">
                                        {{-- The chip says the state, the button says
                                             what pressing it does. A button labelled
                                             with the state it is already in is the
                                             oldest ambiguity in admin screens. --}}
                                        <x-button variant="ghost" size="sm" wire:click="toggleActive({{ $value->id }})">
                                            {{ $value->is_active ? __('Deactivate') : __('Activate') }}
                                        </x-button>

                                        @unless ($value->isNational())
                                            <x-button variant="ghost" size="sm" wire:click="edit({{ $value->id }})">{{ __('Edit') }}</x-button>
                                            <x-button variant="ghost" size="sm" wire:click="$set('confirmingDelete', {{ $value->id }})">{{ __('Delete') }}</x-button>
                                        @endunless
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <aside class="flex flex-col gap-6">
            @if ($showForm)
                @php $editingValue = $editing ? $values->firstWhere('id', $editing) : null; @endphp

                <div class="flex flex-col gap-6 border border-line bg-surface-alt p-6">
                    <div class="flex flex-col gap-2 border-b border-line pb-4">
                        <h3 class="t-title text-xl">{{ $editing ? __('Edit value') : __('Add to :list', ['list' => __($label)]) }}</h3>
                        <p class="text-sm leading-6 text-ink-muted">
                            {{ __('It appears on every form that offers this list, straight away.') }}
                        </p>
                    </div>

                    <div class="flex flex-col gap-7">
                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('What people see on the form')" wire:model="form.name" />

                        <x-form.field
                            name="form.code"
                            :label="__('Code')"
                            required
                            :helper="__('Uppercase, no spaces — LAB_ASSISTANT. Reports and imports use this, so it should outlive a rename')"
                            wire:model="form.code"
                        />

                        <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop offering it on forms — records that hold it keep it')" wire:model="form.is_active" />
                    </div>

                    <div class="flex flex-col gap-3 sm:flex-row">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save value') : __('Add value') }}</x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </div>
            @else
                <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
                    <p class="t-overline text-copper-text">{{ __('Deactivate, do not delete') }}</p>
                    <p class="mt-2 text-[15px] leading-6 text-ink-soft">
                        {{ __('A value somebody already holds cannot be deleted — the record would point at nothing and a report would quietly stop counting it. Deactivating keeps it readable on old records and stops offering it on new ones.') }}
                    </p>
                    <p class="mt-4 text-[15px] leading-6 text-ink-soft">
                        {{ __('Built-in values ship with the application and are shared, so they can be deactivated but not renamed. Roles are managed separately, because the application itself branches on them.') }}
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
                <p class="mt-4 text-[15px] leading-6 text-ink-soft">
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
