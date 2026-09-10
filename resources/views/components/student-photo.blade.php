@props(['student', 'size' => 'sm'])

{{-- Kept as its own name because that is what call sites read best; the
     behaviour is shared with staff (standing rule 6). --}}
<x-person-photo :person="$student" :size="$size" {{ $attributes }} />
