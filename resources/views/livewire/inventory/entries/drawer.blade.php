{{--
 | One stock entry, read in a drawer (M19-24). Expects $entry (from
 | StockEntryBrowser::find), $billUrl, $canCorrect, $tz, $trim, and
 | $accounts (Entries::inAccounts - null unless the person sees the books).
--}}
@php
    use App\Models\Inventory\StockEntry;
    use App\Support\Fees\Money;
    use App\Support\Files\Attachment;

    // A purchase and a sale carry the rate typed; everything else moves at cost.
    $isIn = in_array($entry->type, [StockEntry::RECEIVE, StockEntry::OPENING, StockEntry::SALE], true);
    $mayCorrect = $canCorrect && $entry->status === StockEntry::POSTED && ! $entry->isReversal();
@endphp

<x-drawer wire:key="stock-entry-drawer" close="closeEntry" :label="__('Entry :number', ['number' => $entry->number])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ $entry->typeLabel() }} · {{ $entry->entry_date->format('d/m/Y') }}</p>
        <h2 class="t-num pt-1 text-xl leading-7 font-medium text-ink" dusk="entry-number">{{ $entry->number }}</h2>
        <div class="flex flex-wrap items-center gap-3 pt-2">
            @include('livewire.inventory.entries.status', ['row' => $entry])
            <span class="t-num text-lead font-medium text-ink">{{ Money::rupees((float) $entry->total_amount) }}</span>
        </div>
    </x-slot:header>

    {{-- The correction it is linked to, first: it changes how everything below reads. --}}
    @if ($entry->isReversed() && $entry->reversedBy)
        <div class="flex flex-col gap-1 border-l-[3px] border-l-error bg-error-fill px-4 py-3" dusk="entry-reversed">
            <p class="text-body text-ink">
                {{ __('Corrected by') }}
                <button type="button" wire:click="show({{ $entry->reversedBy->id }})" class="t-num font-medium underline underline-offset-4">{{ $entry->reversedBy->number }}</button>
                {{ __('on :date', ['date' => $entry->reversedBy->entry_date->format('d/m/Y')]) }}@if ($entry->reversedBy->creator) {{ __('by :name', ['name' => $entry->reversedBy->creator->name]) }}@endif.
                {{ __('This entry no longer counts in the stock.') }}
            </p>
            @if ($entry->reversal_reason)
                <p class="text-sm text-ink-soft">{{ __('Reason') }}: {{ $entry->reversal_reason }}</p>
            @endif
        </div>
    @elseif ($entry->isReversal() && $entry->reverses)
        <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" dusk="entry-reverses">
            <p class="text-body text-ink">
                {{ __('This correction undoes') }}
                <button type="button" wire:click="show({{ $entry->reverses->id }})" class="t-num font-medium underline underline-offset-4">{{ $entry->reverses->number }}</button>
                {{ __('of :date. Every quantity below went the other way.', ['date' => $entry->reverses->entry_date->format('d/m/Y')]) }}
            </p>
            @if ($entry->notes)
                <p class="text-sm text-ink-soft">{{ __('Reason') }}: {{ $entry->notes }}</p>
            @endif
        </div>
    @endif

    {{-- The head of the entry --}}
    <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <dt class="t-overline text-ink-muted">{{ $entry->type === StockEntry::TRANSFER ? __('From store') : __('Store') }}</dt>
            <dd class="pt-1 text-body text-ink">{{ $entry->store?->name ?? '—' }}</dd>
        </div>
        @if ($entry->to_store_id)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('To store') }}</dt>
                <dd class="pt-1 text-body text-ink">{{ $entry->toStore?->name ?? '—' }}</dd>
            </div>
        @endif
        @if ($entry->type === StockEntry::RECEIVE || $entry->vendor_ledger_id)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Shop') }}</dt>
                <dd class="pt-1 text-body text-ink">{{ $entry->vendor?->name ?? __('No shop (cash)') }}</dd>
            </div>
        @endif
        @if ($entry->bill_no)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Bill number') }}</dt>
                <dd class="t-num pt-1 text-body text-ink">{{ $entry->bill_no }}@if ($entry->bill_date) · {{ $entry->bill_date->format('d/m/Y') }}@endif</dd>
            </div>
        @endif
        @if ($entry->department_id || $entry->staff_id)
            <div>
                <dt class="t-overline text-ink-muted">{{ $entry->type === StockEntry::RETURN ? __('Returned by') : __('Given to') }}</dt>
                <dd class="pt-1 text-body text-ink">{{ $entry->staff?->fullName() ?? $entry->department?->name ?? '—' }}</dd>
            </div>
        @endif
        @if ($entry->student_id)
            <div>
                <dt class="t-overline text-ink-muted">{{ $entry->type === StockEntry::RETURN ? __('Returned by') : __('Student') }}</dt>
                <dd class="pt-1 text-body text-ink" dusk="entry-student">
                    {{ $entry->student?->fullName() ?? '—' }}
                    @if ($entry->student?->admission_no)
                        <span class="t-num block text-sm text-ink-muted">{{ $entry->student->admission_no }}</span>
                    @endif
                </dd>
            </div>
        @endif
        @if ($entry->payment)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Payment') }}</dt>
                <dd class="pt-1 text-body text-ink" dusk="entry-payment">
                    @include('livewire.inventory.entries.payment', ['row' => $entry])
                    @if ($entry->payment_ref)
                        <span class="t-num block text-sm text-ink-muted">{{ $entry->payment_ref }}</span>
                    @endif
                </dd>
            </div>
        @endif
        @if ($accounts !== null)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('In accounts') }}</dt>
                <dd class="pt-1 text-body text-ink" dusk="entry-accounts">
                    @if ($accounts['voucher'])
                        <a href="{{ $accounts['url'] }}" wire:navigate class="t-num font-medium underline underline-offset-4">{{ $accounts['voucher']->number }}</a>
                        @if ($accounts['voucher']->status === \App\Models\Accounts\Voucher::CANCELLED)
                            <span class="t-overline ml-1 bg-error-fill px-2 py-0.5 text-error">{{ __('Cancelled') }}</span>
                        @endif
                    @else
                        <span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Not in accounts') }}</span>
                        <span class="block pt-1 text-sm text-ink-muted">{{ __('Accounts did not take this entry - usually because the month is locked. Once the month is open, ask the admin to run accounts:post-inventory.') }}</span>
                    @endif
                </dd>
            </div>
        @endif
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Entered by') }}</dt>
            <dd class="pt-1 text-body text-ink">
                {{ $entry->creator?->name ?? '—' }}
                <span class="t-num block text-sm text-ink-muted">{{ $entry->created_at?->timezone($tz)->format('d/m/Y H:i') }}</span>
            </dd>
        </div>
        @if ($entry->attachment_path)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Bill photo') }}</dt>
                <dd class="pt-1">
                    @if ($billUrl)
                        <a href="{{ $billUrl }}" target="_blank" rel="noopener" dusk="entry-bill"
                            class="t-label inline-flex max-w-full items-center gap-1.5 border border-line-strong px-2 py-1 text-sm text-ink transition-colors duration-150 hover:border-copper hover:text-copper-text"
                            title="{{ $entry->attachment_name }}">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5 shrink-0" aria-hidden="true"><path d="M4 1.5h5.5L13 5v9.5H4zM9.5 1.5V5H13"/></svg>
                            <span class="truncate normal-case">{{ $entry->attachment_name }}</span>
                            <span class="shrink-0 text-ink-muted">· {{ Attachment::label($entry->attachment_mime, $entry->attachment_name, (int) $entry->attachment_bytes) }}</span>
                        </a>
                    @endif
                </dd>
            </div>
        @endif
        @if ($entry->notes && ! $entry->isReversal())
            <div class="sm:col-span-2 xl:col-span-3">
                <dt class="t-overline text-ink-muted">{{ __('Notes') }}</dt>
                <dd class="pt-1 text-body text-ink">{{ $entry->notes }}</dd>
            </div>
        @endif
    </dl>

    {{-- The lines --}}
    <section class="flex flex-col gap-4">
        <h3 class="t-overline border-b border-line pb-2 text-ink-muted">{{ trans_choice('{1}1 item|[2,*]:count items', $entry->lines->count(), ['count' => $entry->lines->count()]) }}</h3>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[32rem] border-collapse text-body" data-stack dusk="entry-lines">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Item') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('How many') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ $isIn ? __('Rate') : __('Cost') }}</th>
                        <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Value') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($entry->lines as $line)
                        <tr wire:key="entry-line-{{ $line->id }}" class="border-b border-line-soft last:border-0">
                            <td class="px-3 py-2.5 text-ink" data-cell="identity">
                                {{ $line->variant?->label() ?? __('Removed item') }}
                                @if ($line->reason)
                                    <span class="block text-sm text-ink-muted">{{ $line->reason->name }}</span>
                                @endif
                                @if ($line->notes)
                                    <span class="block text-sm text-ink-muted">{{ $line->notes }}</span>
                                @endif
                                @if ($line->due_back_date)
                                    <span class="t-num block text-sm text-ink-muted">{{ __('Back by :date', ['date' => $line->due_back_date->format('d/m/Y')]) }}</span>
                                @endif
                            </td>
                            <td class="t-num px-3 py-2.5 text-right text-ink" data-label="{{ __('How many') }}">
                                {{ $trim($line->qty) }} {{ $line->unit?->code }}
                                @if ((string) $line->factor !== '1.000')
                                    <span class="block text-sm text-ink-muted">= {{ $trim($line->base_qty) }} {{ $line->variant?->item?->unit?->code }}</span>
                                @endif
                            </td>
                            <td class="t-num px-3 py-2.5 text-right text-ink-soft" data-label="{{ $isIn ? __('Rate') : __('Cost') }}">{{ Money::rupees((float) $line->rate) }}</td>
                            <td class="t-num px-3 py-2.5 text-right font-medium text-ink" data-label="{{ __('Value') }}">{{ Money::rupees((float) $line->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <x-slot:footer>
        @if ($mayCorrect)
            <x-button wire:click="askCorrect" variant="ghost-danger" wire:loading.attr="disabled" wire:target="askCorrect" dusk="entry-correct">
                {{ __('Correct a mistake') }}
            </x-button>
            <p class="self-center text-sm text-ink-muted">{{ __('Puts the stock back as it was before this entry. Nothing is deleted.') }}</p>
        @elseif ($entry->isReversed())
            <p class="self-center text-sm text-ink-muted">{{ __('Already corrected. Enter it again if it was right in part.') }}</p>
        @endif
        <x-button variant="ghost" wire:click="closeEntry" class="ml-auto">{{ __('Close') }}</x-button>
    </x-slot:footer>
</x-drawer>
