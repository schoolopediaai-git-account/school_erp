{{--
 | Reports -> Staff face attendance log (StaffFaceReports): a tab per report,
 | one compact filter row, figures, then the header-filled table. Below 768
 | each row is a card led by the staff member (or the person refused);
 | 768-1023 the table scrolls inside its card with that column pinned. Print
 | opens the printable view (paper, orientation, Print, PDF, Excel). A scan's
 | small photo opens in a drawer.
--}}
@php use App\Services\StaffFaceReportService as R; @endphp
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Staff face attendance log')"
        :subtitle="__('Every face scan, with the Face ID it matched and the login that took it. QR refused lists refused starts of the old phone kiosk.')"
    >
        <x-slot:actions>
            @if ($count > 0)
                <x-button wire:click="printReport" variant="ghost" wire:loading.attr="disabled" wire:target="printReport" dusk="face-report-print">
                    <span wire:loading.remove wire:target="printReport">{{ __('Print / PDF / Excel') }}</span>
                    <span wire:loading wire:target="printReport">{{ __('Preparing…') }}</span>
                </x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @include('livewire.reports.partials.report-tabs')

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-full sm:w-44">
                <x-form.date name="from" :label="__('From')" :value="$from" range="any" :min="$bounds[0]" :max="$bounds[1]" required wire:model.live="from" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.date name="to" :label="__('To')" :value="$to" range="any" :min="$bounds[0]" :max="$bounds[1]" required wire:model.live="to" />
            </div>
            <div class="w-full sm:w-64">
                <x-form.select name="taker" :label="$report === 'scans' ? __('Taken by') : __('Person')" :options="$takerOptions" :placeholder="__('Everybody')" wire:model.live="taker" dusk="face-report-taker" />
            </div>
            @if ($report === 'scans')
                <div class="w-full sm:w-44">
                    <x-form.select name="result" :label="__('Result')" :options="$resultOptions" :placeholder="__('Any result')" wire:model.live="result" dusk="face-report-result" />
                </div>
            @endif
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-4 border-t border-line-soft pt-4">
            <p class="t-overline text-ink-muted" wire:loading.remove>
                {{ \Illuminate\Support\Carbon::parse($range['from'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($range['to'])->format('d/m/Y') }}
            </p>
            <p class="t-overline text-ink-muted" wire:loading>{{ __('Searching…') }}</p>
            @if ($this->hasFilters())
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            @endif
        </div>
    </x-card>

    {{-- ------------------------------------------------------------ figures --}}
    @if ($report === 'scans')
        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <x-stat :label="__('Face scans')" :value="number_format($summary['scans'])" :note="__('Every face scan on a kiosk phone in these dates.')" accent="copper" :index="0" dusk="figure-scans" />
            <x-stat :label="__('Marked')" :value="number_format($summary['accepted'])" :note="__('Scans that saved a check-in or check-out.')" accent="amber" :index="1" />
            <x-stat :label="__('Not counted')" :value="number_format($summary['ignored'])" :note="__('Already marked, a closed day, leave, or a day marked by hand.')" accent="stone" :index="2" />
            <x-stat :label="__('Refused')" :value="number_format($summary['refused'])" :note="__('Face not recognised, live check failed, or the phone too far.')" accent="stone" :index="3" />
        </div>
    @endif

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0" id="card-list">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ $title }}</p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($count === 0)
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" dusk="face-report-empty">
                <p class="t-overline text-ink-muted">{{ __('Nothing to show') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($report === 'scans')
                        {{ __('No face scan in these dates. Pick wider dates, or check that face attendance is on in Staff attendance settings.') }}
                    @else
                        {{ __('Nobody was refused when starting a kiosk in these dates.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                @if ($report === 'scans')
                    <table class="w-full min-w-[72rem] border-collapse text-body" data-stack data-pin="1" data-report="scans">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Staff') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Face ID') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Date and time') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Result') }}</th>
                                <th class="t-overline px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Score') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Taken by') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Phone') }}</th>
                                <th class="t-overline px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Distance') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Photo') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $scan)
                                <tr wire:key="scan-{{ $scan->id }}" class="u-row border-b border-line-soft align-top last:border-0" data-scan="{{ $scan->id }}">
                                    <td class="min-w-[11rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        @if ($scan->staff)
                                            <span class="block font-medium text-ink">{{ $scan->staff->fullName() }}</span>
                                            <span class="t-num block text-sm text-ink-muted">{{ $scan->staff->employee_code }}</span>
                                        @else
                                            <span class="block font-medium text-ink-muted">{{ __('Not recognised') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Face ID') }}" data-face-id>{{ $scan->profile?->face_id ?? '—' }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date and time') }}"><div>
                                        {{ $scan->scanned_at->format('d/m/Y H:i') }}
                                        @if ($scan->kind)
                                            <span class="block text-sm text-ink-muted">{{ R::kindLabel($scan->kind) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3" data-label="{{ __('Result') }}"><div>
                                        <span @class([
                                            'text-success' => $scan->result === 'accepted',
                                            'text-ink-muted' => $scan->result === 'ignored',
                                            'text-error' => $scan->result === 'refused',
                                        ])>{{ R::resultLabel($scan->result) }}</span>
                                        @if ($scan->reason)
                                            <span class="block max-w-xs text-sm text-ink-muted">{{ $scan->reason }}</span>
                                        @endif
                                        @if (! $scan->live_check)
                                            <span class="t-overline mt-1 block w-fit border border-warning px-1.5 py-0.5 text-warning">{{ __('No live check') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink" data-label="{{ __('Score') }}"><div>
                                        {{ R::score($scan->score) }}
                                        @if ($scan->second_score !== null)
                                            <span class="block text-sm text-ink-muted">{{ __('next :s', ['s' => R::score($scan->second_score)]) }}</span>
                                        @endif
                                        @if ($scan->spoof_score !== null)
                                            <span class="block text-sm text-ink-muted">{{ __('real face :s', ['s' => R::score($scan->spoof_score)]) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3 text-ink" data-label="{{ __('Taken by') }}">{{ $scan->user?->name ?? '—' }}</td>
                                    <td class="px-2.5 py-3 text-sm text-ink-muted" data-label="{{ __('Phone') }}"><div>
                                        {{ R::deviceLabel($scan->user_agent) }}
                                        <span class="t-num block">{{ $scan->ip_address }}</span></div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap text-ink" data-label="{{ __('Distance') }}"><div>
                                        {{ $scan->distance_m !== null ? __(':m m', ['m' => number_format($scan->distance_m)]) : '—' }}
                                        @if ($scan->accuracy_m !== null)
                                            <span class="block text-sm text-ink-muted">± {{ __(':m m', ['m' => rtrim(rtrim((string) $scan->accuracy_m, '0'), '.')]) }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-4 py-3 md:px-6" data-label="{{ __('Photo') }}"><div>
                                        @if ($scan->photo_path)
                                            <x-button variant="ghost" size="sm" wire:click="openPhoto({{ $scan->id }})" wire:loading.attr="disabled" wire:target="openPhoto({{ $scan->id }})" dusk="photo-{{ $scan->id }}">{{ __('View photo') }}</x-button>
                                        @else
                                            <span class="text-sm text-ink-muted">{{ __('No photo') }}</span>
                                        @endif</div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1" data-report="refused">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Person') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Date and time') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Why refused') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Phone') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('IP address') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $attempt)
                                <tr wire:key="attempt-{{ $attempt->id }}" class="u-row border-b border-line-soft align-top last:border-0" data-attempt="{{ $attempt->id }}">
                                    <td class="min-w-[11rem] px-4 py-3 font-medium text-ink md:px-6" data-cell="identity">{{ $attempt->user?->name ?? __('Not logged in') }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date and time') }}">{{ $attempt->created_at?->format('d/m/Y H:i') }}</td>
                                    <td class="px-2.5 py-3 text-error" data-label="{{ __('Why refused') }}">{{ $attempt->reason }}</td>
                                    <td class="px-2.5 py-3 text-sm text-ink-muted" data-label="{{ __('Phone') }}">{{ R::deviceLabel($attempt->user_agent) }}</td>
                                    <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted md:px-6" data-label="{{ __('IP address') }}">{{ $attempt->ip_address ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div class="mt-4">
                {{ $rows->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>

    {{-- ----------------------------------------------------- photo drawer --}}
    @if ($photo)
        <x-drawer wire:key="face-photo" close="closePhoto" :label="__('Scan photo')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Scan photo') }} · <span class="t-num">{{ $photo->scanned_at->format('d/m/Y H:i') }}</span></p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $photo->staff?->fullName() ?? __('Not recognised') }}</h2>
                <p class="mt-2 text-sm text-ink-muted">
                    <span @class([
                        'text-success' => $photo->result === 'accepted',
                        'text-error' => $photo->result === 'refused',
                    ])>{{ R::resultLabel($photo->result) }}</span>
                    @if ($photo->reason) · {{ $photo->reason }} @endif
                </p>
            </x-slot:header>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">
                <div class="lg:col-span-4">
                    @if ($photo->photo_path)
                        <img src="{{ route('attendance.face-photo', $photo->id) }}" alt="{{ __('Face scan photo') }}" class="w-full max-w-xs border border-line-strong bg-surface-sunk" data-face-photo />
                    @else
                        <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-6">
                            <p class="text-body text-ink-soft">{{ __('The photo is no longer kept.') }}</p>
                        </div>
                    @endif
                </div>
                <dl class="grid grid-cols-1 gap-4 text-body sm:grid-cols-2 lg:col-span-8">
                    <div><dt class="t-overline text-ink-muted">{{ __('Check-in or out') }}</dt><dd class="text-ink">{{ R::kindLabel($photo->kind) }}</dd></div>
                    <div><dt class="t-overline text-ink-muted">{{ __('Score') }}</dt><dd class="t-num text-ink">{{ R::score($photo->score) }}@if ($photo->second_score !== null) <span class="text-ink-muted">· {{ __('next :s', ['s' => R::score($photo->second_score)]) }}</span>@endif</dd></div>
                    <div><dt class="t-overline text-ink-muted">{{ __('Live person check') }}</dt><dd class="text-ink">{{ $photo->live_check ? __('Passed') : __('Not passed') }}</dd></div>
                    <div><dt class="t-overline text-ink-muted">{{ __('Taken by') }}</dt><dd class="text-ink">{{ $photo->user?->name ?? '—' }}</dd></div>
                    <div><dt class="t-overline text-ink-muted">{{ __('Phone') }}</dt><dd class="text-ink">{{ R::deviceLabel($photo->user_agent) }}</dd></div>
                    <div><dt class="t-overline text-ink-muted">{{ __('Distance') }}</dt><dd class="t-num text-ink">{{ $photo->distance_m !== null ? __(':m m', ['m' => number_format($photo->distance_m)]) : '—' }}</dd></div>
                </dl>
            </div>
        </x-drawer>
    @endif
</div>
