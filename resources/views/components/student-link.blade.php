@props([
    // A Student model, or the student's id (then pass `name` too).
    'student',
    // The text shown. Defaults to the student's full name.
    'name' => null,
    // Whether to paint the small "opens in a new tab" mark after the text.
    // Off when the link wraps a photograph.
    'icon' => true,
])

@php
    /*
     | A student's name in a side panel, opening their record (the Students
     | page with that student's panel open) in a NEW TAB - so a teacher at the
     | fee counter or on a certificate does not lose the panel they are in.
     |
     | Only for staff who may open the Students page. A parent's login - and
     | anyone without students.view - gets the same text, unlinked: a link
     | they cannot follow is worse than none.
     |
     | No wire:navigate: a new tab is a full page load by definition.
     */
    $id = is_object($student) ? (int) $student->id : (int) $student;
    $text = $name ?? (is_object($student) ? $student->fullName() : '');
    $user = auth()->user();

    $linked = $id > 0
        && $user
        && \Illuminate\Support\Facades\Gate::forUser($user)->allows('students.view')
        && ! app(\App\Support\Access\TeachingScope::class)->isParent($user);

    $hasSlot = trim((string) $slot) !== '';
@endphp

@if ($linked)
    <a
        href="{{ route('students.index', ['student' => $id]) }}"
        target="_blank"
        rel="noopener"
        dusk="student-link"
        @if ($hasSlot) aria-label="{{ __('Open :name’s record', ['name' => $text]) }} {{ __('(opens in a new tab)') }}" title="{{ __('Open :name’s record in a new tab', ['name' => $text]) }}" @endif
        {{ $attributes->merge(['class' => $hasSlot
            ? 'flex shrink-0 transition-opacity hover:opacity-80 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper'
            : 'underline decoration-line underline-offset-4 transition-colors hover:text-copper-text hover:decoration-copper focus-visible:text-copper-text']) }}
    >@if ($hasSlot){{ $slot }}@else{{ $text }}@if ($icon)<svg class="ml-1 inline-block h-[0.7em] w-[0.7em] align-baseline" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M5 2H2v8h8V7M7 1.5h3.5V5M10.5 1.5 5.5 6.5"/></svg>@endif<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>@endif</a>
@elseif ($hasSlot)
    {{ $slot }}
@else
    <span {{ $attributes }}>{{ $text }}</span>
@endif
