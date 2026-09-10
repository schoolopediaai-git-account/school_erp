@props(['size' => 'sm', 'invert' => false, 'showName' => true, 'stack' => false])

@php
    /*
     | The school's identity, in one place. Sidebar, sign-in screen and anywhere
     | else that needs it read from here, so uploading a logo in Settings shows
     | up everywhere at once rather than in whichever view remembered to ask.
     |
     | Falls back to the first letter of the school name, so a school that has
     | not uploaded anything still gets a mark rather than a gap.
     */
    $school = app(App\Support\Context\SchoolContext::class)->school();
    $name = $school?->name ?? config('app.name');

    // 'lg' is the sidebar size: 80px, big enough to actually read a crest.
    $box = ['sm' => 'h-7 w-7', 'md' => 'h-12 w-12', 'lg' => 'h-20 w-20'][$size] ?? 'h-7 w-7';
    $text = ['sm' => 'text-[15px]', 'md' => 'text-xl', 'lg' => 'text-[15px]'][$size] ?? 'text-[15px]';
@endphp

<span {{ $attributes->merge([
    'class' => $stack ? 'flex flex-col items-center gap-3 text-center' : 'flex items-center gap-3',
]) }}>
    @if ($school?->hasLogo())
        {{-- Contained, not cropped: a school crest is not a square. --}}
        {{-- The response is cacheable for an hour, so the version stamp is
             what makes a replaced logo appear immediately. --}}
        <img
            src="{{ route('files.logo') }}?v={{ $school->updated_at?->timestamp }}"
            alt="{{ $name }}"
            class="{{ $box }} shrink-0 object-contain"
        >
    @else
        <span @class([
            't-overline grid shrink-0 place-items-center',
            $box,
            'bg-surface text-ink' => $invert,
            'bg-copper text-ink-invert' => ! $invert,
        ])>{{ str($name)->substr(0, 1)->upper() }}</span>
    @endif

    @if ($showName)
        {{-- Real school names are long. Two lines beats an ellipsis that hides
             which of three "St Xavier" schools this is. --}}
        <span @class([
            'line-clamp-2 leading-tight font-medium',
            $text,
            'text-ink-invert' => $invert,
            'text-ink' => ! $invert,
        ])>{{ $name }}</span>
    @endif
</span>
