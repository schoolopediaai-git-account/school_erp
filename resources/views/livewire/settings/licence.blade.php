{{--
 | Settings -> Licence. The licence is the License Admin's to change; the
 | school can only upload a renewed file the admin signed for this
 | installation. Four figures, then the installation key and the upload,
 | then which modules the licence covers, then the file's details.
--}}
@php
    /** @var \Insidedigit\ErpLicence\LicenseState $state */
    $daysLeft = $state->daysLeft();
    $limit = $state->studentLimit;
@endphp
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Licence')"
        :subtitle="__('What the installed licence file says about this installation. For a renewal, upload the new licence file below.')"
    >
        <x-slot:actions>
            <x-button wire:click="checkNow" wire:loading.attr="disabled" wire:target="checkNow">
                <span wire:loading.remove wire:target="checkNow">{{ __('Check now') }}</span>
                <span wire:loading wire:target="checkNow">{{ __('Checking…') }}</span>
            </x-button>
        </x-slot:actions>
    </x-page-header>

    <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('Licence, in numbers') }}">
        <x-stat accent="copper" icon="key" :label="__('Status')"
            :value="$state->isAllowed() ? __('Active') : __('Not active')"
            :status="$state->isAllowed() ? ($state->isWarning() ? 'warn' : 'ok') : 'danger'"
            :meta="$state->isAllowed() ? ($state->isWarning() ? __('Ending soon') : __('Verified')) : $state->reasonText()"
            :note="__('Whether this school’s licence lets the ERP run.')" />
        <x-stat accent="amber" icon="sessions" :index="1" :label="__('Valid until')"
            :value="$state->validUntil?->format('d/m/Y') ?? '—'"
            :meta="$daysLeft === null ? __('No end date') : trans_choice('{0}Ends today|{1}1 day left|[2,*]:count days left', $daysLeft, ['count' => number_format($daysLeft)])"
            :status="$state->isWarning() ? 'warn' : null"
            :note="__('Last day the licence works unless it is renewed.')" />
        <x-stat accent="stone" icon="students" :index="2" :label="__('Students')"
            :value="$limit === null ? number_format($students) : number_format($students).' / '.number_format($limit)"
            :meta="$limit === null ? __('No limit') : __('Active students against the licence limit')"
            :progress="$limit ? (int) min(100, round($students / max(1, $limit) * 100)) : null"
            :status="$limit !== null && $students >= $limit ? 'danger' : null"
            :note="__('Active students, against how many the licence allows.')" />
        {{-- A count, not the school's name: a name at figure size does not
             fit a quarter of the row. The name is under Details. --}}
        @php $on = collect($modules)->where('on', true)->count(); @endphp
        <x-stat accent="ink" icon="lists" :index="3" :label="__('Modules')"
            :value="$on.' / '.count($modules)"
            :meta="$on === count($modules) ? __('All modules on') : trans_choice('{1}1 module off|[2,*]:count modules off', count($modules) - $on, ['count' => count($modules) - $on])"
            :note="__('Parts of the ERP switched on by the licence.')" />
    </section>

    <x-card :lift="false" :title="__('Licence file')" tone="raised" accent="amber">
        <div class="grid grid-cols-1 gap-8 lg:grid-cols-2">
            <div>
                <p class="-mt-2 mb-5 text-sm leading-6 text-ink-muted">
                    {{ __('Send this key to Schoolopedia for a renewed licence file, or when the ERP moves to a new web address: a new address has a new key, and needs a new file.') }}
                </p>
                @if ($key !== null)
                    @include('erp-licence::partials.key', ['key' => $key])
                @endif
            </div>

            {{-- The same checks as /licence (License::install). --}}
            <form wire:submit="install" class="flex flex-col gap-5">
                <div class="flex flex-col gap-2">
                    <span class="t-overline text-ink-muted" id="licenceFile-label">{{ __('Upload a new licence file (.lic)') }}</span>
                    <div @class(['flex flex-wrap items-center gap-3 border-b pb-3', 'border-error' => $errors->has('licenceFile'), 'border-line-strong' => ! $errors->has('licenceFile')])>
                        <label for="licenceFile"
                            class="t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:bg-surface-sunk has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-copper">
                            {{ __('Choose file') }}
                            <input id="licenceFile" type="file" accept=".lic" class="sr-only" wire:model="licenceFile"
                                aria-labelledby="licenceFile-label"
                                @error('licenceFile') aria-invalid="true" aria-describedby="licenceFile-error" @enderror>
                        </label>
                        <span class="min-w-0 flex-1 truncate font-mono text-sm text-ink-soft">
                            <span wire:loading.remove wire:target="licenceFile">{{ $licenceFile?->getClientOriginalName() ?? __('No file chosen') }}</span>
                            <span wire:loading wire:target="licenceFile">{{ __('Uploading…') }}</span>
                        </span>
                    </div>
                    @error('licenceFile')
                        <p id="licenceFile-error" class="font-mono text-sm leading-5 tracking-[0.03em] text-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="install,licenceFile">
                        <span wire:loading.remove wire:target="install">{{ __('Upload licence file') }}</span>
                        <span wire:loading wire:target="install">{{ __('Checking the file…') }}</span>
                    </x-button>
                </div>
            </form>
        </div>
    </x-card>

    <x-card :lift="false" :title="__('Modules')" tone="raised" accent="copper">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
            {{ __('A module that is off disappears from the menu, its pages and the mobile app for everybody. Permissions set for it are kept for when it comes back.') }}
            {{ __('Schoolopedia turns modules on or off from its licence server. A change shows here after the next sign-in or Check now.') }}
        </p>
        <ul class="grid grid-cols-1 gap-x-8 gap-y-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($modules as $code => $module)
                <li class="flex items-center justify-between gap-4 border-b border-line-soft pb-3" wire:key="module-{{ $code }}">
                    <span class="text-body text-ink">{{ $module['label'] }}</span>
                    {{-- Colour never alone: the word says it too. --}}
                    <span @class([
                        't-label px-2 py-1',
                        'bg-success-fill text-success' => $module['on'],
                        'bg-surface-sunk text-ink-muted' => ! $module['on'],
                    ])>{{ $module['on'] ? __('On') : __('Off') }}</span>
                </li>
            @endforeach
        </ul>
    </x-card>

    <x-card :lift="false" :title="__('Details')" tone="raised" accent="stone">
        <dl class="grid grid-cols-1 gap-x-8 gap-y-5 sm:grid-cols-2">
            <div>
                <dt class="t-label text-ink-muted">{{ __('Licensed to') }}</dt>
                <dd class="mt-1 text-body text-ink">{{ $state->school ?? '—' }}</dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Licence id') }}</dt>
                <dd class="mt-1 font-mono text-body text-ink break-all">{{ $state->licenceId ?? '—' }}</dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Issued') }}</dt>
                <dd class="mt-1 font-mono text-body text-ink tabular-nums">
                    {{ $state->issuedAt ? $state->issuedAt->setTimezone(\Insidedigit\ErpLicence\License::TIMEZONE)->format('d/m/Y H:i') : '—' }}
                </dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Licence server') }}</dt>
                <dd class="mt-1 text-body text-ink">{{ $serverStatus ?? '—' }}</dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Last confirmed with Schoolopedia') }}</dt>
                <dd class="mt-1 font-mono text-body text-ink tabular-nums">
                    {{ $lastVerified ? $lastVerified->setTimezone(\Insidedigit\ErpLicence\License::TIMEZONE)->format('d/m/Y H:i') : '—' }}
                </dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Warning from') }}</dt>
                <dd class="mt-1 font-mono text-body text-ink tabular-nums">{{ $state->warnFrom?->format('d/m/Y') ?? '—' }}</dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Support') }}</dt>
                <dd class="mt-1 text-body text-ink">
                    {{ implode(' · ', array_filter($state->support)) ?: '—' }}
                </dd>
            </div>
            <div>
                <dt class="t-label text-ink-muted">{{ __('Message from Schoolopedia') }}</dt>
                <dd class="mt-1 text-body text-ink">{{ $state->message ?? '—' }}</dd>
            </div>
            @if ($lastError)
                <div class="sm:col-span-2">
                    <dt class="t-label text-error">{{ __('Last check failed') }}</dt>
                    <dd class="mt-1 break-words text-body text-error">{{ $lastError }}</dd>
                </div>
            @endif
        </dl>
    </x-card>

    {{-- Clear cache (owner 2026-11-16): optimize:clear for an FTP-only host,
         after an update whose screens do not show yet. Asks first. --}}
    <x-card :lift="false" tone="raised" accent="stone" data-guide="clear-cache">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="t-title text-xl">{{ __('Clear cache') }}</h2>
                <p class="mt-2 text-body text-ink-soft">
                    {{ __('After uploading an update, if a page still shows the old screen, press this. Saved screens and settings are made fresh from the files on the server. No data is deleted and nobody is signed out.') }}
                </p>
                @if ($version)
                    <p class="mt-2 t-overline text-ink-muted">{{ __('Version :v', ['v' => $version]) }}</p>
                @endif
            </div>
            <x-button variant="ghost" wire:click="askClearCache" dusk="clear-cache" class="shrink-0">{{ __('Clear cache') }}</x-button>
        </div>
    </x-card>

    @if ($confirmingClear)
        <x-confirm
            :title="__('Clear cache?')"
            :body="__('Every saved screen and setting is made again from the files on the server. The first page or two may open a little slower. No data is deleted.')"
            :confirm="__('Clear cache')"
            variant="primary"
            action="clearCache"
            cancel="cancelClearCache"
        />
    @endif

    {{-- The server's once-a-day jobs (web-scheduler-plan.md §5): no cron on
         the live host, so this is where an admin sees they ran. --}}
    <livewire:settings.daily-task-status />
</div>
