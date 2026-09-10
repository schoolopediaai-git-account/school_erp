<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Academic sessions')"
        :subtitle="__('Add a new session, edit a previous one, and set the school default. The default is what everyone sees until they pick their own — changing it does not move anyone who already has.')"
    />

    <div class="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-12">

        <section class="flex flex-col gap-6">
            <div class="overflow-x-auto border-t-[3px] border-t-ink">
                <table class="w-full min-w-[42rem] border-collapse text-[15px]" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Session') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Runs') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Enrolments') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sessions as $session)
                            <tr wire:key="session-{{ $session->id }}" class="border-b border-line-soft last:border-0 hover:bg-surface-alt">
                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $session->name }}</span>
                                    @if ($mySession?->id === $session->id)
                                        <span class="block text-xs text-copper-text">{{ __('You are working in this session') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-xs whitespace-nowrap text-ink-muted" data-label="{{ __('Runs') }}">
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
                                <td class="px-4 py-3" data-cell="actions">
                                    <div class="flex flex-wrap items-center justify-end gap-2">
                                        @unless ($session->is_current)
                                            <x-button variant="ghost" size="sm" wire:click="$set('confirmingDefault', {{ $session->id }})">{{ __('Make default') }}</x-button>
                                        @endunless
                                        <x-button variant="ghost" size="sm" wire:click="edit({{ $session->id }})">{{ __('Edit') }}</x-button>
                                        <x-button variant="ghost" size="sm" wire:click="$set('confirmingDelete', {{ $session->id }})">{{ __('Delete') }}</x-button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="border-l-[3px] border-l-copper bg-surface-sunk px-6 py-5">
                <p class="t-overline text-copper-text">{{ __('Default vs your own session') }}</p>
                <p class="mt-3 max-w-2xl text-[15px] leading-6 text-ink-soft">
                    {{ __('The school default applies to everyone who has not chosen a session. Anyone can switch their own session from the header — that changes only what they see, and never what anybody else sees.') }}
                </p>
            </div>
        </section>

        <section class="flex flex-col gap-6 lg:sticky lg:top-24 lg:self-start">
            <div class="flex flex-col gap-2 border-b border-line pb-4">
                <h2 class="t-title text-xl">{{ $editing ? __('Edit session') : __('New session') }}</h2>
                <p class="text-sm leading-6 text-ink-muted">{{ __('Both CBSE and ICSE run April to March.') }}</p>
            </div>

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
        </section>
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
