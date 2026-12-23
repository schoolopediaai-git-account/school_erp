{{--
 | Stock check (L-22). Start one, scan the shelves - over days if need be,
 | every scan is kept - and the copies never scanned are the not-found list.
 | The box never loses the focus and empties itself the moment Enter is
 | pressed, so a barcode scanner can go book after book without waiting for
 | the server; the scans are sent in order behind it.
--}}
@php
    use App\Support\Fees\Money;

    $tones = [
        'ok' => 'border-l-success text-ink',
        'info' => 'border-l-line-strong text-ink-soft',
        'warning' => 'border-l-warning text-warning',
        'error' => 'border-l-error text-error',
    ];
@endphp

@if (! $check)
    <x-card :title="__('Count the books (stock check)')" tone="raised" accent="copper" :lift="false">
        <div class="flex flex-col gap-5">
            <p class="text-body leading-6 text-ink-soft">
                {{ __('Scan every book on the shelves, one by one. Books that should be on the shelf but are not scanned go on the “Not found on the shelf” list. Books given out are not counted. You can take several days; every scan is saved.') }}
            </p>
            @if ($lastCheck)
                <p class="text-sm text-ink-muted" data-last-check>
                    {{ __('The last book count finished on :date.', ['date' => $lastCheck->finished_at->timezone(\App\Services\Library\LibraryReportService::TZ)->format('d/m/Y')]) }}
                    @if ($lastCheck->marked_lost > 0)
                        {{ trans_choice('{1}1 book not found on the shelf was marked lost.|[2,*]:count books not found on the shelf were marked lost.', $lastCheck->marked_lost, ['count' => $lastCheck->marked_lost]) }}
                    @endif
                </p>
            @endif
            @if ($canCheck)
                <div>
                    <x-button wire:click="startCheck" wire:loading.attr="disabled" wire:target="startCheck" data-start-check>
                        <span wire:loading.remove wire:target="startCheck">{{ __('Start counting the books') }}</span>
                        <span wire:loading wire:target="startCheck">{{ __('Starting…') }}</span>
                    </x-button>
                </div>
            @else
                <p class="text-sm text-ink-muted">{{ __('Only the librarian can count the books. They need the Books → Edit permission.') }}</p>
            @endif
        </div>
    </x-card>
