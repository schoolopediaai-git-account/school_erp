{{--
 | Students -> Bulk edit (owner, 2026-12-08). Pick the details to change,
 | then type them down a column for a whole class and save once.
 |
 | Typed values stay in the browser until Save (plain wire:model): the row
 | turns yellow and says "Changed" as soon as it differs from what was
 | loaded - worked out here in Alpine from $wire.values and $wire.original,
 | so typing costs no round trip. Only a state (its districts) and the
 | choices that switch other boxes on or off ask the server at once.
 |
 | Leaving with unsaved changes asks first, in the app's own dialog.
 | Data from BulkEdit::render() / StudentBulkEditService.
--}}
@php
    use App\Services\StudentBulkEditService;
    use App\Support\Privacy\Mask;

    $flagFields = array_values(array_filter(array_keys($catalogue), fn ($f) => StudentBulkEditService::isFlag($f)));
    $aadhaarFields = array_values(array_filter(array_keys($catalogue), fn ($f) => StudentBulkEditService::isAadhaar($f)));
    $classFields = ['section_id', 'roll_no', 'house_code', 'stream_id'];
    $dateRanges = ['dob' => 'lifetime', 'tc_date' => 'past', 'admission_date' => 'any'];
    $changedCount = count($changed);
@endphp

<div
    class="flex flex-col gap-8"
    x-data="{
        flags: @js($flagFields),
        aadhaar: @js($aadhaarFields),
        incomes: @js(StudentBulkEditService::incomes()),
        leaving: false,
        same(field, a, b) {
            if (this.aadhaar.includes(field)) return String(b ?? '').trim() === '';
            if (this.flags.includes(field)) return Boolean(a && a !== '0') === Boolean(b && b !== '0');
            const x = String(a ?? '').trim(), y = String(b ?? '').trim();
            if (this.incomes.includes(field) && x !== '' && y !== '' && ! isNaN(x) && ! isNaN(y)) return parseFloat(x) === parseFloat(y);
            return x === y;
        },
        rowChanged(id) {
            const now = $wire.values[id] || {}, was = $wire.original[id] || {};
            return Object.keys(was).some((field) => ! this.same(field, was[field], now[field]));
        },
        count() {
            return Object.keys($wire.values || {}).filter((id) => this.rowChanged(id)).length;
        },
        init() {
            this.onUnload = (event) => { if (this.count() > 0) { event.preventDefault(); event.returnValue = ''; } };
            this.onNavigate = (event) => {
                if (this.leaving || this.count() === 0) return;
                event.preventDefault();
                const url = event.detail?.url;
                window.appConfirm({ message: @js(__('Your changes are not saved yet. Leave this page and lose them?')), leave: true }).then((ok) => {
                    if (! ok || ! url) return;
                    this.leaving = true;
                    window.Livewire.navigate(url.href ?? String(url));
                });
            };
            window.addEventListener('beforeunload', this.onUnload);
            document.addEventListener('livewire:navigate', this.onNavigate);
        },
        destroy() {
            window.removeEventListener('beforeunload', this.onUnload);
            document.removeEventListener('livewire:navigate', this.onNavigate);
        },
    }"
