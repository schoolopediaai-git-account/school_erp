{{--
    The status buttons for one person. Needs $id, $name, $codes, $readOnly and
    an attendanceGrid() scope around it.

    Phone: every status in one full-width row under the name, equal buttons,
    each a comfortable thumb target - nothing behind a "more" button, so a
    leave is one tap like an absence. Wider: the same buttons, compact, beside
    the name. The code letter is always printed, so a state never rests on
    colour alone.
--}}
@use('App\Support\Attendance\AttendanceStatus', 'Status')
@php
    $idle = 'border-line-strong bg-surface-raised text-ink-muted hover:border-copper hover:text-copper-text';
    $cols = [5 => 'grid-cols-5', 6 => 'grid-cols-6'][count($codes)] ?? 'grid-cols-5';
@endphp

<div class="grid w-full {{ $cols }} gap-1.5 sm:flex sm:w-auto sm:shrink-0" data-guide="status" role="radiogroup" aria-label="{{ __('Attendance for :name', ['name' => $name]) }}">
    @foreach ($codes as $code)
        <button
            type="button"
            role="radio"
            x-on:click="set({{ $id }}, '{{ $code }}')"
            :aria-checked="marks[{{ $id }}] === '{{ $code }}'"
            :class="marks[{{ $id }}] === '{{ $code }}' ? @js(Status::chipClasses($code).' font-medium') : @js($idle)"
            class="t-label flex h-11 items-center justify-center border text-sm transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-60 sm:h-9 sm:min-w-10 sm:px-2 sm:text-sm"
            title="{{ Status::label($code) }}"
            aria-label="{{ Status::label($code) }}"
            @disabled($readOnly)
        >{{ $code }}</button>
    @endforeach
</div>
