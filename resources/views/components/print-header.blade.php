{{--
    The letterhead at the top of a page printed from the browser - hidden on
    screen, first on paper. The school's own print header image when it has
    one (Settings → School details), otherwise a header made from its details
    (App\Support\Printing\Letterhead). PDFs use pdf/partials/letterhead.
--}}
@props(['title' => null])

@php
    $school = app(\App\Support\Context\SchoolContext::class)->school();
    $lines = \App\Support\Printing\Letterhead::lines($school);
@endphp

<div data-print-only {{ $attributes->merge(['class' => 'mb-4']) }}>
    @if ($school?->hasPrintHeader())
        <img src="{{ route('files.print-header') }}?v={{ $school->updated_at?->timestamp }}" alt="{{ $school->name }}" class="block max-h-32 w-full object-contain">
    @else
        <div class="flex items-center gap-4 border-b-2 border-copper pb-3">
            @if ($school?->hasLogo())
                <img src="{{ route('files.logo') }}?v={{ $school->updated_at?->timestamp }}" alt="" class="h-16 w-16 object-contain">
            @endif
            <div @class(['min-w-0 flex-1', 'text-center' => ! $school?->hasLogo()])>
                <p class="text-xl font-bold text-ink">{{ $school?->name }}</p>
                @foreach ($lines as $line)
                    <p class="text-sm text-ink-soft">{{ $line }}</p>
                @endforeach
            </div>
        </div>
    @endif

    @if ($title)
        <p class="mt-3 text-center text-lg font-semibold tracking-wide text-ink uppercase">{{ $title }}</p>
    @endif
</div>
