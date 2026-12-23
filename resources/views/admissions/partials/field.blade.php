{{--
    One field of the admission application, drawn from its definition in
    AdmissionFormCatalogue - the public form and the staff review screen both
    come through here, so a field looks and behaves the same on both.

    $key      the field's key (bound as form.{key})
    $field    its definition (label, type, helper...)
    $options  its choices, for a list
    $form     the answers so far (a date's value, what is shown)
    $live     true when other fields depend on this one's answer
    $flag     (review) why a scan flagged it: ['reason' => ..., 'message' => ...]
--}}
@php
    $name = 'form.'.$key;
    $type = $field['type'];
    $required = (bool) ($field['required'] ?? false);
    $helper = $field['helper'] ?? null;
    $model = ($live ?? false) ? 'wire:model.live' : 'wire:model';
    $flag = $flag ?? null;
    // Handed to each x-form component as its attribute bag, so the binding
    // can be live or deferred without writing every tag twice.
    $attributes = new \Illuminate\View\ComponentAttributeBag([$model => $name]);
@endphp

<div @class([
    'min-w-0',
    'col-span-full' => in_array($type, ['flag', 'textarea'], true) || in_array($key, ['absent_parent', 'emergency_source', 'gender', 'admission_type_code'], true),
    'border-l-[3px] pl-4' => $flag,
    'border-l-warning' => $flag && ! in_array($flag['reason'], ['invalid'], true),
    'border-l-error' => $flag && $flag['reason'] === 'invalid',
]) wire:key="field-{{ $key }}">
    @switch($type)
        @case('date')
            <x-form.date :name="$name" :value="$form[$key] ?? ''" :label="$field['label']" :range="$field['range'] ?? 'any'" :required="$required" :helper="$helper" {{ $attributes }} />
            @break

        @case('phone')
            <x-form.phone :name="$name" :label="$field['label']" :required="$required" :helper="$helper" {{ $attributes }} />
            @break

        @case('digits')
            <x-form.field :name="$name" :label="$field['label']" inputmode="numeric" :maxlength="$field['digits'] ?? null"
                oninput="this.value = this.value.replace(/\D/g, '').slice(0, {{ (int) ($field['digits'] ?? 20) }})"
                :required="$required" :helper="$helper" autocomplete="off" {{ $attributes }} />
            @break

        @case('money')
            <x-form.field :name="$name" :label="$field['label']" inputmode="numeric" :helper="$helper" {{ $attributes }} />
            @break

        @case('email')
            <x-form.field :name="$name" type="email" :label="$field['label']" :helper="$helper" autocomplete="email" {{ $attributes }} />
            @break

        @case('textarea')
            <x-form.textarea :name="$name" :label="$field['label']" :helper="$helper" {{ $attributes }} />
            @break

        @case('flag')
            <x-form.checkbox :name="$name" :label="$field['label']" :helper="$helper" {{ $attributes }} />
            @break

        @case('choice')
            <x-form.radio-group :name="$name" :label="$field['label']" :options="$options" :required="$required" :helper="$helper" {{ $attributes }} />
            @break

        @case('lookup')
            @if (($field['widget'] ?? 'select') === 'radio')
                <x-form.radio-group :name="$name" :label="$field['label']" :options="$options" :required="$required" :helper="$helper" {{ $attributes }} />
            @else
                <x-form.select :name="$name" :label="$field['label']" :options="$options" keyed :required="$required" :helper="$helper" {{ $attributes }} />
            @endif
            @break

        @case('class')
        @case('prev_class')
        @case('section')
            <x-form.select :name="$name" :label="$field['label']" :options="$options" keyed :required="$required"
                :helper="$type === 'section' && empty($options) ? __('Pick a class first, or give the class its sections in Settings') : $helper"
                :placeholder="$type === 'section' ? __('Assign later') : null"
                {{ $attributes }} />
            @break

        @default
            <x-form.field :name="$name" :label="$field['label']" :required="$required" :helper="$helper" {{ $attributes }} />
    @endswitch

    @if ($flag)
        <p @class([
            't-overline mt-2',
            'text-error' => $flag['reason'] === 'invalid',
            'text-warning' => $flag['reason'] !== 'invalid',
        ])>
            {{ match ($flag['reason']) {
                'invalid' => __('Fails a rule'),
                'unreadable' => __('Could not read'),
                'low' => __('Low confidence'),
                default => __('Medium confidence'),
            } }}
            <span class="font-sans text-sm tracking-normal normal-case">— {{ $flag['message'] }}</span>
        </p>
    @endif
</div>
