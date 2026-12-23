{{--
    A parent's dashboard: their own children, nothing of the school's figures.
    Every child here is theirs by Parent ID (Support\Access\ParentScope).
    Each section shows only when it is switched on for this login
    (Support\Dashboard\DashboardSections).
--}}
<div class="flex flex-col gap-8">
    <x-page-header :title="__('Dashboard')" />

    @php
        $shows = fn (string $section) => in_array($section, $visible, true);
    @endphp

    @if ($shows('dashboard.welcome'))
    <section
        data-section="dashboard.welcome"
        class="flex flex-col gap-4 p-6 text-on-dark sm:p-8"
        style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        aria-label="{{ __('Today') }}"
    >
        <span class="block h-[3px] w-16" style="background-image: var(--gradient-brand);" aria-hidden="true"></span>
        <p class="t-overline text-on-dark-muted">{{ $today->translatedFormat('l, j F Y') }}</p>
        <h2 class="text-[length:clamp(calc(var(--fs-title)*1.08),3vw,calc(var(--fs-title)*1.5))] leading-tight font-medium tracking-[-0.01em] text-on-dark">
            {{ $greeting }}, {{ auth()->user()?->name }}.
        </h2>
        @if ($shows('dashboard.children'))
        <p class="max-w-xl text-body-lg leading-7 text-on-dark-muted">
            {{ trans_choice('{0}No child is linked to your login yet. Please ask the school office.|{1}Here is how your child is doing.|[2,*]Here is how your :count children are doing.', $children->count(), ['count' => $children->count()]) }}
        </p>
        @endif
    </section>
    @endif

    @if ($shows('dashboard.children') && $children->isNotEmpty())
        <section class="grid grid-cols-1 gap-6 md:grid-cols-2 xl:grid-cols-3" data-section="dashboard.children" aria-label="{{ __('Your children') }}">
            @foreach ($children as $row)
                @php
                    $child = $row['student'];
                    $status = $row['today'];
                    $tone = match ($status) {
                        'P' => 'bg-success-fill text-success',
                        'A' => 'bg-error-fill text-error',
                        null => 'bg-surface-sunk text-ink-muted',
                        default => 'bg-amber-fill text-copper-text',
                    };
                @endphp

                <x-card tone="raised" accent="copper" wire:key="child-{{ $child->id }}">
                    <div class="flex items-start gap-4">
                        <x-student-photo :student="$child" size="md" />
                        <div class="flex min-w-0 flex-col gap-1">
                            <p class="t-title text-xl">{{ $child->fullName() }}</p>
                            <p class="text-sm text-ink-muted">{{ $child->currentEnrollment?->classLabel() ?? __('No class this session') }}</p>
                            <p class="t-num text-sm text-ink-muted">{{ $child->admission_no }}</p>
                        </div>
                    </div>

                    <dl class="mt-5 grid grid-cols-2 gap-4 border-t border-line-soft pt-4">
                        <div class="flex flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('Today') }}</dt>
                            <dd><span class="t-overline px-2 py-1 {{ $tone }}">{{ $status ? \App\Support\Attendance\AttendanceStatus::label($status) : __('Not marked yet') }}</span></dd>
                        </div>
                        <div class="flex flex-col gap-1">
                            <dt class="t-overline text-ink-muted">{{ __('This month') }}</dt>
                            <dd class="t-num text-heading-lg text-ink">{{ $row['month'] === null ? '—' : number_format($row['month'], 1).'%' }}</dd>
                        </div>
                    </dl>

                    @if ($row['href'])
                        <div class="mt-5">
                            <x-button variant="ghost" size="sm" href="{{ $row['href'] }}" wire:navigate>{{ __('Open record') }}</x-button>
                        </div>
                    @endif
                </x-card>
            @endforeach
        </section>
    @endif

    @unless ($shows('dashboard.welcome') || $shows('dashboard.children'))
        {{-- Never a blank page: say why, and who can change it. --}}
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-6 text-body text-ink-muted" role="status">
            {{ __('Nothing is switched on for your dashboard. The school office can turn its sections on in Settings → Permissions.') }}
        </p>
    @endunless
</div>
