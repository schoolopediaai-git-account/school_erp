{{-- Pages on screen; on paper every row (to the print limit) and a note when there were more. --}}
@if ($printing)
    @if ($paged->total() > $paged->perPage())
        <p class="mt-4 text-sm text-ink-muted">{{ __('Only the first :shown of :total rows are printed. Use Excel to get all of them.', ['shown' => number_format($paged->perPage()), 'total' => number_format($paged->total())]) }}</p>
    @endif
@elseif ($paged->hasPages())
    <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5" data-print-hide>
        {{ $paged->onEachSide(0)->links() }}
    </div>
@endif
