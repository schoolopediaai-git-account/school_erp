{{--
 | Fee setup → Pick students, from the strip under the class fee chart (owner, 2026-10-13).
 |
 | A head for chosen students only (transport, hostel, bus) is never given by
 | class. This drawer lists a class's students with a tick against those who
 | already have it; Save gives it to the newly ticked and takes it off the
 | unticked, after a confirm that names the counts. Locked rows say why.
--}}
@php
    $rs = fn (float $amount) => \App\Livewire\Fees\FeeSetup::rupees($amount);
    $addCount = count($pending['add']);
    $removeCount = count($pending['remove']);
    $pendingCount = $addCount + $removeCount;
    $canChange = ! $readOnly && ($canAdd || $canDelete);
    $allOn = $free !== [] && array_diff($free, $tickedNow) === [];
@endphp
<div>
    <x-drawer wire:key="pick-students-drawer" close="close" :label="__('Pick students')">
        <x-slot:header>
            <p class="t-overline text-ink-muted">{{ __('Pick students') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="pick-head-name">{{ $summary['name'] ?? '' }}</h2>
            @if ($summary)
                <p class="pt-2 text-sm text-ink-soft" dusk="pick-head-terms">
                    @if ($summary['amount'] !== null)
                        <span class="t-num">{{ $rs((float) $summary['amount']) }}</span>
                        {{ $summary['charge_once'] ? __('one time') : __('per year') }}
                    @else
                        {{ __('No amount set') }}
                    @endif
                    · {{ $summary['plan'] ?? __('No due dates yet') }}
                    · {{ trans_choice('{0}nobody has it yet|{1}1 student has it|[2,*]:count students have it', $holders, ['count' => $holders]) }}
                </p>
                @unless ($summary['ready'])
                    <p class="t-overline mt-2 w-fit bg-warning-fill px-2 py-1 text-warning" dusk="pick-not-ready">{{ __('Not ready: :reason', ['reason' => $summary['not_ready_reason']]) }}</p>
                @endunless
            @endif
            <div class="mt-3">
                <x-button @click="$dispatch('guide-start', { id: 'pick-head-students' })" variant="ghost" size="sm" dusk="show-me-how-pick">{{ __('Show me how') }}</x-button>
            </div>
        </x-slot:header>

        {{-- Only its own button starts it, never the page's (PickHeadStudents::guideSteps). --}}
        <x-guide id="pick-head-students" :steps="$guide" :only="true" />

        @if ($readOnly)
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft" dusk="pick-read-only">
                {{ $sessionName
                    ? __('The :session session is closed. Its fees can no longer change.', ['session' => $sessionName])
                    : __('There is no session yet, so no fees can be given.') }}
            </p>
        @endif

        {{-- Step 1: class and section, two fields, never one. --}}
        <p class="t-overline -mb-4 text-copper-text">{{ __('1 · Pick the class and section') }}</p>
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-[repeat(2,minmax(0,12rem))_minmax(0,20rem)] sm:items-end sm:gap-6" data-guide="pick-find">
            <x-form.select
                name="class"
                :label="__('Class')"
                :options="$classes"
                keyed
                :placeholder="__('Pick a class')"
                wire:model.live="class"
                dusk="pick-class"
            />
            <x-form.select
                name="section"
                :label="__('Section')"
                :options="$sections"
                keyed
                :placeholder="$class ? __('All sections') : __('Pick a class first')"
                :disabled="! $class"
                wire:model.live="section"
                dusk="pick-section"
            />
            <div class="col-span-2 sm:col-span-1">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name or admission number')"
                    wire:model.live.debounce.300ms="search"
                    dusk="pick-search"
                />
            </div>
        </div>

        <p class="t-overline -mb-4 text-copper-text" data-guide="pick-tick">{{ __('2 · Tick the students who pay it') }}</p>

        @if (! $listing)
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="pick-guide">
                <p class="t-overline text-ink-muted">{{ __('Now, a class') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('Pick a class, or type a name. Its students are listed with a tick against everybody who already has this fee.') }}</p>
            </div>
        @elseif ($rows->isEmpty())
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="pick-empty">
                <p class="t-overline text-ink-muted">{{ __('No students found') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('Nobody matches. Pick another class or section, or change the search.') }}</p>
            </div>
        @else
            <div class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    @if ($canChange && $free !== [])
                        <label class="flex items-center gap-3" data-guide="pick-all">
                            <input type="checkbox" class="h-5 w-5 accent-copper md:h-4 md:w-4" @checked($allOn) wire:click="toggleAll" dusk="pick-all" />
                            <span class="t-label text-ink">{{ __('All') }}</span>
                        </label>
                    @else
                        <span></span>
                    @endif
                    <p class="t-overline text-ink-muted" wire:loading.remove wire:target="class,section,search" dusk="pick-count">
                        {{ trans_choice('{1}1 student|[2,*]:count students', $rows->count(), ['count' => $rows->count()]) }}
                    </p>
                    <p class="t-overline text-ink-muted" wire:loading wire:target="class,section,search">{{ __('Searching…') }}</p>
                </div>

                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-176 border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 3.5rem" dusk="pick-table">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-14 py-3 pr-2 pl-6"><span class="sr-only">{{ __('Has it') }}</span></th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Student') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Adm. no') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Class') }}</th>
                                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Roll') }}</th>
                                <th class="t-overline py-3 pr-6 pl-3 text-ink-muted">{{ __('This fee') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $row)
                                @php
                                    $student = $row['student'];
                                    $enrollment = $row['enrollment'];
                                    $id = (int) $student->id;
                                    $on = in_array($id, $tickedNow, true);
                                    $changeable = in_array($id, $free, true);
                                    $toAdd = $on && ! $row['has'];
                                    $toRemove = ! $on && $row['has'];
                                    $lockedWhy = null;
                                    if ($row['locked']) {
                                        $lockedWhy = match (true) {
                                            $row['via_group'] !== null => __('Came with the fee group “:group”', ['group' => $row['via_group']]),
                                            $row['via_price_list'] !== null => __('Charged on the old price list “:list”', ['list' => $row['via_price_list']]),
                                            (float) $row['paid'] > 0 => __('Paid :amount — refund to remove', ['amount' => $rs((float) $row['paid'])]),
                                            default => __('Money was taken on it — cannot be removed here'),
                                        };
                                    }
                                    $classLabel = collect([$enrollment?->schoolClass?->name, $enrollment?->section?->name])->filter();
                                @endphp
                                <tr
                                    wire:key="pick-{{ $id }}"
                                    @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-tint' => $toAdd || $toRemove])
                                    dusk="pick-row-{{ $id }}"
                                >
                                    <td class="w-14 py-3 pr-2 pl-6 align-top" style="border-bottom-width: 0" data-cell="identity">
                                        <label class="inline-flex items-center gap-3">
                                            @if ($changeable)
                                                <input type="checkbox" class="h-5 w-5 accent-copper md:h-4 md:w-4" value="{{ $id }}" wire:model.live="ticked" dusk="pick-tick-{{ $id }}" />
                                            @else
                                                <input type="checkbox" class="h-5 w-5 cursor-not-allowed accent-copper opacity-60 md:h-4 md:w-4" @checked($on) disabled
                                                    @if ($lockedWhy) aria-describedby="pick-why-{{ $id }}" @endif
                                                    dusk="pick-tick-{{ $id }}" />
                                            @endif
                                            <span class="sr-only">{{ __('Give :head to :name', ['head' => $summary['name'] ?? '', 'name' => $student->fullName()]) }}</span>
                                        </label>
                                    </td>
                                    <td class="px-3 py-3" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            <x-student-photo :student="$student" size="sm" />
                                            <span class="font-medium text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                        </span>
                                    </td>
                                    <td class="t-num px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Adm. no') }}">{{ $student->admission_no ?? '—' }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Class') }}">
                                        {{ $classLabel->isEmpty() ? '—' : $classLabel->first().($classLabel->count() > 1 ? ' ('.$classLabel->last().')' : '') }}
                                    </td>
                                    <td class="t-num px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Roll') }}">{{ $enrollment?->roll_no ?? '—' }}</td>
                                    <td class="py-3 pr-6 pl-3" data-label="{{ __('This fee') }}" dusk="pick-status-{{ $id }}">
                                        <span class="flex flex-col items-start gap-1">
                                            @if ($toAdd)
                                                <span class="t-overline bg-success-fill px-2 py-0.5 whitespace-nowrap text-success">{{ __('To add') }}</span>
                                            @elseif ($toRemove)
                                                <span class="t-overline bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ __('To remove') }}</span>
                                            @elseif ($row['has'])
                                                <span class="t-num text-ink">{{ __('Has it · :amount', ['amount' => $rs((float) ($row['amount'] ?? 0))]) }}</span>
                                            @else
                                                <span class="text-ink-muted" aria-label="{{ __('Does not have it') }}">—</span>
                                            @endif
                                            @if ($lockedWhy)
                                                <span class="inline-flex items-center gap-1 text-sm leading-5 text-ink-muted" id="pick-why-{{ $id }}" dusk="pick-locked-{{ $id }}">
                                                    <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="7" width="10" height="7" /><path d="M5 7V5a3 3 0 0 1 6 0v2" /></svg>
                                                    {{ $lockedWhy }}
                                                </span>
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <ul class="flex list-disc flex-col gap-1 pl-5 text-sm text-ink-muted" data-guide="pick-notes">
            <li>{{ __('This fee is never given by class. Only the students ticked here pay it.') }}</li>
            <li>{{ __('Taking it off reverses the unpaid charges. Once money is taken, refund it first.') }}</li>
            <li>{{ __('Students in other classes are not changed when you save.') }}</li>
        </ul>

        <x-slot:footer>
            <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p class="t-num text-body text-ink" dusk="pick-pending" aria-live="polite">
                    {{ trans_choice('{0}0 to add|{1}1 to add|[2,*]:count to add', $addCount, ['count' => $addCount]) }}
                    · {{ trans_choice('{0}0 to remove|{1}1 to remove|[2,*]:count to remove', $removeCount, ['count' => $removeCount]) }}
                </p>
                <div class="flex flex-wrap gap-3">
                    @if ($canChange && $pendingCount > 0)
                        <x-button variant="ghost" size="sm" wire:click="undo" dusk="pick-undo">{{ __('Undo changes') }}</x-button>
                    @endif
                    @if ($canChange)
                        <x-button size="sm" wire:click="review" :disabled="$pendingCount === 0" wire:loading.attr="disabled" wire:target="review,save" data-guide="pick-save" dusk="pick-save">
                            <span wire:loading.remove wire:target="review,save">{{ __('Save') }}</span>
                            <span wire:loading wire:target="review,save">{{ __('Working…') }}</span>
                        </x-button>
                    @endif
                    <x-button variant="ghost" size="sm" x-on:click="shut()" dusk="pick-close">{{ __('Close') }}</x-button>
                </div>
            </div>
        </x-slot:footer>
    </x-drawer>

    {{-- Save: the counts and the names, before anybody is billed. --}}
    @if ($confirming && $summary)
        <x-confirm
            wire:key="pick-confirm"
            :title="__('Save :head?', ['head' => $summary['name']])"
            :body="__(':add to add · :remove to remove. Only the students listed here change.', [
                'add' => trans_choice('{0}0 students|{1}1 student|[2,*]:count students', $addCount, ['count' => $addCount]),
                'remove' => trans_choice('{0}0 students|{1}1 student|[2,*]:count students', $removeCount, ['count' => $removeCount]),
            ])"
            :confirm="__('Save and bill')"
            action="save"
            cancel="cancel"
            variant="primary"
        >
            <div class="mt-4 flex max-h-[45vh] flex-col gap-4 overflow-y-auto border-y border-line-soft py-3" dusk="pick-confirm-list">
                @if ($pending['add'] !== [])
                    <div>
                        <p class="t-overline text-ink-muted">{{ trans_choice('{1}Add 1 student|[2,*]Add :count students', $addCount, ['count' => $addCount]) }}</p>
                        @if ($summary['amount'] !== null)
                            <p class="mt-1 text-sm leading-5 text-ink-soft">{{ __('Charged :amount each, on its instalment dates.', ['amount' => $rs((float) $summary['annual'])]) }}</p>
                        @endif
                        <ul class="mt-2 flex flex-col gap-1 text-body text-ink">
                            @foreach ($pending['add'] as $row)
                                <li wire:key="pc-add-{{ $row['student']->id }}">{{ $row['student']->fullName() }} <span class="t-num text-sm text-ink-muted">{{ $row['student']->admission_no }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if ($pending['remove'] !== [])
                    <div>
                        <p class="t-overline text-error">{{ trans_choice('{1}Remove 1 student|[2,*]Remove :count students', $removeCount, ['count' => $removeCount]) }}</p>
                        <p class="mt-1 text-sm leading-5 text-ink-soft">{{ __('Their unpaid charges for this fee are reversed.') }}</p>
                        <ul class="mt-2 flex flex-col gap-1 text-body text-ink">
                            @foreach ($pending['remove'] as $row)
                                <li wire:key="pc-rm-{{ $row['student']->id }}">{{ $row['student']->fullName() }} <span class="t-num text-sm text-ink-muted">{{ $row['student']->admission_no }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </x-confirm>
    @endif
</div>
