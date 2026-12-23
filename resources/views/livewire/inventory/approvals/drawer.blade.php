{{--
 | One thing waiting, in full: a write-off's lines, reasons, value and photo,
 | or a count's differences and what moved since it began.
 | Expects $entry or $count, $countLines, $moved, $photoUrl.
--}}
@php
    use App\Models\Inventory\StockCount;
    use App\Models\Inventory\StockEntry;
    use App\Support\Fees\Money;

    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $tz = config('app.display_timezone', 'Asia/Kolkata');
    $waiting = $entry ? $entry->status === StockEntry::PENDING : $count->status === StockCount::SUBMITTED;
    $label = $entry ? $entry->number : __('Count of :store', ['store' => $count->store->name]);
@endphp

<x-drawer wire:key="approval-drawer" close="closeDrawer" :label="$label">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ $entry ? __('Damaged or lost') : __('Stock count') }} · {{ ($entry ? $entry->entry_date : $count->counted_on)->format('d/m/Y') }}</p>
        <h2 class="t-num pt-1 text-xl leading-7 font-medium text-ink">{{ $label }}</h2>
        @if ($entry)
            <p class="t-num pt-2 text-lead font-medium text-ink">{{ __('Worth about :value', ['value' => Money::rupees((float) $entry->total_amount)]) }}</p>
        @endif
    </x-slot:header>

    @unless ($waiting)
        <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">{{ __('This is no longer waiting to be passed.') }}</p>
    @endunless

    <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Store') }}</dt>
            <dd class="pt-1 text-body text-ink">{{ ($entry ? $entry->store : $count->store)?->name ?? '—' }}</dd>
        </div>
        <div>
            <dt class="t-overline text-ink-muted">{{ $entry ? __('Entered by') : __('Counted by') }}</dt>
            <dd class="pt-1 text-body text-ink">
                {{ ($entry ? $entry->creator : $count->counter)?->name ?? '—' }}
                @php $at = $entry ? $entry->created_at : $count->submitted_at; @endphp
                @if ($at)<span class="t-num block text-sm text-ink-muted">{{ $at->timezone($tz)->format('d/m/Y H:i') }}</span>@endif
            </dd>
        </div>
        @if ($entry && $photoUrl)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Photo') }}</dt>
                <dd class="pt-1"><a href="{{ $photoUrl }}" target="_blank" rel="noopener" class="t-label text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Open the photo') }}</a></dd>
            </div>
        @endif
        @if ($entry && $entry->notes)
            <div class="sm:col-span-2 xl:col-span-3">
                <dt class="t-overline text-ink-muted">{{ __('Note') }}</dt>
                <dd class="pt-1 text-body text-ink-soft">{{ $entry->notes }}</dd>
            </div>
        @endif
    </dl>

    @if ($entry)
        <x-fieldset :title="__('What is damaged or lost')" :columns="1">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[36rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Item') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('How many') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Why') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Value') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entry->lines as $line)
                            <tr wire:key="approval-line-{{ $line->id }}" class="border-b border-line-soft last:border-0">
                                <td class="px-4 py-3 align-top text-ink" data-cell="identity">{{ $line->variant->label() }}</td>
                                <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('How many') }}">{{ $trim($line->qty) }} {{ $line->unit->code }}</td>
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Why') }}">
                                    {{ $line->reason?->name ?? '—' }}
                                    @if ($line->notes)<span class="block text-sm text-ink-muted">{{ $line->notes }}</span>@endif
                                </td>
                                <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Value') }}">{{ Money::rupees((float) $line->amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="text-sm text-ink-muted">{{ __('The value is at the average cost on the day it was entered. Passing it takes the stock out at today’s average cost.') }}</p>
        </x-fieldset>
    @else
        @if ($moved !== [] && $waiting)
            <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" dusk="approval-moved">
                <p class="t-overline text-warning">{{ trans_choice('{1}1 item moved since the count began|[2,*]:count items moved since the count began', count($moved), ['count' => count($moved)]) }}</p>
                <p class="text-body text-ink">{{ __('Their difference may be off by what was received or given out while counting. They are marked below.') }}</p>
            </div>
        @endif

        <x-fieldset :title="__('Counted differently')" :columns="1">
            @if ($countLines->isEmpty())
                <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('Everything counted matches the computer. Passing it changes no stock.') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Item') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Computer') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Counted') }}</th>
                                <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Difference') }}</th>
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Why') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($countLines as $line)
                                @php $less = (float) $line->difference < 0; @endphp
                                <tr wire:key="approval-count-line-{{ $line->id }}" class="border-b border-line-soft last:border-0">
                                    <td class="px-4 py-3 align-top" data-cell="identity">
                                        <span class="block text-ink">{{ $line->variant->label() }}</span>
                                        @if (isset($moved[$line->item_variant_id]) && $waiting)
                                            <span class="t-overline mt-1 inline-block bg-warning-fill px-2 py-0.5 text-warning">{{ __('Moved since the count began') }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Computer') }}">{{ $trim($line->system_qty) }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Counted') }}">{{ $trim($line->counted_qty) }}</td>
                                    <td class="t-num px-4 py-3 text-right align-top font-medium text-error" data-label="{{ __('Difference') }}">
                                        {{ $less ? __(':n less', ['n' => ltrim($trim($line->difference), '-')]) : __(':n more', ['n' => $trim($line->difference)]) }}
                                    </td>
                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Why') }}">{{ $line->reason ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-fieldset>
    @endif

    <x-slot:footer>
        @if ($waiting)
            <x-button wire:click="askApprove" dusk="approval-approve">{{ __('Pass') }}</x-button>
            <x-button variant="ghost-danger" wire:click="askReject" dusk="approval-reject">{{ $entry ? __('Refuse') : __('Refuse') }}</x-button>
        @endif
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Close') }}</x-button>
    </x-slot:footer>
</x-drawer>
