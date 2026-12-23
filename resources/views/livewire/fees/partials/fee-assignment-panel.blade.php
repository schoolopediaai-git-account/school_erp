{{--
 | One student's fee heads, without leaving the list (Fee setup → Assign to
 | students): every head they carry this session, each with Remove. There is
 | no add form here: a student is given fees by ticking them against a fees
 | group on the list.
--}}
@php
    $student = $panel['student'];
    $enrollment = $student->currentEnrollment;
    $canRemove = ! $readOnly && Gate::allows('fees.setup:delete');
    $classLabel = collect([$enrollment?->schoolClass?->name, $enrollment?->section?->name])->filter()->implode(' · ');
@endphp

<x-drawer wire:key="fee-panel" close="closePanel" :label="__('Fees for :name', ['name' => $student->fullName()])">
    <x-slot:header>
        <div class="flex items-center gap-4" dusk="fee-panel">
            <x-student-link :student="$student"><x-student-photo :student="$student" size="md" /></x-student-link>
            <div class="min-w-0">
                <p class="t-overline text-ink-muted">{{ __('Adm. no') }} <span class="t-num">{{ $student->admission_no ?? '—' }}</span></p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink"><x-student-link :student="$student" /></h2>
                <p class="flex flex-wrap items-center gap-x-2 gap-y-1 pt-2 text-sm text-ink-soft">
                    @if ($classLabel !== '')<span>{{ $classLabel }}</span>@endif
                    @if ($enrollment?->roll_no)
                        <span aria-hidden="true">·</span><span>{{ __('Roll') }} <span class="t-num">{{ $enrollment->roll_no }}</span></span>
                    @endif
                </p>
            </div>
        </div>
    </x-slot:header>

    @if ($readOnly)
        <p class="border-l-[3px] border-l-line bg-surface-tint px-4 py-3 text-body text-ink-soft" role="note">
            {{ __('This session is closed. Its fees are shown as they stand and can no longer change.') }}
        </p>
    @endif

    {{-- 1. The heads they have. --}}
    <x-drawer.section :title="__('Fee heads')" cols="1">
        @if ($panel['heads']->isEmpty())
            <p class="text-body text-ink-muted" dusk="panel-no-heads">{{ __('No fee heads assigned yet this session.') }}</p>
        @else
            <div class="flex flex-col gap-3" dusk="panel-heads">
                @foreach ($panel['heads'] as $head)
                    <div class="flex flex-col gap-3 border border-line-soft px-4 py-3" wire:key="ph-{{ $head['assignment_id'] }}">
                        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                            <div class="flex min-w-0 flex-col gap-1">
                                <span class="font-medium text-ink">{{ $head['head'] }}</span>
                                <span class="text-sm text-ink-muted">
                                    {{ $head['plan'] }}
                                    @if ($head['assigned_on'])
                                        · {{ __('since :date', ['date' => \Illuminate\Support\Carbon::parse($head['assigned_on'])->format('d/m/Y')]) }}
                                    @endif
                                </span>
                            </div>
                            @if ($head['in_group'] ?? false)
                                {{-- A group is given and taken off whole: untick them on the list. --}}
                                <span class="max-w-56 text-sm leading-5 text-ink-muted" dusk="in-group-{{ $head['assignment_id'] }}">
                                    {{ __('Came with :group. Untick the student on the list to take it off.', ['group' => $panel['group'] ?? __('the fees group')]) }}
                                </span>
                            @elseif ($canRemove && $panel['removing'] === null)
                                <x-button variant="ghost-danger" size="sm" wire:click="startRemove({{ $head['assignment_id'] }})" dusk="remove-{{ $head['assignment_id'] }}">{{ __('Remove') }}</x-button>
                            @endif
                        </div>
                        <dl class="grid grid-cols-3 gap-x-4 text-sm">
                            <div><dt class="t-overline text-ink-muted">{{ __('A year') }}</dt><dd class="t-num text-ink">{{ $rs((float) $head['annual']) }}</dd></div>
                            <div><dt class="t-overline text-ink-muted">{{ __('Billed') }}</dt><dd class="t-num text-ink">{{ $rs((float) $head['billed']) }}</dd></div>
                            <div><dt class="t-overline text-ink-muted">{{ __('Paid') }}</dt><dd class="t-num text-ink">{{ $rs((float) $head['paid']) }}</dd></div>
                        </dl>

                        @if ($panel['removing'] && (int) $panel['removing']['assignment_id'] === (int) $head['assignment_id'])
                            <div class="flex flex-col gap-3 border-t border-line-soft pt-3" dusk="remove-form">
                                <p class="text-sm leading-6 text-ink-soft">
                                    {{ (float) $head['paid'] > 0
                                        ? __(':amount has been paid on it. It cannot come off until that is refunded.', ['amount' => $rs((float) $head['paid'])])
                                        : __('Its unpaid charges (:amount billed) are reversed. Nothing is owed on it afterwards.', ['amount' => $rs((float) $head['billed'])]) }}
                                </p>
                                <x-form.field
                                    name="removeReason"
                                    :label="__('Why take it off?')"
                                    :placeholder="__('Stopped using the bus from July')"
                                    wire:model="removeReason"
                                    maxlength="200"
                                    required
                                    x-init="$nextTick(() => $el.focus())"
                                />
                                <div class="flex flex-wrap gap-3">
                                    <x-button variant="ghost" size="sm" wire:click="keepHead">{{ __('Cancel') }}</x-button>
                                    <x-button variant="danger" size="sm" wire:click="removeHead" wire:loading.attr="disabled" wire:target="removeHead" dusk="remove-confirm">{{ __('Remove and reverse') }}</x-button>
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
                <p class="t-num flex justify-between border-t border-line-soft pt-2 text-body font-medium text-ink">
                    <span>{{ __('A year, all heads') }}</span>
                    <span>{{ $rs((float) $panel['heads']->sum('annual')) }}</span>
                </p>
            </div>
        @endif
    </x-drawer.section>

    @if ($canCollect)
        <x-slot:footer>
            <x-button variant="ghost" :href="route('fees.collect', ['student' => $student->id, 'view' => 'details'])" wire:navigate>{{ __('Open in Collect fees') }}</x-button>
        </x-slot:footer>
    @endif
</x-drawer>
