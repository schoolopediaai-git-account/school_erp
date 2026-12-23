@props([
    // Anything carrying the attachment_* columns and link_url: a homework, a notice.
    'item',
    // The file's signed, short-lived address - never a public path.
    'url' => null,
    // Full: the file's name and the whole link, one under the other (a
    // reading view). Otherwise two compact chips side by side (a list row).
    'full' => false,
    // What a list cell shows with neither; null shows nothing.
    'empty' => '—',
])

{{-- The file and the link attached to a record - each opens in a new tab, so
     the page stays where it was. One chip pattern for homework and notices. --}}
@if ($item->hasAttachment() || $item->link_url)
    <span {{ $attributes->class(['flex gap-2', 'flex-col items-start' => $full, 'flex-wrap' => ! $full]) }}>
        @if ($item->hasAttachment() && $url)
            <a href="{{ $url }}" target="_blank" rel="noopener"
                class="t-label inline-flex max-w-full items-center gap-1.5 border border-line-strong px-2 py-1 text-sm text-ink transition-colors duration-150 hover:border-copper hover:text-copper-text"
                title="{{ $item->attachment_name }}">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5 shrink-0" aria-hidden="true"><path d="M4 1.5h5.5L13 5v9.5H4zM9.5 1.5V5H13"/></svg>
                @if ($full)
                    <span class="truncate normal-case">{{ $item->attachment_name }}</span>
                    <span class="shrink-0 text-ink-muted">· {{ $item->attachmentLabel() }}</span>
                @else
                    {{ $item->attachmentLabel() }}
                @endif
            </a>
        @endif

        @if ($item->link_url)
            <a href="{{ $item->link_url }}" target="_blank" rel="noopener noreferrer"
                class="t-label inline-flex max-w-full items-center gap-1.5 border border-line-strong px-2 py-1 text-sm text-ink transition-colors duration-150 hover:border-copper hover:text-copper-text"
                title="{{ $item->link_url }}">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5 shrink-0" aria-hidden="true"><path d="M6.5 9.5l3-3M7 4.5l1.2-1.2a2.5 2.5 0 013.5 3.5L10.5 8M9 11.5l-1.2 1.2a2.5 2.5 0 01-3.5-3.5L5.5 8"/></svg>
                @if ($full)
                    <span class="truncate normal-case">{{ $item->link_url }}</span>
                @else
                    {{ __('Link') }}
                @endif
            </a>
        @endif
    </span>
@elseif ($empty !== null)
    <span class="text-ink-muted">{{ $empty }}</span>
@endif
