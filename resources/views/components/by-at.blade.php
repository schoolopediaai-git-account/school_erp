@props(['name' => null, 'at' => null])

{{-- Who did it, and when: the name with the date and time under it. An entry
     brought in from another system has no time of its own - its date only. --}}
<span {{ $attributes->merge(['class' => 'block']) }}>
    <span class="block">{{ filled($name) ? $name : '—' }}</span>
    @if ($at)
        <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $at->format($at->format('H:i:s') === '00:00:00' ? 'd M Y' : 'd M Y, h:i A') }}</span>
    @endif
</span>
