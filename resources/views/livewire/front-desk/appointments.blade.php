{{--
 | Parent appointments (appointments-plan.md §5). The strip "N waiting · M
 | today", the filters, the list (one card per appointment on a phone), the
 | drawer of one appointment with Confirm / Decline / Done, and the desk form
 | for a parent who phoned. Polls every 30 seconds so a decision made on the
 | phone shows here too.
--}}
@use('App\Models\Appointment')
@php
    $pill = fn (string $status) => match ($status) {
        Appointment::WAITING => 'bg-warning-fill text-warning',
        // Green, as on the app (owner, 2026-11-10); the word tells Confirmed from Done.
        Appointment::CONFIRMED, Appointment::DONE => 'bg-success-fill text-success',
        Appointment::NO_SHOW => 'bg-error-fill text-error',
        default => 'bg-surface-sunk text-ink-muted',
    };
@endphp
<div class="flex flex-col gap-5 sm:gap-10" wire:poll.30s>
    <x-page-header
        :title="__('Appointments')"
        :subtitle="__('Parents ask on the app to meet the school. Give them a time, or say no, and mark the meeting done after.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($canChooseHandler)
                <x-button variant="ghost" wire:click="startChoosingHandler" dusk="appointment-handler">{{ __('Who checks appointments') }}</x-button>
            @endif
            @if ($canAdd)
                <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding" :active="$adding" data-guide="appointment-new" dusk="appointment-new">{{ __('Add appointment') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="frontdesk-appointments" :steps="$guide" />

    @if ($handler)
        <p class="border-l-[3px] border-l-amber bg-surface-sunk px-4 py-3 text-sm text-ink-soft" data-handler-note>
            {{ __(':name checks appointments. New requests and the dashboard card go only to them.', ['name' => $handler->staff?->fullName() ?? $handler->name]) }}
        </p>
    @endif

    @if ($choosingHandler && $canChooseHandler)
        <x-drawer wire:key="appointment-handler-drawer" close="cancelChoosingHandler" :label="__('Who checks appointments')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Appointments') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Who checks appointments') }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('Give this work to one member of staff. They get the page, the notifications and the dashboard card.') }}</p>
            </x-slot:header>

            <x-form.select
                name="handlerId"
                :label="__('Member of staff')"
                :options="$handlerOptions"
                keyed
                :placeholder="__('Everybody with the Appointments page')"
                :helper="__('Only staff with a login are listed. Choose the first line to go back to everybody.')"
                wire:model="handlerId"
                dusk="appointment-handler-select"
            />

            <x-slot:footer>
                <x-button wire:click="saveHandler" wire:loading.attr="disabled" wire:target="saveHandler" dusk="appointment-handler-save">{{ __('Save') }}</x-button>
                <x-button variant="ghost" wire:click="cancelChoosingHandler">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- Waiting and today: the same numbers as the dashboard tile. --}}
    <div
        @class([
            'flex flex-col gap-3 border-l-[3px] px-5 py-4 sm:flex-row sm:items-center sm:justify-between',
            'border-l-warning bg-warning-fill' => $counts['waiting'] > 0,
            'border-l-line-strong bg-surface-sunk' => $counts['waiting'] === 0,
        ])
        data-guide="appointment-strip"
        role="status"
        dusk="appointment-strip"
    >
        <p class="text-body text-ink">
            <span class="font-medium">{{ trans_choice('{0}Nobody waiting|{1}1 waiting|[2,*]:count waiting', $counts['waiting'], ['count' => $counts['waiting']]) }}</span>
            · {{ trans_choice('{0}none today|{1}1 today|[2,*]:count today', $counts['today'], ['count' => $counts['today']]) }}
        </p>
        <div class="flex flex-wrap gap-3">
            @if ($counts['waiting'] > 0)
                <x-button size="sm" :variant="$status === Appointment::WAITING && $when === 'any' ? 'primary' : 'ghost'" wire:click="showWaiting" dusk="show-waiting">{{ __('Show waiting') }}</x-button>
            @endif
            @if ($counts['today'] > 0)
                <x-button size="sm" :variant="$status === Appointment::CONFIRMED && $when === 'today' ? 'primary' : 'ghost'" wire:click="showToday" dusk="show-today">{{ __('Show today’s') }}</x-button>
            @endif
        </div>
    </div>

    <x-card tone="raised" accent="copper">
        <div class="mb-6 flex flex-wrap items-end gap-4 border-b border-line-soft pb-6" data-guide="appointment-filters">
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Student, parent or mobile')" wire:model.live.debounce.300ms="search" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="status" :label="__('Status')" :options="$statusOptions" keyed wire:model.live="status" dusk="filter-status" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="when" :label="__('Day')" :options="$whenOptions" keyed wire:model.live="when" dusk="filter-when" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="meetWith" :label="__('Meeting with')" :options="$meetWithOptions" keyed :placeholder="__('Anybody')" wire:model.live="meetWith" dusk="filter-with" />
            </div>

            @if ($when === 'custom')
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :value="$from ?: null" :label="__('From')" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :value="$to ?: null" :label="__('To')" :min="$from ?: null" wire:model.live="to" />
                </div>
            @endif

            <div class="flex items-center gap-4 xl:ml-auto xl:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,status,when,meetWith,from,to,showToday,showWaiting">
                    {{ trans_choice('{0}No appointments|{1}1 appointment|[2,*]:count appointments', $rows->total(), ['count' => $rows->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,status,when,meetWith,from,to,showToday,showWaiting">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No appointments') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($status === Appointment::WAITING && ! $this->hasFilters())
                        {{ __('No parent is waiting for an answer. New requests from the app come here, and you get a message in the bell.') }}
                    @else
                        {{ __('Nothing matches these filters. Clear them to see the waiting requests.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @elseif ($canAdd)
                    <x-button size="sm" wire:click="startAdding">{{ __('Add appointment') }}</x-button>
                @endif
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                <table class="w-full min-w-[64rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Parent') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Meeting with') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Asked for') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Confirmed time') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('From') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $enrolment = $row->student?->currentEnrollment;
                                $isToday = $row->confirmed_on?->isSameDay($today);
                            @endphp
                            <tr
                                wire:key="appointment-{{ $row->id }}"
                                wire:click="view({{ $row->id }})"
                                @class(['u-row cursor-pointer border-b border-line-soft last:border-0', 'bg-surface-tint' => $viewingId === $row->id])
                                dusk="appointment-row-{{ $row->id }}"
                            >
                                <td class="px-6 py-3" data-cell="identity" @if ($loop->first) data-guide="appointment-row" @endif>
                                    <span class="flex min-w-0 items-center">
                                        <button type="button" wire:click.stop="view({{ $row->id }})" class="truncate text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $row->student?->fullName() ?? '—' }}</button>
                                        @if ($row->student)
                                            <x-rte-badge :student="$row->student" class="ml-1 shrink-0" />
                                        @endif
                                    </span>
                                    @if ($enrolment)
                                        <span class="block text-sm text-ink-muted">{{ $enrolment->schoolClass?->name }}@if ($enrolment->section) · {{ __('Section :name', ['name' => $enrolment->section->name]) }}@endif</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Parent') }}">
                                    <span class="text-ink">{{ $row->guardian?->name ?? $row->requester?->name ?? '—' }}</span>
                                    @if ($row->guardian?->mobile)
                                        <span class="t-num block text-sm text-ink-muted">+91 {{ $row->guardian->mobile }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink" data-label="{{ __('Meeting with') }}">
                                    {{ $row->meetWith?->name ?? '—' }}
                                    @if ($row->meetStaff)
                                        <span class="block text-sm text-ink-muted">{{ $row->meetStaff->fullName() }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Asked for') }}">
                                    <span class="t-num text-ink">{{ $row->asked_on?->format('d/m/Y') ?? '—' }}</span>
                                    @if ($row->slot)
                                        <span class="t-num block text-sm text-ink-muted">{{ $row->slot->name }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap" data-label="{{ __('Confirmed time') }}">
                                    @if ($row->confirmed_on)
                                        <span class="t-num text-ink">{{ $row->confirmed_on->format('d/m/Y') }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $row->timeLabel() }}@if ($isToday) · <span class="text-copper-text">{{ __('Today') }}</span>@endif</span>
                                    @else
                                        <span class="text-ink-muted">{{ __('Not yet') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($row->status) }}">{{ $statusOptions[$row->status] ?? $row->status }}</span>
                                </td>
                                <td class="px-6 py-3 text-ink-soft" data-label="{{ __('From') }}">
                                    {{ $row->source === Appointment::SOURCE_DESK ? __('Desk') : __('App') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($rows->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $rows->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($adding && $canAdd)
        @include('livewire.front-desk.appointments.form')
    @elseif ($viewing)
        @include('livewire.front-desk.appointments.view')
    @endif

    @if ($removing && $canRemove)
        <div wire:key="appointment-remove-{{ $removing->id }}">
            <x-confirm
                :title="__('Remove this appointment?')"
                :body="__('The appointment for :name will go from the list. Its history is kept, not erased. The parent is not told — to say no to the parent, use Decline.', ['name' => $removing->student?->fullName() ?? __('a student')])"
                :confirm="__('Remove appointment')"
                action="remove"
                cancel="cancelRemove"
            />
        </div>
    @endif
</div>
