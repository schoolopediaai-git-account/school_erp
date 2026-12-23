{{--
 | Admission enquiries (M23-19 to M23-21).
 |
 | Status tabs with counts, the "follow ups today" strip, filters, the list
 | (one card per enquiry on a phone). One drawer over it: the add / edit form,
 | or one enquiry with its follow up history and the follow up form. Removing
 | asks in the app's own dialog.
--}}
@php
    $pill = fn (string $status) => match ($status) {
        'ADMISSION' => 'bg-success-fill text-success',
        'REJECTED' => 'bg-error-fill text-error',
        'FOLLOW_UP' => 'bg-warning-fill text-warning',
        'REGISTRATION' => 'bg-surface-tint text-copper-text',
        default => 'bg-surface-sunk text-ink-muted',
    };
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Enquiries')"
        :subtitle="__('Families who asked about admission. Write down each talk with them, and see who joined.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('admissions.enquiries.reports')
                <x-button variant="ghost" href="{{ route('admissions.enquiries.report') }}" wire:navigate>{{ __('Enquiry report') }}</x-button>
            @endcan
            @can('admissions.enquiries:add')
                <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding" data-guide="add-enquiry" dusk="add-enquiry">{{ __('New enquiry') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-enquiries" :steps="$guide" />

    {{-- Who to call today: the same numbers as the Dashboard tile. --}}
    <div class="flex flex-col gap-3 border-l-[3px] px-5 py-4 sm:flex-row sm:items-center sm:justify-between {{ $dueCounts['late'] > 0 ? 'border-l-error bg-error-fill' : ($dueCounts['today'] > 0 ? 'border-l-warning bg-warning-fill' : 'border-l-line-strong bg-surface-sunk') }}" data-guide="due-strip" role="status">
        <p class="text-body text-ink">
            @if ($dueCounts['today'] === 0 && $dueCounts['late'] === 0)
                {{ __('No follow ups for today. Nobody was missed.') }}
            @else
                <span class="font-medium">{{ trans_choice('{0}No families to call today|{1}1 family to call today|[2,*]:count families to call today', $dueCounts['today'], ['count' => $dueCounts['today']]) }}</span>
                @if ($dueCounts['late'] > 0)
                    · <span class="text-error">{{ trans_choice('{1}1 missed before|[2,*]:count missed before', $dueCounts['late'], ['count' => $dueCounts['late']]) }}</span>
                @endif
            @endif
        </p>
        <div class="flex flex-wrap gap-3">
            @if ($dueCounts['today'] > 0)
                <x-button size="sm" variant="{{ $this->due === 'today' ? 'primary' : 'ghost' }}" wire:click="showDue('today')" dusk="due-today">{{ __('Show today’s') }}</x-button>
            @endif
            @if ($dueCounts['late'] > 0)
                <x-button size="sm" variant="{{ $this->due === 'late' ? 'primary' : 'ghost' }}" wire:click="showDue('late')" dusk="due-late">{{ __('Show missed') }}</x-button>
            @endif
        </div>
    </div>

    {{-- Status tabs: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Stage') }}" data-guide="status-tabs">
        @foreach (['' => __('All')] + $statuses as $value => $label)
            @php $count = $value === '' ? array_sum($counts) : ($counts[$value] ?? 0); @endphp
            <button
                type="button"
                wire:click="$set('status', '{{ $value }}')"
                @class([
                    't-label shrink-0 border-b-[3px] px-4 py-3 text-sm transition-colors',
                    'border-b-copper text-ink' => $status === $value,
                    'border-b-transparent text-ink-muted hover:text-ink' => $status !== $value,
                ])
                @if ($status === $value) aria-current="page" @endif
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $count }}</span>
            </button>
        @endforeach
    </nav>

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6" data-guide="filters">
            <div class="grid grid-cols-1 items-end gap-4 sm:grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
                <div>
                    <x-form.field name="search" type="search" :label="__('Search')" :placeholder="__('Child, parent or mobile')" wire:model.live.debounce.300ms="search" />
                </div>
                <div>
                    <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" wire:model.live="class" />
                </div>
                <div>
                    <x-form.select name="source" :label="__('Heard of us from')" :options="$sources" keyed :placeholder="__('Any')" wire:model.live="source" />
                </div>
                <div>
                    <x-form.select name="assigned" :label="__('Followed up by')" :options="$staff" :placeholder="__('Anyone')" wire:model.live="assigned" />
                </div>
                <div>
                    <x-form.date name="from" :label="__('From')" :value="$from" range="any" wire:model.live="from" />
                </div>
                <div>
                    <x-form.date name="to" :label="__('To')" :value="$to" range="any" wire:model.live="to" />
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,source,assigned,from,to,status,due,sortOn,showDue">
                    {{ trans_choice('{0}No enquiries|{1}1 enquiry|[2,*]:count enquiries', $enquiries->total(), ['count' => number_format($enquiries->total())]) }}
                    @if ($this->due === 'today') · {{ __('to call today') }} @elseif ($this->due === 'late') · {{ __('missed before') }} @endif
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,source,assigned,from,to,status,due,sortOn,showDue">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        </div>

        @if ($enquiries->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No enquiries') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters() || $status !== '')
                        {{ __('Nothing matches these filters. Clear them to see every enquiry.') }}
                    @else
                        {{ __('Nothing yet. When a family asks about admission, press New enquiry and write it down.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @elseif ($status === '')
                    @can('admissions.enquiries:add')
                        <x-button size="sm" wire:click="startAdding">{{ __('New enquiry') }}</x-button>
                    @endcan
                @endif
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $enquiries->hasPages()])>
                <table class="w-full min-w-5xl border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="child" :label="__('Child')" :sort="$sort" :dir="$dir" class="px-6 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Parent') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Mobile') }}</th>
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Heard from') }}</th>
                            <x-sort-header column="status" :label="__('Stage')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Last talk') }}</th>
                            <x-sort-header column="next" :label="__('Next follow up')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Talks') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($enquiries as $enquiry)
                            @php
                                $next = $enquiry->next_follow_up_on;
                                $open = $enquiry->isOpen();
                                $isToday = $open && $next && $next->isSameDay($today);
                                $isLate = $open && $next && $next->lt($today);
                                $last = $enquiry->follow_up_rows_max_followed_on ? \Illuminate\Support\Carbon::parse($enquiry->follow_up_rows_max_followed_on) : null;
                            @endphp
                            <tr wire:key="enquiry-{{ $enquiry->id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-tint' => $viewingId === $enquiry->id])>
                                <td class="px-6 py-3" data-cell="identity">
                                    <button type="button" wire:click="view({{ $enquiry->id }})" @if ($loop->first) data-guide="open-enquiry" @endif class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $enquiry->child_name }}</button>
                                    <span class="t-num block text-sm text-ink-muted">{{ __('Asked on :date', ['date' => $enquiry->enquired_on?->format('d/m/Y')]) }}</span>
                                </td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Parent') }}">{{ $enquiry->guardian_name }}</td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Mobile') }}">+91 {{ $enquiry->mobile }}</td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">{{ $enquiry->schoolClass?->name ?? '—' }}</td>
                                <td class="px-4 py-3 text-sm text-ink-soft" data-label="{{ __('Heard from') }}">{{ $enquiry->lookupLabel('source_code') ?? '—' }}</td>
                                <td class="px-4 py-3" data-label="{{ __('Stage') }}">
                                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($enquiry->status) }}">{{ $statuses[$enquiry->status] ?? $enquiry->status }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Last talk') }}">{{ $last?->format('d/m/Y') ?? '—' }}</td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap" data-label="{{ __('Next follow up') }}">
                                    @if ($open && $next)
                                        <span @class(['px-2 py-1', 'bg-warning-fill text-warning' => $isToday, 'bg-error-fill text-error' => $isLate, 'text-ink' => ! $isToday && ! $isLate])>
                                            {{ $next->format('d/m/Y') }}
                                            @if ($isToday) · {{ __('Today') }} @elseif ($isLate) · {{ __('Missed') }} @endif
                                        </span>
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Talks') }}">{{ $enquiry->follow_up_rows_count }}</td>
                                <td class="px-6 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('Open'), 'click' => 'view('.$enquiry->id.')'],
                                            ['label' => __('Edit'), 'click' => 'edit('.$enquiry->id.')', 'can' => 'admissions.enquiries:edit'],
                                            $enquiry->status === 'ADMISSION' ? null : ['label' => __('Remove'), 'click' => 'confirmRemove('.$enquiry->id.')', 'danger' => true, 'can' => 'admissions.enquiries:delete'],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($enquiries->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $enquiries->links() }}</div>
            @endif
        @endif
    </x-card>

    {{-- ============================================================ drawer --}}
    @if ($showForm)
        <x-drawer wire:key="enquiry-drawer" close="closeDrawer" :label="$editingId ? __('Edit enquiry') : __('New enquiry')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Admission enquiry') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editingId ? __('Edit enquiry for :child', ['child' => $form['child_name']]) : __('New enquiry') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="enquiry-form" class="flex flex-col gap-10">
                <x-fieldset :title="__('The family')" :note="__('Fields with a star are needed. The rest can be added later.')" :columns="2">
                    <x-form.field name="form.child_name" :label="__('Child’s name')" wire:model="form.child_name" required autofocus maxlength="120" />
                    <x-form.field name="form.guardian_name" :label="__('Parent’s name')" wire:model="form.guardian_name" required maxlength="120" />
                    <div class="flex flex-col gap-3">
                        <x-form.phone name="form.mobile" :label="__('Mobile')" wire:model.blur="form.mobile" required />
                        @if ($previous)
                            <div class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm leading-6 text-ink" role="status" dusk="mobile-seen-before">
                                {{ __('This mobile number asked before: :child, :class, on :date (:status).', [
                                    'child' => $previous->child_name,
                                    'class' => $previous->schoolClass?->name ?? '—',
                                    'date' => $previous->enquired_on?->format('d/m/Y'),
                                    'status' => $statuses[$previous->status] ?? $previous->status,
                                ]) }}
                                <a href="{{ route('admissions.enquiries', ['enquiry' => $previous->id]) }}" target="_blank" class="font-medium text-copper-text underline">{{ __('Open that enquiry') }}</a>
                            </div>
                        @endif
                    </div>
                    <x-form.field name="form.email" type="email" :label="__('Email')" wire:model="form.email" maxlength="150" />
                    <x-form.select name="form.school_class_id" :label="__('Class they want')" :options="$classes" wire:model="form.school_class_id" required />
                    <x-form.field name="form.children_count" :label="__('How many children')" inputmode="numeric" maxlength="2" wire:model="form.children_count" />
                    <div class="sm:col-span-2">
                        <x-form.field name="form.address" :label="__('Address')" :helper="__('Area or locality is enough')" wire:model="form.address" maxlength="300" />
                    </div>
                    <div class="sm:col-span-2">
                        <x-form.textarea name="form.note" :label="__('What they asked')" rows="2" wire:model="form.note" maxlength="1000" />
                    </div>
                </x-fieldset>

                <x-fieldset :title="__('About the enquiry')" :columns="2">
                    <x-form.select name="form.source_code" :label="__('Heard of us from')" :options="$sources" keyed lookup="enquiry_source" wire:model="form.source_code" required />
                    <x-form.select name="form.reference_code" :label="__('Who sent them')" :options="$references" keyed lookup="enquiry_reference" :placeholder="__('Nobody')" wire:model="form.reference_code" />
                    <x-form.date name="form.enquired_on" :label="__('Enquiry date')" :value="$form['enquired_on']" range="past" wire:model="form.enquired_on" required />
                    <x-form.date name="form.next_follow_up_on" :label="__('Next follow up')" :value="$form['next_follow_up_on']" range="any" :helper="__('Leave it empty if no call is needed')" wire:model="form.next_follow_up_on" />
                    <x-form.select name="form.assigned_staff_id" :label="__('Followed up by')" :options="$staff" :placeholder="__('Nobody yet')" wire:model="form.assigned_staff_id" />
                    <x-form.select name="form.academic_session_id" :label="__('Admission for session')" :options="$sessions" wire:model="form.academic_session_id" required />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="enquiry-form" wire:loading.attr="disabled" wire:target="save" dusk="save-enquiry">
                    <span wire:loading.remove wire:target="save">{{ $editingId ? __('Save changes') : __('Add enquiry') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @elseif ($viewing)
        <x-drawer wire:key="enquiry-drawer" close="closeDrawer" :label="$viewing->child_name">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Admission enquiry') }} · {{ $viewing->academicSession?->name }}</p>
                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <h2 class="text-xl leading-7 font-medium text-ink">{{ $viewing->child_name }}</h2>
                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($viewing->status) }}" dusk="enquiry-status">{{ $statuses[$viewing->status] ?? $viewing->status }}</span>
                </div>
                <p class="pt-1 text-body text-ink-soft">{{ $viewing->guardian_name }} · <span class="t-num">+91 {{ $viewing->mobile }}</span></p>
            </x-slot:header>

            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3 lg:grid-cols-4">
                @foreach ([
                    __('Class they want') => $viewing->schoolClass?->name,
                    __('How many children') => $viewing->children_count,
                    __('Enquiry date') => $viewing->enquired_on?->format('d/m/Y'),
                    __('Next follow up') => $viewing->isOpen() ? $viewing->next_follow_up_on?->format('d/m/Y') : null,
                    __('Heard of us from') => $viewing->lookupLabel('source_code'),
                    __('Who sent them') => $viewing->lookupLabel('reference_code'),
                    __('Followed up by') => $viewing->assignedStaff?->fullName(),
                    __('Email') => $viewing->email,
                    __('Written by') => $viewing->creator?->name,
                ] as $label => $value)
                    <div class="min-w-0">
                        <dt class="t-overline text-ink-muted">{{ $label }}</dt>
                        <dd @class(['pt-1 text-body break-words', 'text-ink' => filled($value), 'text-ink-muted' => blank($value)])>{{ filled($value) ? $value : '—' }}</dd>
                    </div>
                @endforeach
                @if ($viewing->address)
                    <div class="col-span-2 sm:col-span-3 lg:col-span-4">
                        <dt class="t-overline text-ink-muted">{{ __('Address') }}</dt>
                        <dd class="pt-1 text-body text-ink">{{ $viewing->address }}</dd>
                    </div>
                @endif
                @if ($viewing->note)
                    <div class="col-span-2 sm:col-span-3 lg:col-span-4">
                        <dt class="t-overline text-ink-muted">{{ __('What they asked') }}</dt>
                        <dd class="pt-1 text-body text-ink">{{ $viewing->note }}</dd>
                    </div>
                @endif
            </dl>

            @if ($viewing->status === 'REJECTED')
                <div class="border-l-[3px] border-l-error bg-error-fill px-5 py-4" role="status">
                    <p class="t-overline text-error">{{ __('Not joining') }}</p>
                    <p class="mt-1 text-body text-error">{{ $viewing->lookupLabel('reject_reason_code') }}@if ($viewing->reject_note): {{ $viewing->reject_note }}@endif</p>
                </div>
            @endif

            {{-- The application made from it, or the button to make one. --}}
            @if ($viewing->student)
                <div class="flex flex-col gap-3 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status">
                    <p class="text-body text-success">{{ __('Admitted as :admission.', ['admission' => $viewing->student->admission_no]) }}</p>
                    @can('students.view')
                        <x-button variant="ghost" size="sm" href="{{ route('students.edit', $viewing->student) }}" wire:navigate>{{ __('Open student record') }}</x-button>
                    @endcan
                </div>
            @elseif ($viewing->application)
                <div class="flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status">
                    <p class="text-body text-ink">{{ __('Application :no · :status', ['no' => $viewing->application->application_no, 'status' => \App\Models\AdmissionApplication::statusLabel($viewing->application->status)]) }}</p>
                    @can('admissions.applications')
                        <x-button variant="ghost" size="sm" href="{{ route('admissions.review', $viewing->application) }}" wire:navigate>{{ __('Open application') }}</x-button>
                    @endcan
                </div>
            @elseif ($viewing->status !== 'ADMISSION')
                @can('admissions.enquiries:edit')
                    <div class="flex flex-col gap-3 border border-line-soft bg-surface-sunk px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-body text-ink-soft">{{ __('Family ready to fill the form? Make an application with these details filled in.') }}</p>
                        <x-button size="sm" wire:click="makeApplication" wire:loading.attr="disabled" wire:target="makeApplication" dusk="make-application">
                            <span wire:loading.remove wire:target="makeApplication">{{ __('Make an application') }}</span>
                            <span wire:loading wire:target="makeApplication">{{ __('Making…') }}</span>
                        </x-button>
                    </div>
                @endcan
            @endif

            {{-- Write a follow up --}}
            @if ($viewing->status !== 'ADMISSION')
                @can('admissions.enquiries:edit')
                    <form wire:submit="saveFollowUp" class="flex flex-col gap-6 border border-line-soft p-5" dusk="follow-up-form">
                        <h3 class="t-title text-lg">{{ __('Write a follow up') }}</h3>
                        <div class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 xl:grid-cols-3">
                            <x-form.date name="followUp.followed_on" :label="__('Date')" :value="$followUp['followed_on']" range="past" wire:model="followUp.followed_on" required />
                            <x-form.select name="followUp.mode_code" :label="__('How')" :options="$modes" keyed lookup="followup_mode" :placeholder="__('Choose')" wire:model="followUp.mode_code" />
                            <x-form.select name="followUp.status" :label="__('Change stage to')" :options="collect($choosable)->except($viewing->status)->all()" keyed :placeholder="__('Keep as :status', ['status' => $statuses[$viewing->status] ?? $viewing->status])" wire:model.live="followUp.status" />
                            <div class="sm:col-span-2 xl:col-span-3">
                                <x-form.textarea name="followUp.note" :label="__('What was said')" rows="2" wire:model="followUp.note" required maxlength="1000" />
                            </div>
                            @if (($followUp['status'] ?? '') === 'REJECTED')
                                <x-form.select name="followUp.reject_reason_code" :label="__('Why not joining')" :options="$reasons" keyed lookup="enquiry_reject_reason" wire:model.live="followUp.reject_reason_code" required />
                                @if (in_array($followUp['reject_reason_code'] ?? '', $otherReasons, true))
                                    <div class="sm:col-span-1 xl:col-span-2">
                                        <x-form.field name="followUp.reject_note" :label="__('Write the reason')" wire:model="followUp.reject_note" required maxlength="500" />
                                    </div>
                                @endif
                            @else
                                <x-form.date name="followUp.next_follow_up_on" :label="__('Next follow up')" :value="$followUp['next_follow_up_on']" range="any" :helper="__('Leave it empty if no more calls are needed')" wire:model="followUp.next_follow_up_on" />
                            @endif
                        </div>
                        <div>
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="saveFollowUp" dusk="save-follow-up">
                                <span wire:loading.remove wire:target="saveFollowUp">{{ __('Save follow up') }}</span>
                                <span wire:loading wire:target="saveFollowUp">{{ __('Saving…') }}</span>
                            </x-button>
                        </div>
                    </form>
                @endcan
            @endif

            {{-- History, newest first. Never changed - a mistake is put right by a new entry. --}}
            <section class="flex flex-col gap-4">
                <div class="flex flex-wrap items-baseline justify-between gap-3 border-b border-line pb-2">
                    <h3 class="t-title text-lg">{{ __('Talks with the family') }}</h3>
                    <p class="t-overline text-ink-muted">{{ trans_choice('{0}None yet|{1}1 talk|[2,*]:count talks', $viewing->followUps->count(), ['count' => $viewing->followUps->count()]) }}</p>
                </div>

                @if ($viewing->followUps->isEmpty())
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody has talked to the family yet. Write the first follow up above after you call them.') }}</p>
                @else
                    <ol class="flex flex-col" dusk="follow-up-history">
                        @foreach ($viewing->followUps as $row)
                            <li wire:key="follow-up-{{ $row->id }}" class="flex flex-col gap-1 border-b border-line-soft py-4 last:border-0">
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
                                    <span class="t-num text-ink">{{ $row->followed_on?->format('d/m/Y') }}</span>
                                    @if ($row->mode_code)<span>· {{ $row->lookupLabel('mode_code') }}</span>@endif
                                    <span>· {{ $row->user?->name ?? __('The system') }}</span>
                                    @if ($row->changedStatus())
                                        <span class="t-overline px-2 py-0.5 {{ $pill((string) $row->status_to) }}">{{ __(':from → :to', ['from' => $statuses[$row->status_from] ?? $row->status_from, 'to' => $statuses[$row->status_to] ?? $row->status_to]) }}</span>
                                    @endif
                                </div>
                                <p class="text-body leading-6 text-ink">{{ $row->note }}</p>
                                @if ($row->next_follow_up_on)
                                    <p class="t-num text-sm text-ink-muted">{{ __('Next follow up: :date', ['date' => $row->next_follow_up_on->format('d/m/Y')]) }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            <x-slot:footer>
                @can('admissions.enquiries:edit')
                    <x-button wire:click="edit({{ $viewing->id }})" wire:loading.attr="disabled" wire:target="edit">{{ __('Edit enquiry') }}</x-button>
                @endcan
                <x-button variant="ghost" wire:click="closeDrawer">{{ __('Close') }}</x-button>
                @if ($viewing->status !== 'ADMISSION')
                    @can('admissions.enquiries:delete')
                        <x-button variant="ghost-danger" class="sm:ml-auto" wire:click="confirmRemove({{ $viewing->id }})" dusk="remove-enquiry">{{ __('Remove enquiry') }}</x-button>
                    @endcan
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($confirming)
        <x-confirm
            :title="__('Remove the enquiry for :child?', ['child' => $confirming->child_name])"
            :body="__('It will be taken off the list, with its talks. The record is kept, not erased.')"
            :confirm="__('Remove enquiry')"
            action="remove"
            cancel="$set('confirmingId', null)"
        />
    @endif
</div>
