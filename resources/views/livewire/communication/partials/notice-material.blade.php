{{-- A notice's document and link, as a reader sees them once the notice is
     open. A photographed circular is shown, not only linked: on a phone the
     picture is the notice, and a chip saying "JPG · 1.2 MB" makes the reader
     tap to find that out. The picture links to the full file. --}}
@if ($notice->attachmentIsPhoto() && $url)
    <a href="{{ $url }}" target="_blank" rel="noopener" class="block w-fit max-w-full border border-line bg-surface-sunk"
        title="{{ __('Open the full picture') }}">
        <img src="{{ $url }}" alt="{{ $notice->attachment_name }}" loading="lazy"
            class="block max-h-72 w-auto max-w-full object-contain">
    </a>
@endif

<x-attachment-links :item="$notice" :url="$url" :full="true" :empty="null" />
