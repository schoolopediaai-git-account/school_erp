@php
    // Part colours in a fixed order - the part's name always sits beside its
    // colour, so nothing is told by colour alone.
    $swatches = ['bg-copper', 'bg-stone', 'bg-amber', 'bg-ink-soft', 'bg-copper-deep', 'bg-stone-deep'];
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Exam setup')"
        :subtitle="__('Choose the exams and classes, then type how the marks are divided — Theory 80 + Practical 20, say.')"
    />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('No exams this session yet. Add one on Exams, then set its marks here.') }}</p>
            <x-button size="sm" :href="route('exams.index')" wire:navigate>{{ __('Go to Exams') }}</x-button>
        </div>
    @else
        @if ($exam)
            {{-- The form on the left, every exam and class in one list on the
                 right. A class whose marks are being entered keeps its parts. --}}
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 xl:items-start lg:gap-x-(--gutter)">

                {{-- ------------------------------------------------- form --}}
                @if ($canEdit)
                    <x-card :lift="false" tone="raised" accent="amber" class="min-w-0 lg:col-span-12 xl:col-span-4"
                        :title="$classId ? __('Edit marks distribution') : __('Add marks distribution')">
                        <div class="flex flex-col gap-5">

                            {{-- Which exams. --}}
                            <div class="flex flex-col gap-2" role="group" aria-labelledby="split-exams-label">
                                <p id="split-exams-label" class="t-overline text-ink-muted">{{ __('Exams') }} <span class="text-error" aria-hidden="true">*</span></p>
                                <div class="grid grid-cols-2 gap-x-4 gap-y-2">
                                    @foreach ($exams as $one)
                                        <label wire:key="split-exam-{{ $one->id }}" class="flex cursor-pointer items-center gap-2 text-body text-ink">
                                            <input type="checkbox" value="{{ $one->id }}" wire:model.live="examIds" class="h-4 w-4 shrink-0 accent-copper" />
                                            <span class="min-w-0 break-words">{{ $one->name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('exams')
                                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            {{-- Which classes. --}}
                            <div class="flex flex-col gap-2" role="group" aria-labelledby="split-classes-label">
                                <div class="flex flex-wrap items-baseline justify-between gap-3">
                                    <p id="split-classes-label" class="t-overline text-ink-muted">{{ __('Classes') }} <span class="text-error" aria-hidden="true">*</span></p>
                                    <span class="flex gap-4">
                                        <button type="button" wire:click="allClasses(true)" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('All') }}</button>
                                        <button type="button" wire:click="tickUnset" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Not set') }}</button>
                                        <button type="button" wire:click="allClasses(false)" class="t-label text-ink-muted transition-colors hover:text-ink">{{ __('None') }}</button>
                                    </span>
                                </div>
                                <div class="grid grid-cols-2 gap-x-4 gap-y-2">
                                    @foreach ($classes as $one)
                                        @php $hasMarks = in_array($one->id, $markedInPicked, true); @endphp
                                        <label wire:key="split-class-{{ $one->id }}" @class([
                                            'flex items-center gap-2 text-body',
                                            'cursor-pointer text-ink' => ! $hasMarks,
                                            'cursor-not-allowed text-ink-muted' => $hasMarks,
                                        ]) @if ($hasMarks) title="{{ __('Marks are already entered for :class', ['class' => $one->name]) }}" @endif>
                                            <input type="checkbox" value="{{ $one->id }}" wire:model.live="classIds" @disabled($hasMarks && ! in_array((string) $one->id, $classIds, true))
                                                class="h-4 w-4 shrink-0 accent-copper disabled:cursor-not-allowed" />
                                            <span class="truncate">{{ $one->name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                                @error('classes')
                                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                                @enderror
                                @if (count($examIds) * count($classIds) > 1)
                                    <p class="text-sm text-ink-muted">{{ __('Saved for every ticked exam and class. Marks already set there are replaced.') }}</p>
                                @endif
                            </div>

                            {{-- Exam marks only: pass marks are each subject's, on
                                 Settings -> Subjects (owner, 2026-09-30). --}}
                            <div class="flex flex-col gap-3 border-t border-line-soft pt-5">
                                <x-form.field name="outOf" wire:model.live.debounce.400ms="outOf" :label="__('Exam marks')" inputmode="numeric"
                                    :placeholder="(string) $total" :helper="__('Optional — the parts must add up to it')" />
                                <p class="text-sm text-ink-muted">{{ __('Pass marks are each subject’s, set on Settings → Subjects.') }}</p>
                            </div>

                            {{-- ------------------------------- the parts --}}
                            <div class="flex flex-col border-t border-line-soft pt-5">
                                {{-- Each part is a type from the school's list, linked by id;
                                     the type says how it is counted. --}}
                                <div class="flex items-baseline justify-between gap-3 pb-3">
                                    <p class="text-sm text-ink-muted">{{ __('Pick each part from the list — “+ Add” under the last one for a new type.') }}</p>
                                    @can('settings.lists')
                                        <a href="{{ route('settings.lists', ['type' => 'mark_part']) }}" wire:navigate class="t-label shrink-0 text-copper-text hover:text-copper">{{ __('Manage types') }}</a>
                                    @endcan
                                </div>
                                <div class="grid grid-cols-[minmax(0,1fr)_5.5rem_2.75rem] gap-3 border-b border-line pb-2" aria-hidden="true">
                                    <span class="t-overline text-ink-muted">{{ __('Type') }}</span>
                                    <span class="t-overline text-ink-muted">{{ __('Marks') }}</span>
                                    <span></span>
                                </div>

                                @foreach ($rows as $i => $row)
                                    <div wire:key="part-{{ $version }}-{{ $i }}" class="flex flex-col gap-2 border-b border-line-soft py-3">
                                        <div class="grid grid-cols-[minmax(0,1fr)_5.5rem_2.75rem] items-start gap-3">
                                            <div class="min-w-0" wire:key="part-type-{{ $version }}-{{ $i }}">
                                                <x-form.select lookup="mark_part" :quick-add="$loop->last" :name="'rows.'.$i.'.part'" wire:model.live="rows.{{ $i }}.part"
                                                    :label="__('Type of part :n', ['n' => $i + 1])" hide-label keyed
                                                    :placeholder="__('Choose a type')" :options="$partTypes" />
                                                @if (($countedAs[$row['part'] ?? ''] ?? null) && ($row['source'] ?? '') !== 'CARRIED')
                                                    <span class="mt-1 block text-sm text-ink-muted">{{ $countedAs[$row['part']] }}</span>
                                                @endif
                                                @if (trim((string) ($row['marks'] ?? '')) === '0')
                                                    <span class="mt-1 block text-sm text-ink-muted">{{ __('0 — only the subjects given their own marks on Exam subjects have it.') }}</span>
                                                @endif
                                            </div>
                                            <input type="number" min="0" max="999" inputmode="numeric"
                                                wire:model.live.debounce.400ms="rows.{{ $i }}.marks"
                                                placeholder="0"
                                                aria-label="{{ __('Marks for part :n', ['n' => $i + 1]) }}"
                                                @class(['u-input py-2 text-body', 'border-error' => $errors->has("rows.$i.marks")]) />
                                            @if (count($rows) > 1)
                                                <x-button size="sm" variant="ghost-danger" wire:click="removeRow({{ $i }})" class="w-11 justify-center px-0"
                                                    aria-label="{{ __('Remove :part', ['part' => $row['title'] ?: __('part :n', ['n' => $i + 1])]) }}">✕</x-button>
                                            @endif
                                        </div>

                                        @if (($row['source'] ?? '') === 'CARRIED')
                                            <div class="flex flex-col gap-3 bg-surface-sunk p-3">
                                                @if ($tests->isEmpty())
                                                    <p class="text-sm text-ink-soft">{{ __('The ticked classes have not all sat another exam this session.') }}</p>
                                                @else
                                                    <p class="text-sm text-ink-soft">{{ __('Take the marks from') }}</p>
                                                    <div class="flex flex-wrap gap-2">
                                                        @foreach ($tests as $test)
                                                            @php $on = in_array((string) $test->id, $row['from'] ?? [], true); @endphp
                                                            <label wire:key="test-{{ $i }}-{{ $test->id }}" @class([
                                                                'flex cursor-pointer items-center gap-2 border px-3 py-1.5 text-body transition-colors',
                                                                'border-copper bg-surface-tint text-ink' => $on,
                                                                'border-line bg-surface-raised text-ink-soft hover:border-line-strong' => ! $on,
                                                            ])>
                                                                <input type="checkbox" value="{{ $test->id }}" wire:model.live="rows.{{ $i }}.from" class="h-4 w-4 accent-copper" />
                                                                {{ $test->name }}
                                                            </label>
                                                        @endforeach
                                                    </div>
                                                    @if (count($row['from'] ?? []) > 1)
                                                        <label class="flex flex-wrap items-center gap-2 text-sm text-ink-soft">
                                                            {{ __('Count the best') }}
                                                            <input type="number" min="1" max="{{ count($row['from']) }}" inputmode="numeric"
                                                                wire:model.blur="rows.{{ $i }}.best_of" placeholder="{{ count($row['from']) }}"
                                                                @class(['u-input w-14 py-1 text-body', 'border-error' => $errors->has("rows.$i.best_of")]) />
                                                            {{ __('of :count, averaged', ['count' => count($row['from'])]) }}
                                                        </label>
                                                    @endif
                                                    <x-form.checkbox name="rows.{{ $i }}.typed_in_part" wire:key="typed-in-part-{{ $i }}"
                                                        :label="__('Tests’ marks are typed in this part')"
                                                        :helper="__('The tests are then not listed on their own for this class: their marks are typed here, in Marks entry and the Marks register.')"
                                                        wire:model="rows.{{ $i }}.typed_in_part" />
                                                @endif
                                            </div>
                                        @endif

                                        @if ($problem = $errors->first("rows.$i.*"))
                                            <p class="text-sm text-error" role="alert">{{ $problem }}</p>
                                        @endif
                                    </div>
                                @endforeach

                                @error('rows')
                                    <p class="pt-2 text-sm text-error" role="alert">{{ $message }}</p>
                                @enderror

                                <div class="flex items-center justify-between gap-3 pt-3">
                                    @if (count($rows) < 12)
                                        <x-button size="sm" variant="ghost" wire:click="addRow">{{ __('+ Add a part') }}</x-button>
                                    @else
                                        <span></span>
                                    @endif
                                    @php $mismatch = trim($outOf) !== '' && (int) $outOf !== $total; @endphp
                                    <p class="text-body text-ink-soft">
                                        {{ __('Total') }}
                                        <span @class(['t-num text-figure-sm leading-none font-medium', 'text-ink' => ! $mismatch, 'text-error' => $mismatch])>{{ $total }}</span>
                                        @if (trim($outOf) !== '')
                                            <span class="t-num text-ink-muted">/ {{ $outOf }}</span>
                                        @endif
                                    </p>
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-3 border-t border-line pt-5">
                                <x-button wire:click="save" wire:loading.attr="disabled">{{ __('Save marks') }}</x-button>
                                @if ($unsaved)
                                    <x-button variant="ghost" wire:click="fresh">{{ __('Cancel') }}</x-button>
                                @endif
                            </div>
                        </div>
                    </x-card>
                @endif

                {{-- ------------------------------------------------- list --}}
                <x-card :lift="false" tone="raised" accent="copper" :class="'min-w-0 '.($canEdit ? 'lg:col-span-12 xl:col-span-8' : 'lg:col-span-12')" :title="__('Exam list')">
                    {{-- Copy one class's split to others (owner, 2026-09-30), as
                         Exam subjects copies its subjects. --}}
                    @php
                        $copyGroup = $copyFrom ? $groups->firstWhere('exam.id', $copyExam) : null;
                        $copyRow = $copyGroup ? $copyGroup['rows']->first(fn ($r) => $r['class']->id === $copyFrom) : null;
                    @endphp
                    @if ($copyRow && $canEdit)
                        <div class="-mt-2 mb-6 flex flex-col gap-4 border-l-[3px] border-l-copper bg-surface-sunk p-4 sm:p-5" wire:key="copy-{{ $copyExam }}-{{ $copyFrom }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-3">
                                <p class="t-overline text-ink">{{ __('Copy :class’s marks distribution to', ['class' => $copyRow['class']->name]).' · '.$copyGroup['exam']->name }}</p>
                                <button type="button" wire:click="copyToUnset" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Every class not set') }}</button>
                            </div>
                            <p class="text-sm text-ink-muted">
                                {{ $copyRow['parts']->map(fn ($p) => $p->title.' '.$p->marks)->join(' · ') }} — {{ __('out of :n', ['n' => $copyRow['total']]) }}.
                                {{ __('A class that is already set gets this instead.') }}
                            </p>
                            <div class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2 xl:grid-cols-3">
                                @foreach ($copyGroup['rows']->reject(fn ($o) => $o['class']->id === $copyFrom) as $o)
                                    @php $locked = in_array($o['class']->id, $copyGroup['marked'], true); @endphp
                                    <label @class(['flex items-center gap-2 text-body', 'cursor-pointer text-ink' => ! $locked, 'text-ink-muted' => $locked])
                                        @if ($locked) title="{{ __('Marks are being entered for :class', ['class' => $o['class']->name]) }}" @endif>
                                        <input type="checkbox" value="{{ $o['class']->id }}" wire:model="copyTo" @disabled($locked) class="h-4 w-4 shrink-0 accent-copper disabled:opacity-50" />
                                        {{ $o['class']->name }}
                                        @if ($o['parts']->isNotEmpty() && ! $locked)<span class="text-sm text-ink-muted">·&nbsp;{{ __('set') }}</span>@endif
                                    </label>
                                @endforeach
                            </div>
                            @error('classes')
                                <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                            @enderror
                            <div class="flex flex-wrap gap-3">
                                <x-button size="sm" wire:click="copy" wire:loading.attr="disabled">{{ __('Copy') }}</x-button>
                                <x-button size="sm" variant="ghost" wire:click="cancelCopy">{{ __('Cancel') }}</x-button>
                            </div>
                        </div>
                    @endif

                    @if ($exams->count() > 1)
                        <div class="mb-4 grid grid-cols-1 lg:grid-cols-12"><div class="lg:col-span-5">
                            <x-form.select name="listExam" :label="__('Show')" keyed wire:model.live="listExam"
                                :options="['all' => __('All exams')] + $exams->mapWithKeys(fn ($e) => [$e->id => $e->name])->all()" />
                        </div></div>
                    @endif

                    @php
                        $listed = $groups->filter(fn ($g) => $listExam === 'all' || $g['exam']->id === (int) $listExam)
                            ->flatMap(fn ($g) => $g['rows']->map(fn ($row) => $row + ['exam' => $g['exam'], 'marked' => in_array($row['class']->id, $g['marked'], true), 'of' => $g['rows']->count()]));
                    @endphp
                    <div class="-mx-6 -mb-6 overflow-x-auto">
                        <table class="w-full border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline py-3 pr-3 pl-6 font-medium text-ink-muted">{{ __('Exam') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Total') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Marks distribution') }}</th>
                                    <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                                    <th class="t-overline py-3 pr-6 pl-3 text-right font-medium text-ink-muted">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($listed as $row)
                                    @php
                                        $set = $row['parts']->isNotEmpty();
                                        $rowExam = $row['exam']->id;
                                        $current = $classId === $row['class']->id && $examId === $rowExam;
                                        $hasMarks = $row['marked'];
                                        $opens = $canEdit && ! $hasMarks;
                                    @endphp
                                    {{-- A click anywhere on the row opens that class in the form -
                                         the same as its Edit / Set, and as locked while another
                                         split is being entered. Enter or Space from the keyboard. --}}
                                    <tr wire:key="split-row-{{ $rowExam }}-{{ $row['class']->id }}"
                                        @if ($opens)
                                            x-on:click="$event.target.closest('[data-row-menu]') || $wire.edit({{ $row['class']->id }}, {{ $rowExam }})"
                                            x-on:keydown.enter.self.prevent="$wire.edit({{ $row['class']->id }}, {{ $rowExam }})"
                                            x-on:keydown.space.self.prevent="$wire.edit({{ $row['class']->id }}, {{ $rowExam }})"
                                            tabindex="0"
                                            aria-label="{{ __('Open :class in the form', ['class' => $row['class']->name]) }}"
                                        @endif
                                        @class([
                                            'u-row border-b border-line-soft last:border-0',
                                            'bg-surface-tint' => $current,
                                            'cursor-pointer hover:bg-surface-alt focus-visible:bg-surface-alt focus-visible:outline-none' => $opens && ! $current,
                                        ])>
                                        <td class="py-3 pr-3 pl-6 align-top text-ink" data-label="{{ __('Exam') }}">{{ $row['exam']->name }}</td>
                                        <td class="px-3 py-3 align-top font-medium whitespace-nowrap text-ink" data-cell="identity">{{ $row['class']->name }}</td>
                                        <td class="t-num px-3 py-3 align-top text-ink" data-label="{{ __('Total marks') }}">{{ $set ? $row['total'] : '—' }}</td>
                                        <td class="px-3 py-3 align-top" data-label="{{ __('Marks distribution') }}">
                                            @if ($set)
                                                <ul class="flex flex-col gap-1">
                                                    @foreach ($row['parts'] as $n => $part)
                                                        <li class="flex items-baseline gap-2 text-sm">
                                                            <span class="h-2.5 w-2.5 shrink-0 {{ $swatches[$n % count($swatches)] }}" aria-hidden="true"></span>
                                                            <span class="whitespace-nowrap text-ink">{{ $part->title }}</span>
                                                            <span class="t-num text-ink-muted">{{ $part->marks }}</span>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                                @if ($row['own'])
                                                    <p class="mt-1 text-sm text-ink-muted">{{ trans_choice('{1}1 subject marked differently|[2,*]:count subjects marked differently', $row['own'], ['count' => $row['own']]) }}</p>
                                                @endif
                                            @else
                                                <span class="text-sm text-ink-muted">{{ __('Nothing set yet') }}</span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-3 align-top" data-label="{{ __('Status') }}">
                                            <span @class([
                                                't-label px-2 py-1 whitespace-nowrap',
                                                'bg-success-fill text-success' => $set && ! $hasMarks,
                                                'bg-surface-sunk text-ink-soft' => $hasMarks,
                                                'bg-warning-fill text-warning' => ! $set && ! $hasMarks,
                                            ])>{{ $hasMarks ? __('Marks entered') : ($set ? __('Set') : __('Not set')) }}</span>
                                        </td>
                                        <td class="py-3 pr-6 pl-3 align-top" data-label="{{ __('Action') }}">
                                            {{-- Everything a row can do, in one menu (owner, 2026-12-04). --}}
                                            <div class="flex justify-end" data-row-menu>
                                                <x-row-actions menu :label="__('Actions')" :actions="[
                                                    $opens ? ['label' => $set ? __('Edit') : __('Set'), 'click' => 'edit('.$row['class']->id.', '.$rowExam.')', 'active' => $current] : null,
                                                    $canEdit && $set && $row['of'] > 1 ? ['label' => __('Copy'), 'click' => 'startCopy('.$row['class']->id.', '.$rowExam.')', 'active' => $copyFrom === $row['class']->id && $copyExam === $rowExam] : null,
                                                    $canClear && $set && ! $hasMarks ? ['label' => __('Clear'), 'click' => 'clear('.$row['class']->id.', '.$rowExam.')', 'danger' => true,
                                                        'confirm' => __('Clear the marks for :class? Any subject marked differently loses its own numbers too.', ['class' => $row['class']->name])] : null,
                                                    $canClear && ! $set && ! $hasMarks ? ['label' => __('Remove'), 'click' => 'remove('.$row['class']->id.', '.$rowExam.')', 'danger' => true,
                                                        'confirm' => __('Remove :class from :exam? Its subjects in this exam go too.', ['class' => $row['class']->name, 'exam' => $row['exam']->name])] : null,
                                                ]" />
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="px-6 py-6 text-body text-ink-muted">{{ __('No class yet. Tick the exams and classes, and save their marks.') }}</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </x-card>
            </div>

            @can('exams.papers')
                <p class="text-sm text-ink-muted">
                    {{ __('One subject marked differently — Physics 70 + 30, say?') }}
                    <a href="{{ route('exams.subjects', ['exam' => $exam->id]) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Change it on Exam subjects') }}</a>
                </p>
            @endcan

        @endif
    @endif
</div>
