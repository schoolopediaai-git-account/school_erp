{{--
 | Settings -> School details -> Auto backup (App\Livewire\Settings\AutoBackup):
 | switch, time, days to keep, Backup now, and the backups saved on this
 | server with Download and Delete. Super admin only.
--}}
<div x-data="{ async next() { while (await $wire.nextStep()) {} } }" x-on:auto-backup-next.window="next()">
    <x-card :lift="false" :title="__('Auto backup')" tone="raised" accent="stone" dusk="auto-backup">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('Every day at the time below, the ERP saves all its data as a .zip file on this server. Files older than the days you choose are deleted. Photos and uploaded documents are not in it.') }}</p>

        <div class="grid grid-cols-1 items-end gap-x-8 gap-y-6 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-4">
                <x-form.checkbox name="enabled" :label="__('Auto backup on')" wire:model="enabled" dusk="auto-backup-enabled" />
            </div>
            <div class="lg:col-span-3">
                <x-form.time name="time" :label="__('Backup time')" wire:model="time" dusk="auto-backup-time" />
            </div>
            <div class="lg:col-span-3">
                <x-form.field name="keepDays" type="number" min="1" max="{{ \App\Services\AutoBackupService::MAX_KEEP_DAYS }}" :label="__('Keep backups for (days)')" wire:model="keepDays" dusk="auto-backup-keep" />
            </div>
            <div class="lg:col-span-2">
                <x-button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save" dusk="auto-backup-save">{{ __('Save') }}</x-button>
            </div>
        </div>

        <p class="mt-4 text-sm text-ink-muted">{{ __('It starts with the first visit to the ERP after this time. If nobody opens the ERP at night, set up the cron link (Background work) so it runs on time.') }}</p>

        {{-- The last scheduled run, as the Daily tasks table shows it. --}}
        @if ($lastRun)
            <p @class(['mt-2 text-sm', 'text-error' => $lastRun->status === \App\Models\ScheduledRun::FAILED, 'text-ink-soft' => $lastRun->status !== \App\Models\ScheduledRun::FAILED]) dusk="auto-backup-last">
                {{ __('Last auto backup (:date):', ['date' => $lastRun->ran_on->format('d/m/Y')]) }}
                @if ($lastRun->status === \App\Models\ScheduledRun::DONE)
                    {{ __('Done.') }}
                @elseif ($lastRun->status === \App\Models\ScheduledRun::FAILED)
                    {{ __('Failed.') }}
                @else
                    {{ __('Running.') }}
                @endif
                {{ $lastRun->message }}
            </p>
        @endif

        <div class="mt-6 flex flex-wrap items-center gap-4 border-t border-line-soft pt-6">
            <x-button type="button" variant="copper" wire:click="backupNow" wire:loading.attr="disabled" wire:target="backupNow" :disabled="$cursor !== null" dusk="auto-backup-now">{{ __('Backup now') }}</x-button>
            @if ($progress)
                <p class="text-sm text-ink-soft" role="status" dusk="auto-backup-progress">{{ $progress }}…</p>
            @endif
        </div>

        <h3 class="mt-6 text-body font-medium text-ink">{{ __('Backups on this server') }}</h3>
        @if ($backups === [])
            <p class="mt-2 text-sm text-ink-muted" dusk="auto-backup-empty">{{ __('No backup saved yet.') }}</p>
        @else
            <ul role="list" class="mt-2 border border-line-soft" dusk="auto-backup-list">
                @foreach ($backups as $backup)
                    <li wire:key="backup-{{ $backup['name'] }}" class="flex flex-col gap-3 border-b border-line-soft px-4 py-3 last:border-b-0 sm:flex-row sm:items-center sm:justify-between">
                        <span class="min-w-0">
                            <span class="block text-body text-ink">{{ $backup['taken']->format('d/m/Y h:i A') }}</span>
                            <span class="block truncate text-sm text-ink-muted"><span class="t-num">{{ \Illuminate\Support\Number::fileSize($backup['size'], 1) }}</span> · {{ $backup['name'] }}</span>
                        </span>
                        <span class="flex shrink-0 gap-3">
                            <x-button variant="ghost" :href="route('settings.school.auto-backup.download', $backup['name'])" dusk="auto-backup-download">{{ __('Download') }}</x-button>
                            <x-button type="button" variant="ghost-danger" wire:click="askDelete('{{ $backup['name'] }}')" dusk="auto-backup-delete">{{ __('Delete') }}</x-button>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif

        <p class="mt-4 text-sm text-ink-muted">{{ __('The files hold every record of the school. Keep a downloaded copy in a safe place and do not share it.') }}</p>
    </x-card>

    @if ($confirmingDelete)
        <x-confirm
            :title="__('Delete this backup?')"
            :body="__('The file :file is deleted from the server. This cannot be undone.', ['file' => $confirmingDelete])"
            :confirm="__('Delete backup')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
