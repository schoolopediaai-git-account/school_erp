@props([
    // Which of the three pages this is: register, summary or log.
    'tab',
    // What to carry over to the other pages - the exam picked here.
    'query' => [],
])

{{-- The three pages of the marks register. They share one ability
     (exam.marks.register) and one menu entry. The page says which it is:
     on a Livewire update the request's route is no longer the page's. --}}
<nav {{ $attributes->merge(['class' => 'flex flex-wrap border-b border-line']) }} aria-label="{{ __('Marks register pages') }}">
    @foreach ([
        'register' => ['exams.register', __('Register')],
        'summary' => ['exams.register.summary', __('Summary')],
        'log' => ['exams.register.log', __('Log')],
    ] as $key => [$name, $text])
        <a href="{{ route($name, array_filter($query)) }}" wire:navigate
            @if ($tab === $key) aria-current="page" @endif
            @class([
                't-label -mb-px border-b-2 px-4 py-2.5 transition-colors',
                'border-copper text-copper-text' => $tab === $key,
                'border-transparent text-ink-soft hover:text-ink' => $tab !== $key,
            ])>{{ $text }}</a>
    @endforeach
</nav>
