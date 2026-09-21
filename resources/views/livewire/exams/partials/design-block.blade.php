{{--
    One block's settings, opened under it in the designer.
    Needs $i, $block and the label lists from ReportCardDesigns::render().
--}}
@php $key = 'layout.'.$i; @endphp

<div class="flex flex-col gap-4">
    @switch($block['type'])
        @case('letterhead')
            <p class="text-sm leading-6 text-ink-muted">
                {{ __('The school’s print header, or a header made from its name, logo and address.') }}
                <a href="{{ route('settings.school') }}" wire:navigate class="text-copper-text hover:text-copper">{{ __('Change it on School details') }} ›</a>
            </p>
            @break

        @case('title')
            <x-form.field name="{{ $key }}.text" wire:model.live.debounce.600ms="{{ $key }}.text" :label="__('Heading')"
                :helper="__('Leave empty to print each result’s own heading — Annual Report Card 2026-27.')" />
            <x-form.checkbox name="{{ $key }}.session" wire:model.live="{{ $key }}.session" :label="__('Show the session beside it when the letterhead does not')" />
            @break

        @case('student')
            <x-form.field name="{{ $key }}.title" wire:model.live.debounce.600ms="{{ $key }}.title" :label="__('Heading above it')" :helper="__('Optional — Student’s particulars')" />
            <x-form.checkbox name="{{ $key }}.photo" wire:model.live="{{ $key }}.photo" :label="__('Print the student’s photograph')" />
            <div class="flex flex-col gap-2">
                <p class="t-overline text-ink-muted">{{ __('Details, two to a line') }}</p>
                @include('livewire.exams.partials.design-list', ['i' => $i, 'list' => 'fields', 'chosen' => $block['fields'], 'labels' => $fieldLabels])
            </div>
            @break

        @case('marks')
            <x-form.field name="{{ $key }}.title" wire:model.live.debounce.600ms="{{ $key }}.title" :label="__('Heading')"
                :helper="__('Leave empty to use the subject category name — Scholastic.')" />
            <x-form.checkbox name="{{ $key }}.out_of" wire:model.live="{{ $key }}.out_of" :label="__('Show what each mark is out of — 32/40')" />
            <div class="flex flex-col gap-2">
                <p class="t-overline text-ink-muted">{{ __('Columns') }}</p>
                @include('livewire.exams.partials.design-list', ['i' => $i, 'list' => 'columns', 'chosen' => $block['columns'], 'labels' => $markLabels])
                <p class="text-sm text-ink-muted">{{ __('The total of the exams shows only when a result is made from more than one exam.') }}</p>
            </div>
            @break

        @case('coscholastic')
            <x-form.field name="{{ $key }}.title" wire:model.live.debounce.600ms="{{ $key }}.title" :label="__('Heading')"
                :helper="__('Leave empty to use the subject category name — Co-scholastic.')" />
            <div class="flex flex-col gap-2">
                <p class="t-overline text-ink-muted">{{ __('Columns') }}</p>
                @include('livewire.exams.partials.design-list', ['i' => $i, 'list' => 'columns', 'chosen' => $block['columns'], 'labels' => $coLabels])
            </div>
            @break

        @case('summary')
            <div class="flex flex-col gap-2">
                <p class="t-overline text-ink-muted">{{ __('Boxes, left to right') }}</p>
                @include('livewire.exams.partials.design-list', ['i' => $i, 'list' => 'items', 'chosen' => $block['items'], 'labels' => $summaryLabels])
            </div>
            @break

        @case('remark')
            <x-form.field name="{{ $key }}.title" wire:model.live.debounce.600ms="{{ $key }}.title" :label="__('Heading')" :helper="__('Leave empty for “Class teacher’s remark”.')" />
            @break

        @case('signatures')
            <p class="text-sm leading-6 text-ink-muted">{{ __('Up to four people sign, left to right. A scanned signature prints above the line.') }}</p>
            <ul class="flex flex-col gap-3">
                @foreach ($block['slots'] as $s => $slot)
                    <li class="flex flex-col gap-3 border border-line-soft p-3" wire:key="slot-{{ $templateId }}-{{ $s }}">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-form.field name="{{ $key }}.slots.{{ $s }}.label" wire:model.live.debounce.600ms="{{ $key }}.slots.{{ $s }}.label" :label="__('Under the line')" :helper="__('Class teacher, Exam controller')" />
                            <x-form.field name="{{ $key }}.slots.{{ $s }}.name" wire:model.live.debounce.600ms="{{ $key }}.slots.{{ $s }}.name" :label="__('Name, if printed')" />
                        </div>
                        <x-form.checkbox name="{{ $key }}.slots.{{ $s }}.principal" wire:model.live="{{ $key }}.slots.{{ $s }}.principal"
                            :label="__('This is the principal — print the name from School details when none is typed')" />

                        <div class="flex flex-wrap items-center gap-3">
                            @if ($slot['image'])
                                <span class="t-label bg-success-fill px-2 py-1 text-success">{{ __('Signature added') }}</span>
                                <button type="button" wire:click="dropSignature({{ $s }})" class="t-label text-sm text-ink-muted hover:text-error">{{ __('Remove signature') }}</button>
                            @else
                                <label class="t-label cursor-pointer text-sm text-copper-text hover:text-copper">
                                    {{ __('Add a scanned signature') }}
                                    <input type="file" accept="image/png,image/jpeg" class="sr-only"
                                        wire:click="pickSignature({{ $s }})" wire:model="signature" />
                                </label>
                                <span wire:loading wire:target="signature" class="text-sm text-ink-muted">{{ __('Uploading…') }}</span>
                            @endif
                            @if (count($block['slots']) > 1)
                                <button type="button" wire:click="removeSignature({{ $i }}, {{ $s }})" class="t-label ml-auto text-sm text-ink-muted hover:text-error">{{ __('Remove this person') }}</button>
                            @endif
                        </div>
                        @if ($signatureSlot === $s)
                            @error('signature') <p class="text-sm text-error">{{ $message }}</p> @enderror
                        @endif
                    </li>
                @endforeach
            </ul>
            @if (count($block['slots']) < $maxSignatures)
                <button type="button" wire:click="addSignature({{ $i }})" class="t-label self-start text-sm text-copper-text hover:text-copper">+ {{ __('Add a person who signs') }}</button>
            @endif
            @break

        @case('note')
            <x-form.textarea name="{{ $key }}.text" wire:model.live.debounce.600ms="{{ $key }}.text" rows="2" :label="__('Note')"
                :helper="__('Leave empty for “Made on … Generated by the school’s records; valid with the school’s seal and signatures.”')" />
            @break
    @endswitch
</div>
