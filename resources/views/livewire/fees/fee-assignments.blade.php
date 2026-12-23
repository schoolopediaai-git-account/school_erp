{{--
 | Fee setup → Assign to students, one fees group at a time.
 |
 | Read top to bottom as the job is done: 1. pick the group - its heads,
 | amounts and instalments are shown, read only; 2. pick a class (section,
 | category, house); 3. tick and untick students - whoever has the group
 | already starts ticked. A bar stuck to the foot says what Save will do -
 | "3 to add · 1 to remove · 40 unchanged" - so the clerk never scrolls back
 | up for it.
 |
 | Below 768 each student is a card of its own (data-stack) and the All box
 | sits above the cards; from 768 to 1023 the table scrolls inside its own box
 | with the tick and the name pinned. A click on a name opens the student's
 | panel: every head they carry, with Remove.
--}}
@php
    $rs = fn (float $amount) => \App\Support\Fees\Money::rupees($amount, round($amount, 2) != floor($amount));
    $date = fn (?string $d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '—';
    $canChange = ! $readOnly && ($canAdd || $canDelete);
    $filtered = $section || $category || $house || $search !== '';
    $pendingCount = count($pending['add']) + count($pending['remove']);
@endphp
<div class="flex flex-col gap-6">
    @if ($session === null)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('No academic session') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('Set up the current academic session first. Fees are assigned one session at a time.') }}</p>
        </div>
    @else
        @if ($session->isClosed())
            <div class="border-l-[3px] border-l-line bg-surface-tint px-6 py-4" role="note" dusk="closed-note">
                <p class="text-body text-ink-soft">{{ __('The :session session is closed. Its fees are shown as they stand and can no longer change.', ['session' => $session->name]) }}</p>
            </div>
        @elseif (! $canAdd && ! $canDelete)
            <div class="border-l-[3px] border-l-line bg-surface-tint px-6 py-4" role="note" dusk="view-only-note">
                <p class="text-body text-ink-soft">{{ __('You can see who has each fees group, but giving or taking one off is not part of your role.') }}</p>
            </div>
        @endif

        {{-- ============================================ 1. The fees group --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col gap-6" dusk="step-group">
                <div class="flex flex-col gap-1">
                    <h2 class="t-overline text-copper-text">{{ __('1 · Pick a fees group') }}</h2>
                    <p class="text-body text-ink-soft">{{ __('A group is a set of fee heads with their amounts and dates - a class\'s group comes from the class fee chart, the others from Groups given by ticks at the foot of this page. Everybody you tick below gets every head in it.') }}</p>
                </div>

                @if ($groups->isEmpty())
                    <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6" dusk="no-groups">
                        <p class="t-overline text-ink-muted">{{ __('No fees groups yet') }}</p>
                        <p class="text-body leading-6 text-ink-soft">{{ __('Class fees come from the class fee chart. For a bus route or the hostel, make a group under Groups given by ticks below, then come back here to give it to students.') }}</p>
                        <x-button variant="ghost" size="sm" :href="route('fees.setup')" wire:navigate dusk="no-groups-link">{{ __('Open the class fee chart') }}</x-button>
                    </div>
                @else
                    {{-- Radio cards: arrow keys move between groups, a click
                         anywhere on a card picks it. A group that is not ready
                         is shown, greyed, with why and where to fix it. --}}
                    <fieldset>
                        <legend class="sr-only">{{ __('Fees group') }}</legend>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            @foreach ($groups as $g)
                                @php
                                    $on = (int) $g['id'] === $group;
                                    $headNames = collect($g['heads'])->pluck('head')->implode(', ');
                                    $students = trans_choice('{0}No students yet|{1}1 student|[2,*]:count students', (int) $g['assigned'], ['count' => (int) $g['assigned']]);
                                @endphp
                                @if ($g['ready'])
                                    <label wire:key="group-{{ $g['id'] }}" @class([
                                        'flex cursor-pointer items-start gap-3 border border-l-[3px] p-4 transition-colors',
                                        'border-copper border-l-copper bg-surface-tint' => $on,
                                        'border-line border-l-line-strong hover:border-copper' => ! $on,
                                    ])>
                                        <input type="radio" name="fee-group" value="{{ $g['id'] }}" wire:model.live="group" class="mt-1 h-4 w-4 shrink-0 accent-copper" dusk="group-{{ $g['id'] }}" />
                                        <span class="flex min-w-0 flex-1 flex-col gap-1">
                                            <span class="font-medium wrap-break-word text-ink" data-group-name>{{ $g['name'] }}</span>
                                            <span class="t-num text-body text-ink">{{ __(':amount a year', ['amount' => $rs((float) $g['annual'])]) }}</span>
                                            <span class="text-sm leading-5 text-ink-muted">{{ $students }}</span>
                                            @if ($headNames !== '')
                                                <span class="line-clamp-2 text-sm leading-5 text-ink-muted" title="{{ $headNames }}">{{ $headNames }}</span>
                                            @endif
                                        </span>
                                    </label>
                                @else
                                    <div wire:key="group-{{ $g['id'] }}" class="flex items-start gap-3 border border-l-[3px] border-line-soft border-l-line bg-surface-sunk p-4" dusk="group-not-ready-{{ $g['id'] }}">
                                        <input type="radio" disabled class="mt-1 h-4 w-4 shrink-0 cursor-not-allowed opacity-50" aria-label="{{ $g['name'] }}" aria-describedby="group-why-{{ $g['id'] }}" dusk="group-{{ $g['id'] }}" />
                                        <span class="flex min-w-0 flex-1 flex-col gap-1">
                                            <span class="font-medium wrap-break-word text-ink-muted">{{ $g['name'] }}</span>
                                            <span class="text-sm leading-5 text-ink-muted" id="group-why-{{ $g['id'] }}">
                                                {{ $g['not_ready_reason'] ?? __('Not ready to give yet.') }}
                                                @if (($g['classes'] ?? []) === [])
                                                    <a href="#tick-groups" class="text-copper-text underline underline-offset-2 hover:text-ink" dusk="group-fix-{{ $g['id'] }}">{{ __('Set it up below') }}</a>
                                                @else
                                                    <a href="{{ route('fees.setup') }}" wire:navigate class="text-copper-text underline underline-offset-2 hover:text-ink" dusk="group-fix-{{ $g['id'] }}">{{ __('Set it on the class fee chart') }}</a>
                                                @endif
                                            </span>
                                        </span>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </fieldset>
                @endif

                {{-- The group picked, read only: its heads, then its instalments. --}}
                @if ($summary)
                    <div class="flex flex-col gap-6 border-t border-line-soft pt-6 lg:flex-row lg:gap-10" dusk="summary">
                        <div class="flex min-w-0 flex-col gap-3 lg:w-96 lg:shrink-0">
                            <div>
                                <p class="t-overline text-ink-muted">{{ __('Fees group') }}</p>
                                <p class="font-medium wrap-break-word text-ink" dusk="summary-name">{{ $summary['name'] }}</p>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full border-collapse text-body" dusk="summary-heads">
                                    <thead>
                                        <tr class="bg-surface-sunk text-left">
                                            <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Head') }}</th>
                                            <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Plan') }}</th>
                                            <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($summary['heads'] as $h)
                                            <tr class="border-b border-line-soft" wire:key="sh-{{ $h['head_id'] }}">
                                                <td class="px-3 py-2 text-ink">{{ $h['head'] }}</td>
                                                <td class="px-3 py-2 text-ink-soft">{{ $h['charge_once'] ? __('One time') : ($h['plan'] ?? '—') }}</td>
                                                <td class="t-num px-3 py-2 text-right whitespace-nowrap text-ink">{{ $rs((float) $h['amount']) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td class="px-3 py-2 font-medium text-ink" colspan="2">{{ __('A year') }}</td>
                                            <td class="t-num px-3 py-2 text-right font-medium whitespace-nowrap text-ink" dusk="summary-annual">{{ $rs((float) $summary['annual']) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>

                        @if ($summary['instalments'] !== [])
                            <div class="min-w-0 flex-1">
                                <p class="t-overline mb-3 text-ink-muted">{{ __('Falls due') }}</p>
                                <div class="overflow-x-auto">
                                    <table class="w-full border-collapse text-body" dusk="summary-instalments">
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Instalment') }}</th>
                                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Due') }}</th>
                                                <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                                            </tr>
                                        </thead>
                                        {{-- One tbody per instalment, so its head lines fold with it. --}}
                                        @foreach ($summary['instalments'] as $i)
                                            <tbody x-data="{ open: false }" wire:key="inst-{{ $loop->index }}" class="border-b border-line-soft">
                                                <tr>
                                                    <td class="px-3 py-2 text-ink">
                                                        @if (count($i['lines'] ?? []) > 0)
                                                            <button type="button" @click="open = ! open" :aria-expanded="open" class="inline-flex items-center gap-2 text-left hover:text-copper-text" dusk="inst-toggle-{{ $loop->index }}">
                                                                <svg class="h-3 w-3 shrink-0 transition-transform" :class="open && 'rotate-90'" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 2l4 4-4 4" /></svg>
                                                                {{ $i['name'] }}
                                                            </button>
                                                        @else
                                                            {{ $i['name'] }}
                                                        @endif
                                                    </td>
                                                    <td class="t-num px-3 py-2 whitespace-nowrap text-ink-soft">{{ $date($i['due_date']) }}</td>
                                                    <td class="t-num px-3 py-2 text-right whitespace-nowrap text-ink">{{ $rs((float) $i['amount']) }}</td>
                                                </tr>
                                                @foreach ($i['lines'] ?? [] as $line)
                                                    <tr x-show="open" x-cloak class="bg-surface-sunk" wire:key="inst-{{ $loop->parent->index }}-{{ $loop->index }}">
                                                        <td class="py-1.5 pr-3 pl-8 text-sm text-ink-soft" colspan="2">{{ $line['head'] }}</td>
                                                        <td class="t-num px-3 py-1.5 text-right text-sm whitespace-nowrap text-ink-soft">{{ $rs((float) $line['amount']) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        @endforeach
                                    </table>
                                </div>
                                <p class="mt-2 text-sm leading-5 text-ink-muted">{{ __('For a student on the roll all year. One who joins mid-year is charged only the instalments still to fall due.') }}</p>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </x-card>

        {{-- ================================================ 2. The students --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <h2 class="t-overline mb-4 text-copper-text">{{ __('2 · Tick the students who pay it') }}</h2>

            {{-- Filters, all in the URL. Class and section are two fields, never
                 one. No wire:key on a select itself: it lands on the native
                 <select>, and the searchable layer keeps watching the old one. --}}
            <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:flex-wrap lg:items-end lg:gap-6">
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 sm:gap-6 lg:w-auto">
                    <x-form.select
                        name="class"
                        :label="__('Class')"
                        :options="$classes"
                        keyed
                        :placeholder="__('Pick a class')"
                        class="lg:w-36"
                        wire:model.live="class"
                    />

                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        :options="$sections"
                        keyed
                        :placeholder="$class ? __('All sections') : __('Pick a class first')"
                        :disabled="! $class"
                        class="lg:w-36"
                        wire:model.live="section"
                    />

                    <x-form.select
                        name="category"
                        :label="__('Category')"
                        :options="$categories"
                        keyed
                        :placeholder="__('Any')"
                        class="lg:w-40"
                        wire:model.live="category"
                    />

                    <x-form.select
                        name="house"
                        :label="__('House')"
                        :options="$houses"
                        keyed
                        :placeholder="__('Any')"
                        class="lg:w-36"
                        wire:model.live="house"
                    />
                </div>

                <div class="lg:max-w-xs lg:flex-1">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="__('Name or admission number')"
                        wire:model.live.debounce.300ms="search"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-4 lg:ml-auto lg:pb-1">
                    @if ($listing)
                        <p class="t-overline text-ink-muted" wire:loading.remove wire:target="group,search,class,section,category,house,sortOn" dusk="count">
                            {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $rows->count(), ['count' => $rows->count()]) }}
                        </p>
                    @endif
                    <p class="t-overline text-ink-muted" wire:loading wire:target="group,search,class,section,category,house,sortOn">{{ __('Searching…') }}</p>

                    @if ($class || $filtered)
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                    @endif
                </div>
            </div>

            {{-- What the last Save did, with whom it could not change and why. --}}
            @if ($outcome)
                <div class="mb-6 flex flex-col gap-2 border-l-[3px] px-4 py-3 {{ $outcome['refused'] !== [] ? 'border-l-warning bg-warning-fill' : 'border-l-success bg-success-fill' }}" role="status" wire:key="outcome" dusk="outcome">
                    <div class="flex items-start justify-between gap-4">
                        <p class="text-body text-ink">{{ $outcomeLine }}</p>
                        <button type="button" wire:click="dismissOutcome" class="t-label shrink-0 text-ink-muted hover:text-ink" aria-label="{{ __('Dismiss') }}">×</button>
                    </div>
                    @if ($outcome['refused'] !== [])
                        <ul class="flex flex-col gap-1 text-sm text-ink-soft" dusk="refused">
                            @foreach ($outcome['refused'] as $r)
                                <li wire:key="refused-{{ $loop->index }}">{{ __(':student — :reason', ['student' => $r['student'], 'reason' => $r['reason']]) }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            @if (! $listing)
                {{-- Nothing listed until there is something to tick for. --}}
                <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="guide">
                    <p class="t-overline text-ink-muted">{{ $group === null ? __('First, a fees group') : __('Now, a class') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        @if ($group === null)
                            {{ __('Pick the fees group above, then a class. Its students are listed with a tick against everybody who already has the group.') }}
                        @else
                            {{ __('Pick a class — and a section, if you like. Its students are listed with a tick against everybody who already has this group.') }}
                        @endif
                    </p>
                </div>
            @elseif ($rows->isEmpty())
                <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="no-students">
                    <p class="t-overline text-ink-muted">{{ __('No students found') }}</p>
                    <p class="text-body leading-6 text-ink-soft">
                        {{ $filtered
                            ? __('Nobody in this class matches these filters. Clear them to see the whole class.')
                            : __('Nobody is on the roll of this class this session yet.') }}
                    </p>
                </div>
            @else
                {{-- The All box, for when the table's heading is folded away. --}}
                @if ($canChange && $free !== [])
                    <label class="mb-4 flex items-center gap-3 border-b border-line-soft pb-4 md:hidden">
                        <input type="checkbox" class="h-5 w-5 accent-copper" @checked($allOn) wire:click="toggleAll" dusk="tick-all-mobile" />
                        <span class="t-label text-ink">{{ __('All') }}</span>
                    </label>
                @endif

                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full min-w-224 border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 3.5rem">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="w-14 py-3 pr-2 pl-6 text-ink-muted">
                                    @if ($canChange && $free !== [])
                                        <label class="inline-flex items-center gap-2">
                                            <input type="checkbox" class="h-4 w-4 accent-copper" @checked($allOn) wire:click="toggleAll" dusk="tick-all" />
                                            {{-- Beside the pinned tick column at 768 there is room for the box only. --}}
                                            <span class="t-overline sr-only lg:not-sr-only">{{ __('All') }}</span>
                                        </label>
                                    @else
                                        <span class="sr-only">{{ __('Has it') }}</span>
                                    @endif
                                </th>
                                <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="admission" :label="__('Adm. no')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="roll" :label="__('Roll')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="father" :label="__('Father')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="category" :label="__('Category')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="gender" :label="__('Gender')" :sort="$sort" :dir="$dir" class="px-3 py-3 text-ink-muted" />
                                <x-sort-header column="status" :label="__('This group')" :sort="$sort" :dir="$dir" class="py-3 pr-6 pl-3 text-ink-muted" />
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
                                        $lockedWhy = (float) ($row['paid'] ?? 0) > 0
                                            ? __('Money taken :amount — refund to remove', ['amount' => $rs((float) $row['paid'])])
                                            : __('Cannot be changed here');
                                    }
                                    $blockedWhy = null;
                                    if (! $row['locked'] && ! $changeable && ! $readOnly) {
                                        // Only when this person can do the other half; a view-only
                                        // user has the note at the top instead of one on every row.
                                        $blockedWhy = match (true) {
                                            $row['has'] && $canAdd => __('Taking it off needs the Delete permission'),
                                            ! $row['has'] && $canDelete => __('Adding needs the Add permission'),
                                            default => null,
                                        };
                                    }
                                    $classLabel = collect([$enrollment?->schoolClass?->name, $enrollment?->section?->name])->filter();
                                @endphp
                                <tr
                                    wire:key="fa-{{ $id }}"
                                    @class([
                                        'u-row border-b border-line-soft last:border-0',
                                        'bg-surface-tint' => $toAdd || $toRemove || ($panel && (int) $panel['student']->id === $id),
                                    ])
                                    dusk="row-{{ $id }}"
                                >
                                    <td class="w-14 py-3 pr-2 pl-6 align-top" style="border-bottom-width: 0" data-cell="identity">
                                        <label class="inline-flex items-center gap-3">
                                            @if ($changeable)
                                                <input type="checkbox" class="h-5 w-5 accent-copper md:h-4 md:w-4" value="{{ $id }}" wire:model.live="ticked" dusk="tick-{{ $id }}" />
                                            @else
                                                <input type="checkbox" class="h-5 w-5 cursor-not-allowed accent-copper opacity-60 md:h-4 md:w-4" @checked($on) disabled
                                                    @if ($lockedWhy || $blockedWhy) aria-describedby="why-{{ $id }}" @endif
                                                    dusk="tick-{{ $id }}" />
                                            @endif
                                            <span class="sr-only">{{ __('Give the group to :name', ['name' => $student->fullName()]) }}</span>
                                        </label>
                                    </td>

                                    <td class="px-3 py-3" data-cell="identity">
                                        <span class="flex items-center gap-3">
                                            <x-student-photo :student="$student" size="sm" />
                                            <span class="min-w-0">
                                                <span class="block"><button type="button" wire:click="open({{ $id }})" class="text-left font-medium text-ink underline-offset-2 hover:text-copper-text hover:underline" dusk="open-{{ $id }}">{{ $student->fullName() }}</button> <x-rte-badge :student="$student" class="ml-1" /></span>
                                                @if ($row['is_new'] ?? false)
                                                    <span class="t-overline mt-1 inline-block bg-surface-tint px-2 py-0.5 text-copper-text">{{ __('New admission') }}</span>
                                                @endif
                                            </span>
                                        </span>
                                    </td>

                                    <td class="t-num px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Adm. no') }}">{{ $student->admission_no ?? '—' }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Class') }}">
                                        {{ $classLabel->isEmpty() ? '—' : $classLabel->first().($classLabel->count() > 1 ? ' ('.$classLabel->last().')' : '') }}
                                    </td>
                                    <td class="t-num px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Roll') }}">{{ $enrollment?->roll_no ?? '—' }}</td>
                                    <td class="px-3 py-3 text-ink-soft" data-label="{{ __('Father') }}">{{ $row['father'] ?? '—' }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Category') }}">{{ $row['category'] ?? '—' }}</td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Gender') }}">{{ $row['gender'] ?? '—' }}</td>

                                    <td class="py-3 pr-6 pl-3" data-label="{{ __('This group') }}" dusk="status-{{ $id }}">
                                        <span class="flex flex-col items-start gap-1">
                                            @if ($toAdd)
                                                <span class="t-overline bg-success-fill px-2 py-0.5 whitespace-nowrap text-success">{{ __('To add') }}</span>
                                            @elseif ($toRemove)
                                                <span class="t-overline bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ __('To remove') }}</span>
                                            @elseif ($row['has'] && ($row['partial'] ?? false))
                                                {{-- Has the group, but not every head of it: one was held from
                                                     elsewhere, or a head was added to the group since. --}}
                                                <span class="t-num inline-flex items-center gap-2 whitespace-nowrap text-ink" title="{{ __('Has some heads of this group, not all') }}" dusk="partly-{{ $id }}">
                                                    <span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Partly') }}</span>
                                                    {{ $rs((float) ($row['amount'] ?? 0)) }}
                                                </span>
                                            @elseif ($row['has'])
                                                <span class="t-num text-ink">{{ __('Has it · :amount', ['amount' => $rs((float) ($row['amount'] ?? 0))]) }}</span>
                                            @else
                                                <span class="text-ink-muted" aria-label="{{ __('Does not have it') }}">—</span>
                                            @endif
                                            @if ($lockedWhy)
                                                <span class="inline-flex items-center gap-1 text-sm leading-5 text-ink-muted" id="why-{{ $id }}" dusk="locked-{{ $id }}">
                                                    <svg class="h-3.5 w-3.5 shrink-0" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="7" width="10" height="7" /><path d="M5 7V5a3 3 0 0 1 6 0v2" /></svg>
                                                    {{ $lockedWhy }}
                                                </span>
                                            @elseif ($blockedWhy)
                                                <span class="text-sm leading-5 text-ink-muted" id="why-{{ $id }}" dusk="blocked-{{ $id }}">{{ $blockedWhy }}</span>
                                            @endif
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        {{-- ================================== what Save will do, at the foot --}}
        @if ($listing && $canChange && $rows->isNotEmpty())
            <div class="sticky bottom-0 z-20 flex flex-col gap-3 border-t border-l-[3px] border-t-line-strong border-l-copper bg-surface-raised px-4 py-3 sm:flex-row sm:items-center sm:justify-between" dusk="save-bar">
                <p class="t-num text-body text-ink" dusk="pending" aria-live="polite">
                    {{ trans_choice('{0}0 to add|{1}1 to add|[2,*]:count to add', count($pending['add']), ['count' => count($pending['add'])]) }}
                    · {{ trans_choice('{0}0 to remove|{1}1 to remove|[2,*]:count to remove', count($pending['remove']), ['count' => count($pending['remove'])]) }}
                    · {{ __(':count unchanged', ['count' => $pending['unchanged']]) }}
                </p>
                <div class="flex shrink-0 flex-wrap gap-3">
                    @if ($pendingCount > 0)
                        <x-button variant="ghost" size="sm" wire:click="undo" dusk="undo">{{ __('Undo changes') }}</x-button>
                    @endif
                    <x-button size="sm" wire:click="review" :disabled="$pendingCount === 0" wire:loading.attr="disabled" wire:target="review,save" dusk="save">
                        <span wire:loading.remove wire:target="review,save">{{ __('Save') }}</span>
                        <span wire:loading wire:target="review,save">{{ __('Working…') }}</span>
                    </x-button>
                </div>
            </div>
        @endif
    @endif

    {{-- Save: the names spelled out, and what each change does, before it bills. --}}
    @if ($confirming && $summary)
        <x-confirm
            wire:key="confirm-save"
            :title="trans_choice('{1}Save “:group” for 1 student?|[2,*]Save “:group” for :count students?', $pendingCount, ['group' => $summary['name'], 'count' => $pendingCount])"
            :body="__('Only the students listed here change. Everybody else keeps what they have.')"
            :confirm="__('Save and bill')"
            action="save"
            cancel="cancel"
            variant="primary"
        >
            <div class="mt-4 flex max-h-[45vh] flex-col gap-4 overflow-y-auto border-y border-line-soft py-3" dusk="confirm-list">
                @if ($pending['add'] !== [])
                    <div>
                        <p class="t-overline text-ink-muted">
                            {{ trans_choice('{1}Add 1 student|[2,*]Add :count students', count($pending['add']), ['count' => count($pending['add'])]) }}
                        </p>
                        <p class="mt-1 text-sm leading-5 text-ink-soft">
                            {{ __('Charged :amount a year each, for every head in the group.', ['amount' => $rs((float) $summary['annual'])]) }}
                        </p>
                        <ul class="mt-2 flex flex-col gap-1 text-body text-ink">
                            @foreach ($pending['add'] as $row)
                                <li wire:key="c-add-{{ $row['student']->id }}">{{ $row['student']->fullName() }} <span class="t-num text-sm text-ink-muted">{{ $row['student']->admission_no }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if ($pending['remove'] !== [])
                    <div>
                        <p class="t-overline text-error">
                            {{ trans_choice('{1}Remove 1 student|[2,*]Remove :count students', count($pending['remove']), ['count' => count($pending['remove'])]) }}
                        </p>
                        <p class="mt-1 text-sm leading-5 text-ink-soft">{{ __('Their unpaid charges for this group are reversed.') }}</p>
                        <ul class="mt-2 flex flex-col gap-1 text-body text-ink">
                            @foreach ($pending['remove'] as $row)
                                <li wire:key="c-rm-{{ $row['student']->id }}">{{ $row['student']->fullName() }} <span class="t-num text-sm text-ink-muted">{{ $row['student']->admission_no }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </x-confirm>
    @endif

    @if ($panel)
        @include('livewire.fees.partials.fee-assignment-panel', ['panel' => $panel, 'rs' => $rs, 'readOnly' => $readOnly, 'canCollect' => $canCollect])
    @endif
</div>
