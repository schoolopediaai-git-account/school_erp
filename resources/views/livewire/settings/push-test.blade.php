{{--
 | Settings -> Test push (App\Livewire\Settings\PushTest): the set-up checks,
 | how many phones have the app, then find a login, see its phones and send
 | it a test push. Firebase's answer for each phone shows below the button.
--}}
<div class="flex flex-col gap-6">
    <x-page-header
        :title="__('Test push')"
        :subtitle="__('Check that push notifications are set up on this server, and send a test push to one person’s phone.')"
    />

    {{-- The checks --}}
    <section class="flex flex-col border border-line bg-surface-raised" aria-labelledby="push-checks" dusk="push-checks">
        <div class="flex flex-wrap items-center gap-3 border-b border-line px-4 py-3">
            <h2 id="push-checks" class="flex-1 text-lg leading-7 font-medium text-ink">{{ __('Set-up on this server') }}</h2>
            <span @class(['t-label text-sm', 'text-success' => $ready, 'text-error' => ! $ready]) dusk="push-ready">
                {{ $ready ? __('Ready to send') : __('Not ready - nothing is sent') }}
            </span>
        </div>
        <ul role="list">
            @foreach ($checks as $check)
                <li class="flex flex-col gap-1 border-b border-line-soft px-4 py-3 last:border-b-0 sm:flex-row sm:items-start sm:gap-4">
                    <span @class(['t-label w-10 shrink-0 text-sm', 'text-success' => $check['ok'], 'text-error' => ! $check['ok']])>{{ $check['ok'] ? __('OK') : __('No') }}</span>
                    <span class="w-56 shrink-0 font-medium text-ink">{{ $check['label'] }}</span>
                    <span class="t-num min-w-0 break-words text-ink-soft">{{ $check['detail'] }}</span>
                </li>
            @endforeach
            <li class="flex flex-col gap-1 px-4 py-3 sm:flex-row sm:items-start sm:gap-4">
                <span @class(['t-label w-10 shrink-0 text-sm', 'text-success' => $phonesAll > 0, 'text-error' => $phonesAll === 0])>{{ $phonesAll > 0 ? __('OK') : __('No') }}</span>
                <span class="w-56 shrink-0 font-medium text-ink">{{ __('Phones with the app') }}</span>
                <span class="t-num min-w-0 break-words text-ink-soft" dusk="push-phones">
                    {{ trans_choice('{0}No phone has signed in with the app and allowed notifications yet.|{1}1 phone|[2,*]:count phones', $phonesAll, ['count' => $phonesAll]) }}
                    @if ($phonesAll > 0) · {{ trans_choice('{0}none of parents|{1}1 of a parent|[2,*]:count of parents', $phonesParents, ['count' => $phonesParents]) }}@endif
                </span>
            </li>
        </ul>
    </section>

    {{-- Pick a login and send --}}
    <section class="flex flex-col gap-4 border border-line bg-surface-raised p-4" aria-labelledby="push-send" dusk="push-send">
        <h2 id="push-send" class="text-lg leading-7 font-medium text-ink">{{ __('Send a test push') }}</h2>

        @if (! $picked)
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Find a login')" :placeholder="__('Name, email or phone')"
                    wire:model.live.debounce.400ms="search" dusk="push-search" />
            </div>

            @if (mb_strlen(trim($search)) >= 2)
                @if ($found->isEmpty())
                    <p class="text-ink-muted">{{ __('No login matches. Try another name, email or phone.') }}</p>
                @else
                    <ul class="flex flex-col border border-line" role="list">
                        @foreach ($found as $user)
                            <li wire:key="push-user-{{ $user->id }}" class="border-b border-line-soft last:border-b-0">
                                <button type="button" wire:click="pick({{ $user->id }})" dusk="push-pick-{{ $user->id }}"
                                    class="flex w-full flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-left transition-colors duration-150 hover:bg-surface-sunk">
                                    <span class="min-w-0 flex-1">
                                        <span class="block font-medium break-words text-ink">{{ $user->name }}</span>
                                        <span class="t-num block text-sm break-words text-ink-muted">{{ collect([$user->role?->name, $user->email, $user->phone])->filter()->implode(' · ') }}</span>
                                    </span>
                                    <span @class(['t-num text-sm', 'text-ink' => $user->devices_count > 0, 'text-ink-muted' => $user->devices_count === 0])>
                                        {{ trans_choice('{0}No phone|{1}1 phone|[2,*]:count phones', $user->devices_count, ['count' => $user->devices_count]) }}
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @else
                <p class="text-sm text-ink-muted">{{ __('Type at least 2 letters.') }}</p>
            @endif
        @else
            <div class="flex flex-wrap items-start gap-3 border border-line bg-surface px-4 py-3">
                <div class="min-w-0 flex-1">
                    <p class="font-medium break-words text-ink" dusk="push-picked">{{ $picked->name }}</p>
                    <p class="t-num text-sm break-words text-ink-muted">{{ collect([$picked->role?->name, $picked->email, $picked->phone])->filter()->implode(' · ') }}</p>
                </div>
                <x-button size="sm" variant="ghost" wire:click="clearPick" dusk="push-change">{{ __('Change') }}</x-button>
            </div>

            @if ($devices->isEmpty())
                <div class="border border-line border-l-4 border-l-error bg-surface px-4 py-3" role="note" dusk="push-no-phone">
                    <p class="font-medium text-ink">{{ __('This login has no phone with the app') }}</p>
                    <p class="text-ink-soft">{{ __('On the phone: sign in to the app with this login and tap Allow when it asks to turn on notifications. If it was not allowed, turn on notifications for the app in the phone’s settings, then sign out and sign in again.') }}</p>
                </div>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[32rem] border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Phone') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('App version') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Last seen') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Signed in on') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($devices as $device)
                                <tr wire:key="push-device-{{ $device->id }}" class="border-t border-line-soft">
                                    <td class="px-4 py-3 text-ink" data-cell="identity">{{ ucfirst($device->platform) }} <span class="t-num text-sm text-ink-muted">#{{ $device->id }}</span></td>
                                    <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('App version') }}">{{ $device->app_version ?: '—' }}</td>
                                    <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Last seen') }}">{{ $device->last_seen_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                    <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Signed in on') }}">{{ $device->created_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-3">
                <x-button variant="copper" wire:click="send" wire:loading.attr="disabled" wire:target="send" :disabled="! $ready || $devices->isEmpty()" dusk="push-send-button">
                    <span wire:loading.remove wire:target="send">{{ __('Send test push') }}</span>
                    <span wire:loading wire:target="send">{{ __('Sending…') }}</span>
                </x-button>
                @unless ($ready)
                    <span class="text-sm text-error">{{ __('Fix the set-up above first.') }}</span>
                @endunless
            </div>

            @if ($result)
                @php $good = $result['error'] === null && $result['sent'] > 0 && $result['failed'] === []; @endphp
                <div @class(['flex flex-col gap-2 border border-line border-l-4 bg-surface px-4 py-3', 'border-l-success' => $good, 'border-l-error' => ! $good]) role="status" dusk="push-result">
                    @if ($good)
                        <p class="font-medium text-ink">{{ trans_choice('{1}Firebase took the push for 1 phone.|[2,*]Firebase took the push for :count phones.', $result['sent'], ['count' => $result['sent']]) }}</p>
                        <p class="text-ink-soft">{{ __('It should show on the phone within a minute, titled “Test push”. If it does not, check that notifications are on for the app in the phone’s settings, and that battery saver is not stopping the app.') }}</p>
                    @else
                        <p class="font-medium text-ink">{{ __('The push did not go through') }}</p>
                        @if ($result['error'])
                            <p class="t-num break-words text-ink-soft">{{ $result['error'] }}</p>
                        @endif
                        @if ($result['sent'] > 0)
                            <p class="text-ink-soft">{{ trans_choice('{1}1 phone got it.|[2,*]:count phones got it.', $result['sent'], ['count' => $result['sent']]) }}</p>
                        @endif
                        @foreach ($result['failed'] as $fail)
                            <p class="t-num break-words text-ink-soft">{{ __('Phone #:id: :error', ['id' => $fail['device_id'], 'error' => $fail['error'] !== '' ? $fail['error'] : __('no reason given')]) }}</p>
                        @endforeach
                        @if ($result['removed'] > 0)
                            <p class="text-ink-soft">{{ trans_choice('{1}Firebase does not know 1 phone any more (the app was removed or signed out), so it was taken off. Sign in to the app again on that phone.|[2,*]Firebase does not know :count phones any more, so they were taken off. Sign in to the app again on those phones.', $result['removed'], ['count' => $result['removed']]) }}</p>
                        @endif
                    @endif
                </div>
            @endif
        @endif
    </section>
</div>
