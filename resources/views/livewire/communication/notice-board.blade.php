<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Notice board')"
        :subtitle="__('What the school tells its staff. A notice goes on everybody\'s dashboard the moment it is put up; give it a date and it becomes an event under Coming up.')"
    >
        @can('notices.manage:add')
            <x-slot:actions>
                <x-button wire:click="compose" :active="$editingId === 0">{{ __('Write a notice') }}</x-button>
            </x-slot:actions>
        @endcan
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4">
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="copper" icon="notice" :index="0"
            :label="__('On the board')"
            :value="$summary['live']"
            :href="route('communication.notices', ['show' => 'LIVE'])"
            :click="$status === 'LIVE' ? '$set(\'status\', \'ALL\')' : '$set(\'status\', \'LIVE\')'"
            :picked="$status === 'LIVE'"
            :note="__('Notices staff can see on the board today.')"
            :meta="trans_choice('{0}Nobody is being told anything|{1}Read by 1 member of staff|[2,*]Read by :count staff', $staffCount, ['count' => $staffCount])"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="amber" icon="sessions" :index="1"
            :label="__('Coming up')"
            :value="$summary['upcoming']"
            :href="route('communication.notices', ['show' => 'UPCOMING'])"
            :click="$status === 'UPCOMING' ? '$set(\'status\', \'ALL\')' : '$set(\'status\', \'UPCOMING\')'"
            :picked="$status === 'UPCOMING'"
            :note="__('Put-up events whose date has not come yet.')"
            :meta="$summary['upcoming'] ? __('Events still to happen') : __('Nothing in the diary')"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="stone" icon="todo" :index="2"
            :label="__('Drafts')"
            :value="$summary['drafts']"
            :href="route('communication.notices', ['show' => 'DRAFT'])"
            :click="$status === 'DRAFT' ? '$set(\'status\', \'ALL\')' : '$set(\'status\', \'DRAFT\')'"
            :picked="$status === 'DRAFT'"
            :note="__('Notices written but not put up yet.')"
            :meta="$summary['drafts'] ? __('Written, not yet put up') : __('Nothing waiting')"
            :status="$summary['drafts'] ? 'warn' : null"
        />
        <x-stat
            class="u-lift u-art u-sheen u-sheen-bright" accent="ink" icon="check" :index="3"
            :label="__('Coming down soon')"
            :value="$summary['expiring']"
            :href="route('communication.notices', ['show' => 'EXPIRING'])"
            :click="$status === 'EXPIRING' ? '$set(\'status\', \'ALL\')' : '$set(\'status\', \'EXPIRING\')'"
            :picked="$status === 'EXPIRING'"
            :note="__('Notices that come off the board within seven days.')"
            :meta="__('Expiring within a week')"
        />
    </div>

    {{-- The form only opens for someone who may save it: an ?editing= link from
         a colleague must not show a viewer a form whose buttons all refuse. --}}
    @if ($editingId !== null && auth()->user()?->can($editingId ? 'notices.manage:edit' : 'notices.manage:add'))
        @include('livewire.communication.partials.notice-form')
    @endif

    {{-- Filters. Buttons, not links: which slice of the board is state on this
         screen and in the URL. --}}
    {{-- One compact row that wraps (the ERP's filter rows): each box its own width, never stretched or squeezed. --}}
    <div class="u-hover-shadow flex flex-col gap-4 border border-line bg-surface-raised p-3 sm:flex-row sm:flex-wrap sm:items-end sm:gap-x-5 sm:p-5">
        <div class="w-full sm:w-56">
        <x-form.select
            name="status" wire:model.live="status" :label="__('Showing')" keyed
            :options="[
                'ALL' => __('Everything'),
                'LIVE' => __('On the board today'),
                'UPCOMING' => __('Events coming up'),
                'EXPIRING' => __('Coming down this week'),
                'PUBLISHED' => __('Put up, any date'),
                'DRAFT' => __('Drafts'),
                'ARCHIVED' => __('Taken down'),
            ]"
        />
        </div>

        <div class="w-full sm:w-44">
        <x-form.select
            name="kind" wire:model.live="kind" :label="__('Kind')" keyed
            :placeholder="__('Notices and events')"
            :options="['NOTICE' => __('Notices only'), 'EVENT' => __('Events only')]"
        />
        </div>

        {{-- The day it was sent (put up; written, for a draft). --}}
        <div class="w-full sm:w-44">
            <x-form.date name="from" :label="__('From date')" :value="$from" range="any" :max="$to" wire:model.live="from" />
        </div>
        <div class="w-full sm:w-44">
            <x-form.date name="to" :label="__('To date')" :value="$to" range="any" :min="$from" wire:model.live="to" />
        </div>
        @if ($from || $to)
            <div class="sm:pb-1">
                <x-button size="sm" variant="ghost" wire:click="clearDates">{{ __('Clear dates') }}</x-button>
            </div>
        @endif

        <p class="text-sm whitespace-nowrap text-ink-muted sm:pb-3">
            {{ trans_choice('{0}Nothing here|{1}1 notice|[2,*]:count notices', $notices->total(), ['count' => $notices->total()]) }}
            @unless ($seesAll)
                · {{ __('only the notices you sent') }}
            @endunless
        </p>

        <div class="w-full shrink-0 sm:ml-auto sm:w-36">
            <x-rows-per-page :options="$pageSizes" />
        </div>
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
                    <div class="min-w-0 flex-1">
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

                    {{-- A chosen-people label can run long ("Class teacher, Accountant ·
                         2 staff · 14 students"): it wraps inside its badge and the
                         badges keep to the right half, rather than squeezing the title. --}}
                    <div class="flex flex-wrap items-center gap-2 sm:max-w-[45%] sm:shrink-0 sm:justify-end">
                        {{-- Opens the names behind the count, as "Sent to" does. --}}
                        <button type="button" wire:click="showSentTo({{ $notice->id }})"
                            title="{{ __('See who it was sent to') }}"
                            class="t-label max-w-full cursor-pointer border border-line px-2 py-1 text-left break-words text-ink-soft underline-offset-2 hover:border-copper hover:text-copper-text hover:underline">
                            <span class="sr-only">{{ __('For:') }}</span>
                            {{ $notice->audienceLabel() }}
                        </button>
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

                <x-attachment-links :item="$notice" :url="$fileUrls[$notice->id] ?? null" :empty="null" />

                {{-- Who sent it and when, to the minute (owner, 2026-12-04): an
                     admin sees every sender's notices here, a sender only their own. --}}
                <p class="text-sm text-ink-muted">
                    @if ($notice->isPublished() || $notice->published_at)
                        {{ __('Sent by') }}
                        <span class="font-medium text-ink">{{ $notice->publishedBy?->name ?? $notice->createdBy?->name ?? __('the office') }}</span>
                        {{ __('on :when', ['when' => $notice->published_at?->format('d/m/Y h:i A') ?? '—']) }}
                    @else
                        {{ __('Written by') }}
                        <span class="font-medium text-ink">{{ $notice->createdBy?->name ?? __('the office') }}</span>
                        {{ __('on :when', ['when' => $notice->created_at?->format('d/m/Y h:i A') ?? '—']) }}
                        · {{ __('not sent yet') }}
                    @endif
                    · {{ __('shows from :from', ['from' => $notice->publish_on?->format('d/m/Y')]) }}
                    @if ($notice->expires_on)
                        {{ __('until :to', ['to' => $notice->expires_on->format('d/m/Y')]) }}
                    @else
                        · {{ __('no end date') }}
                    @endif
                </p>

                <div class="flex flex-wrap gap-3">
                    <x-button size="sm" variant="ghost" wire:click="showSentTo({{ $notice->id }})" :active="$sentToId === $notice->id">
                        {{ __('Sent to') }}
                    </x-button>

                @canany(['notices.manage:edit', 'notices.manage:delete'])
                        @can('notices.manage:edit')
                            @if (! $notice->isPublished())
                                <x-button size="sm" wire:click="publish({{ $notice->id }})">{{ __('Publish') }}</x-button>
                            @endif

                            <x-button size="sm" variant="ghost" wire:click="edit({{ $notice->id }})" :active="$editingId === $notice->id">
                                {{ $editingId === $notice->id ? __('Close') : __('Edit') }}
                            </x-button>
                        @endcan

                        @if ($notice->isPublished())
                            @can('notices.manage:edit')
                                <x-button size="sm" variant="ghost" wire:click="togglePin({{ $notice->id }})" :active="$notice->is_pinned">
                                    {{ $notice->is_pinned ? __('Unpin') : __('Pin to the top') }}
                                </x-button>
                                <x-button size="sm" variant="ghost-danger" wire:click="archive({{ $notice->id }})"
                                    wire:confirm="{{ __('Take this notice off the board?') }}">
                                    {{ __('Take it down') }}
                                </x-button>
                            @endcan
                        @else
                            @can('notices.manage:delete')
                                <x-button size="sm" variant="ghost-danger" wire:click="delete({{ $notice->id }})"
                                    wire:confirm="{{ __('Remove this draft?') }}">
                                    {{ __('Remove') }}
                                </x-button>
                            @endcan
                        @endif
                @endcanany
                </div>
            </article>
        @empty
            <p class="border border-dashed border-line bg-surface-raised px-4 py-10 text-center text-body text-ink-muted">
                {{-- A figure of 0 opens here too: an empty slice is not an
                     empty board, so it must not ask for a first notice. --}}
                @if ($status !== 'ALL' || $kind || $from || $to)
                    {{ __('No notice matches what is chosen under Showing, Kind and the dates.') }}
                @elseif (Gate::allows('notices.manage:add'))
                    {{ __('Nothing on the board yet. Write the first notice.') }}
                @else
                    {{ __('Nothing on the board yet.') }}
                @endif
            </p>
        @endforelse
    </div>

    {{-- Who the notice went to, by name (owner, 2026-12-04). --}}
    @if ($sentNotice && $sentTo)
        <x-drawer wire:key="sent-to-drawer" close="closeSentTo" :label="__('Sent to: :title', ['title' => $sentNotice->title])">
            <x-slot:header>
                <div class="flex flex-col gap-1">
                    <p class="t-overline text-copper-text">{{ __('Sent to') }}</p>
                    <h2 class="text-lead font-medium text-ink">{{ $sentNotice->title }}</h2>
                    <p class="text-sm text-ink-muted">
                        {{ trans_choice('{0}No staff|{1}1 member of staff|[2,*]:count staff', count($sentTo['staff']), ['count' => count($sentTo['staff'])]) }}
                        · {{ trans_choice('{0}no students|{1}1 student|[2,*]:count students', count($sentTo['students']), ['count' => count($sentTo['students'])]) }}
                    </p>
                </div>
            </x-slot:header>

            <div class="flex flex-col gap-8">
                @if (count($sentTo['staff']) > 10 || count($sentTo['students']) > 10)
                    <div class="flex justify-end">
                        <div class="w-32"><x-rows-per-page :options="$pageSizes" model="sentPerPage" /></div>
                    </div>
                @endif

                @if ($sentTo['staff'] === [] && $sentTo['students'] === [])
                    <p class="border border-dashed border-line px-4 py-10 text-center text-body text-ink-muted">
                        {{ __('Nobody is on this notice now. The people it was written for may have left or been removed.') }}
                    </p>
                @endif

                @if ($sentTo['staff'] !== [])
                    <x-drawer.section :title="__('Staff (:count)', ['count' => count($sentTo['staff'])])" cols="1">
                        <div class="overflow-x-auto border border-line">
                            <table class="w-full border-collapse text-body" data-stack>
                                <thead>
                                    <tr class="border-b border-line bg-surface-sunk text-left">
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('#') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Name') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Designation') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Staff code') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($sentStaff as $person)
                                        <tr wire:key="sent-staff-{{ $person['id'] }}" class="border-b border-line-soft last:border-b-0">
                                            <td class="t-num px-4 py-3 text-ink-muted" data-label="{{ __('#') }}">{{ $sentStaff->firstItem() + $loop->index }}</td>
                                            <td class="px-4 py-3 font-medium text-ink" data-label="{{ __('Name') }}">{{ $person['name'] }}</td>
                                            <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Designation') }}">{{ $person['designation'] }}</td>
                                            <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Staff code') }}">{{ $person['code'] ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($sentStaff->hasPages())
                            <div class="mt-2 overflow-x-auto border-t border-line-soft pt-5">{{ $sentStaff->onEachSide(0)->links() }}</div>
                        @endif
                    </x-drawer.section>
                @endif

                @if ($sentTo['students'] !== [])
                    <x-drawer.section :title="__('Students (:count)', ['count' => count($sentTo['students'])])" cols="1">
                        <p class="text-sm text-ink-muted">{{ __('Their parents read the notice in the app.') }}</p>
                        <div class="overflow-x-auto border border-line">
                            <table class="w-full border-collapse text-body" data-stack>
                                <thead>
                                    <tr class="border-b border-line bg-surface-sunk text-left">
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('#') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Name') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Class') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Section') }}</th>
                                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Admission no.') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($sentStudents as $person)
                                        <tr wire:key="sent-student-{{ $person['id'] }}" class="border-b border-line-soft last:border-b-0">
                                            <td class="t-num px-4 py-3 text-ink-muted" data-label="{{ __('#') }}">{{ $sentStudents->firstItem() + $loop->index }}</td>
                                            <td class="px-4 py-3 font-medium text-ink" data-label="{{ __('Name') }}">{{ $person['name'] }}</td>
                                            <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Class') }}">{{ $person['class'] }}</td>
                                            <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Section') }}">{{ $person['section'] }}</td>
                                            <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Admission no.') }}">{{ $person['admission_no'] ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if ($sentStudents->hasPages())
                            <div class="mt-2 overflow-x-auto border-t border-line-soft pt-5">{{ $sentStudents->onEachSide(0)->links() }}</div>
                        @endif
                    </x-drawer.section>
                @endif
            </div>

            <x-slot:footer>
                <x-button variant="ghost" wire:click="closeSentTo">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($notices->hasPages())
        <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $notices->onEachSide(0)->links() }}</div>
    @endif
</div>
