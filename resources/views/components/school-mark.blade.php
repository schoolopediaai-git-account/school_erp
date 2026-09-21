@props(['size' => 'sm', 'invert' => false, 'showName' => true, 'stack' => false, 'details' => false, 'framed' => null])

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
    // 'xl' is the sign-in screen's: an 80px logo in a framed 96px plate.
    $box = ['sm' => 'h-7 w-7', 'md' => 'h-12 w-12', 'lg' => 'h-20 w-20', 'xl' => 'h-20 w-20'][$size] ?? 'h-7 w-7';
    $text = ['sm' => 'text-body', 'md' => 'text-xl', 'lg' => 'text-body', 'xl' => 'text-3xl'][$size] ?? 'text-body';
    $xl = $size === 'xl';
    // The framed plate: always at xl, and on request elsewhere (the sidebar).
    $framed = $framed ?? $xl;
    // Inside anything marked .mark-compact (the collapsed sidebar rail, 96px
    // wide) a framed logo drops to 48px so the plate still fits.
    $compact = $framed ? 'in-[.mark-compact]:h-12 in-[.mark-compact]:w-12' : '';

    // Board, affiliation and town under the name - what tells a parent this
    // is their school and not another with the same name. Only what is filled in.
    $facts = $details && $school ? array_values(array_filter([
        $school->board_code,
        $school->affiliation_no ? __('Affiliation No. :no', ['no' => $school->affiliation_no]) : null,
        collect([$school->city, $school->state])->filter()->join(', ') ?: null,
    ])) : [];
@endphp

<span {{ $attributes->merge([
    'class' => $stack
        ? 'flex flex-col items-center text-center '.($xl ? 'gap-5' : 'gap-3')
        : 'flex items-center '.($xl ? 'gap-5 sm:gap-6' : 'gap-3'),
]) }}>
    {{-- Framed, the logo sits on a plate with a hairline frame around it, so a
         photo or a crest reads as a badge on any background. No resting
         shadow (design overrides). --}}
    @if ($framed)
        <span @class([
            'grid shrink-0 place-items-center p-2 outline-1 outline-offset-4 in-[.mark-compact]:p-1 in-[.mark-compact]:outline-offset-2',
            'bg-on-dark outline-on-dark/25' => $invert,
            'border border-line bg-surface-raised outline-line' => ! $invert,
        ])>
    @endif

    @if ($school?->hasLogo())
        {{-- Contained, not cropped: a school crest is not a square. --}}
        {{-- The response is cacheable for an hour, so the version stamp is
             what makes a replaced logo appear immediately. --}}
        <img
            src="{{ route('files.logo') }}?v={{ $school->updated_at?->timestamp }}"
            alt="{{ $name }}"
            class="{{ $box }} {{ $compact }} shrink-0 object-contain"
        >
    @else
        <span @class([
            'grid shrink-0 place-items-center',
            $xl ? 'text-3xl font-medium' : 't-overline',
            $box,
            $compact,
            'bg-surface text-ink' => $invert && ! $xl,
            'bg-copper text-ink-invert' => ! $invert || $xl,
        ])>{{ str($name)->substr(0, 1)->upper() }}</span>
    @endif

    @if ($framed)
        </span>
    @endif

    @if ($showName)
        <span @class(['flex min-w-0 flex-col', 'gap-2.5' => $xl, 'items-center' => $stack])>
            {{-- Real school names are long. Two lines beats an ellipsis that hides
                 which of three "St Xavier" schools this is. --}}
            <span @class([
                'line-clamp-2 leading-tight font-medium',
                'tracking-[-0.015em] text-balance' => $xl,
                $text,
                'text-on-dark' => $invert,
                'text-ink' => ! $invert,
            ])>{{ $name }}</span>

            @if ($facts)
                <span @class([
                    't-overline flex flex-wrap items-center gap-x-3 gap-y-1',
                    'justify-center' => $stack,
                    'text-on-dark-muted' => $invert,
                    'text-ink-muted' => ! $invert,
                ])>
                    {{-- Each dot travels with the fact after it, and a fact never
                         breaks inside, so a wrap never strands a dot at a line end. --}}
                    @foreach ($facts as $fact)
                        <span class="inline-flex items-center gap-3 whitespace-nowrap">
                            @unless ($loop->first)
                                <span class="h-1 w-1 shrink-0 bg-amber" aria-hidden="true"></span>
                            @endunless
                            {{ $fact }}
                        </span>
                    @endforeach
                </span>
            @endif
        </span>
    @endif
</span>
