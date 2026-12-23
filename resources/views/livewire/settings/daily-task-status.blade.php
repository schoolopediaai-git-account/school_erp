{{--
 | Settings -> Licence, "Daily tasks" (web-scheduler-plan.md §5). One row per
 | task in App\Support\Schedule\DailyTasks with its latest run. Read-only.
 | Status is a word on a tint, never colour alone. Below 768 each row is a
 | card (data-stack).
--}}
@php
    $tones = [
        'success' => 'bg-success-fill text-success',
        'error' => 'bg-error-fill text-error',
        'warning' => 'bg-warning-fill text-warning',
        'muted' => 'bg-surface-sunk text-ink-muted',
    ];
@endphp
<div>
    <x-card :lift="false" :title="__('Daily tasks')" tone="raised" accent="ink">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
            {{ __('Each runs once a day, when the ERP is first opened after the time shown. A missed day is not made up. Full errors are in the server log.') }}
        </p>

        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1">
                <thead>
                    <tr class="border-b border-line">
                        <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Task') }}</th>
                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('From') }}</th>
                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Last run') }}</th>
                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Started') }}</th>
                        <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Finished') }}</th>
                        <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php
                            $task = $row['task'];
                            $run = $row['run'];
                            $state = \App\Livewire\Settings\DailyTaskStatus::state($run);
                        @endphp
                        <tr class="border-b border-line-soft align-top" wire:key="daily-task-{{ $task->name }}">
                            <td data-cell="identity" class="px-6 py-3">
                                <span class="block text-ink">{{ $task->label }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $task->name }}</span>
                            </td>
                            <td data-label="{{ __('From') }}" class="px-4 py-3">
                                <span class="t-num text-ink">{{ $task->time }}</span>
                            </td>
                            <td data-label="{{ __('Last run') }}" class="px-4 py-3">
                                <span class="t-num text-ink">{{ $run?->ran_on->format('d/m/Y') ?? '—' }}</span>
                            </td>
                            <td data-label="{{ __('Started') }}" class="px-4 py-3">
                                <span class="t-num text-ink-soft">{{ $run?->started_at?->format('H:i') ?? '—' }}</span>
                            </td>
                            <td data-label="{{ __('Finished') }}" class="px-4 py-3">
                                <span class="t-num text-ink-soft">{{ $run?->finished_at?->format('H:i') ?? '—' }}</span>
                            </td>
                            <td data-label="{{ __('Status') }}" class="px-6 py-3 md:min-w-56">
                                {{-- One wrapper, so a stacked row keeps the note beside its label. --}}
                                <div>
                                    <span @class(['t-label inline-block px-2 py-1', $tones[$state['tone']]])>{{ $state['label'] }}</span>
                                    @if ($run?->message)
                                        <span @class(['mt-1 block max-w-md break-words text-sm', 'text-error' => $state['tone'] === 'error', 'text-ink-muted' => $state['tone'] !== 'error'])>{{ $run->message }}</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    {{-- The cron link (owner, 2026-11-18): the host gives FTP only, so an
         online cron service opens this every minute. --}}
    <x-card :lift="false" :title="__('Cron link')" tone="raised" accent="ink" class="mt-8">
        <div class="flex flex-col gap-4" x-data="{ copied: false }" data-cron-link>
            <p class="-mt-2 text-sm leading-6 text-ink-muted">
                {{ __('Without it, tasks and big imports run only while someone has the ERP open. Set a free cron service (such as cron-job.org) to open this link every minute. Keep it private: it needs no password.') }}
            </p>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <input type="text" readonly value="{{ $tickUrl }}" x-ref="url" aria-label="{{ __('Cron link') }}"
                    class="w-full min-w-0 border border-line-strong bg-surface-sunk px-3 py-2 font-mono text-sm text-ink" />
                <x-button variant="ghost" type="button" class="shrink-0"
                    x-on:click="navigator.clipboard.writeText($refs.url.value); copied = true; setTimeout(() => copied = false, 2000)">
                    <span x-show="! copied">{{ __('Copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                </x-button>
            </div>
            <ol class="flex max-w-2xl list-decimal flex-col gap-1 pl-5 text-sm leading-6 text-ink-soft">
                <li>{{ __('Sign up free on cron-job.org (or any cron service).') }}</li>
                <li>{{ __('Create a cron job: paste this link as the URL, and choose "Every 1 minute".') }}</li>
                <li>{{ __('Save. The service opens the link every minute; the page answers "worked" or "idle".') }}</li>
            </ol>
        </div>
    </x-card>
</div>
