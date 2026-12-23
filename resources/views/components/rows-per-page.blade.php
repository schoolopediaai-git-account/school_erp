@props(['options' => \App\Support\Lists\PageSizes::labels(), 'model' => 'perPage'])

{{-- "Rows a page" of a list: its sizes are App\Support\Lists\PageSizes. The screen keeps `perPage`,
     or the property named in `model` when one screen has two lists. --}}
<x-form.select :name="$model" :label="__('Rows a page')" wire:model.live="{{ $model }}" :options="$options" :keyed="true" required {{ $attributes }} />
