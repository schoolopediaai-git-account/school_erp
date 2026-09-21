@props(['name'])

{{--
    A stat tile's subject as a small illustration - books and a cap for
    students, a ticked month for attendance, coins and a note for fees - for
    the u-art hover. Inline SVG painted with the palette's own tokens, so it
    stays on brand, needs no image request and cannot break under a
    subfolder deploy.

    A subject without a scene falls back to its icon drawn large.
--}}
@php
    $scenes = [
        'students' => 'students',
        'attendance' => 'attendance',
        'fees' => 'fees',
        'accounts' => 'accounts',
        'todo' => 'todo',
        'sessions' => 'sessions',
        'check' => 'check',
        'exams' => 'exams',
        'notice' => 'notice',
        'leave' => 'leave',
        'staff' => 'staff',
        'subjects' => 'subjects',
        'timetable' => 'timetable',
        'register' => 'timetable',
        'load' => 'load',
        'sections' => 'school',
        'classes' => 'school',
        'school' => 'school',
    ];
    $scene = $scenes[$name] ?? null;
@endphp

@if ($scene)
    <svg viewBox="0 0 200 160" {{ $attributes->merge(['class' => 'u-art-img u-art-scene']) }} aria-hidden="true" focusable="false">
        @include('components.tile-art.'.$scene)
    </svg>
@else
    <x-nav-icon :name="$name" {{ $attributes->merge(['class' => 'u-art-img']) }} />
@endif
