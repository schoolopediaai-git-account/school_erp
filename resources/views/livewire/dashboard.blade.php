<div class="flex flex-col gap-12">
    <x-page-header
        :title="__('Dashboard')"
        :subtitle="__('Overview of the current academic session. Figures update as each module ships.')"
    >
        <x-slot:actions>
            {{-- Range filter. wire:loading on every action - a button that says
                 nothing on click gets clicked twice. --}}
            <div class="flex w-full border border-line-strong sm:w-auto" role="group" aria-label="{{ __('Date range') }}">
                @foreach ($ranges as $option)
                    <button
                        type="button"
                        wire:click="setRange('{{ $option }}')"
                        wire:loading.attr="disabled"
                        @class([
                            't-label h-12 flex-1 px-4 transition-colors sm:flex-none',
                            'bg-copper text-ink-invert' => $range === $option,
                            'bg-transparent text-ink-muted hover:bg-surface-sunk' => $range !== $option,
                        ])
                    >{{ __(ucfirst($option)) }}</button>
                @endforeach
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- Honest state: this is scaffolding, and it says so rather than showing
         invented figures as if they were the school's. --}}
    <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status">
        <p class="t-overline text-warning">{{ __('Design preview') }}</p>
        <p class="mt-2 max-w-2xl text-[15px] leading-6 text-warning">
            {{ __('The figures below are placeholders. Real data arrives with the Students, Attendance and Fees modules.') }}
        </p>
    </div>

    {{-- Tonal ladder across the row: amber steps down through copper into
         stone and ink. Positional, so the markup carries no colour decision. --}}
    <section class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4" aria-label="{{ __('Key figures') }}">
        <x-stat accent="amber" :label="__('Students enrolled')" value="—" :meta="__('Awaiting Students module')" />
        <x-stat accent="copper" :label="__('Attendance today')" value="—" :meta="__('Awaiting Attendance module')" />
        <x-stat accent="stone" :label="__('Fees collected')" value="—" :meta="__('Awaiting Fees module')" />
        <x-stat accent="ink" :label="__('Outstanding dues')" value="—" :meta="__('Awaiting Fees module')" />
    </section>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-card :title="__('Today at a glance')" accent="copper" class="lg:col-span-2">
            {{-- Empty states say what happens next, not just that nothing was found. --}}
            <div class="flex flex-col items-start gap-5 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing to show yet') }}</p>
                <p class="max-w-prose text-[15px] leading-6 text-ink-soft">
                    {{ __('Once the Students and Attendance modules ship, this panel lists sections still to be marked, absentees flagged to parents, and today\'s collections.') }}
                </p>
                <x-button variant="ghost" size="sm" href="#">{{ __('View roadmap') }}</x-button>
            </div>
        </x-card>

        <x-card :title="__('Build status')" accent="stone">
            <ul class="flex flex-col">
                @foreach ([
                    ['module' => __('Platform core'), 'state' => __('In progress'), 'status' => 'warn'],
                    ['module' => __('Design system'), 'state' => __('In progress'), 'status' => 'warn'],
                    ['module' => __('Students'), 'state' => __('Not started'), 'status' => null],
                    ['module' => __('Attendance'), 'state' => __('Not started'), 'status' => null],
                    ['module' => __('Fees'), 'state' => __('Not started'), 'status' => null],
                ] as $row)
                    <li class="flex items-center justify-between gap-3 border-b border-line-soft py-3 first:pt-0 last:border-0 last:pb-0">
                        <span class="text-[15px] text-ink">{{ $row['module'] }}</span>
                        <span @class([
                            't-overline px-2 py-1',
                            'bg-warning-fill text-warning' => $row['status'] === 'warn',
                            'text-ink-muted' => $row['status'] === null,
                        ])>{{ $row['state'] }}</span>
                    </li>
                @endforeach
            </ul>
        </x-card>
    </div>

    {{-- A table, so density and the token values are both visible.
         Wide content scrolls inside its own container, never the body. --}}
    <x-card :title="__('Design tokens in use')" accent="ink">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[36rem] border-collapse text-[15px]" data-stack>
                <thead>
                    <tr class="bg-surface-tint text-left">
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Element') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Token') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Sample') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ([
                        ['Primary action', '--color-copper', 'button'],
                        ['Page ground', '--color-surface', 'swatch'],
                        ['Sunk surface', '--color-surface-sunk', 'swatch'],
                        ['Dark panel', '--color-surface-dark', 'swatch'],
                        ['Decorative amber', '--color-amber', 'swatch'],
                        ['Money figure', '--font-mono', 'number'],
                    ] as $row)
                        <tr class="border-b border-line-soft last:border-0">
                            <td class="px-4 py-3 text-ink" data-cell="identity">{{ $row[0] }}</td>
                            <td class="t-num px-4 py-3 text-xs text-ink-muted" data-label="{{ __('Token') }}">{{ $row[1] }}</td>
                            <td class="px-4 py-3 text-right" data-label="{{ __('Sample') }}">
                                @if ($row[2] === 'button')
                                    <x-button size="sm">{{ __('Collect fee') }}</x-button>
                                @elseif ($row[2] === 'number')
                                    <span class="t-num font-medium text-ink">&#8377;&nbsp;4,500.00</span>
                                @else
                                    <span
                                        class="inline-block h-6 w-16 border border-line align-middle"
                                        style="background-color: var({{ $row[1] }});"
                                    ></span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
</div>
