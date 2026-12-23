{{-- Send notice: one notice a student, the ticked dues added to what staff write. --}}
@php use App\Support\Fees\Money; @endphp

<x-drawer wire:key="dues-notice" close="closeNotice" :label="__('Send notice to parents')">
    <x-slot:header>
        <h2 class="text-xl leading-7 font-medium text-ink">{{ __('Send notice to parents') }}</h2>
        <p class="pt-2 text-sm text-ink-soft">
            {{ trans_choice('{1}1 student|[2,*]:count students', $drafts->count(), ['count' => $drafts->count()]) }}
            · <span class="t-num">{{ Money::rupees((float) $drafts->sum('total')) }}</span>
        </p>
    </x-slot:header>

    @php $noLogin = $drafts->where('reachable', false)->count(); @endphp
    @if ($noLogin)
        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="notice-no-login">
            {{ trans_choice('{1}1 student has no parent login, so their parents cannot read it yet.|[2,*]:count students have no parent login, so their parents cannot read it yet.', $noLogin, ['count' => $noLogin]) }}
        </p>
    @endif

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-6">
            <x-form.field name="noticeTitle" :label="__('Title')" wire:model="noticeTitle" maxlength="160" required dusk="notice-title" />
            <x-form.textarea name="noticeMessage" :label="__('Your message')" rows="6" wire:model="noticeMessage" maxlength="2000"
                :helper="__('Write anything here. The fee details are added below it.')" dusk="notice-message" />
            @error('noticeMessage')<p class="text-sm text-error">{{ $message }}</p>@enderror
            <x-form.date name="noticeUntil" :label="__('Show until')" :value="$noticeUntil" range="any" wire:model="noticeUntil" :helper="__('The notice goes away after this day.')" />
        </div>

        <div class="flex min-w-0 flex-col gap-3">
            <p class="t-overline text-ink-muted">{{ __('Fee details each parent will read') }}</p>
            @foreach ($drafts as $draft)
                <div class="border border-line bg-surface-raised px-4 py-3" wire:key="draft-{{ $draft['student_id'] }}">
                    <p class="text-sm leading-6 break-words whitespace-pre-line text-ink">{{ $draft['details'] }}</p>
                    @unless ($draft['reachable'])
                        <p class="pt-1 text-sm text-error">{{ __('No parent login') }}</p>
                    @endunless
                </div>
            @endforeach
        </div>
    </div>

    <x-slot:footer>
        <x-button wire:click="sendNotice" wire:loading.attr="disabled" wire:target="sendNotice" dusk="notice-send">
            <span wire:loading.remove wire:target="sendNotice">{{ __('Send notice') }}</span>
            <span wire:loading wire:target="sendNotice">{{ __('Sending…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeNotice">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
