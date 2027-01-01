{{--
 | Library -> My library books (MyBooks): the login's own books still out,
 | soonest due first. Read only. Below 768 each book is a card.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('My library books')"
        :subtitle="__('The books you have taken from the school library. To return a book or get more days, go to the library.')"
    />

    @if (! $staff)
        <div class="border-l-[3px] border-l-warning bg-surface-sunk px-5 py-4" data-no-staff>
            <p class="text-body font-medium text-ink">{{ __('This account is not linked to a staff record.') }}</p>
            <p class="mt-1 text-sm text-ink-muted">{{ __('Ask the office to link your login to your staff record.') }}</p>
        </div>
    @elseif (! $isMember && $issues->isEmpty())
        <div class="border-l-[3px] border-l-warning bg-surface-sunk px-5 py-4" data-not-member>
            <p class="text-body font-medium text-ink">{{ __('You are not a library member yet.') }}</p>
            <p class="mt-1 text-sm text-ink-muted">{{ __('Ask the librarian to add you on Library → Members.') }}</p>
        </div>
    @else
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" dusk="my-library-books">
            @if ($issues->isEmpty())
                <p class="text-body text-ink-muted">{{ __('You have no library books right now.') }}</p>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Book') }}</th>
                                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Library') }}</th>
                                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Given on') }}</th>
                                <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Return by') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted md:pr-6">{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($issues as $issue)
                                @php($late = $issue->daysLate())
                                <tr class="u-row border-b border-line-soft last:border-0" wire:key="my-book-{{ $issue->id }}">
                                    <td class="px-4 py-3 md:pl-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $issue->copy?->book?->title ?? '—' }}</span>
                                        <span class="t-num block text-sm text-ink-muted">{{ $issue->copy?->accession_no }}</span></div>
                                    </td>
                                    <td class="px-2.5 py-3" data-label="{{ __('Library') }}">{{ $issue->library?->name }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Given on') }}">{{ $issue->issued_at->format('d/m/Y') }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Return by') }}">{{ $issue->due_on->format('d/m/Y') }}</td>
                                    <td class="px-4 py-3 md:pr-6" data-label="{{ __('Status') }}">
                                        @if ($late > 0)
                                            <span class="t-overline inline-block w-fit bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ trans_choice('{1}1 day late|[2,*]:count days late', $late, ['count' => $late]) }}</span>
                                        @else
                                            <span class="t-overline inline-block w-fit bg-surface-tint px-2 py-0.5 whitespace-nowrap text-copper-text">{{ __('With you') }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif
</div>
