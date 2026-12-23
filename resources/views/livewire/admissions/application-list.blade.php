<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Applications')"
        :subtitle="__('Admission applications, online and from scanned paper forms. Open one to check it, then approve or reject it.')"
    >
        <x-slot:actions>
            {{-- The walk-through again, for anyone who closed it once. --}}
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('admission.paper-form') }}" target="_blank" data-guide="blank-form">{{ __('Blank paper form') }}</x-button>
            <x-button variant="ghost" href="{{ route('admission.landing') }}" target="_blank">{{ __('Public page') }}</x-button>
            @can('admissions.scan')
                <x-button href="{{ route('admissions.scan') }}" wire:navigate data-guide="scan-forms">{{ __('Scan paper forms') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide id="admissions-applications" :steps="$guide" />

    {{-- Status tabs: the count is always beside the word. --}}
    <nav class="-mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Status') }}" data-guide="status-tabs">
        @foreach (['' => __('All')] + $statuses as $value => $label)
            @php $count = $value === '' ? array_sum($counts) : ($counts[$value] ?? 0); @endphp
            <button
                type="button"
                wire:click="$set('status', '{{ $value }}')"
                @class([
                    't-label shrink-0 border-b-[3px] px-4 py-3 text-sm transition-colors',
                    'border-b-copper text-ink' => $status === $value,
                    'border-b-transparent text-ink-muted hover:text-ink' => $status !== $value,
                ])
                @if ($status === $value) aria-current="page" @endif
            >
                {{ $label }} <span class="t-num text-ink-muted">{{ $count }}</span>
            </button>
        @endforeach
    </nav>

    <x-card tone="raised" accent="copper">
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-xs lg:flex-1" data-guide="search">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Name, application no. or mobile')" wire:model.live.debounce.300ms="search" />
            </div>

            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6 lg:w-auto" data-guide="filters">
                <x-form.select name="class" :label="__('Class')" :options="$classes" :placeholder="__('All classes')" class="lg:w-36" wire:model.live="class" />
                <x-form.select name="section" :label="__('Section')" :options="$sections" keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" class="lg:w-36" wire:model.live="section" />
                <x-form.select name="source" :label="__('Source')" :options="$sources" keyed :placeholder="__('All sources')" class="col-span-2 sm:col-span-1 lg:w-44" wire:model.live="source" />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,status,source,sortOn">
                    {{ trans_choice('{0}No applications|{1}1 application|[2,*]:count applications', $applications->total(), ['count' => $applications->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,status,source,sortOn">{{ __('Searching…') }}</p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($applications->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No applications') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nothing matches these filters. Clear them to see every application.') }}
                    @else
                        {{ __('Nothing yet. Applications arrive when parents apply online, or when a paper form is scanned in.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $applications->hasPages()])>
                <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="2" style="--pin-offset: 10rem">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <x-sort-header column="number" :label="__('Application no')" :sort="$sort" :dir="$dir" class="w-[10rem] px-6 py-3 text-ink-muted" />
                            <x-sort-header column="name" :label="__('Child')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="dob" :label="__('Date of birth')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Mobile') }}</th>
                            <x-sort-header column="source" :label="__('Source')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="status" :label="__('Status')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="submitted" :label="__('Received')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($applications as $application)
                            @php $flags = count($application->openFlags()); @endphp
                            <tr wire:key="application-{{ $application->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="t-num w-[10rem] px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Application no') }}">{{ $application->application_no }}</td>
                                <td class="px-4 py-3" data-cell="identity">
                                    <a href="{{ route('admissions.review', $application) }}" wire:navigate @if ($loop->first) data-guide="open-application" @endif class="font-medium text-ink transition-colors hover:text-copper-text">{{ $application->fullName() }}</a>
                                    @if ($flags > 0)
                                        <span class="block text-sm text-warning">{{ trans_choice('{1}1 field to check|[2,*]:count fields to check', $flags, ['count' => $flags]) }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">
                                    {{ $application->schoolClass?->name ?? '—' }}@if ($application->section) &middot; {{ $application->section->name }}@endif
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Date of birth') }}">{{ $application->dob?->format('d/m/Y') ?? '—' }}</td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Mobile') }}">{{ $application->contact_mobile ? '+91 '.$application->contact_mobile : '—' }}</td>
                                <td class="px-4 py-3 text-sm whitespace-nowrap text-ink-soft" data-label="{{ __('Source') }}">
                                    {{ \App\Models\AdmissionApplication::sourceLabel($application->source) }}
                                    @if ($application->scan_status === 'FAILED')
                                        <span class="block text-error">{{ __('Reading failed') }}</span>
                                    @elseif (in_array($application->scan_status, ['QUEUED', 'READING'], true))
                                        <span class="block text-ink-muted">{{ __('Being read…') }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    <span @class([
                                        't-overline px-2 py-1 whitespace-nowrap',
                                        'bg-success-fill text-success' => $application->status === 'APPROVED',
                                        'bg-error-fill text-error' => $application->status === 'REJECTED',
                                        'bg-warning-fill text-warning' => in_array($application->status, ['SUBMITTED', 'NEEDS_REVIEW'], true),
                                        'bg-surface-sunk text-ink-muted' => $application->status === 'DRAFT',
                                    ])>{{ $statuses[$application->status] ?? $application->status }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Received') }}">{{ ($application->submitted_at ?? $application->created_at)?->timezone('Asia/Kolkata')->format('d/m/Y') }}</td>
                                <td class="px-6 py-3" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('Open'), 'href' => route('admissions.review', $application)],
                                            $application->status === 'APPROVED' ? null : ['label' => __('Delete'), 'click' => 'confirmDelete('.$application->id.')', 'danger' => true, 'can' => 'admissions.applications:delete'],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($applications->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $applications->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title">
                <h2 id="confirm-title" class="t-title text-xl">{{ __('Remove this application?') }}</h2>
                <p class="mt-4 text-body leading-6 text-ink-soft">{{ __('This will remove application :no (:name) from the register.', ['no' => $confirming->application_no, 'name' => $confirming->fullName()]) }}</p>
                <p class="mt-3 text-sm leading-6 text-ink-muted">{{ __('The record and its files are kept, not erased.') }}</p>
                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelDelete">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete" wire:loading.attr="disabled">{{ __('Remove application') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
