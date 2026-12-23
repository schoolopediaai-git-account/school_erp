{{-- The recent imports of an import page (Students, Staff): progress, counts
     and the signed "Not imported" download. Needs $imports, $rejectsRoute
     (the route that serves the workbook) and $empty (what to do first). --}}
<x-card tone="raised" accent="copper" :lift="false" :title="__('Recent imports')">
    <div>
        @if ($imports->isEmpty())
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No imports yet') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ $empty }}</p>
            </div>
        @else
            <ul class="flex flex-col divide-y divide-line-soft">
                @foreach ($imports as $import)
                    <li class="flex flex-col gap-3 py-4" wire:key="import-{{ $import->id }}" data-import="{{ $import->original_name }}" data-status="{{ $import->status }}">
                        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                            <span class="min-w-0">
                                <span class="block truncate text-body text-ink">{{ $import->original_name }}</span>
                                <span class="block text-sm text-ink-muted">
                                    {{ $import->user?->name ?? __('Someone') }} · <span class="t-num">{{ $import->created_at->timezone('Asia/Kolkata')->format('d/m/Y H:i') }}</span>
                                </span>
                            </span>
                            <span class="flex shrink-0 flex-wrap items-center gap-3">
                                <span @class([
                                    't-label px-2 py-1',
                                    'bg-success-fill text-success' => $import->status === 'DONE',
                                    'bg-warning-fill text-warning' => $import->isWaiting(),
                                    'bg-error-fill text-error' => $import->status === 'FAILED',
                                ])>{{ $import->statusLabel() }}</span>
                                {{-- Whose data this import added or changed, and what. --}}
                                @if ($import->status === 'DONE')
                                    <x-button variant="ghost" size="sm" wire:navigate data-see-changes
                                        :href="route('imports.changes', ['register' => $import instanceof \App\Models\StaffImport ? 'staff' : 'students', 'import' => $import->id])">
                                        {{ __('See changes') }}
                                    </x-button>
                                    {{-- An import from before change lists were kept: build
                                         its list from the stored sheet. --}}
                                    @if (($canImport ?? false) && ! in_array($import->id, $withChanges ?? [], true))
                                        <x-button variant="ghost" size="sm" data-build-changes
                                            wire:click="rebuildChanges({{ $import->id }})"
                                            wire:loading.attr="disabled" wire:target="rebuildChanges({{ $import->id }})">
                                            <span wire:loading.remove wire:target="rebuildChanges({{ $import->id }})">{{ __('Build change list') }}</span>
                                            <span wire:loading wire:target="rebuildChanges({{ $import->id }})">{{ __('Building…') }}</span>
                                        </x-button>
                                    @endif
                                @endif
                                @if ($import->hasRejectsFile())
                                    <x-not-imported-button size="sm" :count="$import->rejected_count"
                                        :href="\Illuminate\Support\Facades\URL::temporarySignedRoute($rejectsRoute, now()->addMinutes(30), ['import' => $import->id])" />
                                @endif
                            </span>
                        </div>

                        {{-- Progress: rows read of the rows on the sheet. --}}
                        <div class="flex items-center gap-3">
                            <span class="h-1.5 min-w-0 flex-1 bg-surface-sunk" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $import->percent() }}" aria-label="{{ __('Progress') }}">
                                <span class="u-grow-x block h-full bg-copper" style="width: {{ $import->percent() }}%"></span>
                            </span>
                            <span class="t-num shrink-0 text-sm text-ink-soft">{{ number_format(min($import->processed_rows, $import->total_rows)) }} / {{ number_format($import->total_rows) }}</span>
                        </div>

                        <p class="flex flex-wrap gap-x-5 gap-y-1 text-sm text-ink-soft">
                            <span>{{ __('Added') }} <span class="t-num text-ink">{{ $import->created_count }}</span></span>
                            <span>{{ __('Updated') }} <span class="t-num text-ink">{{ $import->updated_count }}</span></span>
                            <span @class(['text-error' => $import->rejected_count > 0])>{{ __('Not imported') }} <span class="t-num">{{ $import->rejected_count }}</span></span>
                            {{-- Staff only: every person added is given a login
                                 when their row has an email and a role. --}}
                            @if ($import instanceof \App\Models\StaffImport)
                                <span>{{ __('Logins made') }} <span class="t-num text-ink">{{ (int) $import->logins_made_count }}</span></span>
                                <span @class(['text-warning' => (int) $import->logins_skipped_count > 0])>{{ __('No login yet') }} <span class="t-num">{{ (int) $import->logins_skipped_count }}</span></span>
                            @endif
                        </p>
                        @if ($import instanceof \App\Models\StaffImport && (int) $import->logins_skipped_count > 0 && $import->status === 'DONE')
                            <p class="text-sm text-ink-soft">
                                {{ __('Some new staff have no login yet, mostly because there was no email on their row.') }}
                                @can('staff.logins')
                                    <a href="{{ route('staff.logins', ['status' => 'none']) }}" wire:navigate class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">{{ __('See them on Staff logins') }}</a>
                                @endcan
                            </p>
                        @endif

                        @if ($import->status === 'FAILED' && $import->error)
                            <p class="text-sm text-error">{{ $import->error }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            <p class="mt-4 text-sm text-ink-muted">{{ __('Imports run in the background, a hundred rows at a time; you can leave this page. A download link lasts 30 minutes - reload the page for a new one.') }}</p>
        @endif
    </div>
</x-card>