>
    <x-page-header
        :title="__('Bulk edit')"
        :subtitle="__('Change the same details for many students at once. Pick a class, tick the details you want to change, type the new values, then press Save changes. Every change is written in the change log.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <div hidden><x-guide id="students-bulk-edit" :steps="$guide" /></div>

    {{-- Which students: class, section, a name. All in the URL. --}}
    <x-card tone="raised" accent="copper" :lift="false">
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
            <div class="flex flex-wrap items-end gap-4 lg:col-span-12" data-guide="filters">
                <div class="w-full sm:w-44">
                    <x-form.select name="class" :label="__('Class')" :options="$classes" keyed :placeholder="__('All classes')" wire:model.live="class" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        :options="$sections"
                        keyed
                        :placeholder="$class ? __('All sections') : __('Pick a class first')"
                        :disabled="! $class"
                        wire:model.live="section"
                    />
                </div>
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Name or admission number')" wire:model.live.debounce.300ms="search" />
                </div>
                <p class="t-overline pb-2 text-ink-muted" wire:loading.remove wire:target="class,section,search">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                </p>
                <p class="t-overline pb-2 text-ink-muted" wire:loading wire:target="class,section,search">{{ __('Searching…') }}</p>
            </div>
        </div>
    </x-card>

    {{-- Which columns show: only the ticked ones are drawn. Remembered for
         this user (session) and in the link. --}}
    <x-card tone="raised" accent="copper" :lift="false">
        <div x-data="{ open: @js($fields === []) }" data-guide="fields">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="min-w-0">
                    <h2 class="t-title text-lg">{{ __('Columns') }}</h2>
                    <p class="mt-1 text-body leading-6 text-ink-soft">
                        {{ trans_choice('{0}No columns shown yet.|{1}1 of :all columns shown.|[2,*]:count of :all columns shown.', count($fields), ['count' => count($fields), 'all' => count($catalogue)]) }}
                        {{ __('Tick only the details you want to work on.') }}
                    </p>
                </div>
                <x-button variant="ghost" size="sm" @click="open = ! open" x-bind:aria-expanded="open" dusk="pick-fields">
                    <span x-show="! open">{{ __('Columns') }}</span>
                    <span x-show="open" x-cloak>{{ __('Hide the list') }}</span>
                </x-button>
            </div>

            <div x-show="open" x-cloak class="mt-6 flex flex-wrap gap-3 border-t border-line-soft pt-6">
                <x-button variant="ghost" size="sm" wire:click="showAllColumns" wire:loading.attr="disabled" dusk="columns-all">{{ __('Show all') }}</x-button>
                <x-button variant="ghost" size="sm" wire:click="hideAllColumns" wire:loading.attr="disabled" dusk="columns-none">{{ __('Hide all') }}</x-button>
                <x-button variant="ghost" size="sm" wire:click="defaultColumns" wire:loading.attr="disabled" dusk="columns-default">{{ __('Usual columns') }}</x-button>
                <p class="basis-full text-body leading-6 text-ink-muted">
                    {{ __('With these columns a page shows :rows students. Fewer columns show more students on a page. Scroll the table sideways to see every column.', ['rows' => $this->rowsPerPage()]) }}
                </p>
            </div>

            <div x-show="open" x-cloak class="mt-6 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-12">
                @foreach ($groups as $group => $heading)
                    <fieldset class="lg:col-span-2" wire:key="group-{{ $group }}">
                        <legend class="t-overline mb-3 text-ink-muted">{{ $heading }}</legend>
                        <div class="flex flex-col gap-2">
                            @foreach ($catalogue as $key => $field)
                                @continue($field['group'] !== $group)
                                @php
                                    $shown = in_array($key, $fields, true);
                                    // A column holding an unsaved change stays until it is saved or undone.
                                    $locked = $shown && collect($changed)->contains(fn ($f) => in_array($key, $f, true));
                                @endphp
                                <label @class(['flex items-start gap-3 text-body leading-6', 'text-ink' => ! $locked, 'text-ink-muted' => $locked])>
                                    <input
                                        type="checkbox"
                                        value="{{ $key }}"
                                        wire:model.live="fields"
                                        @disabled($locked)
                                        class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                        dusk="field-{{ $key }}"
                                    />
                                    <span>
                                        {{ $field['label'] }}
                                        @if ($locked)
                                            <span class="block font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('Has changes - save or undo first') }}</span>
                                        @endif
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
            </div>
        </div>
    </x-card>

    {{-- The grid. --}}
    <x-card tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0" role="status">
                <p
                    class="t-overline text-ink-muted"
                    x-text="count() === 1 ? @js(__('1 student changed, not saved yet')) : @js(__(':count students changed, not saved yet')).replace(':count', count())"
                >{{ trans_choice('{1}1 student changed, not saved yet|[0,*]:count students changed, not saved yet', $changedCount, ['count' => $changedCount]) }}</p>
                @if ($outcome)
                    <p @class(['mt-2 text-body leading-6', 'text-success' => $outcome['failed'] === 0, 'text-error' => $outcome['failed'] > 0]) dusk="bulk-outcome">
                        {{ trans_choice('{0}No student saved.|{1}1 student saved.|[2,*]:count students saved.', $outcome['saved'], ['count' => $outcome['saved']]) }}
                        @if ($outcome['failed'] > 0)
                            {{ trans_choice('{1}1 has mistakes - fix the red boxes.|[2,*]:count have mistakes - fix the red boxes.', $outcome['failed'], ['count' => $outcome['failed']]) }}
                        @endif
                    </p>
                @endif
                @if ($sessionClosed)
                    <p class="mt-2 text-body leading-6 text-ink-soft">{{ __('This session is closed. Section, roll no, house and stream cannot be changed.') }}</p>
                @endif
            </div>
            <div class="flex flex-col gap-3 sm:flex-row" data-guide="save">
                <x-button variant="ghost" wire:click="undoChanges" wire:loading.attr="disabled" x-bind:disabled="count() === 0">{{ __('Undo changes') }}</x-button>
                <x-button wire:click="askSave" wire:loading.attr="disabled" wire:target="askSave,save" x-bind:disabled="count() === 0" dusk="save-changes">
                    <span wire:loading.remove wire:target="askSave,save">{{ __('Save changes') }}</span>
                    <span wire:loading wire:target="askSave,save">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </div>

        @if ($fields === [])
            <div class="flex flex-col items-start gap-3 py-6">
                <p class="text-body leading-6 text-ink-soft">{{ __('No columns are shown. Press Columns above and tick the details you want to change.') }}</p>
            </div>
        @elseif ($students->isEmpty())
            <div class="flex flex-col items-start gap-3 py-6">
                <p class="text-body leading-6 text-ink-soft">
                    {{ $search !== '' ? __('No student matches that name or number in this session.') : __('No active students in this class this session. Pick another class or section.') }}
                </p>
            </div>
        @else
            <div @class(['relative overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $students->hasPages()]) data-guide="grid">
                {{-- relative: the hidden native selects (sr-only, absolute) stay inside
                     this scroller instead of widening the page. data-stack: a card
                     per student below 768, each box under its heading. --}}
                <table class="w-full border-collapse text-body md:min-w-(--grid-min)" data-stack data-pin="1" style="--grid-min: {{ 16 + count($fields) * 13 }}rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            {{-- The name stays on screen while the columns scroll (data-pin does 768-1023; this the rest). --}}
                            <th class="t-overline z-2 min-w-[15rem] bg-surface-sunk px-6 py-3 font-medium text-ink-muted md:sticky md:left-0">{{ __('Student') }}</th>
                            @foreach ($fields as $field)
                                <th class="t-overline min-w-[11rem] px-3 py-3 font-medium text-ink" wire:key="head-{{ $field }}">{{ $catalogue[$field]['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($students as $student)
                            @php
                                $id = $student->id;
                                $row = $values[$id] ?? [];
                                $rowErrors = $errors->get("rows.{$id}");
                                $hasError = $rowErrors !== [] || collect($fields)->contains(fn ($f) => $errors->has("values.{$id}.{$f}"));
                                $emergencyFromParent = in_array($row['emergency_source'] ?? null, ['FATHER', 'MOTHER'], true);
                                $livesAtPermanent = (bool) ($row['current_same_as_permanent'] ?? ($student->current_same_as_permanent ?? true));
                            @endphp
                            <tr
                                wire:key="row-{{ $id }}"
                                class="u-row group border-b border-line-soft align-top last:border-0"
                                :class="rowChanged({{ $id }}) ? 'bg-warning-fill' : ''"
                                data-student="{{ $id }}"
                            >
                                <td
                                    @class(['z-2 border-l-[3px] px-6 py-3 group-hover:bg-surface-tint md:sticky md:left-0', 'border-l-error' => $hasError, 'border-l-transparent' => ! $hasError])
                                    :class="rowChanged({{ $id }}) ? 'bg-warning-fill' : 'bg-surface-raised'"
                                    data-cell="identity"
                                >
                                    <span class="flex min-w-0 items-center">
                                        <span class="truncate font-medium text-ink">{{ $student->fullName() }}</span>
                                        <x-rte-badge :student="$student" class="ml-1 shrink-0" />
                                    </span>
                                    <span class="t-num block text-sm text-ink-muted">
                                        {{ $student->admission_no }}
                                        @if ($student->currentEnrollment)
                                            · {{ $student->currentEnrollment->classLabel() }}
                                            @if ($student->currentEnrollment->roll_no)
                                                · {{ __('Roll') }} {{ $student->currentEnrollment->roll_no }}
                                            @endif
                                        @endif
                                    </span>
                                    <span x-show="rowChanged({{ $id }})" x-cloak class="t-overline text-warning">{{ __('Changed') }}</span>
                                    @foreach ($rowErrors as $message)
                                        <p class="mt-1 font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                                    @endforeach
                                </td>

                                @foreach ($fields as $field)
                                    @php
                                        $spec = $catalogue[$field];
                                        $name = "values.{$id}.{$field}";
                                        $label = __(':detail of :name', ['detail' => $spec['label'], 'name' => $student->fullName()]);
                                        $off = ($sessionClosed && in_array($field, $classFields, true))
                                            || ($emergencyFromParent && in_array($field, ['emergency_name', 'emergency_mobile', 'emergency_relationship'], true))
                                            || ($livesAtPermanent && str_starts_with($field, 'current_') && $field !== 'current_same_as_permanent');
                                        // A choice that changes other boxes, or a state's district list, asks the server at once.
                                        $live = in_array($field, ['permanent_state_code', 'current_state_code', 'emergency_source', 'current_same_as_permanent'], true);
                                    @endphp
                                    <td class="px-3 py-2" data-label="{{ $spec['label'] }}" wire:key="cell-{{ $id }}-{{ $field }}">
                                        @switch($spec['editor'])
                                            @case('select')
                                                @if ($live)
                                                    <x-form.select :name="$name" :label="$label" hide-label :options="$this->optionsFor($field, $student, $lists)" keyed :disabled="$off" wire:model.live="{{ $name }}" />
                                                @else
                                                    <x-form.select :name="$name" :label="$label" hide-label :options="$this->optionsFor($field, $student, $lists)" keyed :disabled="$off" wire:model="{{ $name }}" />
                                                @endif
                                                @break

                                            @case('date')
                                                <x-form.date :name="$name" :label="$label" hide-label :range="$dateRanges[$field] ?? 'any'" :value="$row[$field] ?? null" wire:model="{{ $name }}" />
                                                @break

                                            @case('phone')
                                                <x-form.phone :name="$name" :label="$label" hide-label :disabled="$off" wire:model="{{ $name }}" />
                                                @break

                                            @case('checkbox')
                                                @if ($live)
                                                    <x-form.checkbox :name="$name" :label="__('Yes')" :aria-label="$label" wire:model.live="{{ $name }}" />
                                                @else
                                                    <x-form.checkbox :name="$name" :label="__('Yes')" :aria-label="$label" wire:model="{{ $name }}" />
                                                @endif
                                                @break

                                            @case('aadhaar')
                                                {{-- Never shown in full (DPDP, 8.9): the box starts empty; a number typed replaces the saved one. --}}
                                                @php
                                                    $heldAadhaar = match ($field) {
                                                        'father_aadhaar' => $student->father?->aadhaar,
                                                        'mother_aadhaar' => $student->mother?->aadhaar,
                                                        default => $student->aadhaar,
                                                    };
                                                @endphp
                                                <x-form.field
                                                    :name="$name"
                                                    :label="$label"
                                                    hide-label
                                                    :placeholder="$heldAadhaar ? Mask::aadhaar($heldAadhaar) : __('12 digits')"
                                                    :helper="$heldAadhaar ? __('Type to replace') : null"
                                                    inputmode="numeric"
                                                    maxlength="12"
                                                    autocomplete="off"
                                                    class="t-num"
                                                    wire:model="{{ $name }}"
                                                />
                                                @break

                                            @default
                                                <x-form.field
                                                    :name="$name"
                                                    :label="$label"
                                                    hide-label
                                                    :type="$spec['editor'] === 'email' ? 'email' : 'text'"
                                                    :inputmode="in_array($spec['editor'], ['digits', 'number'], true) ? ($spec['editor'] === 'number' ? 'decimal' : 'numeric') : null"
                                                    :maxlength="$spec['max'] ?? null"
                                                    :disabled="$off"
                                                    @class(['t-num' => in_array($spec['editor'], ['digits', 'number'], true)])
                                                    wire:model="{{ $name }}"
                                                />
                                        @endswitch
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($students->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">
                    <p class="mb-3 text-body leading-6 text-ink-muted">{{ __('Changes on this page are kept when you open another page. Save changes saves them all.') }}</p>
                    {{ $students->links() }}
                </div>
            @endif
        @endif
    </x-card>

    {{-- The app's own confirm: it names every student it will save. --}}
    @if ($confirmingSave && $toSave->isNotEmpty())
        <x-confirm
            :title="trans_choice('{1}Save changes for 1 student?|[2,*]Save changes for :count students?', $toSave->count(), ['count' => $toSave->count()])"
            :body="__('Only the boxes you changed are saved. Each student is saved on their own: a row with a mistake is shown in red and the others are still saved.')"
            :confirm="__('Save changes')"
            action="save"
            cancel="cancelSave"
            variant="primary"
            dusk="confirm-save"
        >
            <ul class="mt-4 flex max-h-64 flex-col overflow-y-auto border border-line-soft" data-save-names>
                @foreach ($toSave as $student)
                    <li class="border-b border-line-soft px-3 py-2 text-body last:border-0" wire:key="save-{{ $student->id }}">
                        <span class="flex min-w-0 items-center">
                            <span class="truncate text-ink">{{ $student->fullName() }}</span>
                            <x-rte-badge :student="$student" class="ml-1 shrink-0" />
                        </span>
                        <span class="block text-sm text-ink-muted">
                            {{ collect($changed[$student->id] ?? [])->map(fn ($f) => $catalogue[$f]['label'])->implode(', ') }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </x-confirm>
    @endif
</div>