@else
    @php
        $percent = $progress['expected'] > 0 ? (int) floor($progress['found'] * 100 / $progress['expected']) : 100;
    @endphp

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-print-hide>
        <x-stat :label="__('Found')" :value="number_format($progress['found'])"
            :meta="__(':found of :expected found', ['found' => number_format($progress['found']), 'expected' => number_format($progress['expected'])])"
            :progress="$percent" :note="__('Books scanned on the shelf in this count.')" accent="copper" :index="0" data-stock-found />
        <x-stat :label="__('Not found on the shelf')" :value="number_format($progress['missing'])" :status="$progress['missing'] > 0 ? 'danger' : null"
            :note="__('Books that should be here but are not scanned yet. Listed below.')" accent="amber" :index="1" />
        <x-stat :label="__('Given out')" :value="number_format($progress['out'])" :meta="__('Not counted')"
            :note="__('Books with readers now, so not looked for.')" accent="stone" :index="2" />
        <x-stat :label="__('Scanned')" :value="number_format($progress['scans'])"
            :meta="__('Since :date', ['date' => $check->started_at->timezone(\App\Services\Library\LibraryReportService::TZ)->format('d/m/Y')])"
            :note="__('Books scanned so far. A book scanned twice counts once.')" accent="ink" :index="3" />
    </div>

    @if ($canCheck)
        <x-card tone="raised" accent="copper" :lift="false" data-print-hide>
            <div class="flex flex-col gap-4">
                <form
                    class="flex flex-col gap-2"
                    autocomplete="off"
                    x-data="{
                        send() {
                            const box = this.$refs.scan;
                            const value = box.value.trim();
                            box.value = '';
                            box.focus();
                            if (value !== '') { $wire.scan(value); }
                        },
                    }"
                    x-on:submit.prevent="send()"
                    x-on:stock-focus.window="setTimeout(() => $refs.scan.focus(), 60)"
                >
                    <label for="stock-box" class="t-overline text-ink-muted">{{ __('Book number') }}</label>
                    <div class="flex items-end gap-3" wire:ignore>
                        <input
                            id="stock-box"
                            x-ref="scan"
                            type="search"
                            placeholder="{{ __('Type or scan') }}"
                            autofocus
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            enterkeyhint="next"
                            maxlength="40"
                            aria-describedby="stock-box-help"
                            class="u-input h-12 min-w-0 flex-1 text-xl"
                            data-stock-box
                        />
                        <x-button type="submit">{{ __('Add') }}</x-button>
                    </div>
                    <p id="stock-box-help" class="font-mono text-sm leading-5 tracking-[0.06em] text-ink-muted">
                        {{ __('Scan one book after another. The box clears itself after each one. You can stop any time and carry on tomorrow from here.') }}
                    </p>
                </form>

                <div wire:loading.delay wire:target="scan" class="t-overline text-ink-muted">{{ __('Saving the scans…') }}</div>

                @if ($scanLog !== [])
                    <ul class="flex flex-col gap-1" aria-live="polite" data-scan-log>
                        @foreach ($scanLog as $i => $line)
                            <li wire:key="scan-{{ $i }}-{{ $line['no'] }}" @class(['border-l-[3px] bg-surface-sunk px-3 py-2 text-body', $tones[$line['tone']] ?? $tones['info']])>{{ $line['text'] }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </x-card>
    @endif

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <x-print-header :title="__('Books not found on the shelf — :library', ['library' => $library->name])" />
        <p data-print-only class="mb-3 text-sm text-ink-soft">
            {{ __('Started :date', ['date' => $check->started_at->timezone(\App\Services\Library\LibraryReportService::TZ)->format('d/m/Y')]) }}
            · {{ __(':found of :expected found', ['found' => number_format($progress['found']), 'expected' => number_format($progress['expected'])]) }}
        </p>

        <div class="mb-5 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4" data-print-hide>
            <p class="text-lead text-ink">{{ __('Not found on the shelf') }} <span class="t-num ml-2 text-ink-muted">{{ number_format($progress['missing']) }}</span></p>
            <p class="text-sm text-ink-muted">{{ __('Books that should be on the shelf but have not been scanned yet.') }}</p>
        </div>

        @if ($paged->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $progress['expected'] > 0 ? __('Every book has been found') : __('No books to look for') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ $progress['expected'] > 0 ? __('Finish the count below.') : __('This library has no books on the shelf.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Book') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Shelf') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Status now') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted md:pr-6">{{ __('Price') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($paged as $copy)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="missing-{{ $copy->id }}">
                                <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                    <span class="block font-medium text-ink">{{ $copy->book?->title ?? '—' }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $copy->accession_no }}@if ($copy->book?->author) · {{ $copy->book->author }}@endif</span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Shelf') }}">{{ $copy->book?->rack ?: '—' }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Status now') }}">{{ \App\Models\Library\LibraryCopy::statusLabel($copy->status) }}</td>
                                <td class="t-num px-4 py-3 text-right whitespace-nowrap md:pr-6" data-label="{{ __('Price') }}">{{ $copy->book?->price !== null ? Money::rupees((float) $copy->book->price) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @include('livewire.library.reports._pages')
        @endif

        @if ($canCheck)
            <div class="mt-6 flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:flex-wrap" data-print-hide>
                @if ($progress['missing'] > 0)
                    <x-button variant="ghost-danger" wire:click="askFinish('lost')" data-finish-lost>
                        {{ trans_choice('{1}Finish and mark 1 book as lost|[2,*]Finish and mark :count books as lost', $progress['missing'], ['count' => number_format($progress['missing'])]) }}
                    </x-button>
                @endif
                <x-button variant="ghost" wire:click="askFinish('keep')" data-finish-keep>{{ $progress['missing'] > 0 ? __('Finish, do not mark them lost') : __('Finish the count') }}</x-button>
            </div>
        @endif
    </x-card>

    @if ($finishing)
        <x-confirm
            :title="$finishing === 'lost' ? __('Mark the books not found as lost?') : __('Finish the book count?')"
            :body="$finishing === 'lost'
                ? trans_choice('{1}1 book not found on the shelf will be marked lost. If you find it later, put it back on the shelf from the Books page.|[2,*]:count books not found on the shelf will be marked lost. If you find any later, put them back on the shelf from the Books page.', $progress['missing'], ['count' => number_format($progress['missing'])])
                : __('The count will close, and its scans are saved. Books not found stay as they are. A new count starts from zero.')"
            :confirm="$finishing === 'lost' ? __('Mark lost and finish') : __('Finish')"
            :variant="$finishing === 'lost' ? 'danger' : 'primary'"
            action="finishCheck"
            cancel="cancelFinish"
        />
    @endif
@endif
