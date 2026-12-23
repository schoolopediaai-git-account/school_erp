<div class="flex flex-col gap-10" @if ($reading) wire:poll.5s="tick" @endif>
    <x-busy-overlay
        :background="$background"
        :upload="__('Uploading the files…')"
        :targets="[
            'storeScan' => __('Saving the forms and starting to read them…'),
        ]"
    />
    <x-page-header
        :title="__('Scan paper forms')"
        :subtitle="__('Upload a filled-in paper admission form. It becomes an application marked “Needs review”: the answers are read for you, and nothing reaches the register until someone checks and approves it.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('admission.paper-form') }}" target="_blank">{{ __('Blank paper form') }}</x-button>
            <x-button variant="ghost" href="{{ route('admissions.index', ['source' => 'OFFLINE']) }}" wire:navigate>{{ __('Offline applications') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-scan" :steps="$guide" />

    @unless ($configured)
        <div class="border-l-[3px] border-l-warning bg-warning-fill px-6 py-4" role="status">
            <p class="t-overline text-warning">{{ __('AI reading is not set up') }}</p>
            <p class="mt-2 text-body leading-6 text-warning">
                {{ __('No AI key is configured on this server (ANTHROPIC_API_KEY), so scans are not read automatically. Uploading still works: the scan is kept and an empty application is made, for you to type in from the pages.') }}
            </p>
        </div>
    @endunless

    <x-card tone="raised" :lift="false" :title="__('Upload one form')">
        <div class="flex flex-col gap-6">
            <p class="text-sm leading-6 text-ink-muted">
                {{ __('One form at a time: a single PDF of all its pages, or a photo of each page (in order). A scan file can be up to 10 MB — the 1 MB limit is only for documents parents upload. Photos of the child and parents are uploaded on the application afterwards.') }}
            </p>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center" data-guide="scan-pick">
                <label for="scan-files" class="u-btn u-btn-light t-label inline-flex h-12 cursor-pointer items-center justify-center border border-line-strong px-4 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text">
                    {{ __('Choose files') }}
                </label>
                <input id="scan-files" type="file" multiple accept="application/pdf,image/*" class="sr-only" wire:model="scans">
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="scans">{{ __('Reading files…') }}</p>
            </div>

            @error('scans')
                <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror
            @error('scans.*')
                <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror

            @if ($scans)
                <ol class="flex flex-col border-t border-line-soft" data-guide="scan-pages">
                    @foreach ($scans as $i => $file)
                        <li wire:key="pending-{{ $i }}" class="flex items-center justify-between gap-3 border-b border-line-soft py-3">
                            <span class="min-w-0 truncate text-body text-ink">{{ $i + 1 }}. {{ $file->getClientOriginalName() }}</span>
                            <span class="flex shrink-0 items-center gap-3" @if ($i === 0) data-guide="scan-remove" @endif>
                                <span class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ \App\Services\OnlineAdmissionService::size((int) $file->getSize()) }}</span>
                                <x-button variant="ghost-danger" size="sm" wire:click="removeScan({{ $i }})">{{ __('Remove') }}</x-button>
                            </span>
                        </li>
                    @endforeach
                </ol>
            @endif

            <div data-guide="scan-upload">
                <x-button wire:click="storeScan" wire:loading.attr="disabled" wire:target="storeScan,scans" :disabled="! $scans">
                    <span wire:loading.remove wire:target="storeScan">{{ $configured ? __('Upload and read') : __('Upload') }}</span>
                    <span wire:loading wire:target="storeScan">{{ __('Uploading…') }}</span>
                </x-button>
            </div>
        </div>
    </x-card>

    <x-card tone="raised" :lift="false" :title="__('Latest scans')" data-guide="scan-recent">
        @if ($recent->isEmpty())
            <p class="py-4 text-body text-ink-muted">{{ __('No paper forms scanned yet.') }}</p>
        @else
            <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Application no') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Child') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Reading') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($recent as $application)
                            <tr wire:key="scan-row-{{ $application->id }}" class="border-b border-line-soft last:border-0">
                                <td class="t-num px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Application no') }}">{{ $application->application_no }}</td>
                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $application->fullName() }}</span>
                                    <span class="block text-sm text-ink-muted">{{ \App\Models\AdmissionApplication::statusLabel($application->status) }}</span>
                                </td>
                                <td class="px-4 py-3 text-sm" data-label="{{ __('Reading') }}">
                                    @switch($application->scan_status)
                                        @case('QUEUED')
                                        @case('READING')
                                            <span class="t-overline bg-surface-tint px-2 py-1 text-copper-text">{{ __('Being read') }}</span>
                                            @break
                                        @case('DONE')
                                            <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Read') }}</span>
                                            @php $open = count($application->openFlags()); @endphp
                                            @if ($open > 0 && $application->isAwaitingReview())
                                                <span class="mt-1 block text-warning">{{ trans_choice('{1}1 field to check|[2,*]:count fields to check', $open, ['count' => $open]) }}</span>
                                            @endif
                                            @break
                                        @case('FAILED')
                                            <span class="t-overline bg-error-fill px-2 py-1 text-error">{{ __('Failed') }}</span>
                                            <span class="mt-1 block text-error">{{ $application->scan_error }}</span>
                                            @break
                                        @default
                                            <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Type in by hand') }}</span>
                                    @endswitch
                                </td>
                                <td class="px-6 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end gap-2">
                                        @if ($application->scan_status === 'FAILED' && $configured)
                                            <x-button variant="ghost" size="sm" wire:click="retry({{ $application->id }})" wire:loading.attr="disabled">{{ __('Try again') }}</x-button>
                                        @endif
                                        @can('admissions.applications')
                                            <x-button variant="ghost" size="sm" href="{{ route('admissions.review', $application) }}" wire:navigate>{{ __('Open') }}</x-button>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-card>
</div>
