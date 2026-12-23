@props([
    // ExamSteps::for(): the three steps, each with an href (null: not open yet).
    'steps',
    'passed' => [],
    'current',
])

{{-- Setting an exam up, as steps across the page (x-steps-bar). --}}
<x-steps-bar :steps="$steps" :passed="$passed" :current="$current" :label="__('Exam steps')" />
