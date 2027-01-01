{{--
 | Import books from Excel (L-10).
 |
 | Upload -> the sheet is checked on the queue -> preview (good lines, lines
 | in red with the reason, values not on a list with "Add to the list?",
 | books that only gain copies) -> Save -> the recent imports with progress.
--}}
<div class="flex flex-col gap-10" @if ($running) wire:poll.3s="tick" @endif>
    <x-busy-overlay
        :background="$background"
        :upload="__('Uploading the file…')"
        :targets="[
            'check' => __('Checking the file…'),
            'save' => __('Saving the books…'),
            'discard' => __('Cancelling this file…'),
            'addToList' => __('Adding to the list…'),
            'sample,badLines,notImported' => __('Making the file to download…'),
        ]"
    />
    <x-page-header
        :title="__('Add books from Excel')"
        :subtitle="__('Add many books at once from an Excel file. We check every line and show you the mistakes before saving.')"
    >
        <x-slot:actions>
            {{-- The header keeps its actions from shrinking; held to a width here,
                 they wrap onto a second line on a tablet instead of running off. --}}
            <div class="flex flex-wrap items-center gap-3 sm:max-w-[34rem] sm:justify-end 2xl:max-w-none">
                <livewire:library.library-switcher />
                <x-button variant="ghost" href="{{ route('library.books') }}" wire:navigate>{{ __('Back to books') }}</x-button>
                <x-button variant="ghost" wire:click="sample" wire:loading.attr="disabled" wire:target="sample" dusk="download-sample">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    {{ __('Download the sample file') }}
                </x-button>
            </div>
        </x-slot:actions>
    </x-page-header>

    @if (! $library)
        <x-card :title="__('No library yet')" tone="raised" accent="stone" :lift="false">
            <p class="text-body leading-6 text-ink-soft">{{ __('There is no library for you yet. Ask the admin to add one on the Library setup page.') }}</p>
        </x-card>
    @elseif ($pending && $pending->status === 'CHECKING')
        {{-- ======================================================= checking --}}
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Checking your file…')">
            <div class="flex flex-col gap-4" role="status" data-import-state="checking">
                <p class="text-body text-ink-soft">{{ __(':name has :count lines. The books will go into :library.', ['name' => $pending->original_name, 'count' => number_format($pending->total_rows), 'library' => $pending->library?->name]) }}</p>
                <span class="block h-1.5 w-full overflow-hidden bg-surface-sunk" aria-hidden="true"><span class="block h-full w-1/3 animate-pulse bg-copper"></span></span>
                <p class="text-sm text-ink-muted">{{ __('We are checking every line. Nothing is saved yet. A big file takes a few seconds.') }}</p>
            </div>
        </x-card>
    @elseif ($pending && $pending->status === 'PREVIEW')
        {{-- ======================================================== preview --}}
        @php $p = $pending->preview ?? []; @endphp
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Check before saving')">
            <x-slot:action>
                <span class="t-overline text-ink-muted">{{ $pending->library?->name }}</span>
            </x-slot:action>

            <div class="flex flex-col gap-8" data-import-state="preview">
                <p class="text-body text-ink-soft">{{ __(':name is not saved yet. Look at the numbers below, then press Save.', ['name' => $pending->original_name]) }}</p>

                <dl class="grid grid-cols-2 gap-px border border-line bg-line sm:grid-cols-4">
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Lines that are fine') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-success" data-count="good">{{ number_format($p['good'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('New books') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="new">{{ number_format($p['new_books'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Total copies') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="copies">{{ number_format($p['copies'] ?? 0) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Lines with mistakes') }}</dt>
                        <dd @class(['t-num pt-1 text-2xl', 'text-error' => ($p['bad'] ?? 0) > 0, 'text-ink-muted' => ($p['bad'] ?? 0) === 0]) data-count="bad">{{ number_format($p['bad'] ?? 0) }}</dd>
                    </div>
                </dl>

                {{-- Values not on the school's lists: add them and check again. --}}
                @if (! empty($p['unknown']))
                    <section class="flex flex-col gap-3">
                        <h3 class="t-title text-lg">{{ __('Not on your lists yet') }}</h3>
                        <ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
                            @foreach ($p['unknown'] as $u)
                                <li class="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="unknown-{{ $u['type'] }}-{{ md5($u['value']) }}">
                                    <p class="text-body text-ink">
                                        {{ __('“:value” is not in your :list yet', ['value' => $u['value'], 'list' => $listNames[$u['type']] ?? $u['type']]) }}
                                        <span class="text-ink-muted">· {{ trans_choice('{1}1 line|[2,*]:count lines', $u['lines'], ['count' => $u['lines']]) }}</span>
                                        @if ($u['suggestion'])
                                            <span class="block text-sm text-ink-soft">{{ __('Did you mean “:suggestion”? Then fix it in the file and upload it again.', ['suggestion' => $u['suggestion']]) }}</span>
                                        @endif
                                    </p>
                                    @if ($canImport)
                                        <x-button size="sm" variant="copper" class="shrink-0" wire:click="addToList('{{ $u['type'] }}', {{ Js::from($u['value']) }})" wire:loading.attr="disabled" wire:target="addToList">
                                            {{ __('Add “:value” to the list', ['value' => \Illuminate\Support\Str::limit($u['value'], 30)]) }}
                                        </x-button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{-- Lines that add copies instead of a new book. --}}
                @if (($p['adds_copies'] ?? 0) > 0)
                    <section class="flex flex-col gap-3">
                        <h3 class="t-title text-lg">{{ trans_choice('{1}1 line adds copies to a book you already have|[2,*]:count lines add copies to books you already have', $p['adds_copies'], ['count' => number_format($p['adds_copies'])]) }}</h3>
                        <p class="text-sm text-ink-muted">{{ __('These have the same ISBN, or the same title and author, as a book you already have. We add the copies to that book instead of making it twice.') }}</p>
                        <ul class="flex flex-col divide-y divide-line-soft border border-line-soft">
                            @foreach ($p['matches'] ?? [] as $m)
                                <li class="flex flex-col gap-1 px-4 py-2 text-body sm:flex-row sm:items-baseline sm:gap-4" wire:key="match-{{ $m['line'] }}">
                                    <span class="t-num w-20 shrink-0 text-sm text-ink-muted">{{ __('Line :line', ['line' => $m['line']]) }}</span>
                                    <span class="min-w-0 text-ink">
                                        {{ $m['line_of']
                                            ? trans_choice('{1}+1 copy of “:title” (as on line :of)|[2,*]+:count copies of “:title” (as on line :of)', $m['copies'], ['count' => $m['copies'], 'title' => $m['title'], 'of' => $m['line_of']])
                                            : trans_choice('{1}+1 copy to “:title”, which you already have|[2,*]+:count copies to “:title”, which you already have', $m['copies'], ['count' => $m['copies'], 'title' => $m['to']]) }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        @if ($p['adds_copies'] > count($p['matches'] ?? []))
                            <p class="text-sm text-ink-muted">{{ __('… and :count more.', ['count' => number_format($p['adds_copies'] - count($p['matches'] ?? []))]) }}</p>
                        @endif
                    </section>
                @endif

                {{-- The lines in red. --}}
                @if ($badRows && $badRows->total() > 0)
                    <section class="flex flex-col gap-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <h3 class="t-title text-lg text-error">{{ trans_choice('{1}1 line with mistakes will not be saved|[2,*]:count lines with mistakes will not be saved', $badRows->total(), ['count' => number_format($badRows->total())]) }}</h3>
                            <x-not-imported-button size="sm" :count="$badRows->total()" wire:click="badLines" wire:target="badLines" dusk="download-bad-lines" />
                        </div>
                        <ul class="flex flex-col divide-y divide-line-soft border-l-[3px] border-l-error bg-error-fill">
                            @foreach ($badRows as $bad)
                                @php $title = $p['title_position'] !== null ? ($bad->cells[$p['title_position']] ?? null) : null; @endphp
                                <li class="flex flex-col gap-1 px-4 py-2 sm:flex-row sm:gap-4" wire:key="bad-{{ $bad->id }}" data-bad-line="{{ $bad->line() }}">
                                    <span class="t-num w-20 shrink-0 text-sm text-error">{{ __('Line :line', ['line' => $bad->line()]) }}</span>
                                    <span class="min-w-0 text-body">
                                        @if ($title)<span class="text-ink">{{ \Illuminate\Support\Str::limit($title, 60) }} — </span>@endif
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
                    @if ($canImport && ($p['good'] ?? 0) > 0)
                        <x-button wire:click="$set('confirmingSave', true)" dusk="save-import">
                            {{ trans_choice('{1}Save 1 good line|[2,*]Save :count good lines', $p['good'], ['count' => number_format($p['good'])]) }}
                        </x-button>
                    @endif
                    <x-button variant="ghost" wire:click="discard" wire:loading.attr="disabled" wire:target="discard" dusk="discard-import">{{ __('Cancel this file') }}</x-button>
                    @if (($p['good'] ?? 0) === 0)
                        <p class="text-sm text-ink-muted">{{ __('No line can be saved yet. Fix the mistakes in the file and upload it again.') }}</p>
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
                        <li class="border-l-[3px] border-l-copper pl-4">{{ __('Download the sample file. It has these columns: Title, Author, Publisher, Edition, Year, Category, Language, ISBN, Copies, Rack (the shelf), Price, Book number. Only Title must be filled.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Category and Language must be on your lists (Settings → Lists → Library). If one is new, you can add it before saving.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('If Copies is empty, we take 1. If Book number is empty, we give numbers for you. To use your own numbers, put commas between them.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('If you already have the book (same ISBN, or same title and author), we add the copies to it instead of adding it twice.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('You check every line before saving. Lines with mistakes are not saved. You can download them, fix them and upload again.') }}</li>
                    </ul>
                </div>

                <div class="flex min-w-0 flex-col gap-4">
                    <h2 class="t-title text-xl">{{ __('Upload your file') }}</h2>

                    @if ($canImport)
                        <form wire:submit="check" class="flex flex-col gap-5">
                            @if ($libraries->count() > 1)
                                <x-form.select name="libraryId" :label="__('Which library the books go into')" :options="$libraries->pluck('name', 'id')->all()" keyed required wire:model="libraryId" />
                            @else
                                <p class="text-body text-ink-soft">{{ __('The books go into :library.', ['library' => $library->name]) }}</p>
                            @endif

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
                                @error('libraryId') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                            </div>

                            <div>
                                <x-button type="submit" wire:loading.attr="disabled" wire:target="check" :disabled="! $file || $errors->has('file')" dusk="check-sheet">
                                    <span wire:loading.remove wire:target="check">{{ __('Check the file') }}</span>
                                    <span wire:loading wire:target="check">{{ __('Reading the file…') }}</span>
                                </x-button>
                            </div>
                        </form>
                    @else
                        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('You are not allowed to add books. Ask the admin to allow “Add” for Books on Settings → Permissions.') }}</p>
                    @endif
                </div>
            </div>
        </x-card>
    @endif

    {{-- ===================================================== recent imports --}}
    <x-card tone="raised" accent="copper" :lift="false" :title="__('Files added before')">
        @if ($imports->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No files added yet') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('Download the sample file, type in your books and upload it above.') }}</p>
            </div>
        @else
            <ul class="flex flex-col divide-y divide-line-soft">
                @foreach ($imports as $import)
                    <li class="flex flex-col gap-3 py-4" wire:key="import-{{ $import->id }}" data-import="{{ $import->original_name }}" data-status="{{ $import->status }}">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <span class="min-w-0">
                                <span class="block truncate text-body text-ink">{{ $import->original_name }}</span>
                                <span class="block text-sm text-ink-muted">
                                    {{ $import->library?->name }} · {{ $import->user?->name ?? __('Someone') }} · <span class="t-num">{{ $import->created_at->timezone('Asia/Kolkata')->format('d/m/Y H:i') }}</span>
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

                        <p class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink-soft">
                            <span>{{ __('New books') }} <span class="t-num text-ink">{{ number_format($import->created_count) }}</span></span>
                            <span>{{ __('Added to books you already have') }} <span class="t-num text-ink">{{ number_format($import->updated_count) }}</span></span>
                            <span>{{ __('Copies') }} <span class="t-num text-ink">{{ number_format($import->copies_count) }}</span></span>
                            <span @class(['text-error' => $import->rejected_count > 0])>{{ __('Not saved') }} <span class="t-num">{{ number_format($import->rejected_count) }}</span></span>
                        </p>

                        @if ($import->status === 'FAILED' && $import->error)
                            <p class="text-sm text-error">{{ $import->error }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="mt-4 text-sm text-ink-muted">{{ __('Books are saved in the background. You can leave this page.') }}</p>
        @endif
    </x-card>

    @if ($confirmingSave && $pending && $pending->status === 'PREVIEW')
        @php $p = $pending->preview ?? []; @endphp
        <x-confirm
            variant="primary"
            :title="__('Save these books?')"
            :body="__(':new new books and :copies copies will be added to :library.', ['new' => number_format($p['new_books'] ?? 0), 'copies' => number_format($p['copies'] ?? 0), 'library' => $pending->library?->name]).' '.(($p['bad'] ?? 0) > 0 ? trans_choice('{1}1 line with a mistake will not be saved.|[2,*]:count lines with mistakes will not be saved.', $p['bad'], ['count' => number_format($p['bad'])]) : '')"
            :confirm="__('Save')"
            action="save"
            cancel="$set('confirmingSave', false)"
        />
    @endif
</div>
