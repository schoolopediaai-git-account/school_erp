@props([
    // The screen property holding "classId-sectionId" (PicksClassSection).
    'property',
    // The flat map the screen already had: "3-7" => "Class III · B".
    'options' => [],
    'value' => '',
    'label' => null,
    'sectionLabel' => null,
    // Options that are not a class at all - "Every section" on the year
    // report. Chosen as they stand, and they hide the section dropdown.
    'specials' => [],
])

@php
    /*
     | The class, then its section - two dropdowns over the one value the
     | screen holds.
     |
     | A school of twelve classes with four sections each makes forty-eight
     | entries in a combined list, and the person opening it knows which class
     | they want before they know anything else. Splitting it turns a scroll
     | into two short lists, and the second one is only ever four long.
     |
     | The lists are read out of the map the screen already builds, which is
     | also what keeps the value a single string: nothing that reads it - a CSV
     | heading, a drill-in from a card, the URL - had to change.
     */
    $classes = [];
    $sectionsOf = [];

    foreach ($options as $key => $optionLabel) {
        $key = (string) $key;

        if (! str_contains($key, '-')) {
            // A special that was passed inside the map rather than beside it.
            $specials[$key] ??= $optionLabel;

            continue;
        }

        [$classId] = explode('-', $key, 2);
        [$className, $sectionName] = array_pad(explode(' · ', $optionLabel, 2), 2, null);

        $classes[$classId] ??= $className;
        $sectionsOf[$classId][$key] = $sectionName ?? __('Whole class');
    }

    $value = (string) $value;
    $currentClass = str_contains($value, '-') ? explode('-', $value, 2)[0] : $value;
    $sections = $sectionsOf[$currentClass] ?? [];

    /*
     | No second dropdown when there is nothing to choose in it: a special
     | like "Every section" is not a class, and a class that runs no sections
     | has the single entry "3-0", whose only option would read "Whole class".
     */
    $showSections = $sections !== []
        && (count($sections) > 1 || ! array_key_exists($currentClass.'-0', $sections));
@endphp

<div {{ $attributes->merge(['class' => 'flex w-full flex-col gap-4 sm:flex-row sm:items-end sm:gap-4']) }}>
    <div @class(['w-full', 'sm:w-1/2' => $showSections])>
        <x-form.select
            name="{{ $property }}-class"
            :label="$label ?? __('Class')"
            :options="$specials + $classes"
            :selected="$currentClass"
            keyed
            required
            wire:change="pickClass('{{ $property }}', $event.target.value)"
        />
    </div>

    @if ($showSections)
        <div class="w-full sm:w-1/2">
            <x-form.select
                name="{{ $property }}-section"
                :label="$sectionLabel ?? __('Section')"
                :options="$sections"
                :selected="$value"
                keyed
                required
                wire:change="pickSection('{{ $property }}', $event.target.value)"
            />
        </div>
    @endif
</div>
