{{-- One complaint: what it is, who it is given to, the form to write what
     happened, and the history underneath - newest first, never changed. --}}
@use('App\Models\FrontDesk\Complaint')
@php
    $days = $viewing->daysOpen($today);
@endphp
<x-drawer wire:key="complaint-drawer" close="closePanel" :label="__('Complaint from :name', ['name' => $viewing->complainant_name])">
    <x-slot:header>
        <div class="flex w-full items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="t-overline text-ink-muted">{{ $viewing->type?->name ?? __('Complaint') }} · {{ $viewing->complained_on?->format('d/m/Y') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Complaint from :name', ['name' => $viewing->complainant_name]) }}</h2>
                <p class="flex flex-wrap items-center gap-2 pt-2">
                    <span class="t-overline px-2 py-1 whitespace-nowrap {{ $pill($viewing->status) }}">{{ $statuses[$viewing->status] }}</span>
                    @if ($days !== null)
                        <span @class([
                            't-overline px-2 py-1 whitespace-nowrap',
                            'bg-error-fill text-error' => $days >= Complaint::LATE_DAYS,
                            'bg-surface-sunk text-ink-soft' => $days < Complaint::LATE_DAYS,
                        ])>{{ $days === 0 ? __('Came today') : trans_choice('{1}Open 1 day|[2,*]Open :count days', $days, ['count' => $days]) }}</span>
                    @endif
                </p>
            </div>
            <x-button @click="$dispatch('guide-start', { id: 'frontdesk-complaints-view' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-view">{{ __('Show me how') }}</x-button>
        </div>
    </x-slot:header>

    <x-guide id="frontdesk-complaints-view" :steps="$viewGuide" :only="true" />

    <section class="flex flex-col gap-4" data-guide="complaint-detail">
        <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Complaint by') }}</dt>
                <dd class="pt-1 text-ink">{{ $viewing->complainant_name }} <span class="text-sm text-ink-muted">· {{ Complaint::complainantLabel($viewing->complainant_type) }}</span></dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Mobile') }}</dt>
                <dd class="t-num pt-1 text-ink">
                    @if ($viewing->mobile)
                        <a href="tel:+91{{ $viewing->mobile }}" class="hover:text-copper-text">+91 {{ $viewing->mobile }}</a>
                    @else
                        —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Came in by') }}</dt>
                <dd class="pt-1 text-ink">{{ $viewing->source?->name ?? __('Not given') }}</dd>
            </div>
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Given to') }}</dt>
                <dd class="pt-1 text-ink">{{ $viewing->assignedStaff?->fullName() ?? __('Nobody yet') }}</dd>
            </div>
        </dl>

        <div>
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('What is the complaint?') }}</h3>
            <p class="pt-3 text-body leading-6 whitespace-pre-line text-ink-soft">{{ $viewing->description }}</p>
        </div>

        @if ($viewing->resolution)
            <div class="border-l-[3px] border-l-success bg-success-fill px-5 py-4">
                <p class="t-overline text-success">{{ __('What was done') }}</p>
                <p class="pt-1 text-body leading-6 whitespace-pre-line text-ink">{{ $viewing->resolution }}</p>
            </div>
        @endif

        @if ($viewing->files->isNotEmpty())
            <ul class="flex flex-col gap-2">
                @foreach ($viewing->files as $kept)
                    <li wire:key="file-{{ $kept->id }}">
                        <a href="{{ route('frontdesk.complaints.file', $kept->id) }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 text-body text-copper-text hover:underline">
                            {{ $kept->attachment_name ?: __('File') }}
                            <span class="t-num text-sm text-ink-muted">· {{ $kept->label() }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($canEdit)
        <section class="flex flex-col gap-4" data-guide="complaint-give">
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Give it to somebody') }}</h3>
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                <div class="sm:flex-1">
                    <x-form.select name="giveTo" :label="__('Give to')" :options="['none' => __('Nobody')] + $staff" keyed :placeholder="__('Choose a staff member')" wire:model="giveTo" />
                </div>
                <x-button wire:click="assign" wire:loading.attr="disabled" wire:target="assign" dusk="complaint-give">{{ __('Give') }}</x-button>
            </div>
        </section>
    @endif

    @if ($mayUpdate)
        <section class="flex flex-col gap-4" data-guide="complaint-reply">
            <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('Write what happened') }}</h3>
            <x-form.select name="reply.status" :label="__('Status')" :options="$replyStatuses" keyed required wire:model.live="reply.status" />

            @if (($reply['status'] ?? '') === Complaint::RESOLVED && $viewing->status !== Complaint::RESOLVED)
                <x-form.textarea name="reply.resolution" :label="__('What was done to solve it?')" rows="3" required wire:model="reply.resolution" />
                <x-form.textarea name="reply.note" :label="__('Note')" rows="2" :helper="__('Optional.')" wire:model="reply.note" />
            @elseif (($reply['status'] ?? '') === Complaint::CLOSED && $viewing->status !== Complaint::CLOSED)
                <x-form.textarea name="reply.note" :label="__('Why is it being closed without a fix?')" rows="3" required wire:model="reply.note" />
            @else
                <x-form.textarea name="reply.note" :label="__('Note')" rows="3" :required="($reply['status'] ?? '') === $viewing->status" :helper="__('What was done, or what was said.')" wire:model="reply.note" />
            @endif

            <div>
                <x-button wire:click="sendReply" wire:loading.attr="disabled" wire:target="sendReply" dusk="complaint-reply">
                    <span wire:loading.remove wire:target="sendReply">{{ ($reply['status'] ?? '') === $viewing->status ? __('Save note') : __('Save and change status') }}</span>
                    <span wire:loading wire:target="sendReply">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </section>
    @endif

    <section class="flex flex-col gap-3" data-guide="complaint-history">
        <h3 class="t-title border-b border-line pb-4 text-xl">{{ __('History') }}</h3>
        <ol class="flex flex-col">
            @foreach ($history as $line)
                <li wire:key="history-{{ $line->id }}" class="flex flex-col gap-1 border-b border-line-soft py-3 last:border-b-0">
                    <p class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                        <span class="t-num text-sm text-ink-muted">{{ $line->created_at?->copy()->timezone('Asia/Kolkata')->format('d/m/Y, H:i') }}</span>
                        <span class="text-sm text-ink">{{ $line->user_name ?? __('Somebody') }}</span>
                        @if ($line->changedStatus())
                            <span class="t-overline px-1.5 py-0.5 {{ $pill($line->status_to) }}">{{ $statuses[$line->status_from] ?? $line->status_from }} → {{ $statuses[$line->status_to] ?? $line->status_to }}</span>
                        @endif
                    </p>
                    @if ($line->note)
                        <p class="text-body leading-6 whitespace-pre-line text-ink-soft">{{ $line->note }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    </section>

    @if ($canEdit || $canRemove)
        <x-slot:footer>
            @if ($canEdit)
                <x-button variant="ghost" wire:click="edit({{ $viewing->id }})">{{ __('Edit details') }}</x-button>
            @endif
            @if ($canRemove)
                <div class="ml-auto">
                    <x-button variant="ghost-danger" wire:click="confirmRemove({{ $viewing->id }})"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove complaint') }}</x-button>
                </div>
            @endif
        </x-slot:footer>
    @endif
</x-drawer>
