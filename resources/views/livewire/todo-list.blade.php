{{-- What this person may do here (Settings -> Permissions): without Add
     there is no new-task form, and the lists say nothing about adding. --}}
@php $canAdd = Gate::allows('todo.use:add'); @endphp
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('To-do')"
        :subtitle="$canAssign
            ? __('Your own list, and the tasks you hand to staff. Anything given to someone shows on their dashboard and in their notifications until they finish it.')
            : __('Your own list, and anything the principal or the office has given you. Tasks given to you and anything dated today or earlier also show on the dashboard until you finish them.')"
    />

    @if (count($views) > 1)
        {{-- Buttons, not links: the view is state on this screen and in the URL. --}}
        <nav class="-mb-px flex overflow-x-auto border-b border-line [scrollbar-width:none]" aria-label="{{ __('What to show') }}">
            @foreach (array_intersect_key([
                'mine' => [__('My list'), $mineOpen],
                'received' => [__('Given to you'), $receivedOpen],
                'assigned' => [__('Given by you'), $givenOpen],
            ], array_flip($views)) as $key => [$label, $badge])
                <button
                    type="button"
                    wire:click="show('{{ $key }}')"
                    aria-pressed="{{ $view === $key ? 'true' : 'false' }}"
                    @class([
                        't-label u-sheen u-sheen-light flex shrink-0 items-center gap-2 border-b-[3px] px-3 py-3 whitespace-nowrap transition-colors duration-200 sm:px-4',
                        'border-b-copper text-ink' => $view === $key,
                        'border-b-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $view !== $key,
                    ])
                >
                    {{ $label }}
                    @if ($badge)
                        <span @class([
                            't-num px-1.5 text-sm',
                            'bg-copper text-ink-invert' => $key === 'received',
                            'bg-surface-sunk text-ink-muted' => $key !== 'received',
                        ])>{{ $badge }}</span>
                    @endif
                </button>
            @endforeach
        </nav>
    @endif

    {{-- Where the list stands, before the list itself. --}}
    @if ($view === 'assigned')
        <section class="grid grid-cols-1 gap-6 sm:grid-cols-3" aria-label="{{ __('Summary') }}">
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="todo" :label="__('Waiting')" :value="$givenOpen - $givenStarted" :href="route('todos.index', ['view' => 'assigned', 'only' => 'waiting'])" :picked="$only === 'waiting'" :note="__('Tasks you gave that nobody has started yet.')" :meta="__('Not started yet')" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="sessions" :label="__('In progress')" :value="$givenStarted" :href="route('todos.index', ['view' => 'assigned', 'only' => 'started'])" :picked="$only === 'started'" :note="__('Tasks you gave that are started but not finished.')" :meta="__('Started, not finished')" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="check" :label="__('Done')" :value="$givenDone" :href="route('todos.index', ['view' => 'assigned', 'only' => 'done'])" :picked="$only === 'done'" :note="__('Tasks you gave that are finished and reported.')" :meta="__('Finished and reported')" />
        </section>
    @elseif ($view === 'received')
        <section class="grid grid-cols-1 gap-6 sm:grid-cols-3" aria-label="{{ __('Summary') }}">
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="todo" :label="__('Given to you')" :value="$receivedOpen" :href="route('todos.index', ['view' => 'received'])" :note="__('Tasks others gave you that are not finished.')" :meta="trans_choice('{0} Nothing waiting|{1} task to finish|[2,*] tasks to finish', $receivedOpen)" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="sessions" :label="__('In progress')" :value="$receivedStarted" :href="route('todos.index', ['view' => 'received', 'only' => 'started'])" :picked="$only === 'started'" :note="__('Tasks given to you that you have started.')" :meta="$overdueCount ? trans_choice('{1}1 past its date|[2,*]:count past their date', $overdueCount, ['count' => $overdueCount]) : __('Nothing late')" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="check" :label="__('Done today')" :value="$doneToday" :href="route('todos.index', ['view' => 'received', 'only' => 'done_today'])" :picked="$only === 'done_today'" :note="__('Tasks given to you that you finished today.')" :meta="__('Reported since midnight')" />
        </section>
    @else
        <section class="grid grid-cols-1 gap-6 sm:grid-cols-3" aria-label="{{ __('Summary') }}">
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="todo" :label="__('Open')" :value="$openCount" :href="route('todos.index', ['view' => 'mine'])" :note="__('Your own tasks not ticked off yet.')" :meta="trans_choice('{0} Nothing waiting|{1} task waiting|[2,*] tasks waiting', $openCount)" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="sessions" :label="__('Overdue')" :value="$overdueCount" :href="route('todos.index', ['view' => 'mine', 'only' => 'overdue'])" :picked="$only === 'overdue'" :note="__('Your open tasks whose date has passed.')" :meta="$overdueCount ? __('Past their date') : __('Nothing late')" />
            <x-stat class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="check" :label="__('Done today')" :value="$doneToday" :href="route('todos.index', ['view' => 'mine', 'only' => 'done_today'])" :picked="$only === 'done_today'" :note="__('Your tasks ticked off today.')" :meta="__('Ticked off since midnight')" />
        </section>
    @endif

    {{-- Why the list is shorter than the figures: one of them was opened.
         Said out loud, with the way back, so a narrowed list never reads as
         missing tasks. --}}
    @if ($onlyLabel)
        <div class="flex flex-wrap items-center justify-between gap-3 border border-line border-l-[3px] border-l-copper bg-surface-raised px-4 py-3" role="status">
            <p class="t-label text-ink">{{ $onlyLabel }}</p>
            <x-button variant="ghost" size="sm" wire:click="$set('only', '')">{{ __('Show all') }}</x-button>
        </div>
    @endif

    <div @class(['grid grid-cols-1 gap-10', 'lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-x-(--gutter)' => $canAdd])>

        @if ($view === 'assigned')
            <section class="flex flex-col gap-8" aria-label="{{ __('Tasks you have given') }}">
                <x-card :title="__('Given by you')" tone="raised" accent="copper">
                    <x-slot:action>
                        <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ $givenShown->count() }}</span>
                    </x-slot:action>

                    @if ($givenShown->isEmpty() && $only !== '')
                        <p class="-mt-2 px-0 pb-2 text-body leading-6 text-ink-soft">{{ __('None of the tasks you have given are in this state.') }}</p>
                    @elseif ($givenShown->isEmpty())
                        <p class="-mt-2 px-0 pb-2 text-body leading-6 text-ink-soft">
                            {{ $canAdd
                                ? __('You have not given anyone a task yet. Choose a person under “Give to” on the right, and the task appears on their dashboard and in their notifications.')
                                : __('You have not given anyone a task yet.') }}
                        </p>
                    @else
                        <ul class="-mx-6 flex flex-col">
                            @foreach ($givenShown as $todo)
                                @include('livewire.partials.todo-given-row', ['todo' => $todo])
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            </section>
        @else
            <section class="flex flex-col gap-8" aria-label="{{ $view === 'received' ? __('Tasks given to you') : __('Your tasks') }}">
                @forelse ($groups as $key => $group)
                    <x-card :title="$group['label']" tone="raised" :accent="match ($key) { 'overdue' => 'amber', 'today' => 'copper', default => 'stone' }">
                        <x-slot:action>
                            <span @class([
                                't-overline px-2 py-1',
                                'bg-warning-fill text-warning' => $key === 'overdue',
                                'bg-surface-sunk text-ink-muted' => $key !== 'overdue',
                            ])>{{ $group['items']->count() }}</span>
                        </x-slot:action>

                        <ul class="-mx-6 flex flex-col">
                            @foreach ($group['items'] as $todo)
                                @include('livewire.partials.todo-row', ['todo' => $todo])
                            @endforeach
                        </ul>
                    </x-card>
                @empty
                    {{-- Empty states say what happens next. A "done today" slice
                         has no open tasks by design, so it says nothing here and
                         lets the Done card below speak. --}}
                    @if ($only === 'done_today')
                        @if ($done->isEmpty())
                            <x-card :title="__('Done')" tone="raised" accent="ink">
                                <p class="-mt-2 text-body leading-6 text-ink-soft">{{ __('Nothing has been finished yet today.') }}</p>
                            </x-card>
                        @endif
                    @elseif ($only !== '')
                        <x-card :title="__('All clear')" tone="raised" accent="copper">
                            <p class="-mt-2 text-body leading-6 text-ink-soft">{{ __('No open task is in this state.') }}</p>
                        </x-card>
                    @else
                        <x-card :title="__('All clear')" tone="raised" accent="copper">
                            <p class="-mt-2 text-body leading-6 text-ink-soft">
                                {{ $view === 'received'
                                    ? __('Nobody has given you a task that is still open. When the principal or the office gives you one, it appears here, on your dashboard and in your notifications.')
                                    : ($canAdd
                                        ? __('Nothing is waiting on you. Add a task on the right and it appears here, and on the dashboard if it is for today.')
                                        : __('Nothing is waiting on you.')) }}
                            </p>
                        </x-card>
                    @endif
                @endforelse

                @if ($done->isNotEmpty())
                    <x-card :title="$only === 'done_today' ? __('Done today') : __('Done')" tone="raised" accent="ink">
                        <x-slot:action>
                            <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ $done->count() }}</span>
                        </x-slot:action>

                        <ul class="-mx-6 flex flex-col">
                            @foreach ($done as $todo)
                                @include('livewire.partials.todo-row', ['todo' => $todo])
                            @endforeach
                        </ul>
                    </x-card>
                @endif
            </section>
        @endif

        {{-- On a phone the form comes first: adding is why you opened this. --}}
        @if ($canAdd)
        <x-card :lift="false" :title="$canAssign ? __('New task') : __('New task for yourself')" tone="raised" accent="amber" class="order-first lg:sticky lg:top-24 lg:order-last lg:self-start">
            <p class="-mt-2 mb-6 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">
                {{ $canAssign
                    ? __('Leave “Give to” on yourself for your own list, or choose anyone from the staff directory. Those with a login are notified straight away.')
                    : __('Only the task is needed. Leave the date empty for something with no deadline.') }}
            </p>

            <form wire:submit="add" class="flex flex-col gap-6">
                @if ($canAssign)
                    <x-form.select
                        name="form.assign_to"
                        :label="__('Give to')"
                        :options="[0 => __('Myself')] + $assignees"
                        :keyed="true"
                        :search-threshold="0"
                        :placeholder="__('Myself')"
                        wire:model.live="form.assign_to"
                    />
                @endif
                <x-form.field name="form.title" :label="__('Task')" required wire:model="form.title" />
                <x-form.date name="form.due_on" :value="$form['due_on'] ?? ''" :label="__('Date')" wire:model="form.due_on" />
                <x-form.field name="form.due_at" type="time" :label="__('Time')" :helper="__('Optional')" wire:model="form.due_at" />
                <x-form.field
                    name="form.note"
                    :label="$form['assign_to'] ? __('Details for them') : __('Where, or a note')"
                    :helper="__('Shown under the task, like a room on a timetable')"
                    wire:model="form.note"
                />

                <div>
                    <x-button type="submit" wire:loading.attr="disabled">
                        {{ $form['assign_to'] ? __('Give task') : __('Add task') }}
                    </x-button>
                </div>
            </form>
        </x-card>
        @endif
    </div>

    @if ($updatingTodo)
        <x-confirm
            :title="__('Update this task')"
            :body="$updatingTodo->isAssigned()
                ? __('“:title”, from :name. They see the status and your note as soon as you save.', ['title' => $updatingTodo->title, 'name' => $tasks->nameOf($updatingTodo->assigner)])
                : __('“:title”', ['title' => $updatingTodo->title])"
            :confirm="__('Save status')"
            action="saveStatus"
            cancel="$set('updating', null)"
            variant="primary"
        >
            <div class="mt-6 flex flex-col gap-6">
                <x-form.radio-group name="statusForm.status" :label="__('Status')" :options="$statusOptions" wire:model="statusForm.status" />
                <x-form.textarea
                    name="statusForm.note"
                    :label="__('Note')"
                    :helper="__('Optional. For example: done, the report is on your desk.')"
                    rows="3"
                    maxlength="255"
                    wire:model="statusForm.note"
                />
            </div>
        </x-confirm>
    @endif

    @if ($confirmDelete)
        <x-confirm
            :title="__('Remove this task?')"
            :body="__('“:title” is deleted, not marked done. To keep a record of it, tick it off instead.', ['title' => $confirmDelete->title])"
            :confirm="__('Remove task')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif

    @if ($confirmWithdraw)
        <x-confirm
            :title="__('Take this task back?')"
            :body="__('“:title” is removed from :name’s list and dashboard. Anything they wrote about it goes with it.', ['title' => $confirmWithdraw->title, 'name' => $tasks->holderOf($confirmWithdraw)])"
            :confirm="__('Take it back')"
            action="withdraw"
            cancel="$set('confirmingWithdraw', null)"
        />
    @endif
</div>
