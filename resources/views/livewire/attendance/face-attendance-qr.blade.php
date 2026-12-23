{{--
 | Staff -> Face attendance desks (FaceAttendanceQr). On the 12-column grid:
 | the desks take 8, "how to start" and the staff still to register take 4.
 | Below lg they stack, the desks first - approving one is why the page is
 | open. Below 768 each desk row is a card led by its computer name. Stop asks
 | first in the app's own confirm box.
--}}
<div class="flex flex-col gap-8" wire:poll.15s.keep-alive>
    <x-page-header
        :title="__('Face attendance desks')"
        :subtitle="__('Staff face attendance runs on Face Desk, an app on the office computer. Approve a computer here before it can take attendance.')"
    />

    @if (! $faceOn)
        <div class="border-l-[3px] border-l-warning bg-surface-sunk px-5 py-4" data-face-off>
            <p class="text-body font-medium text-ink">{{ __('Face attendance is switched off.') }}</p>
            <p class="mt-1 text-sm leading-6 text-ink-muted">
                {{ $switchedOn
                    ? __('Staff attendance is taken by location only. Choose By face or Both so Face Desk can take attendance.')
                    : __('Automatic staff attendance is off. Switch it on and choose By face or Both so Face Desk can take attendance.') }}
            </p>
            @can('attendance.location-settings')
                <a href="{{ route('settings.attendance-location') }}" wire:navigate class="t-label mt-3 inline-block text-copper-text hover:text-copper">{{ __('Open Staff attendance settings') }} →</a>
            @endcan
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">
        {{-- --------------------------------------------------- the desks --}}
        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 lg:col-span-8 lg:self-start" dusk="face-desks">
            <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
                <div>
                    <p class="text-lead text-ink">{{ __('Face Desk computers') }}</p>
                    <p class="mt-1 text-sm text-ink-muted">{{ __('A new computer waits here until it is approved. Stop a computer that is no longer used.') }}</p>
                </div>
                <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted" data-desk-count>{{ $desks->filter(fn ($d) => $d->deskStatus() === 'pending')->count() }} {{ __('waiting') }}</span>
            </div>

            @if ($desks->isEmpty())
                <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10" data-no-desks>
                    <p class="t-overline text-ink-muted">{{ __('No computer yet') }}</p>
                    <p class="text-body leading-6 text-ink-soft">{{ __('Install Face Desk on the office computer, sign in, then approve it here.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" data-desks>
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Computer') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Signed in as') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Last seen') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('App version') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted md:px-6"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($desks as $desk)
                                @php $status = $desk->deskStatus(); @endphp
                                <tr wire:key="desk-{{ $desk->id }}" class="u-row border-b border-line-soft align-top last:border-0" data-desk="{{ $desk->id }}" data-desk-status="{{ $status }}">
                                    <td class="min-w-[12rem] px-4 py-3 md:px-6" data-cell="identity"><div>
                                        <span class="block font-medium text-ink">{{ $desk->name ?? '—' }}</span>
                                        @if ($status === 'approved')
                                            <span class="t-overline mt-1 inline-block border border-success px-1.5 py-0.5 text-success">{{ __('Approved') }}</span>
                                            @if ($desk->approvedBy)
                                                <span class="block text-sm text-ink-muted">{{ __('by :name', ['name' => $desk->approvedBy->name]) }} · <span class="t-num">{{ $desk->approved_at?->format('d/m/Y') }}</span></span>
                                            @endif
                                        @elseif ($status === 'pending')
                                            <span class="t-overline mt-1 inline-block border border-warning px-1.5 py-0.5 text-warning">{{ __('Waiting for approval') }}</span>
                                        @else
                                            <span class="t-overline mt-1 inline-block border border-line-strong px-1.5 py-0.5 text-ink-muted">{{ __('Stopped') }}</span>
                                            @if ($desk->stoppedBy)
                                                <span class="block text-sm text-ink-muted">{{ __('by :name', ['name' => $desk->stoppedBy->name]) }} · <span class="t-num">{{ $desk->stopped_at?->format('d/m/Y') }}</span></span>
                                            @endif
                                        @endif</div>
                                    </td>
                                    <td class="px-2.5 py-3 text-ink" data-label="{{ __('Signed in as') }}"><div>
                                        {{ $desk->user?->name ?? '—' }}
                                        <span class="block text-sm break-all text-ink-muted">{{ $desk->user?->email }}</span></div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Last seen') }}">{{ $desk->last_seen_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('App version') }}">{{ $desk->app_version ?? '—' }}</td>
                                    <td class="px-4 py-3 text-right md:px-6" data-label=""><div class="flex flex-wrap justify-end gap-2">
                                        @if ($status === 'pending')
                                            <x-button size="sm" wire:click="approve({{ $desk->id }})" wire:loading.attr="disabled" wire:target="approve({{ $desk->id }})" dusk="approve-desk-{{ $desk->id }}">{{ __('Approve') }}</x-button>
                                        @endif
                                        @if ($status !== 'stopped')
                                            <x-button variant="ghost-danger" size="sm" wire:click="askStop({{ $desk->id }})" dusk="stop-desk-{{ $desk->id }}">{{ __('Stop') }}</x-button>
                                        @endif</div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>

        <div class="flex min-w-0 flex-col gap-6 lg:col-span-4">
            {{-- ------------------------------------------- how to start --}}
            <x-card :lift="false" :title="__('How to start')" tone="raised" accent="ink" dusk="face-desk-steps">
                <ol class="flex flex-col gap-4 text-body leading-6 text-ink-soft">
                    <li class="flex gap-3">
                        <span class="t-num flex h-6 w-6 shrink-0 items-center justify-center border border-line-strong text-sm text-ink">1</span>
                        <span>{{ __('Install Face Desk on the office computer, with a webcam.') }}</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="t-num flex h-6 w-6 shrink-0 items-center justify-center border border-line-strong text-sm text-ink">2</span>
                        <span>{{ __('Sign in on it with a login that has Face attendance: staff.') }}</span>
                    </li>
                    <li class="flex gap-3">
                        <span class="t-num flex h-6 w-6 shrink-0 items-center justify-center border border-line-strong text-sm text-ink">3</span>
                        <span>{{ __('Approve the computer here. It then takes attendance by face.') }}</span>
                    </li>
                </ol>
                <p class="mt-5 border-t border-line-soft pt-4 text-sm leading-6 text-ink-muted">{{ __('Faces are registered on Face Desk too, by a login with Register staff faces. Only active staff can be registered.') }}</p>
            </x-card>

            {{-- -------------------------------- staff still to register --}}
            <x-card :lift="false" tone="raised" accent="copper" dusk="face-desk-to-register">
                <div class="mb-4 flex items-end justify-between gap-3 border-b border-line-soft pb-3">
                    <p class="text-lead text-ink">{{ __('Staff still to register with Face Desk') }}</p>
                    <span class="t-num t-overline bg-surface-sunk px-2 py-1 text-ink-muted" data-to-register-count>{{ $toRegister->count() }}</span>
                </div>

                @if ($toRegister->isEmpty())
                    <p class="text-body leading-6 text-ink-soft" data-all-registered>{{ __('Every active staff member has a face registered.') }}</p>
                @else
                    <ul class="flex max-h-[28rem] flex-col overflow-y-auto" data-to-register>
                        @foreach ($toRegister as $member)
                            <li wire:key="reg-{{ $member->id }}" class="border-b border-line-soft py-2.5 last:border-0">
                                <span class="block text-ink">{{ $member->fullName() }}</span>
                                <span class="block text-sm text-ink-muted">{{ collect([$member->lookupLabel('designation_code'), $member->employee_code])->filter()->implode(' · ') ?: '—' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        </div>
    </div>

    @if ($confirmDesk)
        <x-confirm
            :title="__('Stop this computer?')"
            :body="__(':name (signed in as :login) stops taking face attendance now. To use it again, press Request again on it and approve it here.', [
                'name' => $confirmDesk->name ?? '—',
                'login' => $confirmDesk->user?->name ?? '—',
            ])"
            :confirm="__('Stop computer')"
            action="stop"
            cancel="cancelStop"
            dusk="confirm-stop"
        />
    @endif
</div>
