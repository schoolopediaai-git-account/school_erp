@props(['name'])

@php
    /*
     | Nav icons, drawn inline rather than pulled from an icon font.
     |
     | They exist because the sidebar collapses to a rail: without them a
     | collapsed rail is a column of nothing. Stroke-only, 1.5px, on the same
     | 20px box, so they sit on one optical weight with the mono labels.
     */
    $paths = [
        'dashboard' => '<rect x="2.5" y="2.5" width="6" height="6"/><rect x="11.5" y="2.5" width="6" height="6"/><rect x="2.5" y="11.5" width="6" height="6"/><rect x="11.5" y="11.5" width="6" height="6"/>',
        'parents' => '<circle cx="6" cy="5.5" r="2.25"/><circle cx="14" cy="5.5" r="2.25"/><circle cx="10" cy="11.25" r="1.75"/><path d="M1.75 15.5c0-2.6 1.9-4.25 4.25-4.25M18.25 15.5c0-2.6-1.9-4.25-4.25-4.25M6.75 18c0-2 1.45-3.25 3.25-3.25S13.25 16 13.25 18"/>',
        'students' => '<circle cx="10" cy="6.5" r="3.25"/><path d="M3.5 17c0-3.2 2.9-5.25 6.5-5.25S16.5 13.8 16.5 17"/>',
        'attendance' => '<rect x="2.5" y="3.5" width="15" height="14"/><path d="M2.5 7.5h15M6.5 2v3M13.5 2v3M7 12l2 2 4-4"/>',
        'timetable' => '<rect x="2.5" y="3.5" width="15" height="14"/><path d="M2.5 8h15M7.5 8v9.5M12.5 8v9.5"/>',
        'exams' => '<path d="M4.5 2.5h11v15l-5.5-3-5.5 3z"/><path d="M7.5 7h5M7.5 10h5"/>',
        // A rupee, not a dollar: this is an Indian school's fee counter.
        'fees' => '<circle cx="10" cy="10" r="7.5"/><path d="M7.25 6.5h5.5M7.25 9h5.5M9 6.5c1.9 0 2.9 1 2.9 2.4 0 1.5-1.1 2.5-3 2.5H7.5l4.5 3.6"/>',
        'accounts' => '<path d="M2.5 7.5 10 3l7.5 4.5"/><path d="M4.5 7.5v8M8 7.5v8M12 7.5v8M15.5 7.5v8M2.5 17.5h15"/>',
        'school' => '<path d="M2.5 17.5h15M4.5 17.5V8L10 4.5 15.5 8v9.5"/><path d="M8.5 17.5v-4h3v4"/>',
        'classes' => '<rect x="2.5" y="4.5" width="15" height="11"/><path d="M6 8.5h8M6 11.5h5"/>',
        'sections' => '<rect x="2.5" y="2.5" width="6.5" height="15"/><rect x="11" y="2.5" width="6.5" height="6.5"/><rect x="11" y="11" width="6.5" height="6.5"/>',
        'sessions' => '<circle cx="10" cy="10" r="7.5"/><path d="M10 5.5V10l3 2"/>',
        'staff' => '<circle cx="7" cy="6.5" r="2.75"/><path d="M2 16.5c0-2.8 2.2-4.5 5-4.5s5 1.7 5 4.5"/><circle cx="14.5" cy="7.5" r="2"/><path d="M13 12.2c.5-.15 1-.2 1.5-.2 2 0 3.5 1.3 3.5 3.5"/>',
        'leave' => '<rect x="2.5" y="3.5" width="15" height="14"/><path d="M2.5 7.5h15M6.5 2v3M13.5 2v3"/><path d="m7.5 12.5 5 3M12.5 12.5l-5 3"/>',
        // Three books on a shelf, the last one leaning.
        'library' => '<path d="M2.5 17.5h15"/><rect x="3.5" y="4" width="3" height="13.5"/><rect x="7.5" y="6" width="3" height="11.5"/><path d="m11.75 7.4 2.9-.78 2.85 10.65-2.9.78z"/>',
        'payroll' => '<rect x="2" y="5" width="16" height="10"/><circle cx="10" cy="10" r="2.5"/><path d="M5 10h.01M15 10h.01"/>',
        'roles' => '<path d="M10 2.5 3.5 5v4.5c0 3.6 2.7 6.6 6.5 8 3.8-1.4 6.5-4.4 6.5-8V5z"/><path d="m7.5 10 1.8 1.8L13 8"/>',
        'lists' => '<path d="M7 5h10.5M7 10h10.5M7 15h10.5"/><path d="M2.5 5h1.5M2.5 10h1.5M2.5 15h1.5"/>',
        'subjects' => '<path d="M3 4.5h5.5a2 2 0 0 1 2 2v9a1.5 1.5 0 0 0-1.5-1.5H3z"/><path d="M17 4.5h-5.5a2 2 0 0 0-2 2v9a1.5 1.5 0 0 1 1.5-1.5H17z"/>',
        // A sheet with a rising line: a report, not a list.
        'register' => '<rect x="3.5" y="2.5" width="13" height="15"/><path d="M6.5 14l2.5-3 2 1.5 2.5-4"/><path d="M6.5 6h4"/>',
        // A calendar with one day ringed: a day the school is shut.
        'bell' => '<path d="M5 14.5V9a5 5 0 0 1 10 0v5.5l1.5 1.5h-13z"/><path d="M8.5 18h3M10 2.5V4"/>',
        'rooms' => '<path d="M3.5 17.5h13M5.5 17.5V3.5h9v14"/><circle cx="11.75" cy="10.5" r=".75"/>',
        'load' => '<path d="M3 15a7 7 0 1 1 14 0"/><path d="M10 15l3.5-4.5M3 15h2M15 15h2"/>',
        'holidays' =>'<rect x="2.5" y="3.5" width="15" height="14"/><path d="M2.5 7.5h15M6.5 2v3M13.5 2v3"/><circle cx="10" cy="12.5" r="2.25"/>',
        // Permissions: a key, because the page decides who opens what.
        'key' => '<circle cx="6.5" cy="13.5" r="3.5"/><path d="m9 11 8.5-8.5M14.5 5.5l2 2M12.5 7.5l1.5 1.5"/>',
        'todo' => '<path d="m2.5 5.5 1.5 1.5 2.5-2.5M2.5 13.5 4 15l2.5-2.5"/><path d="M9.5 5.5h8M9.5 13.5h8"/>',
        // A sheet pinned to a board, not a megaphone: this board is read,
        // not shouted, and the pin is what says "put up" at 20px.
        'notice' => '<path d="M4 4.5h12v13l-2-1.5-2 1.5-2-1.5-2 1.5-2-1.5z"/><path d="M7 8.5h6M7 11.5h4"/><circle cx="10" cy="2.5" r="1.5"/>',
        'results' => '<circle cx="10" cy="12" r="5"/><path d="M7 2.5h6l-1.5 5M7 2.5l1.5 5"/><path d="m10 9.75.8 1.6 1.7.25-1.25 1.2.3 1.7-1.55-.8-1.55.8.3-1.7-1.25-1.2 1.7-.25z"/>',
        'check' => '<circle cx="10" cy="10" r="7.5"/><path d="m6.75 10.25 2.25 2.25 4.25-4.5"/>',
        // Not a nav entry: the sidebar toggle. A panel with its rail marked
        // off - the same shape the button actually produces.
        'drawer' => '<rect x="2.5" y="3.5" width="15" height="13"/><path d="M8 3.5v13"/>',
        // A speech bubble: the school assistant, and Bot training.
        // A photo frame: a sun over two hills (Gallery).
        'gallery' => '<rect x="2.5" y="3.5" width="15" height="13"/><circle cx="7" cy="8" r="1.5"/><path d="m2.5 14.5 4.5-4 3.5 3 2.5-2 4.5 4"/>',
        'chat' => '<path d="M2.5 4.5h15v9.5h-8l-4 3.5V14h-3z"/><path d="M6 8h8M6 11h5"/>',
        'settings' => '<circle cx="10" cy="10" r="2.75"/><path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M15.3 4.7l-1.4 1.4M6.1 13.9l-1.4 1.4"/>',
    ];
@endphp

<svg
    viewBox="0 0 20 20"
    fill="none"
    stroke="currentColor"
    stroke-width="1.5"
    stroke-linecap="square"
    {{ $attributes->merge(['class' => 'h-5 w-5 shrink-0']) }}
    aria-hidden="true"
>{!! $paths[$name] ?? $paths['dashboard'] !!}</svg>
