{{--
 | A Smart class subject's icon (smart-class-elibrary-plan.md 3.3, E14.1):
 | the school's logo for the subject when it has one, else our own flat
 | closed book (SubjectIcons::SHAPES) in the subject's colour - the theme
 | copper when it has none. Decorative: the subject's name is always written
 | beside it, so it is hidden from screen readers.
 |
 | :subject  the Subject (or null with :colour, for a preview)
 | :colour   a colour to draw with instead of the subject's (the drawer's live pick)
 | :src      a picture to show instead (a logo just picked, before saving)
 | :book     true = draw the book even when the subject has a logo ("Remove logo" ticked)
 | class     the size (required - there is no default), like "size-10"
--}}
@props(['subject' => null, 'colour' => null, 'src' => null, 'book' => false])

@use('App\Services\SmartClass\SubjectIcons')

@php
    $logo = $src;

    if ($logo === null && ! $book && $subject !== null && filled($subject->icon_path)) {
        $logo = route('smartclass.elibrary.subject-icon', [
            'subject' => $subject->id,
            'v' => ($subject->updated_at?->getTimestamp() ?? 0).'.'.SubjectIcons::VERSION,
        ]);
    }

    $chosen = $colour ?? $subject?->colour;
    $own = is_string($chosen) && preg_match('/^#[0-9a-fA-F]{6}$/', $chosen) === 1;
    [$main, $deep] = SubjectIcons::paints($own ? $chosen : null);
    $paint = [
        'main' => $own ? $main : 'var(--color-copper)',
        'deep' => $own ? $deep : 'var(--color-copper-deep)',
        'paper' => SubjectIcons::PAPER,
    ];
    $grid = SubjectIcons::GRID;
@endphp

@if ($logo !== null)
    <img src="{{ $logo }}" alt="" aria-hidden="true" loading="lazy" decoding="async"
        {{ $attributes->class(['shrink-0 object-contain']) }}>
@else
    <svg viewBox="0 0 {{ $grid }} {{ $grid }}" aria-hidden="true" focusable="false"
        {{ $attributes->class(['shrink-0']) }}>
        @foreach (SubjectIcons::SHAPES as [$x, $y, $w, $h, $kind])
            <rect x="{{ $x }}" y="{{ $y }}" width="{{ $w }}" height="{{ $h }}" style="fill: {{ $paint[$kind] }}" />
        @endforeach
    </svg>
@endif
