{{--
 | One PDF as a row on the E-library read screen: icon, title, where it sits
 | (search results only), pages. The whole row opens the full page viewer.
 | A book made from a book zip is read in the mobile app only
 | (elibrary-flipbook-plan.md 6.2, Q8): the same row, no link, "App only".
 |
 | @var \App\Models\SmartClass\Document $doc
 | @var ?string $where
--}}
@php($appOnly = $doc->isBook())
<{{ $appOnly ? 'div' : 'a' }} @unless ($appOnly) href="{{ route('smartclass.elibrary.document', $doc) }}" @endunless
    class="{{ $appOnly ? '' : 'u-row ' }}flex items-center gap-4 px-2 py-3 sm:px-4" data-pdf="{{ $doc->title }}" @if ($appOnly) data-app-only @endif>
    <span class="flex h-10 w-10 shrink-0 items-center justify-center border border-line bg-surface-sunk text-copper-text" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5"><path d="M6 2.75h8.5L19 7.25v14H6z"/><path d="M14.5 2.75v4.5H19"/></svg>
    </span>
    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
        <span class="text-body font-medium text-ink">{{ $doc->title }}</span>
        @if ($where)
            <span class="truncate text-sm text-ink-muted">{{ $where }}</span>
        @elseif ($doc->author)
            <span class="truncate text-sm text-ink-muted">{{ $doc->author }}</span>
        @endif
    </span>
    @if ($doc->page_count)
        <span class="t-num hidden shrink-0 text-sm text-ink-muted sm:inline">{{ trans_choice('{1}1 page|[2,*]:count pages', $doc->page_count, ['count' => $doc->page_count]) }}</span>
    @endif
    @if ($appOnly)
        <span class="t-label shrink-0 border border-line-strong px-1.5 py-0.5 text-xs text-ink-soft">{{ __('App only') }}</span>
    @else
        <span class="t-label shrink-0 text-copper-text">{{ __('Read') }}</span>
    @endif
</{{ $appOnly ? 'div' : 'a' }}>
