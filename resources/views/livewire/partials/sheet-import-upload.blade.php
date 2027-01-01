{{-- The upload half of an import page (Students, Staff). Needs $canImport,
     the component's $file, and $denied - what to say to somebody who may
     read the imports but not import. --}}
<div class="flex min-w-0 flex-col gap-4">
    <h2 class="t-title text-xl">{{ __('Upload a sheet') }}</h2>

    @if ($canImport)
        <form wire:submit="import" class="flex flex-col gap-4">
            <div class="flex flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5">
                <label for="import-file" class="t-label text-ink-muted">{{ __('Excel file (.xlsx or .csv, up to 10 MB)') }}</label>

                @if ($file && ! $errors->has('file'))
                    <p class="flex min-w-0 items-center gap-3">
                        <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                        <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                    </p>
                @else
                    <input
                        id="import-file"
                        type="file"
                        accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                        wire:model="file"
                        class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk"
                    />
                @endif

                <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading…') }}</p>
                @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
            </div>

            <div>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="file,import" :disabled="! $file || $errors->has('file')">
                    <span wire:loading.remove wire:target="import">{{ __('Import') }}</span>
                    <span wire:loading wire:target="import">{{ __('Reading the sheet…') }}</span>
                </x-button>
            </div>
        </form>
    @else
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ $denied }}</p>
    @endif
</div>
