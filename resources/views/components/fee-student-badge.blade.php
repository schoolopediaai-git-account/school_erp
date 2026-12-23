@props([
    // One answer of FeeReceiptStudents::forVouchers(), or null: no badge.
    'student' => null,
])

{{-- The student a fee voucher is for (owner, 2026-12-03): the admission
     number, under the voucher number. It opens the student on Collect fees
     (an LWTC receipt: on LWTC students) in a new tab, so the report stays
     where it was. --}}
@if ($student)
    @php
        $badge = 't-num inline-block bg-amber-fill px-2 py-0.5 text-sm whitespace-nowrap text-copper-text';
        $href = match (true) {
            $student['lwtc'] => Gate::allows('students.lwtc') ? route('fees.lwtc', ['search' => $student['admission_no']]) : null,
            Gate::allows('fees.collect') => route('fees.collect', ['search' => $student['admission_no'], 'student' => $student['id']]),
            default => null,
        };
    @endphp
    <span class="block pt-1" data-fee-student="{{ $student['id'] }}">
        @if ($href)
            <a href="{{ $href }}" target="_blank" rel="noopener"
                class="{{ $badge }} hover:underline focus-visible:outline-2 focus-visible:outline-copper"
                title="{{ __('Open the fees of :name', ['name' => $student['name']]) }}">{{ __('Adm. :no', ['no' => $student['admission_no']]) }}</a>
        @else
            <span class="{{ $badge }}" title="{{ $student['name'] }}">{{ __('Adm. :no', ['no' => $student['admission_no']]) }}</span>
        @endif
    </span>
@endif
