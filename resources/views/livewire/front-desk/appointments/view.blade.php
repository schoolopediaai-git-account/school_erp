{{-- One appointment: who, what for, what the parent asked, what the school
     gave - then the one thing to do next (Confirm / Decline, Change the time,
     Done / No show) and the history underneath, newest first, never changed. --}}
@use('App\Models\Appointment')
@php
    $enrolment = $viewing->student?->currentEnrollment;
    $isWaiting = $viewing->status === Appointment::WAITING;
    $isConfirmed = $viewing->status === Appointment::CONFIRMED;
    // Done / No show only once the day has come.
    $dayCame = $isConfirmed && $viewing->confirmed_on && $viewing->confirmed_on->lte($today);
    $studentName = $viewing->student?->fullName() ?? __('Student');
@endphp
<x-drawer wire:key="appointment-drawer" close="closePanel" :label="__('Appointment for :name', ['name' => $studentName])">
    <x-slot:header>
        <div class="min-w-0">
            <p class="t-overline text-ink-muted">{{ $viewing->meetWith?->name ?? __('Appointment') }} · {{ $viewing->source === Appointment::SOURCE_DESK ? __('Written at the desk') : __('Asked on the app') }}</p>
            <h2 class="flex flex-wrap items-center gap-x-1 pt-1 text-xl leading-7 font-medium text-ink">
                {{ $studentName }}
                @if ($viewing->student)
                    <x-rte-badge :student="$viewing->student" />
                @endif
            </h2>
            <p class="flex flex-wrap items-center gap-2 pt-2">
                <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($viewing->status) }}" dusk="appointment-status">{{ $statusOptions[$viewing->status] ?? $viewing->status }}</span>
                @if ($viewing->confirmed_on)
                    <span class="t-num text-sm text-ink-soft">{{ $viewing->confirmed_on->format('d/m/Y') }} · {{ $viewing->timeLabel() }}</span>
                @endif
            </p>
        </div>
    </x-slot:header>

    <section class="flex flex-col gap-4">
        <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Class') }}</dt>
                <dd class="pt-1 text-ink">
                    @if ($enrolment)
                        {{ $enrolment->schoolClass?->name }}@if ($enrolment->section) · {{ __('Section :name', ['name' => $enrolment->section->name]) }}@endif
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Parent') }}</dt>
                <dd class="pt-1 text-ink">
                    {{ $viewing->guardian?->name ?? $viewing->requester?->name ?? '—' }}
                    @if ($viewing->guardian?->mobile)
                        <a href="tel:+91{{ $viewing->guardian->mobile }}" class="t-num block text-sm text-ink-soft hover:text-copper-text">+91 {{ $viewing->guardian->mobile }}</a>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Asked for') }}</dt>
                <dd class="t-num pt-1 text-ink">{{ $viewing->asked_on?->format('d/m/Y') ?? '—' }}@if ($viewing->slot) · {{ $viewing->slot->name }}@endif</dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Who will meet') }}</dt>
                <dd class="pt-1 text-ink">{{ $viewing->meetStaff?->fullName() ?? __('Not chosen') }}</dd>
            </div>
        </dl>

        <div>
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Why they want to meet') }}</h3>
            <p class="pt-3 text-body leading-6 whitespace-pre-line text-ink-soft">{{ $viewing->reason }}</p>
        </div>

        @if ($viewing->note_to_parent)
            <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4">
                <p class="t-overline text-copper-text">{{ __('Note to the parent') }}</p>
                <p class="pt-1 text-body leading-6 whitespace-pre-line text-ink">{{ $viewing->note_to_parent }}</p>
            </div>
        @endif

        @if ($viewing->status === Appointment::DECLINED)
            <div class="border-l-[3px] border-l-error bg-error-fill px-5 py-4">
                <p class="t-overline text-error">{{ __('Declined') }} · {{ $viewing->declineReason?->name }}</p>
                @if ($viewing->decline_note)
                    <p class="pt-1 text-body leading-6 whitespace-pre-line text-ink">{{ $viewing->decline_note }}</p>
                @endif
            </div>
        @endif
    </section>

    @if ($canEdit && $act === 'confirm' && ($isWaiting || $isConfirmed))
        <section class="flex flex-col gap-4" wire:key="act-confirm">
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ $isConfirmed ? __('Change the time') : __('Confirm a time') }}</h3>
            <p class="text-body text-ink-soft">{{ __('The parent’s day and time are filled in. Change them if needed.') }}</p>
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <x-form.date name="confirmForm.confirmed_on" :value="$confirmForm['confirmed_on'] ?? null" :label="__('Date')" range="future" required wire:model="confirmForm.confirmed_on" />
                <x-form.field name="confirmForm.confirmed_time" type="time" :label="__('Time')" required wire:model="confirmForm.confirmed_time" />
                <div class="sm:col-span-2">
                    <x-form.select name="confirmForm.meet_staff_id" :label="__('Who will meet')" :options="$staff" keyed :placeholder="__('Not chosen')" :helper="__('Optional. They get a push on their phone and see it on their dashboard.')" wire:model="confirmForm.meet_staff_id" />
                </div>
                <div class="sm:col-span-2">
                    <x-form.textarea name="confirmForm.note_to_parent" :label="__('Note to the parent')" rows="2" maxlength="500" :helper="__('Optional. The parent sees this on the app.')" wire:model="confirmForm.note_to_parent" />
                </div>
            </div>
            <div class="flex flex-wrap gap-3">
                <x-button wire:click="confirm" wire:loading.attr="disabled" wire:target="confirm" dusk="appointment-confirm-save">
                    <span wire:loading.remove wire:target="confirm">{{ $isConfirmed ? __('Save new time') : __('Confirm') }}</span>
                    <span wire:loading wire:target="confirm">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="cancelAct">{{ __('Cancel') }}</x-button>
            </div>
        </section>
    @elseif ($canEdit && $act === 'decline' && ($isWaiting || $isConfirmed))
        <section class="flex flex-col gap-4" wire:key="act-decline">
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Decline') }}</h3>
            <x-form.select name="declineForm.reason" :label="__('Why')" :options="$declineReasons" keyed required lookup="appointment_decline_reason" :placeholder="__('Choose a reason')" wire:model="declineForm.reason" />
            <x-form.textarea name="declineForm.note" :label="__('Note to the parent')" rows="2" maxlength="500" :helper="__('Optional. The parent sees this on the app.')" wire:model="declineForm.note" />
            <div class="flex flex-wrap gap-3">
                <x-button variant="danger" wire:click="decline" wire:loading.attr="disabled" wire:target="decline" dusk="appointment-decline-save">
                    <span wire:loading.remove wire:target="decline">{{ __('Decline appointment') }}</span>
                    <span wire:loading wire:target="decline">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="cancelAct">{{ __('Cancel') }}</x-button>
            </div>
        </section>
    @elseif ($canEdit && $act === 'done' && $dayCame)
        <section class="flex flex-col gap-4" wire:key="act-done">
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Did the parent come?') }}</h3>
            @if ($canBook)
                <x-form.checkbox name="addToVisitorBook" :label="__('Add to visitor book')" :helper="__('Writes the parent in today’s visitor book.')" wire:model="addToVisitorBook" />
            @endif
            <div class="flex flex-wrap gap-3">
                <x-button wire:click="markDone" wire:loading.attr="disabled" wire:target="markDone,markNoShow" dusk="appointment-done">{{ __('Yes, done') }}</x-button>
                <x-button variant="ghost-danger" wire:click="markNoShow" wire:loading.attr="disabled" wire:target="markDone,markNoShow" dusk="appointment-no-show">{{ __('No show') }}</x-button>
                <x-button variant="ghost" wire:click="cancelAct">{{ __('Cancel') }}</x-button>
            </div>
        </section>
    @endif

    <section class="flex flex-col gap-3">
        <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('History') }}</h3>
        <ol class="flex flex-col">
            @forelse ($viewing->updates->sortByDesc('id') as $line)
                <li wire:key="history-{{ $line->id }}" class="flex flex-col gap-1 border-b border-line-soft py-3 last:border-b-0">
                    <p class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <span class="t-num text-sm text-ink-muted">{{ $line->created_at?->copy()->timezone('Asia/Kolkata')->format('d/m/Y, H:i') }}</span>
                        <span class="text-sm text-ink">{{ $line->user_name ?? $line->user?->name ?? __('Somebody') }}</span>
                        @if ($line->status_to && $line->status_from !== $line->status_to)
                            <span class="t-overline px-1.5 py-0.5 {{ $pill($line->status_to) }}">
                                @if ($line->status_from){{ $statusOptions[$line->status_from] ?? $line->status_from }} → @endif{{ $statusOptions[$line->status_to] ?? $line->status_to }}
                            </span>
                        @endif
                    </p>
                    @if ($line->note)
                        <p class="text-body leading-6 whitespace-pre-line text-ink-soft">{{ $line->note }}</p>
                    @endif
                </li>
            @empty
                <li class="py-3 text-body text-ink-muted">{{ __('Nothing yet.') }}</li>
            @endforelse
        </ol>
    </section>

    <x-slot:footer>
        @if ($canEdit && $act === '')
            @if ($isWaiting)
                <x-button wire:click="openAct('confirm')" dusk="appointment-confirm">{{ __('Confirm') }}</x-button>
                <x-button variant="ghost-danger" wire:click="openAct('decline')" dusk="appointment-decline">{{ __('Decline') }}</x-button>
            @elseif ($isConfirmed)
                @if ($dayCame)
                    <x-button wire:click="openAct('done')" dusk="appointment-finish">{{ __('Done / No show') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="openAct('confirm')" dusk="appointment-reschedule">{{ __('Change the time') }}</x-button>
            @endif
        @endif
        <x-button variant="ghost" wire:click="closePanel" class="ml-auto">{{ __('Cancel') }}</x-button>
        @if ($canRemove && $act === '')
            <x-button variant="ghost-danger" wire:click="confirmRemove" dusk="appointment-remove"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove appointment') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
