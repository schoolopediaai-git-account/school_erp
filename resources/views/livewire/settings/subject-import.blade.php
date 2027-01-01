<div>
    <x-busy-overlay
        :upload="__('Uploading and checking the file…')"
        :targets="[
            'import' => __('Importing the subjects…'),
            'sample,downloadNotImported' => __('Making the file to download…'),
        ]"
    />
    @if ($open)
        <x-drawer wire:key="subject-import-drawer" close="close" :label="__('Import subjects from Excel')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Subjects') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Import from Excel') }}</h2>
                <p class="pt-1 text-sm text-ink-muted">{{ __('Fill the sample file, upload it, check the lines, then import.') }}</p>
            </x-slot:header>

            {{-- 1. The sample --}}
            <section class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ __('1. Download the sample file') }}</h3>
                <p class="text-body leading-6 text-ink-soft">
                    {{ __('It has the columns and a few example subjects. Change them to your school’s subjects. The Help sheet inside lists what each column takes and your class names.') }}
                </p>
                <ul class="max-w-3xl list-disc pl-5 text-sm leading-6 text-ink-soft">
                    <li>{{ __('Code and Name must be filled. Other columns can be left blank.') }}</li>
                    <li>{{ __('A code already in the list updates that subject. A new code adds a subject.') }}</li>
                    <li>{{ __('Classes: write All, or class names with commas — like I, II, III. Classes are only added, never taken off.') }}</li>
                    @unless ($maySetResult)
                        <li>{{ __('Result as is set by the admin or the principal, so that column is not read for you.') }}</li>
                    @endunless
                </ul>
                <div>
                    <x-button variant="ghost" size="sm" wire:click="sample" wire:loading.attr="disabled" wire:target="sample" dusk="subject-import-sample">{{ __('Download sample file') }}</x-button>
                </div>
            </section>

            {{-- 2. The upload --}}
            <section class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ __('2. Upload your file') }}</h3>
                <div class="flex max-w-3xl flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5">
                    <label for="subject-import-file" class="t-label text-ink-muted">{{ __('Excel file (.xlsx or .csv)') }}</label>

                    @if ($file && ! $errors->has('file'))
                        <p class="flex min-w-0 items-center gap-3">
                            <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                            <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                        </p>
                    @else
                        <input id="subject-import-file" type="file" dusk="subject-import-file"
                            accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                            wire:model="file"
                            class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk" />
                    @endif

                    <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading and checking…') }}</p>
                    @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                </div>
            </section>

            {{-- After an import that left lines out: what it did, and those lines to download. --}}
            @if ($imported)
                <section class="flex flex-col gap-3 border-l-[3px] border-l-copper pl-4" data-subject-import-result>
                    <h3 class="t-title text-lg">{{ __('Imported') }}</h3>
                    <p class="text-body text-ink-soft">
                        {{ __(':added subjects added, :updated updated.', ['added' => $imported['added'], 'updated' => $imported['updated']]) }}
                        <span class="text-error">{{ trans_choice('{1}1 line was not imported.|[2,*]:count lines were not imported.', $imported['left_out'], ['count' => $imported['left_out']]) }}</span>
                    </p>
                    <p class="text-sm text-ink-muted">{{ __('Download these lines, fix them in that file and upload it here again.') }}</p>
                    @if ($notImported)
                        <div><x-not-imported-button size="sm" :count="$imported['left_out']" wire:click="downloadNotImported" wire:target="downloadNotImported" dusk="subject-import-not-imported" /></div>
                    @endif
                </section>
            @endif

            {{-- 3. The check --}}
            @if ($lines !== [])
                <section class="flex flex-col gap-4">
                    <h3 class="t-title text-lg">{{ __('3. Check the lines') }}</h3>

                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-body">
                        <span class="text-success">{{ trans_choice('{0}No new subjects|{1}1 new subject|[2,*]:count new subjects', $counts['add'], ['count' => $counts['add']]) }}</span>
                        <span class="text-ink-soft">{{ trans_choice('{0}None to update|{1}1 to update|[2,*]:count to update', $counts['update'], ['count' => $counts['update']]) }}</span>
                        @if ($counts['error'] > 0)
                            <span class="text-error">{{ trans_choice('{1}1 line with a mistake (left out)|[2,*]:count lines with mistakes (left out)', $counts['error'], ['count' => $counts['error']]) }}</span>
                        @endif
                    </div>

                    <div class="overflow-x-auto border border-line">
                        <table class="w-full min-w-[640px] text-left text-body" dusk="subject-import-lines">
                            <thead class="bg-surface-alt">
                                <tr class="t-label text-ink-muted">
                                    <th class="px-3 py-2 font-normal">{{ __('Line') }}</th>
                                    <th class="px-3 py-2 font-normal">{{ __('Code') }}</th>
                                    <th class="px-3 py-2 font-normal">{{ __('Name') }}</th>
                                    <th class="px-3 py-2 font-normal">{{ __('Classes') }}</th>
                                    <th class="px-3 py-2 font-normal">{{ __('What happens') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($lines as $line)
                                    <tr wire:key="sil-{{ $line['line'] }}" @class(['border-t border-line-soft align-top', 'bg-error-fill' => $line['action'] === 'error'])>
                                        <td class="t-num px-3 py-2 text-ink-muted">{{ $line['line'] }}</td>
                                        <td class="px-3 py-2 font-mono text-sm">{{ $line['code'] ?: '—' }}</td>
                                        <td class="px-3 py-2">{{ $line['name'] ?: '—' }}</td>
                                        <td class="px-3 py-2 text-sm text-ink-soft">{{ $line['classes'] === [] ? '—' : implode(', ', $line['classes']) }}</td>
                                        <td class="px-3 py-2 text-sm">
                                            @if ($line['action'] === 'add')
                                                <span class="text-success">{{ __('Will be added') }}</span>
                                            @elseif ($line['action'] === 'update')
                                                <span class="text-ink-soft">{{ __('Will be updated') }}</span>
                                            @else
                                                <ul class="flex flex-col gap-1 text-error">
                                                    @foreach ($line['errors'] as $error)
                                                        <li>{{ $error }}</li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($counts['error'] > 0)
                        <p class="text-sm text-ink-muted">{{ __('Fix the red lines in your file and upload it again, or import now without them.') }}</p>
                        @if ($notImported)
                            <div><x-not-imported-button size="sm" :count="$counts['error']" wire:click="downloadNotImported" wire:target="downloadNotImported" dusk="subject-import-not-imported" /></div>
                        @endif
                    @endif
                </section>
            @endif

            <x-slot:footer>
                @unless ($imported)
                    <x-button wire:click="askToImport" :disabled="$counts['good'] === 0" dusk="subject-import-go">
                        {{ $counts['good'] > 0 ? trans_choice('{1}Import 1 subject|[2,*]Import :count subjects', $counts['good'], ['count' => $counts['good']]) : __('Import') }}
                    </x-button>
                @endunless
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        @if ($confirming)
            <div class="relative z-[60]">
                <x-confirm
                    variant="primary"
                    :title="__('Import these subjects?')"
                    :body="__(':add will be added and :update updated.', ['add' => $counts['add'], 'update' => $counts['update']]).($counts['error'] > 0 ? ' '.trans_choice('{1}1 line with a mistake will be left out.|[2,*]:count lines with mistakes will be left out.', $counts['error'], ['count' => $counts['error']]) : '')"
                    :confirm="__('Import')"
                    action="import"
                    cancel="$set('confirming', false)"
                />
            </div>
        @endif
    @endif
</div>
