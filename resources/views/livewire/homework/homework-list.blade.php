<div class="flex flex-col gap-5 sm:gap-10">
    @php
        $canAdd = ! $isParent && Gate::allows('homework.view:add');
        $canEdit = ! $isParent && Gate::allows('homework.view:edit');
        $canRemove = ! $isParent && Gate::allows('homework.view:delete');

        // A parent's children sitting in a homework's section - who "Mark as
        // done" is offered for. The list follows the child chip; the side
        // panel shows every child of theirs in that section.
        $kidsIn = fn ($h, bool $followFilter = true) => collect($children)
            ->filter(fn ($c) => $c['school_class_id'] === (int) $h->school_class_id
                && $c['section_id'] === (int) $h->section_id
                && (! $followFilter || ! $student || $c['id'] === $student))
            ->values()->all();
    @endphp

    <x-page-header
        :title="__('Homework')"
        :subtitle="$isParent
            ? __('What your children have been set, newest first.')
            : __('Set homework to a class and section you teach. Their parents see it on the app.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($canAdd)
                <x-button wire:click="compose" :active="$editingId === 0" data-guide="assign">{{ __('Assign homework') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="homework-list" :steps="$guide" />

    <x-card tone="raised" accent="copper">
        {{-- Filters. Every one is in the URL, so this view can be shared. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            @if ($isParent)
                {{-- A parent picks a child, not a class: the child is who
                     they are asking about. --}}
                @if (count($children) > 1)
                    <div class="flex flex-col gap-2 lg:flex-1" role="group" aria-label="{{ __('Child') }}" data-guide="child">
                        <span class="t-overline text-ink-muted">{{ __('Child') }}</span>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="$set('student', null)" aria-pressed="{{ $student ? 'false' : 'true' }}"
                                @class([
                                    't-label border px-3 py-2 text-sm transition-colors duration-150',
                                    'border-copper bg-surface-tint text-copper-text' => ! $student,
                                    'border-line text-ink-soft hover:border-line-strong' => $student,
                                ])>{{ __('All children') }}</button>
                            @foreach ($children as $child)
                                <button type="button" wire:key="child-{{ $child['id'] }}" wire:click="$set('student', {{ $child['id'] }})"
                                    aria-pressed="{{ $student === $child['id'] ? 'true' : 'false' }}"
                                    @class([
                                        't-label border px-3 py-2 text-sm transition-colors duration-150',
                                        'border-copper bg-surface-tint text-copper-text' => $student === $child['id'],
                                        'border-line text-ink-soft hover:border-line-strong' => $student !== $child['id'],
                                    ])>
                                    {{ $child['name'] }}
                                    <span class="text-ink-muted">· {{ trim($child['class'].' '.$child['section']) }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
            @else
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6 lg:w-auto" data-guide="filters">
                    <x-form.select
                        name="class"
                        :label="__('Class')"
                        :options="$classes"
                        keyed
                        :placeholder="__('All classes')"
                        class="lg:w-40"
                        wire:model.live="class"
                    />

                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        :options="$sections"
                        keyed
                        :placeholder="$class ? __('All sections') : __('Select section')"
                        :disabled="! $class"
                        class="lg:w-36"
                        wire:model.live="section"
                    />

                    <x-form.select
                        name="subject"
                        :label="__('Subject')"
                        :options="$subjects"
                        keyed
                        :placeholder="__('All subjects')"
                        class="col-span-2 sm:col-span-1 lg:w-48"
                        wire:model.live="subject"
                    />
                </div>
            @endif

            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Title')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,subject,student">
                    {{ trans_choice('{0}No homework|{1}1 homework|[2,*]:count homework', $items->total(), ['count' => $items->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,subject,student">{{ __('Searching…') }}</p>

                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($items->isEmpty())
            {{-- An empty state says what to do next, not just that nothing matched. --}}
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No homework') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nothing matches these filters. Clear them to see all the homework.') }}
                    @elseif ($isParent)
                        {{ $children === []
                            ? __('None of your children is in a class this session yet, so there is no homework to show.')
                            : __('No homework has been set for your children yet.') }}
                    @elseif ($classes === [])
                        {{ __('You are not given any class to teach this session. Classes are given on Timetable setup.') }}
                    @elseif ($canAdd)
                        {{ __('No homework set yet. Assign the first one to a class you teach.') }}
                    @else
                        {{ __('No homework set yet.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @elseif ($canAdd && $classes !== [])
                    <x-button size="sm" wire:click="compose">{{ __('Assign homework') }}</x-button>
                @endif
            </div>
        @else
            {{-- Wide content scrolls inside its own container; the body never
                 does. Below 768 each homework becomes a card of its own. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $items->hasPages()])>
                <table class="w-full min-w-[60rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Homework') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Set on') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Due on') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Material') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Set by') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Done') }}</th>
                            @if ($canEdit || $canRemove)
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            {{-- The whole row opens the homework to read; the title is
                                 the keyboard way in. --}}
                            <tr
                                wire:key="homework-{{ $item->id }}"
                                wire:click="view({{ $item->id }})"
                                @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $viewingId === $item->id || $editingId === $item->id,
                                ])
                            >
                                <td class="max-w-[22rem] px-6 py-3" data-cell="identity" @if ($loop->first) data-guide="homework-row" @endif>
                                    <button type="button" wire:click.stop="view({{ $item->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                        {{ $item->title }}
                                    </button>
                                    @if ($item->description)
                                        <span class="line-clamp-2 block text-sm text-ink-muted">{{ $item->description }}</span>
                                    @endif
                                </td>

                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">{{ $item->classLabel() }}</td>

                                <td class="px-4 py-3 text-ink" data-label="{{ __('Subject') }}">{{ $item->subject?->name ?? '—' }} <x-subject-tag :subject="$item->subject" class="block" /></td>

                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Set on') }}">{{ $item->assigned_on?->format('d/m/Y') }}</td>

                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Due on') }}">
                                    @if ($item->due_on)
                                        <span class="t-num text-ink">{{ $item->due_on->format('d/m/Y') }}</span>
                                        {{-- Colour always ships with its word. --}}
                                        @if ($item->due_on->isToday())
                                            <span class="t-overline ml-1 bg-warning-fill px-1.5 py-0.5 text-warning">{{ __('Today') }}</span>
                                        @elseif ($item->due_on->isTomorrow())
                                            <span class="t-overline ml-1 bg-surface-sunk px-1.5 py-0.5 text-ink-soft">{{ __('Tomorrow') }}</span>
                                        @endif
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>

                                {{-- Clicks here are the links', not the row's. --}}
                                <td class="px-4 py-3" data-label="{{ __('Material') }}" x-on:click.stop>
                                    @include('livewire.homework.partials.material', ['item' => $item, 'url' => $files[$item->id] ?? null])
                                </td>

                                <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Set by') }}">{{ $item->createdBy?->name ?? '—' }}</td>

                                {{-- Staff: how many of the section said done. A parent:
                                     the button itself, so a busy evening is one tap. --}}
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Done') }}" @if ($isParent) x-on:click.stop @endif @if ($loop->first) data-guide="done" @endif>
                                    @if ($isParent)
                                        @include('livewire.homework.partials.done', ['item' => $item, 'kids' => $kidsIn($item)])
                                    @else
                                        <span class="t-num text-ink" title="{{ __(':done of :total children marked done', ['done' => (int) $item->done_count, 'total' => (int) $item->students_count]) }}">{{ (int) $item->done_count }} / {{ (int) $item->students_count }}</span>
                                    @endif
                                </td>

                                @if ($canEdit || $canRemove)
                                    <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                        <div class="flex items-center justify-end" @if ($loop->first) data-guide="row-actions" @endif>
                                            <x-row-actions :actions="[
                                                ['label' => __('Edit'), 'click' => 'edit('.$item->id.')', 'can' => 'homework.view:edit', 'active' => $editingId === $item->id],
                                                ['label' => __('Remove'), 'click' => 'confirmRemove('.$item->id.')', 'danger' => true, 'can' => 'homework.view:delete'],
                                            ]" />
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($items->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $items->links() }}</div>
            @endif
        @endif
    </x-card>

    {{-- The side panel: one drawer, either the form or the homework to read.
         The form only opens for somebody who may save it. --}}
    @if ($editingId !== null && ($editingId === 0 ? $canAdd : ($canEdit && $editing)))
        @include('livewire.homework.partials.form')
    @elseif ($viewing)
        <x-drawer wire:key="homework-drawer" close="closePanel" :label="$viewing->title">
            <x-slot:header>
                <div class="flex w-full items-start justify-between gap-4">
                    <div class="min-w-0">
                        <p class="t-overline text-ink-muted">
                            {{ $viewing->classLabel() }}@if ($viewing->subject) · {{ $viewing->subject->name }} <x-subject-tag :subject="$viewing->subject" />@endif
                        </p>
                        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $viewing->title }}</h2>
                    </div>
                    <x-button @click="$dispatch('guide-start', { id: 'homework-list-view' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-view">{{ __('Show me how') }}</x-button>
                </div>
            </x-slot:header>

            <x-guide id="homework-list-view" :steps="$viewGuide" :only="true" />

            <dl class="grid grid-cols-2 gap-x-6 gap-y-4">
                <div>
                    <dt class="t-overline text-ink-muted">{{ __('Set on') }}</dt>
                    <dd class="t-num pt-1 text-ink">{{ $viewing->assigned_on?->format('d/m/Y') }}</dd>
                </div>
                <div>
                    <dt class="t-overline text-ink-muted">{{ __('Due on') }}</dt>
                    <dd class="t-num pt-1 text-ink">{{ $viewing->due_on?->format('d/m/Y') ?? __('No date given') }}</dd>
                </div>
                <div class="col-span-2">
                    <dt class="t-overline text-ink-muted">{{ __('Set by') }}</dt>
                    <dd class="pt-1 text-ink">{{ $viewing->createdBy?->name ?? '—' }}</dd>
                </div>
            </dl>

            <section class="flex flex-col gap-3" data-guide="hw-view-what">
                <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Homework details') }}</h3>
                <p class="text-body leading-6 whitespace-pre-line text-ink-soft">{{ $viewing->description ?: __('Nothing more than the title.') }}</p>
            </section>

            @if ($viewing->hasAttachment() || $viewing->link_url)
                <section class="flex flex-col gap-3" data-guide="hw-view-material">
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Material') }}</h3>
                    @include('livewire.homework.partials.material', ['item' => $viewing, 'url' => $files[$viewing->id] ?? null, 'full' => true])
                </section>
            @endif

            @if ($isParent && $kidsIn($viewing, false) !== [])
                <section class="flex flex-col gap-3" data-guide="hw-view-done">
                    <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Done') }}</h3>
                    <p class="text-sm leading-5 text-ink-muted">{{ __('Once it is done and handed in at school, mark it here. :teacher is told.', ['teacher' => $viewing->createdBy?->name ?? __('The teacher')]) }}</p>
                    @include('livewire.homework.partials.done', ['item' => $viewing, 'kids' => $kidsIn($viewing, false), 'full' => true])
                </section>
            @endif

            @if ($doneList)
                {{-- Who has done it, by roll number: what the parents said. --}}
                <section class="flex flex-col gap-3" data-guide="hw-view-who">
                    <div class="flex items-baseline justify-between gap-3 border-b border-line pb-4">
                        <h3 class="t-title text-xl">{{ __('Who has done it') }}</h3>
                        <span class="t-num text-ink-muted">{{ $doneList['done'] }} / {{ $doneList['total'] }}</span>
                    </div>

                    @if ($doneList['rows'] === [])
                        <p class="text-body leading-6 text-ink-muted">{{ __('No child is enrolled in this section this session.') }}</p>
                    @else
                        <p class="text-sm leading-5 text-ink-muted">{{ __('Marked by the parents, on the app or the School ERP.') }}</p>
                        <ol class="flex flex-col">
                            @foreach ($doneList['rows'] as $row)
                                <li wire:key="done-row-{{ $row['student_id'] }}" class="flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-line-soft py-2.5 last:border-b-0">
                                    <span class="t-num w-8 shrink-0 text-sm text-ink-muted">{{ $row['roll_no'] ?? '—' }}</span>
                                    <span class="min-w-0 flex-1 text-ink">{{ $row['name'] }} <x-rte-badge :rte="(bool) ($row['rte'] ?? false)" class="ml-1" /></span>
                                    @if ($row['done'])
                                        <span class="t-overline inline-flex items-center gap-1 bg-success-fill px-1.5 py-0.5 text-success">
                                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" class="h-3 w-3" aria-hidden="true"><path d="m3 8.5 3.25 3.25L13 5" /></svg>
                                            {{ __('Done') }}
                                        </span>
                                        <span class="t-num w-full pl-11 text-sm text-ink-muted">
                                            {{ $row['marked_at']?->copy()->timezone(\App\Models\HomeworkCompletion::TIMEZONE)->format('j M Y, H:i') }}@if ($row['marked_by']) · {{ __('by :name', ['name' => $row['marked_by']]) }}@endif
                                        </span>
                                    @else
                                        <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-ink-muted">{{ __('Not yet') }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </section>
            @endif

            @if ($canEdit || $canRemove)
                <x-slot:footer>
                    @if ($canEdit)
                        <x-button wire:click="edit({{ $viewing->id }})" data-guide="hw-view-edit">{{ __('Edit') }}</x-button>
                    @endif
                    @if ($canRemove)
                        <div class="ml-auto">
                            <x-button variant="ghost-danger" wire:click="confirmRemove({{ $viewing->id }})" data-guide="hw-view-remove"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove homework') }}</x-button>
                        </div>
                    @endif
                </x-slot:footer>
            @endif
        </x-drawer>
    @endif

    {{-- Removing names the homework and the class it goes from. --}}
    @if ($confirming && $canRemove)
        <div wire:key="confirm-{{ $confirming->id }}">
            <x-confirm
                :title="__('Remove this homework?')"
                :body="__('“:title” will no longer show to :class or their parents.', ['title' => $confirming->title, 'class' => $confirming->classLabel()])"
                :confirm="__('Remove homework')"
                action="remove"
                cancel="cancelRemove"
            >
                <p class="mt-3 text-sm leading-6 text-ink-muted">{{ __('The record and its file are kept, not erased.') }}</p>
                <div class="mt-4">
                    <x-button @click="$dispatch('guide-start', { id: 'homework-list-remove' })" variant="ghost" size="sm" dusk="show-me-how-remove">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="homework-list-remove" :steps="$removeGuide" :only="true" />
            </x-confirm>
        </div>
    @endif
</div>
