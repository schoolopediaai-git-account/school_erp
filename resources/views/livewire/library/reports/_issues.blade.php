{{--
 | A table of lendings - the register and both histories. $without leaves
 | out the column the report is already about ('borrower' on a student's
 | history, 'title' on a book's). Status always carries its word, never
 | only its colour.
--}}
@php
    $without ??= null;
    $tones = [
        'late' => 'bg-error-fill text-error',
        'lost' => 'bg-error-fill text-error',
        'damaged' => 'bg-error-fill text-error',
        'returned_late' => 'bg-warning-fill text-warning',
        'out' => 'bg-surface-tint text-copper-text',
        'returned' => 'bg-success-fill text-success',
    ];
@endphp

<div class="overflow-x-auto md:-mx-6">
    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
        <thead>
            <tr class="border-b border-line bg-surface-sunk text-left">
                <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Given on') }}</th>
                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ $without === 'title' ? __('Book number') : __('Book') }}</th>
                @if ($without !== 'borrower')
                    <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Student or staff') }}</th>
                    <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                @endif
                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Return by') }}</th>
                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Returned on') }}</th>
                <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Days late') }}</th>
                <th class="t-overline px-4 py-3 text-ink-muted md:pr-6">{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($issueRows as $id => $row)
                <tr class="u-row border-b border-line-soft last:border-0" wire:key="issue-{{ $id }}">
                    <td class="t-num px-4 py-3 whitespace-nowrap md:pl-6" data-label="{{ __('Given on') }}">{{ $row['issued_on']->format('d/m/Y') }}</td>
                    <td class="px-2.5 py-3" data-cell="identity">
                        @if ($without !== 'title')
                            <span class="block font-medium text-ink">{{ $row['title'] }}</span>
                        @endif
                        <span @class(['t-num block whitespace-nowrap', 'text-sm text-ink-muted' => $without !== 'title', 'font-medium text-ink' => $without === 'title'])>{{ $row['book_no'] }}</span>
                    </td>
                    @if ($without !== 'borrower')
                        <td class="px-2.5 py-3" data-label="{{ __('Student or staff') }}">
                            <span class="block whitespace-nowrap text-ink">{{ $row['borrower'] }}</span>
                            <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['member_id'] }}</span>
                        </td>
                        <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                    @endif
                    <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Return by') }}">{{ $row['due_on']->format('d/m/Y') }}</td>
                    <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Returned on') }}">{{ $row['returned_on']?->format('d/m/Y') ?? '—' }}</td>
                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Days late') }}">{{ $row['days_late'] ?: '—' }}</td>
                    <td class="px-4 py-3 md:pr-6" data-label="{{ __('Status') }}">
                        <span class="t-overline inline-block w-fit px-2 py-0.5 whitespace-nowrap {{ $tones[$row['state']] ?? '' }}">{{ $row['state_label'] }}</span>
                        @if ($row['note'] !== '')
                            <span class="mt-1 block max-w-64 text-sm text-ink-soft">{{ $row['note'] }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@include('livewire.library.reports._pages')
