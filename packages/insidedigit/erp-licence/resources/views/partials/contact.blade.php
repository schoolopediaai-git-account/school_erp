{{--
 | Whom to call: the licence file's support contact, else License::SUPPORT_*.
 | Expects: $support (array{name: ?string, phone: ?string, email: ?string}).
--}}
<div>
    <p class="t-label text-ink-muted">{{ __('Contact') }}</p>
    @if (array_filter($support))
        <ul class="mt-3 flex flex-col gap-2 text-body">
            @if ($support['name'])
                <li class="font-medium text-ink">{{ $support['name'] }}</li>
            @endif
            @if ($support['phone'])
                <li><a class="font-mono text-copper-text underline" href="tel:{{ preg_replace('/[^0-9+]/', '', $support['phone']) }}">{{ $support['phone'] }}</a></li>
            @endif
            @if ($support['email'])
                <li><a class="break-all text-copper-text underline" href="mailto:{{ $support['email'] }}">{{ $support['email'] }}</a></li>
            @endif
        </ul>
    @else
        <p class="mt-3 text-body text-ink-soft">{{ __('Contact Schoolopedia, the company that provides your ERP.') }}</p>
    @endif
</div>
