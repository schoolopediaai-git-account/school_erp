<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Promotion')"
        :subtitle="__('The end of the year: the whole school moves up a class. Make the list, read it, change what is wrong — nothing moves until it is approved.')"
        data-print-hide
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            {{-- An empty screen has its own "Set one up"; one button is enough. --}}
            @if ($canAdd && $rollovers->isNotEmpty() && ! $editing)
                <x-button wire:click="startAdding" data-guide="new-move">{{ __('New move') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- A walk-through for each state of the page: nothing set up yet, the
         rules being written, and a move being worked through. --}}
    <x-guide :id="$guideId" :steps="$guide" />

    @if ($rollovers->isEmpty() && ! $editing)
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">
                {{ $canAdd ? __('No move set up yet. Start one when the year’s results are out.') : __('No move set up yet.') }}
            </p>
            @if ($canAdd)
                <x-button wire:click="startAdding" data-guide="new-move">{{ __('Set one up') }}</x-button>
            @endif
        </div>
    @endif

    {{-- Which move is being looked at. --}}
    @if ($rollovers->count() > 1 && ! $editing)
        <div class="flex flex-wrap gap-2" data-print-hide data-guide="moves">
            @foreach ($rollovers as $one)
                <button type="button" wire:click="open({{ $one->id }})" wire:key="move-{{ $one->id }}"
                    @class([
                        't-label flex h-11 items-center gap-2 border px-4 transition-colors',
                        'border-copper bg-copper text-ink-invert' => $rollover?->id === $one->id,
                        'border-line-strong text-ink-muted hover:bg-surface-tint hover:text-ink' => $rollover?->id !== $one->id,
                    ])>
                    {{ $one->fromSession?->name }} → {{ $one->toSession?->name }}
                    @if ($one->isDone()) <span class="text-xs opacity-70">{{ __('done') }}</span> @endif
                </button>
            @endforeach
        </div>
    @endif

    {{-- ============================================== the rules of a move --}}
    @if ($editing)
        <x-card :lift="false" tone="raised" accent="amber" :title="$rollover ? __('Edit the rules') : __('A new move')">
            <div class="flex flex-col gap-5">
                <p class="-mt-2 text-sm leading-6 text-ink-muted">
                    {{ __('Which year is ending, which one students move into, and what the result means. Changing any of this clears the list, so it is made again from the new rules.') }}
                </p>

                <div class="grid gap-5 sm:grid-cols-2" data-guide="years">
                    <x-form.select name="form.from_session" :label="__('The year that is ending')" keyed required
                        wire:model.live="form.from_session"
                        :options="$sessions->mapWithKeys(fn ($s) => [$s->id => $s->name.($s->isClosed() ? ' — '.__('closed') : '')])->all()" />

                    <x-form.select name="form.to_session" :label="__('Students move into')" keyed required
                        wire:model="form.to_session"
                        :options="$sessions->mapWithKeys(fn ($s) => [$s->id => $s->name])->all()" />
                </div>

                <div data-guide="result">
                    <x-form.select name="form.result_setup" :label="__('Decided by which result')"
                        :placeholder="__('Nothing — everybody moves up')" keyed
                        wire:model.live="form.result_setup"
                        :helper="__('The result whose pass and fail decides who goes up. Leave it empty in a junior school where everybody is promoted.')"
                        :options="$setups->mapWithKeys(fn ($s) => [$s->id => $s->name])->all()" />
                </div>

                @if ($form['result_setup'] !== '')
                    <div class="grid gap-5 sm:grid-cols-2" data-guide="result-rules">
                        <x-form.select name="form.compartment" :label="__('A student with a compartment')" keyed
                            wire:model="form.compartment" :options="$choices"
                            :helper="__('Failed one or two subjects, within the result’s limit.')" />

                        <x-form.select name="form.no_result" :label="__('A student with no result')" keyed
                            wire:model="form.no_result" :options="$choices"
                            :helper="__('Joined late, or the result was never made for their class.')" />
                    </div>
                @endif

                <div data-guide="copy-teachers">
                    <x-form.checkbox name="form.copy_teachers" wire:model="form.copy_teachers"
                        :label="__('Copy this year’s class and subject teachers into the new year')"
                        :helper="__('A starting point for the new year’s timetable. Change them as staff move.')" />
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelEditing" data-guide="cancel-rules">{{ __('Cancel') }}</x-button>
                    <x-button wire:click="save" wire:loading.attr="disabled" data-guide="save-rules">{{ __('Save') }}</x-button>
                </div>
            </div>
        </x-card>
    @elseif ($rollover)
        {{-- ================================================ where it stands --}}
        <x-card :lift="false" tone="raised" :accent="$rollover->isDone() ? 'stone' : 'copper'"
            :title="$rollover->fromSession?->name.' → '.$rollover->toSession?->name" data-guide="move">
            <x-slot:action>
                @if (($canManage || $canDelete) && ! $rollover->isDone())
                    <x-row-actions :actions="[
                        ['label' => __('Edit the rules'), 'click' => 'edit', 'can' => 'sessions.rollover:edit'],
                        ['label' => __('Remove'), 'click' => '$set(\'confirmingDelete\', '.$rollover->id.')', 'danger' => true, 'can' => 'sessions.rollover:delete'],
                    ]" />
                @endif
            </x-slot:action>

            <div class="flex flex-col gap-5">
                <dl class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('Decided by') }}</dt>
                        <dd class="mt-1 text-body text-ink">{{ $rollover->resultSetup?->name ?? __('Nothing — everybody moves up') }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('A compartment') }}</dt>
                        <dd class="mt-1 text-body text-ink">{{ $choices[$rollover->rule('compartment')] ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="t-overline text-ink-muted">{{ __('No result') }}</dt>
                        <dd class="mt-1 text-body text-ink">{{ $choices[$rollover->rule('no_result')] ?? '—' }}</dd>
                    </div>
                </dl>

                {{-- The three steps, in the order they happen. --}}
                <ol class="flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:items-stretch sm:gap-4">
                    @php
                        $steps = [
                            ['n' => 1, 'title' => __('Make the list'),
                             'done' => $rollover->previewed_at !== null,
                             'note' => $rollover->previewed_at?->format('d/m/Y H:i') ?? __('Not made yet')],
                            ['n' => 2, 'title' => __('Approve it'),
                             'done' => $rollover->isApproved(),
                             'note' => $rollover->approved_at
                                ? ($rollover->approvedBy?->name ?? __('someone')).' · '.$rollover->approved_at->format('d/m/Y')
                                : __('Nobody has approved it')],
                            ['n' => 3, 'title' => __('Move everybody'),
                             'done' => $rollover->isDone(),
                             'note' => $rollover->executed_at
                                ? ($rollover->executedBy?->name ?? __('someone')).' · '.$rollover->executed_at->format('d/m/Y')
                                : __('Nothing has moved')],
                        ];
                    @endphp
                    @foreach ($steps as $step)
                        <li @class([
                            'flex flex-1 items-start gap-3 border px-4 py-3',
                            'border-success bg-success-fill' => $step['done'],
                            'border-line bg-surface-raised' => ! $step['done'],
                        ])>
                            <span @class([
                                't-num flex size-7 shrink-0 items-center justify-center text-sm',
                                'bg-success text-ink-invert' => $step['done'],
                                'bg-surface-sunk text-ink-muted' => ! $step['done'],
                            ])>{{ $step['n'] }}</span>
                            <span class="min-w-0">
                                <span class="block text-body text-ink">{{ $step['title'] }}</span>
                                <span class="block text-sm text-ink-muted">{{ $step['note'] }}</span>
                            </span>
                        </li>
                    @endforeach
                </ol>

                @if ($canManage && ! $rollover->isDone())
                    <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                        <x-button variant="ghost" wire:click="preview" wire:loading.attr="disabled" wire:target="preview" data-guide="make-list">
                            {{ $rollover->previewed_at ? __('Make the list again') : __('Make the list') }}
                        </x-button>
                        @if ($rollover->isApproved())
                            <x-button variant="ghost" wire:click="unapprove" data-guide="back-draft">{{ __('Back to a draft') }}</x-button>
                            <x-button wire:click="$set('confirmingExecute', true)" data-guide="move-all">{{ __('Move everybody') }}</x-button>
                        @elseif ($rollover->previewed_at)
                            <x-button wire:click="approve" data-guide="approve">{{ __('Approve the list') }}</x-button>
                        @endif
                    </div>
                @endif
            </div>
        </x-card>

        {{-- ========================================================= the list --}}
        @if ($rollover->previewed_at)
            @php
                $S = \App\Models\SessionRolloverStudent::class;
                $editable = $canManage && ! $rollover->isDone();
                $open = $rows->reject(fn ($r) => $r->isDone());
            @endphp
            <x-card :lift="false" tone="raised" accent="ink" :title="__('The list')" data-guide="list">
                <div class="flex flex-col gap-5">
                    {{-- The whole move's counts; a tap shows only that decision. --}}
                    <div class="flex flex-wrap items-center gap-2" data-print-hide>
                        @foreach ($decisions as $code => $label)
                            <button type="button" wire:click="$set('decisionFilter', '{{ $decisionFilter === $code ? '' : $code }}')"
                                wire:key="count-{{ $code }}"
                                @class([
                                    't-label flex h-10 items-center gap-2 border px-3 transition-colors',
                                    'border-copper bg-copper text-ink-invert' => $decisionFilter === $code,
                                    'border-line-strong text-ink-muted hover:bg-surface-tint hover:text-ink' => $decisionFilter !== $code,
                                ])>
                                {{ $label }}
                                <span class="t-num">{{ $counts[$code] ?? 0 }}</span>
                            </button>
                        @endforeach
                    </div>

                    {{-- One class at a time. --}}
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        <div class="sm:w-64">
                            <x-form.select name="classFilter" :label="__('Class this year')" keyed wire:model.live="classFilter"
                                :options="$listClasses->mapWithKeys(fn ($c) => [$c->id => $c->name])->all()" />
                        </div>
                        @if ($editable)
                            <p class="text-sm leading-6 text-ink-muted sm:max-w-md sm:text-right">
                                {{ __('Change any student’s decision, class or section in their row — it saves at once. Tick several to give them the same.') }}
                            </p>
                        @endif
                    </div>

                    {{-- Several at once: shown once any row is ticked. --}}
                    @if ($editable && count($selected) > 0)
                        <div class="sticky top-16 z-20 flex flex-col gap-3 border border-copper bg-surface-tint p-3 sm:p-4" data-print-hide>
                            <p class="text-body text-ink">
                                <span class="t-num font-medium">{{ count($selected) }}</span>
                                {{ trans_choice('{1}student ticked|[2,*]students ticked', count($selected)) }}
                            </p>
                            <div class="grid gap-3 sm:grid-cols-3">
                                <x-form.select name="bulk.decision" wire:model.live="bulk.decision" keyed :label="__('What happens')" :placeholder="__('Choose…')"
                                    :options="$decisions" />
                                @if ($bulk['decision'] === $S::PROMOTE)
                                    <x-form.select name="bulk.class" wire:model.live="bulk.class" keyed :label="__('Into class')" :placeholder="__('Each one’s next class')"
                                        :options="$classChoices" />
                                @endif
                                @if (in_array($bulk['decision'], [$S::PROMOTE, $S::DETAIN], true) && ($bulk['decision'] === $S::DETAIN || $bulk['class'] !== ''))
                                    @php
                                        $sectionOptions = $bulk['decision'] === $S::DETAIN
                                            ? ($sectionsOf[(int) $classFilter] ?? [])
                                            : $bulkSections;
                                    @endphp
                                    <x-form.select name="bulk.section" wire:model="bulk.section" keyed :label="__('Section')" :placeholder="__('Same name as now')"
                                        :options="$sectionOptions" />
                                @endif
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <x-button size="sm" wire:click="applyBulk" wire:loading.attr="disabled">{{ __('Apply to the ticked') }}</x-button>
                                <x-button size="sm" variant="ghost" wire:click="resetSelected">{{ __('Back to the result’s decision') }}</x-button>
                                <x-button size="sm" variant="ghost" wire:click="selectAll(false)">{{ __('Unselect all') }}</x-button>
                            </div>
                        </div>
                    @endif

                    @if ($rows->isEmpty())
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">
                            {{ __('Nobody on the list matches that.') }}
                        </p>
                    @else
                        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                            <table class="w-full border-collapse text-body md:min-w-[56rem]" data-stack data-pin="1">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="px-6 py-2">
                                            @if ($editable && $open->isNotEmpty())
                                                <label class="flex items-center gap-3" data-guide="tick-all">
                                                    <input type="checkbox" class="h-4 w-4 accent-copper"
                                                        @checked(count($selected) > 0 && count($selected) === $open->count())
                                                        wire:click="selectAll({{ count($selected) === $open->count() ? 'false' : 'true' }})"
                                                        aria-label="{{ __('Tick every student shown') }}" />
                                                    <span class="t-overline font-medium">{{ __('Student') }}</span>
                                                </label>
                                            @else
                                                <span class="t-overline font-medium">{{ __('Student') }}</span>
                                            @endif
                                        </th>
                                        <th class="t-overline px-3 py-2 font-medium">{{ __('This year') }}</th>
                                        <th class="t-overline px-3 py-2 font-medium">{{ __('Result') }}</th>
                                        <th class="t-overline px-3 py-2 font-medium">{{ __('What happens') }}</th>
                                        <th class="t-overline px-3 py-2 font-medium">{{ __('Class next year') }}</th>
                                        <th class="t-overline px-3 py-2 font-medium">{{ __('Section') }}</th>
                                        <th class="t-overline px-6 py-2 font-medium">{{ __('Why') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-line-soft">
                                    @foreach ($rows as $row)
                                        @php $live = $editable && ! $row->isDone(); @endphp
                                        <tr wire:key="row-{{ $row->id }}" @class(['bg-surface-tint' => $row->overridden || in_array($row->id, $selected, true)])>
                                            <td class="px-6 py-3 text-ink" data-cell="identity">
                                                <span class="flex items-start gap-3">
                                                    @if ($live)
                                                        <input type="checkbox" value="{{ $row->id }}" wire:model.live="selected" class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                                            aria-label="{{ __('Tick :name', ['name' => $row->student?->fullName()]) }}" />
                                                    @endif
                                                    <span class="min-w-0">
                                                        {{ $row->student?->fullName() ?? '—' }} <x-rte-badge :student="$row->student" class="ml-1" />
                                                        @if ($row->student?->admission_no)
                                                            <span class="t-num block text-sm text-ink-muted">{{ $row->student->admission_no }}</span>
                                                        @endif
                                                    </span>
                                                </span>
                                            </td>
                                            <td class="px-3 py-3 text-ink-soft" data-label="{{ __('This year') }}">
                                                {{ $row->fromClass?->name }}{{ $row->fromSection ? ' / '.$row->fromSection->name : '' }}
                                            </td>
                                            <td class="px-3 py-3" data-label="{{ __('Result') }}">
                                                @if ($row->result_status)
                                                    <span class="text-ink-soft">{{ \App\Models\Result::statusLabels()[$row->result_status] ?? $row->result_status }}</span>
                                                    @if ($row->percent !== null)
                                                        <span class="t-num block text-sm text-ink-muted">{{ $row->percent }}%</span>
                                                    @endif
                                                @else
                                                    <span class="text-ink-muted">—</span>
                                                @endif
                                            </td>

                                            {{-- The choices, right in the row; each saves as it changes. --}}
                                            <td class="px-3 py-3" data-label="{{ __('What happens') }}">
                                                @if ($live)
                                                    <div class="min-w-[10rem]">
                                                        <x-form.select
                                                            name="decision-{{ $row->id }}"
                                                            :label="__('What happens to :name', ['name' => $row->student?->fullName()])"
                                                            hide-label
                                                            :options="$decisions"
                                                            :selected="$row->decision"
                                                            required
                                                            wire:change="setDecision({{ $row->id }}, $event.target.value)"
                                                        />
                                                    </div>
                                                @else
                                                    <span @class([
                                                        't-label px-2 py-1',
                                                        'bg-success-fill text-success' => $row->decision === $S::PROMOTE,
                                                        'bg-warning-fill text-warning' => $row->decision === $S::DETAIN,
                                                        'bg-surface-sunk text-ink-muted' => in_array($row->decision, [$S::PASSED_OUT, $S::SKIP], true),
                                                    ])>{{ $row->decisionLabel() }}</span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-3" data-label="{{ __('Class next year') }}">
                                                @if ($live && $row->decision === $S::PROMOTE)
                                                    <div class="min-w-[8rem]">
                                                        <x-form.select
                                                            name="to-class-{{ $row->id }}"
                                                            :label="__('Class next year for :name', ['name' => $row->student?->fullName()])"
                                                            hide-label
                                                            :options="$classChoices"
                                                            :selected="$row->to_class_id"
                                                            keyed
                                                            required
                                                            wire:change="setClass({{ $row->id }}, $event.target.value)"
                                                        />
                                                    </div>
                                                @else
                                                    <span class="text-ink-soft">{{ $row->toClass?->name ?? '—' }}</span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-3" data-label="{{ __('Section') }}">
                                                @if ($live && $row->to_class_id && ($sectionsOf[$row->to_class_id] ?? []) !== [])
                                                    <div class="min-w-[6rem]">
                                                        <x-form.select
                                                            name="to-section-{{ $row->id }}"
                                                            :label="__('Section next year for :name', ['name' => $row->student?->fullName()])"
                                                            hide-label
                                                            :options="$sectionsOf[$row->to_class_id]"
                                                            :selected="$row->to_section_id"
                                                            keyed
                                                            :placeholder="__('Not yet')"
                                                            wire:change="setSection({{ $row->id }}, $event.target.value)"
                                                        />
                                                    </div>
                                                @else
                                                    <span class="text-ink-soft">{{ $row->toSection?->name ?? '—' }}</span>
                                                @endif
                                            </td>
                                            <td class="px-6 py-3 text-sm text-ink-muted" data-label="{{ __('Why') }}">
                                                {{ $row->reason }}
                                                @if ($row->isDone())
                                                    <span class="block text-xs">{{ __('moved') }}</span>
                                                @elseif ($row->overridden)
                                                    <span class="block text-xs text-copper-text">
                                                        {{ __('changed by hand') }}
                                                        @if ($live)
                                                            · <button type="button" wire:click="resetRow({{ $row->id }})" class="underline hover:text-copper">{{ __('undo') }}</button>
                                                        @endif
                                                    </span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </x-card>
        @endif
    @endif

    {{-- ====================================================== closing a year --}}
    <x-card :lift="false" tone="raised" accent="stone" :title="__('Sessions')" data-guide="sessions">
        <div class="flex flex-col gap-4">
            <p class="-mt-2 text-sm leading-6 text-ink-muted">
                {{ __('A closed year is read-only: its marks, results and exams cannot change. Close it once the results are published and everybody has moved.') }}
            </p>

            <ul class="flex flex-col divide-y divide-line-soft">
                @foreach ($sessions as $session)
                    <li class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="session-{{ $session->id }}">
                        <span class="min-w-0">
                            <span class="block text-body text-ink">
                                {{ $session->name }}
                                @if ($session->is_current)
                                    <span class="t-label ml-2 bg-copper px-2 py-0.5 text-ink-invert">{{ __('default') }}</span>
                                @endif
                            </span>
                            <span class="block text-sm text-ink-muted">
                                {{ $session->starts_on->format('d/m/Y') }} – {{ $session->ends_on->format('d/m/Y') }}
                                @if ($session->isClosed())
                                    · {{ __('closed by :name on :date', [
                                        'name' => $session->closedBy?->name ?? __('someone'),
                                        'date' => $session->closed_at?->format('d/m/Y') ?? '—',
                                    ]) }}
                                @endif
                            </span>
                        </span>
                        <span class="flex shrink-0 items-center gap-3">
                            @if ($session->isClosed())
                                <span class="t-label bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Closed') }}</span>
                                @if ($canReopen && $canManage)
                                    <x-button variant="ghost" size="sm" wire:click="$set('confirmingReopen', {{ $session->id }})">{{ __('Reopen') }}</x-button>
                                @endif
                            @elseif ($canManage && $session->is_current)
                                {{-- Closing the year everybody works in would be refused; say why instead of offering it. --}}
                                <span class="text-sm text-ink-muted">{{ __('In use — make another session the default to close it') }}</span>
                            @elseif ($canManage)
                                <x-button variant="ghost" size="sm" wire:click="$set('confirmingClose', {{ $session->id }})">{{ __('Close the year') }}</x-button>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </x-card>

    {{-- ============================================================ questions --}}
    @if ($confirmingExecute && $rollover)
        <x-confirm
            :title="__('Move everybody?')"
            :body="__(':count students go into :session. Marks and results stay where they are; this only gives each student their class for the new year. It cannot be undone from this screen.', [
                'count' => $rollover->students()->whereNull('done_at')->count(),
                'session' => $rollover->toSession?->name,
            ])"
            :confirm="__('Move them')"
            variant="primary"
            action="execute"
            cancel="$set('confirmingExecute', false)"
        >
            @if ($dialogGuides['execute'])
                <x-guide id="promotion-move-everybody" :steps="$dialogGuides['execute']" :only="true" />
                <div class="mt-4" data-guide="execute-dialog">
                    <x-button variant="ghost" size="sm" @click="$dispatch('guide-start', { id: 'promotion-move-everybody' })" dusk="show-me-how-dialog">{{ __('Show me how') }}</x-button>
                </div>
            @endif
        </x-confirm>
    @endif

    @if ($confirming)
        <x-confirm
            :title="__('Remove this move?')"
            :body="__('The list goes with it. Nothing that has already moved is affected.')"
            :confirm="__('Remove')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        >
            @if ($dialogGuides['delete'])
                <x-guide id="promotion-remove" :steps="$dialogGuides['delete']" :only="true" />
                <div class="mt-4" data-guide="delete-dialog">
                    <x-button variant="ghost" size="sm" @click="$dispatch('guide-start', { id: 'promotion-remove' })" dusk="show-me-how-dialog">{{ __('Show me how') }}</x-button>
                </div>
            @endif
        </x-confirm>
    @endif

    @if ($confirmingClose)
        <x-confirm
            :title="__('Close :name?', ['name' => $sessions->firstWhere('id', $confirmingClose)?->name])"
            :body="__('Its marks, results and exams become read-only. Somebody with permission can open it again if a correction is needed.')"
            :confirm="__('Close the year')"
            action="closeSession"
            cancel="$set('confirmingClose', null)"
        >
            @if ($dialogGuides['close'])
                <x-guide id="promotion-close-year" :steps="$dialogGuides['close']" :only="true" />
                <div class="mt-4" data-guide="close-dialog">
                    <x-button variant="ghost" size="sm" @click="$dispatch('guide-start', { id: 'promotion-close-year' })" dusk="show-me-how-dialog">{{ __('Show me how') }}</x-button>
                </div>
            @endif
        </x-confirm>
    @endif

    @if ($confirmingReopen)
        <x-confirm
            :title="__('Reopen :name?', ['name' => $sessions->firstWhere('id', $confirmingReopen)?->name])"
            :body="__('Marks and results for that year can be changed again. Published report cards already printed will not match if anything changes.')"
            :confirm="__('Reopen')"
            variant="primary"
            action="reopenSession"
            cancel="$set('confirmingReopen', null)"
        >
            @if ($dialogGuides['reopen'])
                <x-guide id="promotion-reopen-year" :steps="$dialogGuides['reopen']" :only="true" />
                <div class="mt-4" data-guide="reopen-dialog">
                    <x-button variant="ghost" size="sm" @click="$dispatch('guide-start', { id: 'promotion-reopen-year' })" dusk="show-me-how-dialog">{{ __('Show me how') }}</x-button>
                </div>
            @endif
        </x-confirm>
    @endif
</div>
