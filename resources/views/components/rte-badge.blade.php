@props([
    // A Student model. Lists that carry plain rows pass `rte` instead.
    'student' => null,
    // Whether the student is RTE, when there is no model to ask.
    'rte' => null,
])

@php
    /*
     | The RTE mark beside a student's name in every student list (owner,
     | 2026-10-15: "with out filter i pata chale konsa student rte wala hai").
     |
     | RTE here means what the Students page's "RTE students" list means:
     | ticked as RTE on the form, or given RTE as the fee concession - the
     | same child said another way. The lookup id is read once per request.
     */
    $isRte = $rte;

    if ($isRte === null && $student) {
        $rteConcession = once(fn () => app(\App\Support\Lookups\LookupCatalogue::class)->find('concession_type', 'RTE'));
        $isRte = (bool) $student->is_rte
            || ($rteConcession && (int) $student->concession_type_id === (int) $rteConcession);
    }
@endphp

@if ($isRte)
    <span data-rte {{ $attributes->merge(['class' => 't-overline inline-block bg-amber-fill px-2 py-0.5 align-middle text-copper-text']) }} title="{{ __('Admitted under the RTE quota') }}">{{ __('RTE') }}</span>
@endif
