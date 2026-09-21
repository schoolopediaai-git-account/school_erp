<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Roles')"
        :subtitle="__('Who someone is in the school. A role decides what a person can open once they sign in — staff, students and parents all hold one.')"
    >
        <x-slot:actions>
            @unless ($showForm)
                <x-button wire:click="startAdding">{{ __('Add role') }}</x-button>
            @endunless
        </x-slot:actions>
    </x-page-header>

    @if ($mine)
        <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
            <p class="t-overline text-copper-text">{{ __('You') }}</p>
            <p class="mt-2 max-w-3xl text-body leading-6 text-ink-soft">
                {{ __('You are signed in as :name — :description.', ['name' => $mine->name, 'description' => $mine->description]) }}
                @if ($mine->isSuperAdmin())
                    {{ __('That is the account that hands out every other role, so it cannot be removed.') }}
                @endif
            </p>
        </div>
    @endif

    {{-- The side panel waits for xl: at lg it left the table 570px, which is
         less than its columns need, and Actions fell off the right edge. --}}
    <div class="grid grid-cols-1 gap-10 xl:grid-cols-[minmax(0,1fr)_20rem] xl:gap-x-(--gutter)">

        <section class="flex flex-col gap-6">
            {{-- Every section is a white card with a coloured top rule (x-card
                 tone="raised"); the table runs to the card's edges. --}}
            <x-card :title="__('Roles')" tone="raised" accent="copper">
            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[38rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Role') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Applies to') }}</th>
                            <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Held by') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($roles as $role)
                            <tr wire:key="role-{{ $role->id }}" class="border-b border-line-soft last:border-0 u-row">
                                <td class="px-6 py-4 align-top" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $role->name }}</span>
                                    @if ($role->description)
                                        <span class="block text-sm leading-5 text-ink-muted">{{ $role->description }}</span>
                                    @endif
                                </td>

                                <td class="t-num px-4 py-4 align-top text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    {{ $role->code }}
                                </td>

                                <td class="px-4 py-4 align-top" data-label="{{ __('Applies to') }}">
                                    <span class="flex flex-wrap items-center gap-1.5">
                                        <span class="t-overline border border-line px-2 py-1 text-ink-muted">{{ $scopes[$role->scope] ?? $role->scope }}</span>
                                        @if ($role->is_system)
                                            {{-- Ships with the application: the code
                                                 branches on it, so it can be renamed
                                                 but never redefined or removed. --}}
                                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Built in') }}</span>
                                        @endif
                                    </span>
                                </td>

                                <td class="t-num px-4 py-4 align-top text-ink-muted" data-label="{{ __('Held by') }}">
                                    {{ $role->users_count + $role->staff_count }}
                                </td>

                                <td class="px-6 py-4 align-top" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('Edit'), 'click' => 'edit('.$role->id.')', 'active' => $editing === $role->id],
                                            auth()->user()->can('settings.permissions')
                                                ? ['label' => __('Permissions'), 'href' => route('settings.permissions', ['role' => $role->id])]
                                                : null,
                                            $role->is_system ? null : ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$role->id.')', 'danger' => true],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </x-card>

            @if ($peopleWithoutRole > 0)
                <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4">
                    <p class="t-overline text-warning">{{ __('No role yet') }}</p>
                    <p class="mt-2 text-body leading-6 text-warning">
                        {{ trans_choice(
                            '{1}1 account has no role and can open nothing beyond the dashboard.|[2,*]:count accounts have no role and can open nothing beyond the dashboard.',
                            $peopleWithoutRole,
                            ['count' => $peopleWithoutRole],
                        ) }}
                    </p>
                </div>
            @endif
        </section>

        <aside class="flex flex-col gap-6">
            @if ($showForm)
                @php $editingRole = $editing ? $roles->firstWhere('id', $editing) : null; @endphp

                <x-card :lift="false" :title="$editing ? __('Edit role') : __('Add role')" tone="raised" accent="amber">
                    <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">
                        @if ($editingRole?->is_system)
                            {{ __('This role ships with the application. You can rename it and change its description; the code and who it applies to are fixed, because the code branches on them.') }}
                        @else
                            {{ __('A role you add behaves like a plain staff account until a policy is written for it — it will not invent permissions of its own.') }}
                        @endif
                    </p>

                    <div class="flex flex-col gap-7">
                        <x-form.field name="form.name" :label="__('Name')" required :helper="__('What people see — Lab technician')" wire:model="form.name" />

                        {{-- A built-in role shows its code and scope as facts,
                             not as controls: the combobox has no disabled state,
                             and a control that silently ignores you is worse than
                             one that is plainly not a control. --}}
                        @if ($editingRole?->is_system)
                            <x-form.field name="code_display" :label="__('Code')" :value="$form['code']" :helper="__('Fixed — the application branches on this')" disabled />
                            <x-form.field name="scope_display" :label="__('Applies to')" :value="$scopes[$form['scope']] ?? $form['scope']" :helper="__('Fixed for a built-in role')" disabled />
                        @else
                            <x-form.field
                                name="form.code"
                                :label="__('Code')"
                                required
                                :helper="__('Lowercase, no spaces — lab_technician')"
                                wire:model="form.code"
                            />

                            <x-form.select
                                name="form.scope"
                                :label="__('Applies to')"
                                :options="$scopes"
                                required
                                :helper="__('Staff roles are offered on the staff form; a parent cannot be given one')"
                                wire:model="form.scope"
                            />
                        @endif

                        <x-form.textarea name="form.description" :label="__('Description')" :rows="3" :helper="__('One line on what this role is for')" wire:model="form.description" />
                    </div>

                    <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save role') : __('Add role') }}</x-button>
                        <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                    </div>
                </x-card>
            @else
                <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
                    <p class="t-overline text-copper-text">{{ __('Why roles are not a settings list') }}</p>
                    <p class="mt-2 text-body leading-6 text-ink-soft">
                        {{ __('The application itself branches on a role — what the navigation shows, what a policy allows, whose dashboard somebody lands on. A role invented here is a real role, but it starts with no special powers until a policy names it.') }}
                    </p>
                </div>
            @endif
        </aside>
    </div>

    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="role-confirm-title">
                <h2 id="role-confirm-title" class="t-title text-xl">{{ __('Remove this role?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('":name" will be removed. Anyone still holding it would be left with no role at all, so this is refused while it is in use.', ['name' => $confirming->name]) }}
                </p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="$set('confirmingDelete', null)">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
