{{-- The card's heading: the design's words, or the result's own title. The
     session goes beside it when the made letterhead is not there to carry it
     - an uploaded header image has no room for it, and no letterhead has
     nowhere at all. --}}
@php
    $letterheadOn = (bool) (collect($design['layout'])->firstWhere('type', 'letterhead')['on'] ?? false);
    $withSession = $block['session'] && ($letterhead['image'] || ! $letterheadOn);
@endphp
<div class="title">{{ $block['text'] !== '' ? $block['text'] : $card['setup']->title() }}@if ($withSession) <span style="font-weight: normal; font-size: 10px;">· {{ __('Session :s', ['s' => $card['session']]) }}</span>@endif</div>
