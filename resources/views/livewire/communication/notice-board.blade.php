<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Notice board')"
        :subtitle="__('What the school tells its staff. A notice goes on everybody\'s dashboard the moment it is put up; give it a date and it becomes an event under Coming up.')"
    >
        <x-slot:actions>
            <x-button wire:click="compose" :active="$editingId === 0">{{ __('Write a notice') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="notice" :index="0"
            :label="__('On the board')"
            :value="$summary['live']"
            :meta="trans_choice('{0}Nobody is being told anything|{1}Read by 1 member of staff|[2,*]Read by :count staff', $staffCount, ['count' => $staffCount])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="sessions" :index="1"
            :label="__('Coming up')"
            :value="$summary['upcoming']"
            :meta="$summary['upcoming'] ? __('Events still to happen') : __('Nothing in the diary')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="todo" :index="2"
            :label="__('Drafts')"
            :value="$summary['drafts']"
            :meta="$summary['drafts'] ? __('Written, not yet put up') : __('Nothing waiting')"
            :status="$summary['drafts'] ? 'warn' : null"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="ink" icon="check" :index="3"
            :label="__('Coming down soon')"
            :value="$summary['expiring']"
            :meta="__('Expiring within a week')"
        />
    </div>

    @if ($editingId !== null)
        @include('livewire.communication.partials.notice-form')
    @endif

    {{-- Filters. Buttons, not links: which slice of the board is state on this
         screen and in the URL. --}}
    <div class="u-hover-shadow flex flex-col gap-4 border border-line bg-surface-raised p-3 sm:flex-row sm:items-end sm:gap-5 sm:p-5">
        <x-form.select
            name="status" wire:model.live="status" :label="__('Showing')" keyed
            :options="[
                'ALL' => __('Everything'),
                'PUBLISHED' => __('On the board'),
                'DRAFT' => __('Drafts'),
                'ARCHIVED' => __('Taken down'),
            ]"
            class="sm:max-w-xs"
        />

        <x-form.select
            name="kind" wire:model.live="kind" :label="__('Kind')" keyed
            :placeholder="__('Notices and events')"
            :options="['NOTICE' => __('Notices only'), 'EVENT' => __('Events only')]"
            class="sm:max-w-xs"
        />

        <p class="text-sm text-ink-muted sm:pb-3">
            {{ trans_choice('{0}Nothing here|{1}1 notice|[2,*]:count notices', $notices->count(), ['count' => $notices->count()]) }}
        </p>
    </div>

    {{-- One card a notice, at every width: a notice is read, not scanned
         across columns (ADR-018). --}}
    <div class="flex flex-col gap-4">
        @forelse ($notices as $notice)
            @php
                $edge = match ($notice->status) {
                    'PUBLISHED' => $notice->is_pinned ? 'border-l-error' : 'border-l-success',
                    'DRAFT' => 'border-l-warning',
                    default => 'border-l-line',
                };
            @endphp

            <article wire:key="notice-{{ $notice->id }}"
                class="u-row u-hover-shadow flex flex-col gap-4 border border-line border-l-[3px] {{ $edge }} bg-surface-raised p-3 sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h2 class="text-lead leading-6 font-medium text-ink">
                            @if ($notice->is_pinned)
                                <span class="t-overline mr-2 bg-error-fill px-1.5 py-0.5 text-error">{{ __('Pinned') }}</span>
                            @endif
                            {{ $notice->title }}
                        </h2>
                        @if ($notice->whenLabel())
                            <p class="t-num pt-1 text-body text-copper-text">{{ $notice->whenLabel() }}</p>
                        @endif
                    </div>

                    <div class="flex flex-wrap items-center gap-2 sm:shrink-0">
                        <span class="t-label border border-line px-2 py-1 text-ink-soft">{{ $notice->audienceLabel() }}</span>
                        <span @class([
                            't-label px-2 py-1',
                            'bg-success-fill text-success' => $notice->status === 'PUBLISHED',
                            'bg-warning-fill text-warning' => $notice->status === 'DRAFT',
                            'bg-surface-sunk text-ink-muted' => $notice->status === 'ARCHIVED',
                        ])>{{ $notice->statusLabel() }}</span>
                    </div>
                </div>

                @if ($notice->body)
                    <p class="border-t border-line-soft pt-3 text-body leading-6 whitespace-pre-line text-ink-soft">{{ $notice->body }}</p>
                @endif

                <p class="text-sm text-ink-muted">
                    {{ $notice->isPublished()
                        ? __('Put up by :who on :when', [
                            'who' => $notice->publishedBy?->name ?? __('the office'),
                            'when' => $notice->published_at?->format('d/m/Y') ?? '—',
                        ])
                        : __('Written by :who', ['who' => $notice->createdBy?->name ?? __('the office')]) }}
                    · {{ __('shows from :from', ['from' => $notice->publish_on?->format('d/m/Y')]) }}
                    @if ($notice->expires_on)
                        {{ __('until :to', ['to' => $notice->expires_on->format('d/m/Y')]) }}
                    @else
                        · {{ __('no end date') }}
                    @endif
                </p>

                <div class="flex flex-wrap gap-3">
                    @if (! $notice->isPublished())
                        <x-button size="sm" wire:click="publish({{ $notice->id }})">{{ __('Put it up') }}</x-button>
                    @endif

                    <x-button size="sm" variant="ghost" wire:click="edit({{ $notice->id }})" :active="$editingId === $notice->id">
                        {{ $editingId === $notice->id ? __('Close') : __('Change') }}
                    </x-button>

                    @if ($notice->isPublished())
                        <x-button size="sm" variant="ghost" wire:click="togglePin({{ $notice->id }})" :active="$notice->is_pinned">
                            {{ $notice->is_pinned ? __('Unpin') : __('Pin to the top') }}
                        </x-button>
                        <x-button size="sm" variant="ghost-danger" wire:click="archive({{ $notice->id }})"
                            wire:confirm="{{ __('Take this notice off the board?') }}">
                            {{ __('Take it down') }}
                        </x-button>
                    @else
                        <x-button size="sm" variant="ghost-danger" wire:click="delete({{ $notice->id }})"
                            wire:confirm="{{ __('Remove this draft?') }}">
                            {{ __('Remove') }}
                        </x-button>
                    @endif
                </div>
            </article>
        @empty
            <p class="border border-dashed border-line bg-surface-raised px-4 py-10 text-center text-body text-ink-muted">
                {{ __('Nothing on the board yet. Write the first notice.') }}
            </p>
        @endforelse
    </div>
</div>
