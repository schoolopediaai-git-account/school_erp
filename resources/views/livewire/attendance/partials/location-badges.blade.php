{{--
 | What automatic staff attendance says about a day: a pin when the staff
 | app's location made it, a camera ("Face") when a face scan on the kiosk
 | phone made it, "auto" when the check-out was put in at school end, "sent late"
 | when a time came from a phone that was offline, and Early in / Early out /
 | Late out against the school timings (StaffLocationSetting::timeBadges()).
 | Text with every mark, so it never rests on the icon or a colour alone.
 | Needs $mark (StaffAttendance); $timings (StaffLocationSetting) optional,
 | passed by a list so the settings row is read once.
--}}
@php $timeBadges = ($timings ?? \App\Models\StaffLocationSetting::current())->timeBadges($mark); @endphp
@if ($mark && $mark->source === \App\Models\StaffAttendance::SOURCE_LOCATION)
    <span class="inline-flex items-center gap-1 text-copper-text" title="{{ __('Marked by the staff app’s location') }}" data-badge="location">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="h-3.5 w-3.5 shrink-0" aria-hidden="true">
            <path d="M10 18s-5.5-5.2-5.5-9.5a5.5 5.5 0 1 1 11 0C15.5 12.8 10 18 10 18Z" /><circle cx="10" cy="8.5" r="2" />
        </svg>
        <span class="t-overline">{{ __('Location') }}</span>
    </span>
@endif
@if ($mark && $mark->source === \App\Models\StaffAttendance::SOURCE_FACE)
    <span class="inline-flex items-center gap-1 text-copper-text" title="{{ __('Marked by a face scan on the kiosk phone') }}" data-badge="face">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="h-3.5 w-3.5 shrink-0" aria-hidden="true">
            <path d="M2.5 7a1.5 1.5 0 0 1 1.5-1.5h2l1.5-2h5l1.5 2h2A1.5 1.5 0 0 1 17.5 7v8a1.5 1.5 0 0 1-1.5 1.5H4A1.5 1.5 0 0 1 2.5 15V7Z" /><circle cx="10" cy="10.5" r="3" />
        </svg>
        <span class="t-overline">{{ __('Face') }}</span>
    </span>
@endif
@if ($mark && $mark->check_out_auto)
    <span class="t-overline border border-line-strong px-1.5 py-0.5 text-ink-muted" title="{{ __('No check-out came; it was put in at school end time') }}" data-badge="auto">{{ __('Auto') }}</span>
@endif
@if ($mark && ($mark->check_in_sent_late || $mark->check_out_sent_late))
    <span class="t-overline border border-warning px-1.5 py-0.5 text-warning" title="{{ __('A time came from a phone that was offline and sent it later') }}" data-badge="sent-late">{{ __('Sent late') }}</span>
@endif
@if ($timeBadges['early_in'])
    <span class="t-overline border border-success px-1.5 py-0.5 text-success" title="{{ __('In before school start time') }}" data-badge="early-in">{{ __('Early in') }}</span>
@endif
@if ($timeBadges['early_out'])
    <span class="t-overline border border-warning px-1.5 py-0.5 text-warning" title="{{ __('Out before school end time') }}" data-badge="early-out">{{ __('Early out') }}</span>
@endif
@if ($timeBadges['late_out'])
    <span class="t-overline border border-line-strong px-1.5 py-0.5 text-ink" title="{{ __('Out after school end time') }}" data-badge="late-out">{{ __('Late out') }}</span>
@endif
