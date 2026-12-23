<div class="flex flex-col gap-10">
    {{-- The panel is the new-session form, or the edit form once a row is
         picked; without the matching action it is not drawn at all and the
         table takes the width. --}}
    @php $showPanel = Gate::allows($editing ? 'settings.sessions:edit' : 'settings.sessions:add'); @endphp
    <x-page-header
        :title="__('Academic sessions')"
        :subtitle="__('Add or edit a session and set the school default. Changing the default does not move anyone who picked their own.')"
    />

    {{-- A brand-new install lands here from every page until a session
         exists (EnsureAcademicSession): say why, and what to do. --}}
    @if ($sessions->isEmpty())
        <div class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-sm text-ink" role="status" data-no-session>
            <p class="font-medium">{{ __('Add the current academic session to get started.') }}</p>
            <p class="mt-1 text-ink-muted">{{ __('Add this year’s session and tick “Make this the school default” to start.') }}</p>
        </div>
    @endif

    <div @class(['grid grid-cols-1 gap-10 lg:gap-x-(--gutter)', 'lg:grid-cols-[minmax(0,1fr)_22rem]' => $showPanel])>

        <section class="flex flex-col gap-6">
            {{-- Every section is a white card with a coloured top rule (x-card
                 tone="raised"); the table runs to the card's edges. --}}
            <x-card :title="__('Sessions')" tone="raised" accent="copper">
            <div class="-mx-6 -mb-6 overflow-x-auto">
                <table class="w-full min-w-[42rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Session') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Runs') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Enrolments') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sessions as $session)
                            <tr wire:key="session-{{ $session->id }}" class="border-b border-line-soft last:border-0 u-row">
                                <td class="px-6 py-3" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $session->name }}</span>
                                    @if ($mySession?->id === $session->id)
                                        <span class="block text-sm text-copper-text">{{ __('You are working in this session') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Runs') }}">
                                    {{ $session->starts_on?->format('d/m/Y') }} — {{ $session->ends_on?->format('d/m/Y') }}
                                </td>
                                <td class="t-num px-4 py-3 text-ink-muted" data-label="{{ __('Enrolments') }}">{{ $session->enrollments_count }}</td>
                                <td class="px-4 py-3" data-label="{{ __('State') }}">
                                    <div class="flex flex-wrap gap-2">
                                        @if ($session->is_current)
                                            <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('School default') }}</span>
                                        @endif
                                        @if ($session->is_locked)
                                            <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Locked') }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-6 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('Edit'), 'click' => 'edit('.$session->id.')', 'active' => $editing === $session->id, 'can' => 'settings.sessions:edit'],
                                            $session->is_current ? null : ['label' => __('Make default'), 'click' => '$set(\'confirmingDefault\', '.$session->id.')', 'can' => 'settings.sessions:edit'],
                                            ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$session->id.')', 'danger' => true, 'can' => 'settings.sessions:delete'],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            </x-card>

            <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
                <p class="t-overline text-copper-text">{{ __('Default vs your own session') }}</p>
                <p class="mt-3 text-body leading-6 text-ink-soft">
                    {{ __('The default is for everyone who has not picked a session. Anyone can switch from the header, for their own screen only.') }}
                </p>
            </div>
        </section>

        @if ($showPanel)
            <x-card :lift="false" :title="$editing ? __('Edit session') : __('New session')" tone="raised" accent="amber" class="lg:sticky lg:top-24 lg:self-start">
                <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">{{ __('Both CBSE and ICSE run April to March.') }}</p>

                <div class="flex flex-col gap-6">
                    <x-form.field name="form.name" :label="__('Session name')" :helper="__('2026-27')" required wire:model="form.name" />
                    <x-form.date name="form.starts_on" :value="$form['starts_on'] ?? ''" :label="__('Starts on')" required wire:model="form.starts_on" />
                    <x-form.date name="form.ends_on" :value="$form['ends_on'] ?? ''" :label="__('Ends on')" required wire:model="form.ends_on" />
                    <x-form.textarea name="form.note" :label="__('Note')" :rows="2" wire:model="form.note" />

                    <x-form.checkbox name="form.is_current" :label="__('Make this the school default')" :helper="__('Users who have picked their own session keep it')" wire:model="form.is_current" />
                    <x-form.checkbox name="form.is_locked" :label="__('Locked')" :helper="__('Closed for edits — used after year-end close')" wire:model="form.is_locked" />

                    <div class="flex flex-wrap items-center gap-3">
                        <x-button wire:click="save" wire:loading.attr="disabled">{{ $editing ? __('Save session') : __('Add session') }}</x-button>
                        @if ($editing)
                            <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                        @endif
                    </div>
                </div>
            </x-card>
        @endif
    </div>

    @if ($confirmDefault)
        <x-confirm
            :title="__('Make this the school default?')"
            :body="__(':name becomes the default session for everyone who has not chosen their own. Anyone who has already switched keeps their choice.', ['name' => $confirmDefault->name])"
            :confirm="__('Make default')"
            variant="primary"
            action="makeDefault"
            cancel="$set('confirmingDefault', null)"
        />
    @endif

    @if ($confirmDelete)
        <x-confirm
            :title="__('Remove this session?')"
            :body="__('A session with enrolments cannot be removed — last year\'s reports resolve against them. Lock it instead.')"
            :confirm="__('Remove session')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
