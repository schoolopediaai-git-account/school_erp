{{--
 | Opening stock from Excel (M19-21) - the same flow and look as Library ->
 | Import books.
 |
 | Template (the school's own items, prefilled) -> upload -> the sheet is
 | checked on the queue -> preview (lines ready, new items, lines in red with
 | the reason, downloadable) -> Save -> the recent imports with progress.
--}}
<div class="flex flex-col gap-10" @if ($running) wire:poll.3s="tick" @endif>
    <x-busy-overlay
        :background="$background"
        :upload="__('Uploading the file…')"
        :targets="[
            'check' => __('Checking the sheet…'),
            'save' => __('Saving the stock…'),
            'discard' => __('Throwing this sheet away…'),
            'sample,badLines,notImported' => __('Making the file to download…'),
        ]"
    />
    <x-page-header
        :title="__('Starting stock')"
        :subtitle="__('What each store already holds on the day you start. Download the sheet, fill in how many and upload it.')"
    >
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                <x-button variant="ghost" :href="route('inventory.stock')" wire:navigate>{{ __('Back to stock') }}</x-button>
                <x-button variant="ghost" wire:click="sample" wire:loading.attr="disabled" wire:target="sample" dusk="download-template">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    {{ __('Download the sheet') }}
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    @if ($pending && $pending->status === 'CHECKING')
        {{-- ======================================================= checking --}}
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Checking the sheet…')">
            <div class="flex flex-col gap-4" role="status" data-import-state="checking">
                <p class="text-body text-ink-soft">{{ __(':name — :count lines.', ['name' => $pending->original_name, 'count' => number_format($pending->total_rows)]) }}</p>
                <span class="block h-1.5 w-full overflow-hidden bg-surface-sunk" aria-hidden="true"><span class="block h-full w-1/3 animate-pulse bg-copper"></span></span>
                <p class="text-sm text-ink-muted">{{ __('Every line is being checked. Nothing is saved yet. A big sheet takes a few seconds.') }}</p>
            </div>
        </x-card>
    @elseif ($pending && $pending->status === 'PREVIEW')
        {{-- ======================================================== preview --}}
        @php $p = $pending->preview ?? []; @endphp
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Check before saving')">
            <x-slot:action>
                <span class="t-overline text-ink-muted">{{ $pending->opening_date?->format('d/m/Y') }}</span>
            </x-slot:action>

            <div class="flex flex-col gap-8" data-import-state="preview">
                <p class="text-body text-ink-soft">{{ __(':name — nothing from it is saved until you press Save.', ['name' => $pending->original_name]) }}</p>

                <dl class="grid grid-cols-2 gap-px border border-line bg-line sm:grid-cols-4">
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Lines ready') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-success" data-count="good">{{ number_format($p['good'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('New items') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="new">{{ number_format($p['new_items'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Left blank') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink-muted" data-count="skipped">{{ number_format($p['skipped'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Lines to fix') }}</dt>
                        <dd @class(['t-num pt-1 text-2xl', 'text-error' => ($p['bad'] ?? 0) > 0, 'text-ink-muted' => ($p['bad'] ?? 0) === 0]) data-count="bad">{{ number_format($p['bad'] ?? 0) }}</dd>
                    </div>
                </dl>

                @if (! empty($p['stores']))
                    <section class="flex flex-col gap-3">
                        <h3 class="t-title text-lg">{{ __('Where it goes') }}</h3>
                        <ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
                            @foreach ($p['stores'] as $s)
                                <li class="flex items-baseline justify-between gap-4 px-4 py-2 text-body" wire:key="store-{{ md5($s['name']) }}">
                                    <span class="min-w-0 text-ink">{{ $s['name'] }}</span>
                                    <span class="t-num shrink-0 text-ink-soft">{{ trans_choice('{1}1 line|[2,*]:count lines', $s['lines'], ['count' => number_format($s['lines'])]) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if (($p['skipped'] ?? 0) > 0)
                            <p class="text-sm text-ink-muted">{{ __('Lines with no quantity are simply left out — the sheet lists every item, and you fill in only what you have.') }}</p>
                        @endif
                    </section>
                @endif

                {{-- The lines in red. --}}
                @if ($badRows && $badRows->total() > 0)
                    <section class="flex flex-col gap-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <h3 class="t-title text-lg text-error">{{ trans_choice('{1}1 line needs fixing|[2,*]:count lines need fixing', $badRows->total(), ['count' => number_format($badRows->total())]) }}</h3>
                            <x-not-imported-button size="sm" :count="$badRows->total()" wire:click="badLines" wire:target="badLines" dusk="download-bad-lines" />
                        </div>
                        <ul class="flex flex-col divide-y divide-line-soft border-l-[3px] border-l-error bg-error-fill">
                            @foreach ($badRows as $bad)
                                @php $itemName = ($p['item_position'] ?? null) !== null ? ($bad->cells[$p['item_position']] ?? null) : null; @endphp
                                <li class="flex flex-col gap-1 px-4 py-2 sm:flex-row sm:gap-4" wire:key="bad-{{ $bad->id }}" data-bad-line="{{ $bad->line() }}">
                                    <span class="t-num w-20 shrink-0 text-sm text-error">{{ __('Line :line', ['line' => $bad->line()]) }}</span>
                                    <span class="min-w-0 text-body">
                                        @if ($itemName)<span class="text-ink">{{ \Illuminate\Support\Str::limit($itemName, 60) }} — </span>@endif
                                        <span class="text-error">{{ $bad->reason }}</span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($badRows->hasPages())
                            <div>{{ $badRows->links() }}</div>
                        @endif
                    </section>
                @endif

                <div class="flex flex-col gap-3 border-t border-line-soft pt-6 sm:flex-row sm:flex-wrap sm:items-center">
                    @if ($canSave && ($p['good'] ?? 0) > 0)
                        <x-button wire:click="$set('confirmingSave', true)" dusk="save-import">
                            {{ trans_choice('{1}Save 1 good line|[2,*]Save :count good lines', $p['good'], ['count' => number_format($p['good'])]) }}
                        </x-button>
                    @endif
                    <x-button variant="ghost" wire:click="discard" wire:loading.attr="disabled" wire:target="discard" dusk="discard-import">{{ __('Throw this sheet away') }}</x-button>
                    @if (($p['good'] ?? 0) === 0)
                        <p class="text-sm text-ink-muted">{{ __('No line can go in yet. Correct the sheet and upload it again.') }}</p>
                    @elseif (! $canSave)
                        <p class="text-sm text-ink-muted">{{ __('Saving stock needs the Stock in / Stock out permission as well. Ask the admin.') }}</p>
                    @endif
                </div>
            </div>
        </x-card>
    @else
        {{-- ========================================================= upload --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="grid gap-8 lg:grid-cols-2 lg:gap-10">
                <div class="flex min-w-0 flex-col gap-4">
                    <h2 class="t-title text-xl">{{ __('How it works') }}</h2>
                    <ul class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                        <li class="border-l-[3px] border-l-copper pl-4">{{ __('Download the sheet. It already lists your items — Item, Size, Category, Unit, Store, Quantity, Rate. Type how many you have on each line. Leave the rest blank.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('A new item can go on a line of its own: write its name and unit (pcs, kg …). Its unit and category must already be on Setup.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Leave Store blank for the store chosen here, or write the name of another store. Each store gets one starting stock entry.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Starting stock is set once. An item that already has entries in a store is left out — use Stock in or a stock count for it instead.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('You see every line checked before anything is saved. Lines with mistakes are left out, and you can download them to correct.') }}</li>
                    </ul>
                </div>

                <div class="flex min-w-0 flex-col gap-4">
                    <h2 class="t-title text-xl">{{ __('Upload a sheet') }}</h2>

                    <form wire:submit="check" class="flex flex-col gap-5">
                        @if (count($stores) > 1)
                            <x-form.select name="storeId" :label="__('Store, where the Store column is blank')" :options="$stores" keyed required wire:model="storeId" />
                        @else
                            <p class="text-body text-ink-soft">{{ __('The stock goes into :store.', ['store' => $stores[(int) $storeId] ?? reset($stores)]) }}</p>
                            @error('storeId') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                        @endif

                        <x-form.date name="openingDate" range="past" :value="$openingDate" :label="__('Date of the stock')" :helper="__('The day the counted stock was in the store.')" wire:model="openingDate" required />

                        <div class="flex flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5">
                            <label for="import-file" class="t-label text-ink-muted">{{ __('Excel file (.xlsx or .csv, up to 10 MB)') }}</label>

                            @if ($file && ! $errors->has('file'))
                                <p class="flex min-w-0 items-center gap-3">
                                    <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                                    <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                                </p>
                            @else
                                <input id="import-file" type="file" dusk="import-file"
                                    accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                                    wire:model="file"
                                    class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk" />
                            @endif

                            <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading…') }}</p>
                            @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="check" :disabled="! $file || $errors->has('file')" dusk="check-sheet">
                                <span wire:loading.remove wire:target="check">{{ __('Check the sheet') }}</span>
                                <span wire:loading wire:target="check">{{ __('Reading the sheet…') }}</span>
                            </x-button>
                        </div>
                    </form>
                </div>
            </div>
        </x-card>
    @endif

    {{-- ===================================================== recent imports --}}
    <x-card tone="raised" accent="copper" :lift="false" :title="__('Recent sheets')">
        @if ($imports->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No sheets uploaded yet') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('Download the sheet, fill in what each store holds and upload it above.') }}</p>
            </div>
        @else
            <ul class="flex flex-col divide-y divide-line-soft">
                @foreach ($imports as $import)
                    <li class="flex flex-col gap-3 py-4" wire:key="import-{{ $import->id }}" data-import="{{ $import->original_name }}" data-status="{{ $import->status }}">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <span class="min-w-0">
                                <span class="block truncate text-body text-ink">{{ $import->original_name }}</span>
                                <span class="block text-sm text-ink-muted">
                                    {{ $import->store?->name }} · {{ $import->user?->name ?? __('Someone') }} · <span class="t-num">{{ $import->created_at->timezone('Asia/Kolkata')->format('d/m/Y H:i') }}</span>
                                    @if ($import->entry)
                                        · <span class="t-num">{{ $import->entry->number }}</span>
                                    @endif
                                </span>
                            </span>
                            <span class="flex shrink-0 flex-wrap items-center gap-3">
                                <span @class([
                                    't-label px-2 py-1',
                                    'bg-success-fill text-success' => $import->status === 'DONE',
                                    'bg-warning-fill text-warning' => $import->isWaiting(),
                                    'bg-error-fill text-error' => $import->status === 'FAILED',
                                ])>{{ $import->statusLabel() }}</span>
                                @if ($import->hasRejectsFile())
                                    <x-not-imported-button size="sm" :count="$import->rejected_count" wire:click="notImported({{ $import->id }})" wire:target="notImported({{ $import->id }})" />
                                @endif
                            </span>
                        </div>

                        <div class="flex items-center gap-3">
                            <span class="h-1.5 min-w-0 flex-1 bg-surface-sunk" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $import->percent() }}" aria-label="{{ __('Progress') }}">
                                <span class="u-grow-x block h-full bg-copper" style="width: {{ $import->percent() }}%"></span>
                            </span>
                            <span class="t-num shrink-0 text-sm text-ink-soft">{{ number_format(min($import->processed_rows, $import->total_rows)) }} / {{ number_format($import->total_rows) }}</span>
                        </div>

                        <p class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink-soft" data-summary>
                            <span>{{ trans_choice('{0}No lines added|{1}1 line added|[2,*]:count lines added', $import->updated_count, ['count' => number_format($import->updated_count)]) }}</span>
                            <span>{{ __('New items') }} <span class="t-num text-ink">{{ number_format($import->created_count) }}</span></span>
                            <span @class(['text-error' => $import->rejected_count > 0])>{{ trans_choice('{0}nothing to fix|{1}1 line needs fixing|[2,*]:count lines need fixing', $import->rejected_count, ['count' => number_format($import->rejected_count)]) }}</span>
                        </p>

                        @if ($import->status === 'FAILED' && $import->error)
                            <p class="text-sm text-error">{{ $import->error }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="mt-4 text-sm text-ink-muted">{{ __('The sheet keeps saving by itself. You can leave this page.') }}</p>
        @endif
    </x-card>

    @if ($confirmingSave && $pending && $pending->status === 'PREVIEW')
        @php $p = $pending->preview ?? []; @endphp
        <x-confirm
            variant="primary"
            :title="__('Save this starting stock?')"
            :body="trans_choice('{1}1 line goes in|[2,*]:count lines go in', $p['good'] ?? 0, ['count' => number_format($p['good'] ?? 0)]).' '.trans_choice('{0}|{1}as one starting stock entry.|[2,*]as :count starting stock entries.', $p['entries'] ?? 0, ['count' => $p['entries'] ?? 0]).' '.(($p['new_items'] ?? 0) > 0 ? trans_choice('{1}1 new item is added to Setup.|[2,*]:count new items are added to Setup.', $p['new_items'], ['count' => number_format($p['new_items'])]) : '').' '.(($p['bad'] ?? 0) > 0 ? trans_choice('{1}1 line with a mistake is left out.|[2,*]:count lines with mistakes are left out.', $p['bad'], ['count' => number_format($p['bad'])]) : '')"
            :confirm="__('Save')"
            action="save"
            cancel="$set('confirmingSave', false)"
        />
    @endif
</div>
