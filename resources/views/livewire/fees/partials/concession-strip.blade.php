{{--
 | "Concessions this session": one slim, read-only line - the school's
 | concessions the student holds (in force, or waiting for approval) and the
 | ones typed at the counter. A typed concession is given inline in "Take the
 | payment", beside Waive off (owner 2026-10-14); "Give one from the list"
 | opens the list-only drawer. Shown on Collect and above the dues report on
 | Details. Needs $concession (GivesConcessions::concessionView).
--}}
@php use App\Support\Fees\Money; @endphp

@if (isset($concession) && ($concession['grants'] !== [] || $concession['given'] !== [] || $concession['can']))
    <div class="col-span-full flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-line-soft pb-3 text-sm" dusk="concession-strip" data-guide="concessions-line">
        <span class="t-overline text-ink-muted">{{ __('Concessions this session') }}</span>
        @if ($concession['grants'] === [] && $concession['given'] === [])
            <span class="text-ink-muted">{{ __('None yet.') }}</span>
        @endif
        @foreach ($concession['grants'] as $grant)
            <span class="text-ink">
                {{ $grant['name'] }}
                @if ($grant['reason'])
                    <span class="text-ink-soft">· {{ $grant['reason'] }}</span>
                @endif
                {{-- Worded, not only coloured. --}}
                @if ($grant['status'] === \App\Models\FeeConcessionGrant::PENDING)
                    <span class="t-overline ml-1 bg-warning-fill px-2 py-0.5 whitespace-nowrap text-warning" title="{{ __('Nothing comes off until it is approved.') }}">{{ __('Waiting for approval') }}</span>
                @else
                    <span class="t-overline ml-1 bg-success-fill px-2 py-0.5 whitespace-nowrap text-success">{{ __('In force') }}</span>
                @endif
            </span>
        @endforeach
        @foreach ($concession['given'] as $given)
            <span class="text-ink" dusk="counter-concession">
                <span class="t-num">{{ Money::rupees($given['amount']) }}</span>
                · {{ $given['reason'] }}
                @if ($given['by'])
                    <span class="text-ink-soft">· {{ __('by :name', ['name' => $given['by']]) }}</span>
                @endif
                <span class="t-num text-ink-muted">· {{ $given['on']->format('d/m/Y') }}</span>
            </span>
        @endforeach
        @if (($concession['noneSetUp'] ?? false) && Route::has('fees.concessions'))
            {{-- Nothing set up on Concessions yet: a shortcut there, in a new tab
                 so the payment being taken is not lost. --}}
            <a
                href="{{ route('fees.concessions') }}"
                target="_blank"
                rel="noopener"
                class="t-label ml-auto text-sm whitespace-nowrap text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep"
                dusk="setup-concessions"
            >{{ __('Set up concessions') }} <span class="sr-only">{{ __('(opens in a new tab)') }}</span></a>
        @elseif ($concession['can'])
            <button
                type="button"
                wire:click="openConcession"
                wire:loading.attr="disabled"
                wire:target="openConcession"
                class="t-label ml-auto text-sm whitespace-nowrap text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep"
                dusk="open-concession"
            >{{ __('Give one from the list') }}</button>
        @endif
    </div>
@endif
