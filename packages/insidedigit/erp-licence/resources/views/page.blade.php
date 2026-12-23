@php
    /** @var \Insidedigit\ErpLicence\LicenseState $state */
    /** @var ?string $accessId */
    /** @var ?string $key */
    /** @var bool $timedOut */
    /** @var bool $hasLicence */
    /** @var string $loginUrl */
    $allowed = $state->isAllowed();
@endphp
{{--
 | /licence (LicenceController::show). Every address comes here while the
 | licence is not active on this web address. Speaks as the product, never
 | as a school, and never names the web address: whoever opens the site sees
 | it, and an unlicensed copy must say nothing about whose it is.
 |
 | A visitor sees the status, whom to call and the licence administrator's
 | sign-in. The signed-in licence administrator sees the installation key,
 | the three steps and the upload instead.
--}}
<x-layouts.auth :title="__('Licence')" generic>
    <div class="mb-8">
        <p @class(['t-overline', 'text-copper-text' => $allowed, 'text-error' => ! $allowed])>{{ __('Licence') }}</p>
        <h1 class="mt-3 text-2xl leading-snug font-medium tracking-[-0.01em] text-ink sm:text-3xl" data-licence-status>{{ $state->reasonText() }}</h1>
        <p class="mt-4 text-body leading-6 text-ink-soft">
            @if ($allowed)
                {{ __('Staff sign in as usual.') }}
                <a href="{{ $loginUrl }}" class="text-copper-text underline">{{ __('Go to sign in') }}</a>
            @else
                {{ __('Nobody can sign in, on the website or the app, until the licence is active. No data has been lost.') }}
            @endif
        </p>
    </div>

    @if (session('licence_status'))
        <p class="mb-6 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-sm text-ink" role="status">{{ session('licence_status') }}</p>
    @endif

    @if ($timedOut)
        <p class="mb-6 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-sm text-ink" role="status">
            {{ __('You were signed out as licence administrator after 60 minutes without activity. Sign in again to continue.') }}
        </p>
    @endif

    @error('access')
        <p class="mb-6 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-sm text-error" role="alert">{{ $message }}</p>
    @enderror

    @if ($accessId !== null)
        {{-- The licence administrator: the key, what to do with it, the upload. --}}
        <section aria-labelledby="licence-admin-heading" class="flex flex-col gap-8">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-4">
                <div class="min-w-0">
                    <h2 id="licence-admin-heading" class="t-label text-ink">{{ __('Licence administrator') }}</h2>
                    <p class="mt-1 font-mono text-sm break-all text-ink-soft">{{ $accessId }}</p>
                </div>
                <form method="POST" action="{{ route('licence.sign-out') }}">
                    @csrf
                    <x-button type="submit" variant="ghost" size="sm">{{ __('Sign out') }}</x-button>
                </form>
            </div>

            @if ($key !== null)
                @include('erp-licence::partials.key', ['key' => $key])

                <ol class="flex flex-col gap-3 text-body leading-6 text-ink">
                    <li class="flex gap-3"><span class="font-mono text-copper-text">1.</span><span>{{ __('Copy this key and send it to Schoolopedia.') }}</span></li>
                    <li class="flex gap-3"><span class="font-mono text-copper-text">2.</span><span>{{ __('You will receive a licence file.') }}</span></li>
                    <li class="flex gap-3"><span class="font-mono text-copper-text">3.</span><span>{{ __('Upload it here.') }}</span></li>
                </ol>

                @include('erp-licence::partials.upload')
            @else
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-sm text-error" role="alert">
                    {{ __('This installation cannot show its key yet. Contact Schoolopedia.') }}
                </p>
            @endif
        </section>

        <div class="mt-10 border-t border-line pt-6">
            @include('erp-licence::partials.contact', ['support' => $state->support])
        </div>
    @else
        @include('erp-licence::partials.contact', ['support' => $state->support])

        {{-- Not for a file past its own end date: only a renewed file helps. --}}
        @if ($state->onlineCheck && ! $allowed && ! ($state->validUntil && $state->today && $state->validUntil->lessThan($state->today)))
            {{-- After the licence server lifts a suspension the school need
                 not wait for the next scheduled check. --}}
            <form method="POST" action="{{ route('licence.check') }}" class="mt-6"
                  onsubmit="const b = this.querySelector('button'); b.disabled = true; b.textContent = @js(__('Checking…'));">
                @csrf
                <x-button type="submit" variant="ghost" block>{{ __('Check again') }}</x-button>
            </form>
        @endif

        {{-- Small on purpose: it is for one person at the school, once. --}}
        <section aria-labelledby="licence-sign-in-heading" class="mt-10 border-t border-line pt-6">
            <h2 id="licence-sign-in-heading" class="t-label text-ink">{{ __('Licence administrator sign-in') }}</h2>
            <p class="mt-2 text-sm leading-6 text-ink-soft">
                {{ $hasLicence
                    ? __('To renew the licence or move it to a new web address. Use the Access ID and code you received from Schoolopedia.')
                    : __('For the person activating this ERP. Use the Access ID and code you received from Schoolopedia.') }}
            </p>
            <form method="POST" action="{{ route('licence.sign-in') }}" class="mt-6 flex flex-col gap-6"
                  onsubmit="const b = this.querySelector('button[type=submit]'); b.disabled = true; b.textContent = @js(__('Checking…'));">
                @csrf
                <x-form.field name="access_id" :label="__('Access ID')" autocomplete="off" required />
                <x-form.field name="access_code" :label="__('Access code')" type="password" autocomplete="off" required />
                <x-button type="submit" variant="ghost" block>{{ __('Sign in as licence administrator') }}</x-button>
            </form>
        </section>
    @endif
</x-layouts.auth>
