{{--
 | The staff register's drawer: one person's ins and outs for the day
 | (StaffDayLocations). Each in / out is a row; below 768 each row stacks as
 | a card. A note box under each out for whoever may edit the register.
--}}
<div>
    @if ($staff && $day)
        @php $canNote = Gate::allows('attendance.staff.mark:edit'); @endphp
        <x-drawer wire:key="staff-day-locations" close="close" :label="__('In / out list')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('In / out list') }} · <span class="t-num">{{ $day->format('d/m/Y') }}</span></p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $staff->fullName() }}</h2>
                @if ($mark)
                    <p class="mt-2 flex flex-wrap items-center gap-2 text-sm text-ink-muted" data-day-summary>
                        <span>{{ \App\Support\Attendance\AttendanceStatus::label($mark->status) }}</span>
                        @if ($mark->checkIn())
                            · <span>{{ __('In') }} <span class="t-num text-ink">{{ $mark->checkIn() }}</span></span>
                        @endif
                        @if ($mark->checkOut())
                            · <span>{{ __('Out') }} <span class="t-num text-ink">{{ $mark->checkOut() }}</span></span>
                        @endif
                        @include('livewire.attendance.partials.location-badges', ['mark' => $mark])
                        @if (! in_array($mark->source, [\App\Models\StaffAttendance::SOURCE_LOCATION, \App\Models\StaffAttendance::SOURCE_FACE], true))
                            <span class="t-overline text-ink-muted">· {{ __('Marked by hand, the app did not change it') }}</span>
                        @endif
                    </p>
                @endif
            </x-slot:header>

            @if ($events->isEmpty())
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                    <p class="t-overline text-ink-muted">{{ __('Nothing sent') }}</p>
                    <p class="mt-2 text-body text-ink-soft">{{ __('The app sent no in or out for this person on this day.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full border-collapse text-body" data-stack data-day-events>
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Time') }}</th>
                                <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In / out') }}</th>
                                <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Result') }}</th>
                                <th class="t-overline px-3 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Distance') }}</th>
                                <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Phone') }}</th>
                                <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Note') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($events as $event)
                                @php $isOut = $event->kind === \App\Models\StaffLocationEvent::KIND_OUT; @endphp
                                <tr wire:key="day-event-{{ $event->id }}" class="border-b border-line-soft align-top last:border-0" data-event="{{ $event->id }}">
                                    <td class="px-3 py-3 whitespace-nowrap" data-cell="identity"><div>
                                        <span class="t-num text-ink">{{ $event->event_time->format('H:i') }}</span>
                                        @if ($event->sent_late)
                                            <span class="t-overline ml-1 border border-warning px-1.5 py-0.5 text-warning" title="{{ __('Sent :time, when the phone was back online', ['time' => $event->received_at?->format('d/m/Y H:i')]) }}">{{ __('Sent late') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('In / out') }}"><div>
                                        {{ \App\Services\StaffLocationReportService::kindLabel($event->kind) }}
                                        @if ($event->source === \App\Models\StaffLocationEvent::SOURCE_APP_OPEN)
                                            <span class="block text-sm text-ink-muted">{{ __('App opened') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-3 py-3" data-label="{{ __('Result') }}"><div>
                                        <span @class([
                                            'text-success' => $event->result === 'accepted',
                                            'text-ink-muted' => $event->result === 'ignored',
                                            'text-error' => $event->result === 'refused',
                                        ])>{{ \App\Services\StaffLocationReportService::resultLabel($event->result) }}</span>
                                        @if ($event->reason)
                                            <span class="block text-sm text-ink-muted">{{ $event->reason }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-3 py-3 text-right whitespace-nowrap text-ink" data-label="{{ __('Distance') }}">{{ $event->distance_m !== null ? __(':m m', ['m' => number_format($event->distance_m)]) : '—' }}</td>
                                    <td class="px-3 py-3 text-sm text-ink-muted" data-label="{{ __('Phone') }}">{{ \App\Services\StaffLocationReportService::phoneLabel($event) }}</td>
                                    <td class="min-w-[16rem] px-3 py-3" data-label="{{ __('Note') }}"><div>
                                        @if ($isOut && $canNote)
                                            <div class="flex items-end gap-2">
                                                <input
                                                    type="text" maxlength="255"
                                                    wire:model="notes.{{ $event->id }}"
                                                    wire:keydown.enter="saveNote({{ $event->id }})"
                                                    placeholder="{{ __('Reason (optional)') }}"
                                                    aria-label="{{ __('Note for the out at :time', ['time' => $event->event_time->format('H:i')]) }}"
                                                    class="u-input py-1.5 text-sm"
                                                    dusk="note-{{ $event->id }}"
                                                />
                                                <x-button variant="ghost" size="sm" type="button" wire:click="saveNote({{ $event->id }})" wire:loading.attr="disabled" wire:target="saveNote({{ $event->id }})" dusk="save-note-{{ $event->id }}">
                                                    <span wire:loading.remove wire:target="saveNote({{ $event->id }})">{{ __('Save') }}</span>
                                                    <span wire:loading wire:target="saveNote({{ $event->id }})">{{ __('Saving…') }}</span>
                                                </x-button>
                                            </div>
                                            @error('notes.'.$event->id)
                                                <p class="mt-1 text-sm text-error" role="alert">{{ $message }}</p>
                                            @enderror
                                        @elseif ($event->note)
                                            <span class="text-ink">{{ $event->note }}</span>
                                        @else
                                            <span class="text-ink-muted">—</span>
                                        @endif
                                        @if ($event->note && $event->noted_at)
                                            <span class="mt-1 block text-sm text-ink-muted">{{ __('By :name, :time', ['name' => $event->notedBy?->name ?? '—', 'time' => $event->noted_at->format('d/m/Y H:i')]) }}</span>
                                        @endif</div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-ink-muted">{{ __('Only counted ins and outs make the day. A note explains an out; it does not change the attendance.') }}</p>
            @endif

            <x-slot:footer>
                <x-button variant="ghost" type="button" x-on:click="shut()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
