{{--
 | Smart class -> Games / Quiz while nothing is there to open
 | (smart-class-elibrary-plan.md 11.0): the message and nothing else - no
 | buttons, nothing to press. The words come from SmartClassModules, the same
 | the app shows.
--}}
<div class="flex flex-col gap-10">
    <x-page-header :title="$item['label']" />

    <x-card tone="raised" accent="amber" :lift="false">
        <div class="flex flex-col items-start gap-4 py-4" data-coming-soon="{{ $item['code'] }}">
            <span class="t-overline bg-amber-fill px-2 py-1 text-copper-text">{{ $item['badge'] ?? __('Coming soon') }}</span>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ $item['message'] ?? __('Coming soon') }}</p>
        </div>
    </x-card>
</div>
