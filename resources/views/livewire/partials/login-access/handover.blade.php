{{-- A password just set, shown once. Needs $handover, $tab, $firstName. --}}
@if ($handover && $tab === 'sign-in')
    <div class="border-l-[3px] border-l-success bg-success-fill px-6 py-4" role="status" wire:key="handover" data-guide="handover">
        <p class="t-overline text-success">{{ __('Give these to :name', ['name' => $firstName]) }}</p>
        <dl class="mt-3 grid grid-cols-[6rem_minmax(0,1fr)] gap-x-4 gap-y-2 text-body">
            <dt class="text-ink-muted">{{ __('Email') }}</dt>
            <dd class="break-all text-ink">{{ $handover[0] }}</dd>
            <dt class="text-ink-muted">{{ __('Password') }}</dt>
            <dd class="t-num select-all text-ink">{{ $handover[1] }}</dd>
        </dl>
        <p class="mt-3 text-sm leading-5 text-ink-soft">{{ __('This password is shown only now. Write it down or read it out before you leave this page.') }}</p>
    </div>
@endif
