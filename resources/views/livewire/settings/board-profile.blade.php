<div class="flex flex-col gap-5 sm:gap-8">
    @php
        $canAdd = Gate::allows('settings.board:add');
        $canEdit = Gate::allows('settings.board:edit');
        $canDelete = Gate::allows('settings.board:delete');
    @endphp
    <x-page-header
        :title="__('Board rules')"
        :subtitle="__('The rules for results: subjects counted, compartment, attendance and the report card. Each version starts on its own date.')"
    />

    <p class="border-l-[3px] border-l-copper bg-surface-sunk px-5 py-4 text-sm leading-6 text-ink-soft">
        {{ __('The school follows :board — change it on School details. A class can follow another board below. Results use the rules in force on the last day of their last exam. A version already used cannot change; start a new one.', ['board' => $schoolBoard ?: __('no board yet')]) }}
    </p>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] xl:items-start">
        {{-- ================================================ boards and versions --}}
        <div class="flex flex-col gap-6">
            @forelse ($boards as $board)
                <x-card :lift="false" tone="raised" :accent="$board['school'] ? 'copper' : 'stone'" :title="$board['name']" wire:key="board-{{ $board['id'] }}">
                    <x-slot:action>
                        @if ($board['school'])
                            <span class="t-label bg-surface-tint px-2 py-1 text-copper-text">{{ __('the school’s board') }}</span>
                        @endif
                    </x-slot:action>

                    <div class="flex flex-col gap-4">
                        <p class="-mt-2 text-sm text-ink-muted">
                            {{ $board['classes']->isEmpty()
                                ? __('No class follows it now.')
                                : __('Classes: :list', ['list' => $board['classes']->pluck('name')->implode(', ')]) }}
                        </p>

                        @if ($board['versions']->isEmpty())
                            {{-- No rules yet: start from a shipped starting point. --}}
                            <div class="flex flex-col gap-3 border border-dashed border-line p-4">
                                <p class="text-body text-ink-soft">{{ __('No rules yet — every marked subject counts, and a new result starts empty.') }}</p>
                                @if ($canAdd)
                                    <div class="grid gap-4 sm:grid-cols-2">
                                        <x-form.select name="start.{{ $board['id'] }}.template" wire:model="start.{{ $board['id'] }}.template" keyed
                                            :label="__('Start from')" :placeholder="__('Choose…')"
                                            :options="collect($templates)->mapWithKeys(fn ($t, $key) => [$key => $t['name']])->all()" />
                                        <x-form.date name="start.{{ $board['id'] }}.effective_from" wire:model="start.{{ $board['id'] }}.from" :label="__('In force from')" />
                                    </div>
                                    @error("start.{$board['id']}.template") <p class="text-sm text-error">{{ $message }}</p> @enderror
                                    <p class="text-sm text-warning">{{ __('These numbers are not checked against this year’s circular. Check each one before making a result.') }}</p>
                                    <x-button size="sm" class="self-start" wire:click="startFrom({{ $board['id'] }})">{{ __('Start these rules') }}</x-button>
                                @endif
                            </div>
                        @else
                            <ul class="flex flex-col divide-y divide-line-soft border-y border-line-soft">
                                @foreach ($board['versions'] as $v)
                                    @php $rules = \App\Support\Exams\BoardRules::normalise($v->rules); @endphp
                                    <li wire:key="version-{{ $v->id }}">
                                        <button type="button" wire:click="open({{ $v->id }})"
                                            @class(['flex w-full flex-col gap-1 px-2 py-3 text-left transition-colors hover:bg-surface-tint sm:flex-row sm:items-center sm:justify-between', 'bg-surface-tint' => $versionId === $v->id])>
                                            <span class="min-w-0">
                                                <span class="block font-medium text-ink">{{ __('From :date', ['date' => $v->effective_from->format('d/m/Y')]) }}</span>
                                                <span class="block truncate text-sm text-ink-muted">{{ $v->reference ?: __('No circular noted') }}</span>
                                            </span>
                                            <span class="flex shrink-0 flex-wrap items-center gap-2 text-sm text-ink-soft">
                                                <span>{{ $rules['best_of'] ? __('Best :n', ['n' => $rules['best_of']]) : __('All subjects') }}</span>
                                                @if ($v->isLocked())
                                                    <span class="t-label bg-surface-sunk px-2 py-0.5 text-ink-muted">{{ trans_choice('{1}Used by 1 result|[2,*]Used by :count results', max(1, $v->results_count), ['count' => $v->results_count]) }}</span>
                                                @else
                                                    <span class="t-label bg-warning-fill px-2 py-0.5 text-warning">{{ __('Not used yet') }}</span>
                                                @endif
                                            </span>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>

                            {{-- A change to the scheme: the latest rules again, from a later day. --}}
                            @php $latest = $board['versions']->first(); @endphp
                            @if ($canAdd)
                                <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-3">
                                    <div class="sm:w-56">
                                        <x-form.date name="newFrom.{{ $board['id'] }}.new_from" wire:model="newFrom.{{ $board['id'] }}" :label="__('New version from')" />
                                    </div>
                                    <x-button variant="ghost" size="sm" wire:click="newVersion({{ $latest->id }})">{{ __('Start a new version') }}</x-button>
                                </div>
                            @endif
                        @endif
                    </div>
                </x-card>
            @empty
                <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-8">
                    <p class="text-body text-ink-muted">{{ __('The school has no board yet. Choose it on School details.') }}</p>
                    <x-button size="sm" :href="route('settings.school')" wire:navigate>{{ __('School details') }}</x-button>
                </div>
            @endforelse

            {{-- ================================================ class boards --}}
            <x-card :lift="false" tone="raised" :title="__('Which board each class follows')">
                <div class="flex flex-col gap-3">
                    <p class="-mt-2 text-sm leading-6 text-ink-muted">{{ __('Change a class only if it follows another board or the school’s own rules.') }}</p>
                    <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                        <table class="w-full border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-2 font-medium text-ink-muted">{{ __('Class') }}</th>
                                    <th class="t-overline px-6 py-2 font-medium text-ink-muted">{{ __('Board') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($classes as $class)
                                    <tr class="border-b border-line-soft" wire:key="cb-{{ $class->id }}">
                                        <td class="px-6 py-2 font-medium text-ink" data-cell="identity">{{ $class->name }}</td>
                                        <td class="px-6 py-2" data-label="{{ __('Board') }}">
                                            <x-form.select name="classBoards.{{ $class->id }}" wire:model.live="classBoards.{{ $class->id }}" keyed hide-label :disabled="! $canEdit"
                                                :label="__('Board for :class', ['class' => $class->name])"
                                                :placeholder="($schoolBoard ?: __('Board')).' — '.__('the school’s')"
                                                :options="$boardOptions" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </x-card>
        </div>

        {{-- ==================================================== the version --}}
        @if ($version)
            <x-card :lift="false" tone="raised" accent="amber" class="xl:sticky xl:top-24"
                :title="__(':board · from :date', ['board' => app(\App\Support\Lookups\LookupCatalogue::class)->label($version->board_id), 'date' => $version->effective_from->format('d/m/Y')])">
                <x-slot:action>
                    <x-button variant="ghost" size="sm" wire:click="close">{{ __('Close') }}</x-button>
                </x-slot:action>

                @php $locked = $version->isLocked(); @endphp
                <div class="flex flex-col gap-5">
                    @if ($locked)
                        <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                            {{ __('Results use these rules, so they cannot change. Start a new version from the day the change applies.') }}
                        </p>
                    @endif

                    {{-- Without Edit the rules are shown, not changed. --}}
                    <fieldset @disabled($locked || ! $canEdit) class="flex flex-col gap-5">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-form.date name="form.effective_from" wire:model="form.effective_from" :label="__('In force from')" />
                            <x-form.field name="form.reference" wire:model="form.reference" :label="__('Circular')"
                                :helper="__('The circular or decision these rules follow — CBSE Acad-31/2026')" />
                        </div>

                        <div class="flex flex-col gap-3 border-t border-line-soft pt-4">
                            <p class="t-overline text-ink-muted">{{ __('The total and percentage') }}</p>
                            <x-form.field name="form.best_of" wire:model="form.best_of" inputmode="numeric" :label="__('Count the best … subjects')"
                                :helper="__('Leave empty to count every marked subject.')" />
                            <div class="flex flex-col gap-2">
                                <p class="text-sm text-ink-soft">{{ __('Always counted, whatever the marks') }}</p>
                                <div class="grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                                    @foreach ($subjects as $code => $label)
                                        <label class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                            <input type="checkbox" value="{{ $code }}" wire:model="form.always_counted" class="h-4 w-4 accent-copper" />
                                            <span class="truncate">{{ $label }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>

                        <div class="grid gap-4 border-t border-line-soft pt-4 sm:grid-cols-2">
                            <p class="t-overline text-ink-muted sm:col-span-2">{{ __('What a new result starts with') }}</p>
                            <x-form.field name="form.compartment_limit" wire:model="form.compartment_limit" inputmode="numeric" :label="__('Compartment up to')"
                                :helper="__('Subjects failed and still a compartment. Empty: none')" />
                            <x-form.field name="form.min_attendance" wire:model="form.min_attendance" inputmode="numeric" :label="__('Attendance needed (%)')"
                                :helper="__('Empty: no rule')" />
                        </div>

                        <div class="border-t border-line-soft pt-4">
                            <x-form.select name="form.report_card_design" wire:model="form.report_card_design" keyed :label="__('Report card design')"
                                :placeholder="__('The school’s default')" :options="$designs"
                                :helper="__('The card this board’s results print on, when a result does not choose one.')" />
                        </div>

                        <div class="border-t border-line-soft pt-4">
                            <x-form.select name="form.tc_format" wire:model="form.tc_format" keyed :label="__('Transfer certificate layout')"
                                :placeholder="__('Standard')" :options="$tcFormats"
                                :helper="__('The items and wording this board’s TC prints, for certificates prepared from this date.')" />
                        </div>
                    </fieldset>

                    @if (! $locked && ($canEdit || $canDelete))
                        <div class="flex flex-wrap gap-3">
                            @if ($canEdit)
                                <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save rules') }}</x-button>
                            @endif
                            @if ($canDelete)
                                <x-button variant="ghost-danger" wire:click="$set('confirmingDelete', {{ $version->id }})">{{ __('Remove') }}</x-button>
                            @endif
                        </div>
                    @endif
                </div>
            </x-card>
        @endif
    </div>

    @if ($confirmingDelete)
        <x-confirm
            :title="__('Remove these rules?')"
            :body="__('No result has been made on them. Results made later follow the version before, if there is one.')"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
