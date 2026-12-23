@props([
    // The part the page asks for next (the component's $partsDone).
    'part',
])

{{--
    Drives an import that runs in parts (App\Livewire\Concerns\ImportsInParts,
    owner 2026-11-14). Render it while the import runs: each part, once in,
    gives this a new key, and the new element asks the component for the next
    part. Nothing to see - the busy cover shows the progress.
--}}
<div wire:key="import-part-{{ $part }}" x-init="$wire.importNext({{ (int) $part }})" hidden data-import-part="{{ (int) $part }}"></div>
