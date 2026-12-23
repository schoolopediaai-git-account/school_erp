{{--
 | The count sheet, in a drawer (the whole screen on a phone). Grouped by
 | category; each line: item and size, what the computer says (hidden when
 | counting blind), the count, and the difference worked out as it is typed
 | - red "less" / "more", green "matches", always in words. A difference
 | asks why. Sent on, the sheet reads only.
 | Expects $count, $sheet, $categories, $summary, $movedCount, $canApprove.
--}}
@php
    use App\Models\Inventory\StockCount;

    $draft = $count->status === StockCount::DRAFT;
    $hidden = $draft && $blind;
    $showOptions = ['all' => __('Everything'), 'left' => __('Not counted yet'), 'differ' => __('Only differences')];
    $lessText = __(':n less');
    $moreText = __(':n more');
@endphp

<x-drawer wire:key="count-sheet-drawer" close="closeSheet" :label="__('Count of :store', ['store' => $count->store->name])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Stock count') }} · {{ $count->counted_on->format('d/m/Y') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $count->store->name }}</h2>
        <div class="flex flex-wrap items-center gap-3 pt-2">
            @include('livewire.inventory.stock-counts.status', ['row' => $count])
            <span class="t-num text-sm text-ink-soft" dusk="count-progress">{{ __(':counted of :lines counted · :differ differ', ['counted' => $summary['counted'], 'lines' => $summary['lines'], 'differ' => $summary['differ']]) }}</span>
        </div>
    </x-slot:header>

    @error('sheet')
        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="count-refused">{{ $message }}</p>
    @enderror

    @if ($count->status === StockCount::REJECTED && $count->rejected_reason)
        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-ink">{{ __('Refused: :reason', ['reason' => $count->rejected_reason]) }}</p>
    @elseif ($count->status === StockCount::APPROVED)
        <p class="border-l-[3px] border-l-success bg-success-fill px-4 py-3 text-body text-ink">
            {{ $count->stock_entry_id ? __('Passed. The stock is put right to match the count.') : __('Passed. Everything matched.') }}
        </p>
    @elseif ($count->status === StockCount::SUBMITTED)
        <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">{{ __('Sent to be passed. Nothing in the stock changes until it is passed.') }}</p>
    @endif

    @if ($movedCount > 0 && in_array($count->status, [StockCount::DRAFT, StockCount::SUBMITTED], true))
        <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3" dusk="count-moved">
            <p class="t-overline text-warning">{{ trans_choice('{1}1 item moved since you started|[2,*]:count items moved since you started', $movedCount, ['count' => $movedCount]) }}</p>
            <p class="text-body text-ink">{{ __('Something was received or given out after this count began. For those items, the computer’s figure here is from the start, so their difference may be off by what moved. They are marked below.') }}</p>
        </div>
    @endif

    {{-- Finding a line on a long sheet --}}
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
        <x-form.field name="find" type="search" :label="__('Find an item')" wire:model.live.debounce.400ms="find" autocomplete="off" />
        @if (count($categories) > 1)
            <x-form.select name="category" :label="__('Category')" :options="$categories" :keyed="true" :placeholder="__('Every category')" wire:model.live="category" />
        @endif
        <x-form.select name="show" :label="__('Show')" :options="$showOptions" :keyed="true" wire:model.live="show" />
        @if ($draft)
            <div class="flex items-end pb-2">
                <x-form.checkbox name="blind" :label="__('Hide the computer’s figures while counting')" wire:model.live="blind" />
            </div>
        @endif
    </div>

    <div wire:loading.delay wire:target="find,category,show,blind" class="t-overline text-ink-muted">{{ __('Loading…') }}</div>

    @if ($sheet === [])
        <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">
            {{ $summary['lines'] === 0 ? __('This store has no items to count. Add items on Store setup first.') : __('No lines match. Change what is shown above.') }}
        </p>
    @endif

    @foreach ($sheet as $categoryName => $rows)
        <section class="flex flex-col" wire:key="count-cat-{{ md5($categoryName) }}" aria-label="{{ $categoryName }}">
            <h3 class="t-overline border-b border-line bg-surface-sunk px-3 py-2 text-ink-muted">{{ $categoryName }} <span class="t-num">· {{ count($rows) }}</span></h3>
            <ol class="flex flex-col">
                @foreach ($rows as $row)
                    @php
                        $key = $row['key'];
                        $needsReason = $row['saved_difference'] !== null && (float) $row['saved_difference'] != 0.0;
                        $now = $row['difference'] === null ? null : (float) $row['difference'];
                        $reasonError = $errors->has('reasons.'.$key);
                    @endphp
                    <li
                        wire:key="count-line-{{ $key }}"
                        class="grid grid-cols-2 gap-x-4 gap-y-3 border-b border-line-soft px-1 py-4 sm:grid-cols-12 sm:items-start"
                        @if ($draft)
                            x-data="{
                                c: @js($row['counted']),
                                sys: @js((float) $row['system']),
                                get d() {
                                    if (this.c === null || String(this.c).trim() === '' || isNaN(parseFloat(this.c))) return null;
                                    return Math.round((parseFloat(this.c) - this.sys) * 1000) / 1000;
                                },
                            }"
                        @endif
                    >
                        <div class="col-span-2 min-w-0 sm:col-span-4">
                            <p class="font-medium text-ink">{{ $row['label'] }}</p>
                            <p class="t-num pt-1 text-sm text-ink-muted">
                                @if ($row['code']){{ $row['code'] }} · @endif
                                @unless ($hidden){{ __('Computer: :qty :unit', ['qty' => $row['system'], 'unit' => $row['unit']]) }}@else{{ $row['unit'] }}@endunless
                            </p>
                            @if ($row['moved'] && in_array($count->status, [StockCount::DRAFT, StockCount::SUBMITTED], true))
                                <p class="pt-2"><span class="t-overline bg-warning-fill px-2 py-0.5 text-warning">{{ __('Moved since you started') }}</span></p>
                            @endif
                        </div>

                        <div class="col-span-1 sm:col-span-2">
                            @if ($draft)
                                <x-form.field
                                    name="counted.{{ $key }}"
                                    :label="__('Counted')"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    class="t-num"
                                    data-count
                                    wire:model="counted.{{ $key }}"
                                    x-on:input="c = $event.target.value"
                                    x-on:keydown.enter.prevent="const all = [...document.querySelectorAll('[data-count]')]; (all[all.indexOf($el) + 1] ?? $el).focus()"
                                />
                            @else
                                <p class="t-overline text-ink-muted">{{ __('Counted') }}</p>
                                <p class="t-num pt-2 text-ink">{{ $row['counted'] !== '' ? $row['counted'].' '.$row['unit'] : __('Not counted') }}</p>
                            @endif
                        </div>

                        <div class="col-span-1 sm:col-span-2">
                            <p class="t-overline text-ink-muted">{{ __('Difference') }}</p>
                            @if ($hidden)
                                <p class="pt-2 text-sm text-ink-muted">{{ __('Hidden') }}</p>
                            @elseif ($draft)
                                {{-- Drawn by the server as it was last sent, then kept live by Alpine. --}}
                                <p class="t-num pt-2" aria-live="polite">
                                    <span x-show="d === null" class="text-ink-muted" @style(['display: none' => $now !== null])>{{ __('Not counted') }}</span>
                                    <span x-show="d === 0" class="font-medium text-success" @style(['display: none' => $now !== 0.0])>{{ __('Matches') }}</span>
                                    <span x-show="d !== null && d < 0" x-text="@js($lessText).replace(':n', -d)" class="font-medium text-error" @style(['display: none' => ! ($now !== null && $now < 0)])>{{ $now !== null && $now < 0 ? __(':n less', ['n' => ltrim($row['difference'], '-')]) : '' }}</span>
                                    <span x-show="d !== null && d > 0" x-text="@js($moreText).replace(':n', d)" class="font-medium text-error" @style(['display: none' => ! ($now !== null && $now > 0)])>{{ $now !== null && $now > 0 ? __(':n more', ['n' => $row['difference']]) : '' }}</span>
                                </p>
                            @else
                                @php $diff = $row['saved_difference']; @endphp
                                <p class="t-num pt-2">
                                    @if ($diff === null)
                                        <span class="text-ink-muted">{{ __('Not counted') }}</span>
                                    @elseif ((float) $diff == 0.0)
                                        <span class="font-medium text-success">{{ __('Matches') }}</span>
                                    @elseif ((float) $diff < 0)
                                        <span class="font-medium text-error">{{ __(':n less', ['n' => ltrim($diff, '-')]) }}</span>
                                    @else
                                        <span class="font-medium text-error">{{ __(':n more', ['n' => $diff]) }}</span>
                                    @endif
                                </p>
                            @endif
                        </div>

                        <div class="col-span-2 sm:col-span-4">
                            @if ($draft)
                                <div
                                    @if ($hidden)
                                        @class(['hidden' => ! $needsReason && ! $reasonError && $row['reason'] === ''])
                                    @else
                                        x-show="(d !== null && d !== 0) || @js($reasonError)"
                                        @style(['display: none' => ! ($now !== null && $now != 0.0) && ! $reasonError])
                                    @endif
                                >
                                    <x-form.field name="reasons.{{ $key }}" :label="__('Why it differs')" wire:model="reasons.{{ $key }}" autocomplete="off" required />
                                    @if ($hidden && $needsReason)
                                        <p class="pt-1 font-mono text-sm tracking-[0.06em] text-error">{{ __('Counted differently. Count again, or write why.') }}</p>
                                    @endif
                                </div>
                            @elseif ($row['reason'] !== '')
                                <p class="t-overline text-ink-muted">{{ __('Why it differs') }}</p>
                                <p class="pt-2 text-body text-ink-soft">{{ $row['reason'] }}</p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
    @endforeach

    <x-slot:footer>
        @if ($draft)
            <x-button wire:click="submit" wire:loading.attr="disabled" wire:target="submit,saveProgress" dusk="count-submit">
                <span wire:loading.remove wire:target="submit">{{ __('Send to be passed') }}</span>
                <span wire:loading wire:target="submit">{{ __('Sending…') }}</span>
            </x-button>
            <x-button variant="ghost" wire:click="saveProgress" wire:loading.attr="disabled" wire:target="submit,saveProgress" dusk="count-save">
                <span wire:loading.remove wire:target="saveProgress">{{ __('Save progress') }}</span>
                <span wire:loading wire:target="saveProgress">{{ __('Saving…') }}</span>
            </x-button>
        @elseif ($count->status === StockCount::SUBMITTED && $canApprove)
            <x-button wire:click="askApprove" dusk="count-approve">{{ __('Pass') }}</x-button>
            <x-button variant="ghost-danger" wire:click="askReject" dusk="count-reject">{{ __('Refuse') }}</x-button>
        @endif
        <x-button variant="ghost" wire:click="closeSheet" wire:loading.attr="disabled" wire:target="closeSheet">{{ $draft ? __('Save and close') : __('Close') }}</x-button>
    </x-slot:footer>
</x-drawer>
