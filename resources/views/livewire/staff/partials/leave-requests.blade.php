{{-- The queue. One card a person on a phone, the same card widened on a desk:
     a leave application is read, not scanned across columns, so it never
     becomes a table (ADR-018). --}}
<section class="flex flex-col gap-5" aria-label="{{ __('Applications') }}">
    <div class="u-hover-shadow flex flex-col gap-4 border border-line bg-surface-raised p-3 sm:flex-row sm:items-end sm:gap-5 sm:p-5" data-guide="leave-filter">
        <x-form.select
            name="show"
            wire:model.live="show"
            :label="__('Showing')"
            :options="[
                'PENDING' => __('Waiting'),
                'AWAY_TODAY' => __('Away today'),
                'THIS_MONTH' => __('Approved, starting this month'),
                'APPROVED' => __('Approved'),
                'REJECTED' => __('Refused'),
                'CANCELLED' => __('Cancelled'),
                'ALL' => __('Everything'),
            ]"
            keyed
            class="sm:max-w-xs"
        />

        <x-form.select
            name="staffId"
            wire:model.live="staffId"
            :label="__('Person')"
            :options="$people->mapWithKeys(fn ($p) => [$p->id => $p->fullName()])->all()"
            :placeholder="__('Everybody')"
            keyed
            class="sm:max-w-xs"
        />

        <p class="text-sm text-ink-muted sm:pb-3">
            {{ trans_choice('{0}Nothing here|{1}1 application|[2,*]:count applications', $requests->count(), ['count' => $requests->count()]) }}
        </p>
    </div>

    @forelse ($requests as $request)
        @php
            $isPending = $request->isPending();
            $accent = match ($request->status) {
                'PENDING' => 'border-l-warning',
                'APPROVED' => 'border-l-success',
                'REJECTED' => 'border-l-error',
                default => 'border-l-line',
            };
        @endphp

        <article
            wire:key="leave-{{ $request->id }}"
            class="u-row u-hover-shadow flex flex-col gap-4 border border-line border-l-[3px] {{ $accent }} bg-surface-raised p-3 sm:p-5"
        >
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="flex min-w-0 items-start gap-3">
                    <x-person-photo :person="$request->staff" size="sm" class="hidden sm:block" />
                    <div class="min-w-0">
                        <p class="truncate text-body font-medium text-ink">{{ $request->staff?->fullName() }}</p>
                        <p class="truncate text-sm text-ink-muted">
                            <span class="t-num">{{ $request->staff?->employee_code }}</span> · {{ $request->staff?->postLabel() }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 sm:shrink-0 sm:justify-end">
                    <span class="t-label border border-line px-2 py-1 text-ink-soft">{{ $request->leaveType?->name }}</span>
                    <span @class([
                        't-label px-2 py-1',
                        'bg-warning-fill text-warning' => $request->status === 'PENDING',
                        'bg-success-fill text-success' => $request->status === 'APPROVED',
                        'bg-error-fill text-error' => $request->status === 'REJECTED',
                        'bg-surface-sunk text-ink-muted' => $request->status === 'CANCELLED',
                    ])>{{ $request->statusLabel() }}</span>
                </div>
            </div>

            <div class="flex flex-wrap items-baseline gap-x-5 gap-y-2 border-t border-line-soft pt-3">
                <span class="text-body text-ink">
                    <span class="t-num">{{ $request->dateLabel() }}</span>
                </span>
                <span class="text-sm text-ink-muted">
                    {{ trans_choice('{1}:days working day|[2,*]:days working days', (float) $request->days >= 2 ? 2 : 1, [
                        'days' => rtrim(rtrim(number_format((float) $request->days, 1), '0'), '.'),
                    ]) }}
                </span>
                @if ($request->reason)
                    <span class="min-w-0 basis-full text-sm text-ink-soft sm:basis-auto sm:flex-1">{{ $request->reason }}</span>
                @endif
                {{-- The photo or PDF sent with it - opens in a new tab through
                     a signed, short-lived address. --}}
                @if ($request->hasAttachment() && ($fileUrls[$request->id] ?? null))
                    <x-attachment-links :item="$request" :url="$fileUrls[$request->id]" :empty="null" class="basis-full sm:basis-auto" />
                @endif
            </div>

            @if ($request->decided_at)
                <p class="text-sm text-ink-muted">
                    {{ __(':decision by :who on :when', [
                        'decision' => $request->statusLabel(),
                        'who' => $request->decidedBy?->name ?? __('the office'),
                        'when' => $request->decided_at->format('d/m/Y'),
                    ]) }}
                    @if ($request->decision_note) — <span class="text-ink-soft">{{ $request->decision_note }}</span> @endif
                </p>
            @endif

            {{-- Waiting applications get the decision; a decided one can still
                 be taken back, which is what a cancelled leave is. --}}
            @can('leave.manage:edit')
            <div class="flex flex-wrap gap-3">
                @if ($isPending)
                    <x-button size="sm" wire:click="decide({{ $request->id }})" :active="$decidingId === $request->id" data-guide="leave-decide">
                        {{ $decidingId === $request->id ? __('Close') : __('Decide') }}
                    </x-button>
                @endif

                @if ($isPending || $request->isApproved())
                    <x-button size="sm" variant="ghost-danger" wire:click="cancel({{ $request->id }})" data-guide="leave-take-back"
                        wire:confirm="{{ __('Take this application back?') }}">
                        {{ __('Take back') }}
                    </x-button>
                @endif
            </div>
            @endcan

            @if ($decidingId === $request->id && Gate::allows('leave.manage:edit'))
                <div class="flex flex-col gap-4 border-t border-line bg-surface-tint p-3 sm:p-4">
                    <x-form.textarea
                        name="decisionNote"
                        wire:model="decisionNote"
                        :label="__('Note (optional)')"
                        rows="2"
                        :helper="__('Why it was approved or refused. The person sees this.')"
                    />
                    <div class="flex flex-wrap gap-3">
                        <x-button size="sm" wire:click="approve({{ $request->id }})">{{ __('Approve') }}</x-button>
                        <x-button size="sm" variant="ghost-danger" wire:click="reject({{ $request->id }})">{{ __('Refuse') }}</x-button>
                    </div>
                </div>
            @endif
        </article>
    @empty
        <p class="border border-dashed border-line bg-surface-raised px-4 py-10 text-center text-body text-ink-muted">
            {{ $show === 'PENDING' ? __('Nothing is waiting on a decision.') : __('No applications to show.') }}
        </p>
    @endforelse
</section>
