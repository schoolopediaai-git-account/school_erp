{{-- Student history: pick a student (or a member of staff) → every book they borrowed here. --}}
@php use App\Livewire\Library\Reports; @endphp

@if (! $chosenMember)
    <x-card :lift="false" tone="raised" accent="copper" data-print-hide>
        <div class="max-w-xl">
            <x-form.field name="memberSearch" :label="__('Find a student or staff member')" wire:model.live.debounce.300ms="memberSearch" :helper="__('Name, admission no or employee code — at least 2 letters')" autofocus />
        </div>

        <div wire:loading.delay wire:target="memberSearch" class="t-overline mt-4 text-ink-muted">{{ __('Searching…') }}</div>

        @if (mb_strlen(trim($memberSearch)) >= 2)
            @if ($memberMatches->isEmpty())
                <p class="mt-5 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft" wire:loading.remove wire:target="memberSearch">
                    {{ __('Nobody with that name has taken a book from :library yet.', ['library' => $library->name]) }}
                </p>
            @else
                <ul class="mt-5 flex flex-col border-t border-line-soft" wire:loading.remove wire:target="memberSearch" data-member-matches>
                    @foreach ($memberMatches as $match)
                        <li class="border-b border-line-soft" wire:key="member-{{ $match->id }}">
                            <button type="button" wire:click="pickMember({{ $match->id }})" class="flex w-full flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-2 py-3 text-left transition-colors hover:bg-surface-tint focus-visible:bg-surface-tint">
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ $match->name() }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $match->memberId() }} · {{ Reports::memberDetail($match) }}</span>
                                </span>
                                <span class="t-num text-sm text-ink-soft">{{ trans_choice('{0}No books yet|{1}1 book|[2,*]:count books', $match->issues_count, ['count' => $match->issues_count]) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        @else
            <p class="mt-5 text-body text-ink-muted">{{ __('Type a name to see every book they have taken from :library.', ['library' => $library->name]) }}</p>
        @endif
    </x-card>
@else
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <x-print-header :title="__('One student’s books — :library', ['library' => $library->name])" />

        <div class="mb-5 flex flex-wrap items-end justify-between gap-4 border-b border-line-soft pb-4">
            <div class="min-w-0">
                <p class="text-lead text-ink" data-chosen-member>{{ $chosenMember->name() }}</p>
                <p class="t-num mt-1 text-sm text-ink-muted">
                    {{ $chosenMember->memberId() }} · {{ $chosenMember->isStudent() ? ($memberClass ?? __('Student')) : __('Staff') }}
                    · {{ trans_choice('{0}no books taken|{1}1 book taken|[2,*]:count books taken', $paged->total(), ['count' => $paged->total()]) }}
                    @if ($stillOut) · {{ trans_choice('{1}1 not back yet|[2,*]:count not back yet', $stillOut, ['count' => $stillOut]) }} @endif
                </p>
            </div>
            <x-button wire:click="clearMember" variant="ghost" size="sm" data-print-hide>{{ __('Another person') }}</x-button>
        </div>

        @if ($paged->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No books taken yet') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Books given out on the Give / take back books page show here.') }}</p>
            </div>
        @else
            @include('livewire.library.reports._issues', ['without' => 'borrower'])
        @endif
    </x-card>
@endif
