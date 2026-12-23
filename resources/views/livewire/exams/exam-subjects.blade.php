@php
    // What this person may do to a paper; a control they cannot use is not drawn.
    $canAdd = Gate::allows('exams.papers:add');
    $canEdit = Gate::allows('exams.papers:edit');
    $canDelete = Gate::allows('exams.papers:delete');
@endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam subjects')"
        :subtitle="__('Choose a class, tick its subjects, and number them in printing order. Set once — every exam of the class uses them.')"
    />

    @if (! $hasExams)
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('No exams this session yet. Add one on Exams, then set its subjects here.') }}</p>
            <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
        </div>
    @else
        {{-- Which class, and whether for every exam or one. --}}
        <section class="u-hover-shadow grid grid-cols-1 gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-5 lg:grid-cols-12 lg:gap-x-(--gutter)"
            aria-label="{{ __('Which class and exam') }}">
            @php $span = count($streams) ? 'lg:col-span-3' : 'lg:col-span-4'; @endphp
            <div class="{{ $span }}" wire:key="class-pick-{{ $target }}-{{ $classId }}">
                <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId" :placeholder="__('Choose a class')"
                    :options="$classes->mapWithKeys(fn ($c) => [$c->id => $c->name])->all()" />
            </div>
            <div class="{{ $span }}" wire:key="section-pick-{{ $classId }}">
                <x-form.select name="sectionId" :label="__('Section')" keyed wire:model.live="sectionId" :placeholder="__('All sections')"
                    :options="$sectionOptions" :helper="__('Shows the subjects taught in this section. Exam subjects are set for the whole class.')" />
            </div>
            {{-- Stream only where the class has one (XI and XII). --}}
            @if (count($streams))
                <div class="{{ $span }}" wire:key="stream-pick-{{ $classId }}-{{ $sectionId }}">
                    <x-form.select name="streamId" :label="__('Stream')" keyed wire:model.live="streamId" :placeholder="__('All streams')"
                        :options="$streams" :helper="__('Shows the core subjects and the optional ones this stream’s students chose.')" />
                </div>
            @endif
            <div class="{{ $span }}" wire:key="exam-pick-{{ $target }}-{{ $classId }}">
                {{-- No "All exams" (owner, 2026-12-14): the class's first exam is
                     picked, and its subjects are the class's - every other exam
                     uses them unless changed for that exam. --}}
                <x-form.select name="target" :label="__('Subjects for')" keyed wire:model.live="target" :placeholder="__('Select exam')"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name])->all()" />
            </div>
        </section>

        @if ($class && $target !== '' && $rows->isEmpty() && $stream)
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-6">
                <p class="text-body text-ink-soft">
                    {{ __('No subject of :class is taken by the :stream students here. Pick All streams to see every subject.', ['class' => $class->name, 'stream' => $stream]) }}
                </p>
            </div>
        @elseif ($class && $target !== '' && $rows->isEmpty())
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-6">
                <p class="text-body text-ink-soft">
                    {{ __('No subject in :class is ticked for Exams. Tick “Exams and marks entry” on a subject, and make sure the class runs it.', ['class' => $class->name]) }}
                </p>
                <a href="{{ route('settings.subjects') }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Go to Subjects') }}</a>
            </div>
        @elseif ($class && $target !== '')
            <x-card :lift="false" :title="$class->name" tone="raised" accent="copper">
                {{-- Every exam looks the same here (owner, 2026-12-14): its marks,
                     and a note only when it keeps its own subjects. --}}
                @if ($isOwn)
                    <div class="mb-3 flex flex-wrap items-center justify-between gap-3 border-l-[3px] border-l-copper bg-surface-alt px-4 py-3">
                        <p class="min-w-0 text-sm text-ink-soft">{{ __('This exam has its own subjects, not the class’s. Changes to the class’s subjects do not touch it.') }}</p>
                        @if ($exam && $canAdd && $canDelete)
                            <x-button size="sm" variant="ghost" wire:click="askClassList({{ $exam->id }})">{{ __('Use class subjects') }}</x-button>
                        @endif
                    </div>
                @endif

                @if ($parts->isNotEmpty())
                    <p class="-mt-2 mb-3 text-sm leading-6 text-ink-muted">
                        {{ __('Every subject of :class is marked out of :total — :parts — unless it has its own marks split below.', [
                            'class' => $class->name,
                            'total' => $parts->sum('marks'),
                            'parts' => $parts->where('marks', '>', 0)->map(fn ($p) => $p->title.' '.$p->marks)->join(' + '),
                        ]) }}
                    </p>
                @else
                    <div class="mb-4 flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-4">
                        <p class="text-body text-ink-soft">
                            {{ __(':class has no marks distribution for :exam yet. Subjects can still go in.', ['class' => $class->name, 'exam' => $exam->name]) }}
                        </p>
                        @can('exams.marks')
                            <a href="{{ route('exams.marks', ['exam' => $exam->id]) }}" wire:navigate class="t-label text-copper-text underline underline-offset-4">{{ __('Set the marks distribution') }}</a>
                        @endcan
                    </div>
                @endif

                <div class="mb-6 flex flex-col gap-3">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        {{-- Counted over the subjects shown: a section shows only its own. --}}
                        @php $ticked = $rows->filter(fn ($r) => array_key_exists($r['subject']->id, $orders))->count(); @endphp
                        <p class="text-sm text-ink-muted">
                            {{ ! $canAdd && ! $ticked
                                ? __('None of the :total subjects of :class is ticked yet.', ['total' => $rows->count(), 'class' => $class->name])
                                : trans_choice('{0}None of the :total subjects of :class is ticked yet — tick the ones that are.|{1}1 of :total subjects is ticked for :class.|[2,*]:count of :total subjects are ticked for :class.', $ticked, ['count' => $ticked, 'total' => $rows->count(), 'class' => $class->name]) }}
                            @if ($canEdit && $ticked > 1)
                                <span class="block">{{ __('Drag a subject by its handle, or type its order number, to change the order.') }}</span>
                            @endif
                            {{-- Pass marks are the subject's, never typed here (owner, 2026-09-30). --}}
                            <span class="block">
                                {{ __('Pass marks come from Settings → Subjects.') }}
                                @can('subjects.manage')
                                    <a href="{{ route('settings.subjects') }}" wire:navigate class="text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Change them there') }}</a>
                                @endcan
                            </span>
                        </p>
                        <div class="flex flex-wrap gap-3">
                            @if ($canAdd && count($orders) < $rows->count())
                                <x-button size="sm" wire:click="selectAll" wire:loading.attr="disabled">{{ __('Select all subjects') }}</x-button>
                            @endif
                            @if (! $isOwn && $canAdd && $canEdit && count($orders) && $classes->count() > 1)
                                <x-button size="sm" variant="ghost" wire:click="$toggle('copyOpen')" :active="$copyOpen">{{ __('Copy to other classes') }}</x-button>
                            @endif
                        </div>
                    </div>

                    @if (! $isOwn && $copyOpen && $canAdd && $canEdit)
                        <div class="flex flex-col gap-4 border-l-[3px] border-l-copper bg-surface-sunk p-4 sm:p-5">
                            <p class="t-overline text-ink">{{ __('Copy :class’s subjects and their order to', ['class' => $class->name]) }}</p>
                            <div class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-4 xl:grid-cols-6">
                                @foreach ($classes->reject(fn ($o) => $o->id === $class->id) as $o)
                                    <label class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                        <input type="checkbox" value="{{ $o->id }}" wire:model="copyTo" class="h-4 w-4 shrink-0 accent-copper" />
                                        {{ $o->name }}
                                    </label>
                                @endforeach
                            </div>
                            <div class="flex flex-wrap gap-3">
                                <x-button size="sm" wire:click="copy" wire:loading.attr="disabled">{{ __('Copy') }}</x-button>
                                <x-button size="sm" variant="ghost" wire:click="$set('copyOpen', false)">{{ __('Cancel') }}</x-button>
                            </div>
                        </div>
                    @endif
                </div>

                {{-- A row a subject: the tick, its order number, its name, and
                     its pass marks - theory and practical apart, shown from
                     Settings -> Subjects and never typed here (owner,
                     2026-09-30). Rows come in marksheet order - the numbered
                     papers first. --}}
                <div class="-mx-6 -mb-6 overflow-x-auto" wire:key="papers-{{ $target }}-{{ $classId }}-{{ $version }}">
                    <table class="w-full border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline w-24 py-3 pr-3 pl-6 font-medium whitespace-nowrap text-ink-muted">{{ __('In exam') }}</th>
                                <th class="t-overline w-36 px-3 py-3 font-medium text-ink-muted">{{ __('Order') }}</th>
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Subject') }}</th>
                                @if ($exam)
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Marks split') }}</th>
                                @endif
                                <th class="t-overline w-36 px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Theory pass') }}</th>
                                <th class="t-overline w-36 py-3 pr-6 pl-3 font-medium whitespace-nowrap text-ink-muted">
                                    {{ __('Practical pass') }}
                                </th>
                            </tr>
                        </thead>
                        {{-- Drag a ticked row by its handle to move it (owner, 2026-12-05):
                             the ticked rows shown, in their new order, go to reorder(). --}}
                        <tbody x-data="{
                            dragId: null,
                            overId: null,
                            start(e, id) {
                                this.dragId = id;
                                e.dataTransfer.effectAllowed = 'move';
                                e.dataTransfer.setData('text/plain', String(id));
                            },
                            over(e, id) {
                                if (this.dragId === null) return;
                                e.preventDefault();
                                e.dataTransfer.dropEffect = 'move';
                                this.overId = id;
                            },
                            drop(e, id) {
                                e.preventDefault();
                                const moved = this.dragId;
                                this.end();
                                if (moved === null || moved === id) return;
                                const ids = [...$el.querySelectorAll('[data-drag-id]')].map((row) => Number(row.dataset.dragId));
                                const from = ids.indexOf(moved);
                                const target = ids.indexOf(id);
                                ids.splice(from, 1);
                                ids.splice(ids.indexOf(id) + (from < target ? 1 : 0), 0, moved);
                                $wire.reorder(ids);
                            },
                            end() {
                                this.dragId = null;
                                this.overId = null;
                                $el.querySelectorAll('[data-drag-id]').forEach((row) => row.draggable = false);
                            },
                        }">
                            @foreach ($rows as $row)
                                @php
                                    $subject = $row['subject'];
                                    $id = $subject->id;
                                    $in = array_key_exists($id, $orders);
                                    $problem = $errors->first("orders.{$id}");
                                    $decides = $subject->decidesPass();
                                    // What the subject is examined in: a part it has no exam in shows nothing.
                                    $theory = $subject->theoryPassMarks();
                                    $practical = $subject->practicalPassMark();
                                @endphp

                                <tr wire:key="paper-{{ $id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk/60' => ! $in])
                                    @if ($in && $canEdit)
                                        data-drag-id="{{ $id }}"
                                        x-on:dragstart="start($event, {{ $id }})"
                                        x-on:dragover="over($event, {{ $id }})"
                                        x-on:dragleave="overId === {{ $id }} && (overId = null)"
                                        x-on:drop="drop($event, {{ $id }})"
                                        x-on:dragend="end()"
                                        x-bind:class="{ 'opacity-50': dragId === {{ $id }}, 'bg-surface-tint ring-2 ring-inset ring-copper': overId === {{ $id }} && dragId !== {{ $id }} }"
                                    @endif>
                                    <td class="py-3 pr-3 pl-6 align-top" data-label="{{ __('In exam') }}">
                                        {{-- Ticking needs Add, unticking needs Delete. --}}
                                        <input type="checkbox" class="mt-1 h-5 w-5 accent-copper disabled:cursor-not-allowed disabled:opacity-60" @checked($in)
                                            @if ($in ? $canDelete : $canAdd) wire:click="toggle({{ $id }})" @else disabled @endif
                                            aria-label="{{ __(':subject is in this exam', ['subject' => $subject->name]) }}" />
                                    </td>

                                    <td class="px-3 py-3 align-top" data-label="{{ __('Order') }}">
                                        @if (! $in)
                                            <span class="text-sm text-ink-muted">—</span>
                                        @elseif ($canEdit)
                                            <div class="flex items-center gap-2">
                                            {{-- The handle: pressing it lets the row be dragged. --}}
                                            <button type="button"
                                                class="flex h-9 w-6 shrink-0 cursor-grab items-center justify-center text-ink-muted hover:text-copper active:cursor-grabbing"
                                                x-on:mousedown="$el.closest('tr').draggable = true"
                                                x-on:mouseup="$el.closest('tr').draggable = false"
                                                title="{{ __('Drag to move') }}"
                                                aria-label="{{ __('Drag to move :subject', ['subject' => $subject->name]) }}">
                                                <svg viewBox="0 0 10 16" class="h-4 w-2.5" fill="currentColor" aria-hidden="true">
                                                    <circle cx="2" cy="2" r="1.5" /><circle cx="8" cy="2" r="1.5" />
                                                    <circle cx="2" cy="8" r="1.5" /><circle cx="8" cy="8" r="1.5" />
                                                    <circle cx="2" cy="14" r="1.5" /><circle cx="8" cy="14" r="1.5" />
                                                </svg>
                                            </button>
                                            <input type="number" min="1" max="99" inputmode="numeric"
                                                wire:model="orders.{{ $id }}"
                                                wire:change="saveOrder({{ $id }})"
                                                x-on:keydown.enter.prevent="$event.target.blur()"
                                                placeholder="—"
                                                aria-label="{{ __('Order of :subject on the marksheet', ['subject' => $subject->name]) }}"
                                                @class(['u-input w-20 py-1.5 text-body', 'border-error' => $problem]) />
                                            </div>
                                        @else
                                            <span class="t-num text-ink">{{ ($orders[$id] ?? '') !== '' ? $orders[$id] : '—' }}</span>
                                        @endif
                                    </td>

                                    <td class="px-3 py-3 align-top" data-cell="identity">
                                        <span @class(['block font-medium', 'text-ink' => $in, 'text-ink-muted' => ! $in])>{{ $subject->name }}</span>
                                        <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">
                                            {{ $subject->tag() }} · {{ $subject->resultLabel() }}@if ($subject->pivot?->is_optional) · {{ __('Optional') }}@endif
                                        </span>
                                        @if ($problem)
                                            <span class="mt-1 block text-sm leading-5 text-error" role="alert">{{ $problem }}</span>
                                        @elseif (isset($saved[$id]))
                                            <span class="mt-1 block text-sm text-success">{{ __('Saved :time', ['time' => $saved[$id]]) }}</span>
                                        @elseif (! $in)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('Not in this exam') }}</span>
                                        @endif
                                    </td>

                                    @if ($exam)
                                    {{-- What the subject is marked out of: the class's split, or its own. --}}
                                    <td class="px-3 py-3 align-top" data-label="{{ __('Marks split') }}">
                                        @if (! $in || ! $row['paper'] || $subject->isGraded() || $parts->isEmpty())
                                            <span class="text-sm text-ink-muted">{{ $subject->isGraded() && $in ? __('Graded') : '—' }}</span>
                                        @else
                                            @php
                                                $values = array_filter($row['paper']->marksFor($parts));
                                                $ownSplit = ($row['paper']->marks ?? []) !== [];
                                            @endphp
                                            <span class="block text-sm text-ink">
                                                {{ $ownSplit
                                                    ? $parts->filter(fn ($p) => isset($values[$p->id]))->map(fn ($p) => $p->title.' '.$values[$p->id])->join(' + ').' = '.array_sum($values)
                                                    : __('As the class · out of :n', ['n' => array_sum($values)]) }}
                                            </span>
                                            @if ($canEdit)
                                                <button type="button" wire:click="openSplit({{ $id }})" class="t-label mt-1 text-sm text-copper-text hover:text-copper">
                                                    {{ $ownSplit ? __('Change') : __('Give it its own') }} ›
                                                </button>
                                            @endif
                                        @endif
                                    </td>
                                    @endif

                                    {{-- The subject's own pass marks, read from Settings -> Subjects. --}}
                                    @foreach ([[__('Theory pass'), $theory, $subject->hasTheory(), 'px-3'], [__('Practical pass'), $practical, $subject->hasPractical(), 'pr-6 pl-3']] as [$passLabel, $passMarks, $examined, $pad])
                                        <td class="py-3 align-top {{ $pad }}" data-label="{{ $passLabel }}">
                                            @if (! $in)
                                                <span class="text-sm text-ink-muted">—</span>
                                            @elseif (! $decides)
                                                @if ($loop->first)
                                                    <span class="text-sm text-ink-muted">{{ $subject->isGraded() ? __('Graded') : __('No pass mark') }}</span>
                                                @endif
                                            @elseif (! $examined)
                                                <span class="text-sm text-ink-muted">{{ __('Not examined') }}</span>
                                            @elseif ($passMarks === null)
                                                <span class="text-sm text-ink-muted">{{ __('Not set') }}</span>
                                            @else
                                                <span class="t-num text-ink">{{ $passMarks }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-card>
        @else
            {{-- Nothing until a class is picked (owner, 2026-12-14). --}}
            <div class="flex flex-col items-start gap-2 border border-dashed border-line bg-surface-raised px-5 py-10">
                <p class="text-body text-ink-muted">{{ $class ? __('Select an exam above to see its subjects.') : __('Choose a class above to see its subjects.') }}</p>
            </div>
        @endif


        {{-- Putting an exam back on the class's subjects: the app's own box. --}}
        @if ($classListExam && $class)
            <x-confirm
                :title="__('Use class subjects?')"
                :body="__('Make the subjects of :exam the same as :class? Subjects not ticked here leave that exam.', ['exam' => $classListExam->name, 'class' => $class->name])"
                :confirm="__('Use class subjects')"
                action="useClassList({{ $classListExam->id }})"
                cancel="$set('classListExamId', null)"
                variant="primary" />
        @endif

        {{-- One subject's own marks split: the class's parts with this
             subject's number in each (0 leaves it out), and parts only this
             subject has. --}}
        @if ($split && $splitSubject)
            <x-drawer wire:key="subject-split" close="closeSplit" :label="__('Marks split of :subject', ['subject' => $splitSubject->fullLabel()])">
                <x-slot:header>
                    <p class="t-overline text-ink-muted">{{ $exam->name }} · {{ $class->name }}</p>
                    <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Marks split of :subject', ['subject' => $splitSubject->fullLabel()]) }}</h2>
                </x-slot:header>

                <div class="flex flex-col gap-6">
                    <p class="text-body text-ink-soft">{{ __('Type what this subject is out of in each part. 0 leaves a part out of this subject. Other subjects keep the class’s split.') }}</p>

                    @if ($split['locked'])
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ $split['locked'] }}</p>
                    @endif

                    @error('split')
                        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
                    @enderror

                    <table class="w-full border-collapse text-body">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Part') }}</th>
                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('The class') }}</th>
                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ $splitSubject->name }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($split['parts'] as $part)
                                <tr wire:key="split-{{ $part['id'] }}" class="border-b border-line-soft">
                                    <td class="px-3 py-2 text-ink">{{ $part['title'] }}</td>
                                    <td class="t-num px-3 py-2 text-ink-muted">{{ $part['class'] ?: __('only some subjects') }}</td>
                                    <td class="px-3 py-2">
                                        <input type="number" min="0" max="999" inputmode="numeric" wire:model.live.debounce.300ms="splitMarks.{{ $part['id'] }}"
                                            aria-label="{{ __(':subject out of, in :part', ['subject' => $splitSubject->name, 'part' => $part['title']]) }}"
                                            class="u-input t-num w-24 py-1.5" @disabled($split['locked']) />
                                    </td>
                                </tr>
                            @endforeach
                            @foreach ($splitAdd as $code => $addMarks)
                                <tr wire:key="split-add-{{ $code }}" class="border-b border-line-soft bg-surface-tint">
                                    <td class="px-3 py-2 text-ink">{{ $partLabels[$code] ?? $code }} <span class="text-sm text-ink-muted">· {{ __('new, this subject only') }}</span></td>
                                    <td class="t-num px-3 py-2 text-ink-muted">—</td>
                                    <td class="px-3 py-2">
                                        <span class="flex items-center gap-2">
                                            <input type="number" min="1" max="999" inputmode="numeric" wire:model.live.debounce.300ms="splitAdd.{{ $code }}"
                                                aria-label="{{ __(':subject out of, in :part', ['subject' => $splitSubject->name, 'part' => $partLabels[$code] ?? $code]) }}"
                                                class="u-input t-num w-24 py-1.5" />
                                            <x-button size="sm" variant="ghost-danger" wire:click="removeSplitPart(@js($code))" aria-label="{{ __('Remove :part', ['part' => $partLabels[$code] ?? $code]) }}">✕</x-button>
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td class="t-overline px-3 py-2 text-ink-muted">{{ __('Total') }}</td>
                                <td class="t-num px-3 py-2 text-ink-muted">{{ collect($split['parts'])->sum('class') }}</td>
                                <td class="t-num px-3 py-2 font-medium text-ink">{{ collect($splitMarks)->sum(fn ($v) => (int) $v) + collect($splitAdd)->sum(fn ($v) => (int) $v) }}</td>
                            </tr>
                        </tfoot>
                    </table>

                    @unless ($split['locked'])
                        {{-- A part the class does not have: Theory, Practical. --}}
                        <div class="flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:items-end">
                            <div class="sm:w-64">
                                <x-form.select name="newPart" :label="__('Add a part for this subject only')" :placeholder="__('Pick a part')" keyed
                                    wire:model="newPart" :options="$newPartOptions" />
                            </div>
                            <div class="sm:w-32">
                                <x-form.field name="newMarks" :label="__('Out of')" inputmode="numeric" wire:model="newMarks" />
                            </div>
                            <x-button variant="ghost" wire:click="addSplitPart">{{ __('Add') }}</x-button>
                        </div>
                        <p class="-mt-3 text-sm text-ink-muted">
                            {{ __('Not in the list? Add it under Settings → Lists → Marks distribution types.') }}
                        </p>
                    @endunless
                </div>

                <x-slot:footer>
                    @unless ($split['locked'])
                        <x-button wire:click="saveSplit" wire:loading.attr="disabled">{{ __('Save') }}</x-button>
                        @if ($split['own'])
                            <x-button variant="ghost" wire:click="resetSplit">{{ __('Use the class’s split') }}</x-button>
                        @endif
                    @endunless
                    <x-button variant="ghost" wire:click="closeSplit">{{ __('Cancel') }}</x-button>
                </x-slot:footer>
            </x-drawer>
        @endif
    @endif
</div>
