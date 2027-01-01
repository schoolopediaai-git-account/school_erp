{{--
 | Class-wise fees from Excel (M08-49).
 |
 | Download the sheet (a row per class, a column per instalment of every fee
 | head, today's amounts filled in) -> upload it -> either everything to fix,
 | with row and column, and nothing imported; or a preview of each class's
 | fee and its fee group -> Save fees, behind the app's own confirm.
 |
 | With several fee charts, the sheet is one chart's: its classes and its
 | columns. The chart is picked above the upload (`?chart=`, the one Fee setup
 | was showing) and the template link follows it.
--}}
@php use App\Support\Fees\Money; @endphp
<div class="flex flex-col gap-10">
    <x-busy-overlay
        :upload="__('Uploading the file…')"
        :targets="[
            'check' => __('Checking the sheet…'),
            'save' => __('Saving the fees… this can take a minute.'),
            'downloadNotImported' => __('Making the file to download…'),
        ]"
    />
    <x-page-header
        :title="__('Fees from Excel')"
        :subtitle="__('Type every class\'s fees in one sheet and upload it. The ERP checks every name first, and saves nothing until you press Save fees.')"
    >
        <x-slot:actions>
            @if ($guide !== [])
                <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @endif
            <x-button variant="ghost" :href="route('fees.setup', $chartQuery)" wire:navigate>{{ __('Back to Fee setup') }}</x-button>
            <x-button variant="ghost" :href="route('fees.setup.import.template', $chartQuery)" data-guide="import-template" dusk="download-template">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                {{ __('Download template') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The walk-through for the state on screen (FeeSheetImport::guideSteps). --}}
    <x-guide :id="$guideId" :steps="$guide" />

    @if ($closed)
        {{-- ========================================================= closed --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" data-import-state="closed">
                <p class="t-overline text-ink-muted">{{ __('Read only') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    {{ $session ? __('The :session session is closed, so its fees cannot change.', ['session' => $session->name]) : __('There is no current session yet. Start one on Sessions first.') }}
                </p>
            </div>
        </x-card>
    @elseif ($saved)
        {{-- ========================================================== saved --}}
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Fees saved')">
            <div class="flex flex-col gap-6" data-import-state="saved">
                <p class="text-body leading-6 text-ink-soft">
                    @if ($saved['changed'] === 0)
                        {{ __('Nothing had changed. The fees were already as in the sheet.') }}
                    @else
                        {{ trans_choice('{0}|{1}1 fee group was made.|[2,*]:count fee groups were made.', $saved['created'], ['count' => $saved['created']]) }}
                        {{ trans_choice('{0}|{1}1 fee group was updated.|[2,*]:count fee groups were updated.', $saved['updated'], ['count' => $saved['updated']]) }}
                        {{ __('Students who already have the fee group follow the change: a fee added is billed to them, and a changed or removed fee changes on those who paid nothing on it. Those who paid on it keep their bill as it is.') }}
                    @endif
                </p>
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                    <x-button :href="route('fees.setup', $chartQuery)" wire:navigate dusk="back-to-setup">{{ __('Back to Fee setup') }}</x-button>
                    <x-button variant="ghost" wire:click="startOver">{{ __('Upload another sheet') }}</x-button>
                </div>
            </div>
        </x-card>
    @elseif ($problems !== [])
        {{-- ======================================================= problems --}}
        <x-card tone="raised" accent="copper" :lift="false" :title="trans_choice('{1}1 thing to fix|[2,*]:count things to fix', count($problems), ['count' => count($problems)])">
            <x-slot:action>
                <span class="t-overline truncate text-ink-muted">@if ($feeChart){{ $feeChart->name }} · @endif{{ $fileName }}</span>
            </x-slot:action>

            <div class="flex flex-col gap-6" data-import-state="problems">
                <p class="max-w-prose border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">
                    {{ __('Nothing was imported. Fix these in the sheet and upload it again.') }}
                    @if ($notImported)
                        {{ __('Or download the sheet with the reason on each row, fix it there and upload that.') }}
                    @endif
                </p>

                <div class="overflow-x-auto md:-mx-6" data-guide="import-problems">
                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Row') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Column') }}</th>
                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('What is wrong') }}</th>
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('What to do') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($problems as $i => $problem)
                                <tr class="border-b border-line-soft align-top" wire:key="problem-{{ $i }}" data-problem>
                                    <td data-label="{{ __('Row') }}" class="t-num px-6 py-3 text-ink">{{ $problem['row'] ?? '—' }}</td>
                                    <td data-label="{{ __('Column') }}" class="px-4 py-3 text-ink-soft">{{ $problem['column'] ?? '—' }}</td>
                                    <td data-label="{{ __('What is wrong') }}" class="px-4 py-3 text-error">{{ $problem['message'] }}</td>
                                    <td data-label="{{ __('What to do') }}" class="px-6 py-3 text-ink-soft" @if ($loop->first) data-guide="import-fix" @endif>{{ $problem['fix'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    @if ($notImported)
                        <x-not-imported-button :count="$notImported['rows']" wire:click="downloadNotImported" wire:target="downloadNotImported" dusk="download-not-imported" />
                    @endif
                    <x-button wire:click="startOver" data-guide="import-again" dusk="start-over">{{ __('Upload the corrected sheet') }}</x-button>
                </div>
            </div>
        </x-card>
    @elseif ($preview)
        {{-- ======================================================== preview --}}
        @php
            $heads = $preview['heads'];
            $changes = (int) $preview['changes'];
        @endphp
        <x-card tone="raised" accent="copper" :lift="false" :title="__('Check before saving')">
            <x-slot:action>
                <span class="t-overline truncate text-ink-muted">@if ($feeChart){{ $feeChart->name }} · @endif{{ $fileName }}</span>
            </x-slot:action>

            <div class="flex flex-col gap-8" data-import-state="preview">
                <dl class="grid grid-cols-2 gap-px border border-line bg-line sm:grid-cols-4" data-guide="import-counts">
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Classes') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="classes">{{ count($preview['classes']) }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('New fee groups') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="creates">{{ $preview['creates'] }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Fee groups changed') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="updates">{{ $preview['updates'] }}</dd>
                    </div>
                    <div class="bg-surface-raised px-5 py-4">
                        <dt class="t-overline text-ink-muted">{{ __('Students already billed') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-count="billed">{{ number_format($preview['billed']) }}</dd>
                    </div>
                </dl>

                @if ($preview['billed'] > 0)
                    <p class="max-w-prose border-l-[3px] border-l-copper pl-4 text-body leading-6 text-ink-soft">
                        {{ trans_choice('{0}No bill of a student already billed changes.|{1}The bill of 1 student already billed changes now.|[2,*]The bills of :count students already billed change now.', $preview['spread']['changed'] ?? 0, ['count' => number_format($preview['spread']['changed'] ?? 0)]) }}
                        @if (($preview['spread']['kept'] ?? 0) > 0)
                            {{ trans_choice('{1}1 student who already paid that fee keeps their bill as it is.|[2,*]:count students who already paid that fee keep their bill as it is.', $preview['spread']['kept'], ['count' => number_format($preview['spread']['kept'])]) }}
                        @endif
                    </p>
                @endif

                <div class="overflow-x-auto md:-mx-6" data-guide="import-preview">
                    <table class="w-full min-w-[50rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line">
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Class') }}</th>
                                @foreach ($heads as $head)
                                    <th class="px-4 py-3 t-overline text-right text-ink-muted" wire:key="head-{{ $head['id'] }}">
                                        {{ $head['name'] }}
                                        @if (! empty($head['who_pays']))
                                            <span class="block normal-case tracking-normal text-ink-muted">{{ $head['who_pays'] }}</span>
                                        @endif
                                    </th>
                                @endforeach
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Existing student, a year') }}</th>
                                <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('New student, a year') }}</th>
                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Fee group') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($preview['classes'] as $row)
                                <tr class="border-b border-line-soft align-top" wire:key="class-{{ $row['class_id'] }}" data-class="{{ $row['class'] }}">
                                    <td data-label="{{ __('Class') }}" class="px-6 py-3 font-medium text-ink">{{ $row['class'] }}</td>
                                    @foreach ($heads as $head)
                                        @php $amount = (float) ($row['amounts'][$head['id']] ?? 0); @endphp
                                        <td data-label="{{ $head['name'] }}" class="t-num px-4 py-3 text-right {{ $amount > 0 ? 'text-ink' : 'text-ink-muted' }}">
                                            {{ $amount > 0 ? Money::group($amount, false) : '—' }}
                                        </td>
                                    @endforeach
                                    <td data-label="{{ __('Existing student, a year') }}" class="t-num px-4 py-3 text-right text-ink">{{ Money::rupees($row['continuing'], false) }}</td>
                                    <td data-label="{{ __('New student, a year') }}" class="t-num px-4 py-3 text-right text-ink">{{ Money::rupees($row['new'], false) }}</td>
                                    <td data-label="{{ __('Fee group') }}" class="px-6 py-3">
                                        @forelse ($row['groups'] as $group)
                                            <span class="flex flex-wrap items-baseline gap-x-2">
                                                <span class="text-ink">{{ $group['name'] }}</span>
                                                <span @class([
                                                    't-label px-1.5 py-0.5 text-xs',
                                                    'bg-success-fill text-success' => $group['action'] === 'create',
                                                    'bg-warning-fill text-warning' => $group['action'] === 'update',
                                                    'text-ink-muted' => $group['action'] === 'same',
                                                ])>{{ match ($group['action']) { 'create' => __('New'), 'update' => __('Changes'), default => __('No change') } }}</span>
                                            </span>
                                            @if ($group['also_for'] !== [])
                                                <span class="block text-sm text-ink-muted">{{ __('Also for :classes', ['classes' => implode(', ', $group['also_for'])]) }}</span>
                                            @endif
                                        @empty
                                            <span class="text-ink-muted">{{ __('No fees, nothing to save') }}</span>
                                        @endforelse
                                        @if ($row['billed'] > 0)
                                            <span class="block text-sm text-ink-muted">{{ trans_choice('{1}1 student already billed|[2,*]:count students already billed', $row['billed'], ['count' => number_format($row['billed'])]) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-col gap-3 border-t border-line-soft pt-6 sm:flex-row sm:flex-wrap sm:items-center">
                    @if ($changes > 0 && $canSave)
                        <x-button wire:click="$set('confirmingSave', true)" data-guide="import-save" dusk="save-fees">{{ __('Save fees') }}</x-button>
                    @endif
                    <x-button variant="ghost" wire:click="startOver" data-guide="import-start-over" dusk="start-over">{{ __('Upload a different sheet') }}</x-button>
                    @if ($changes === 0)
                        <p class="text-sm text-ink-muted" data-nothing-to-save>{{ __('Nothing has changed. These fees are already saved.') }}</p>
                    @elseif (! $canSave)
                        <p class="text-sm text-ink-muted">{{ __('Saving needs the Edit permission on Fee setup. Ask the admin.') }}</p>
                    @endif
                </div>
            </div>
        </x-card>
    @else
        {{-- ========================================================= upload --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="grid gap-8 lg:grid-cols-2 lg:gap-10">
                <div class="flex min-w-0 flex-col gap-4" data-guide="import-how">
                    <h2 class="t-title text-xl">{{ __('How it works') }}</h2>
                    <ul class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                        <li class="border-l-[3px] border-l-copper pl-4">{{ __('1. Download the template. It has a row for every class and a column for every fee head and instalment, with today\'s amounts.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('2. Type each class\'s amounts. Type 0 where a class does not pay a fee. Do not change the class or column names.') }}</li>
                        <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('3. Upload it here. You see every class\'s fee before anything is saved.') }}</li>
                    </ul>
                    <p class="text-sm text-ink-muted">{{ __('Need a new fee head, class or instalment? Add it in the ERP first, then download the template again.') }}</p>
                </div>

                <div class="flex min-w-0 flex-col gap-4">
                    <h2 class="t-title text-xl">{{ __('Upload the sheet') }}</h2>

                    @if ($chartOptions !== [])
                        {{-- Several fee charts: the template and the check are this one's. --}}
                        <div class="sm:max-w-sm" data-guide="import-chart">
                            <x-form.select name="chart" :label="__('Fee chart')" :options="$chartOptions" :keyed="true" wire:model.live="chart" :helper="__('The template and the check cover this chart\'s classes and fees only.')" dusk="import-chart" />
                        </div>
                    @endif

                    <form wire:submit="check" class="flex flex-col gap-5">
                        <div class="flex flex-col gap-3 border border-dashed border-line-strong bg-surface-sunk p-5" data-guide="import-file">
                            <label for="import-file" class="t-label text-ink-muted">{{ __('Excel file (.xlsx or .csv, up to 10 MB)') }}</label>

                            @if ($file && ! $errors->has('file'))
                                <p class="flex min-w-0 items-center gap-3">
                                    <span class="truncate font-mono text-sm tracking-[0.06em] text-ink">{{ $file->getClientOriginalName() }}</span>
                                    <button type="button" wire:click="clearFile" class="t-label shrink-0 text-sm text-ink-muted hover:text-error">{{ __('Remove') }}</button>
                                </p>
                            @else
                                <input id="import-file" type="file" dusk="import-file"
                                    accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                                    wire:model="file"
                                    class="block w-full min-w-0 text-sm text-ink-soft file:mr-4 file:cursor-pointer file:border file:border-line-strong file:bg-surface-raised file:px-3 file:py-2 file:font-mono file:text-xs file:capitalize file:tracking-[0.06em] file:text-ink hover:file:bg-surface-sunk" />
                            @endif

                            <p class="text-sm text-ink-muted" wire:loading wire:target="file">{{ __('Uploading…') }}</p>
                            @error('file') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div data-guide="import-check" class="w-fit">
                            <x-button type="submit" wire:loading.attr="disabled" wire:target="check" :disabled="! $file || $errors->has('file')" dusk="check-sheet">
                                <span wire:loading.remove wire:target="check">{{ __('Check the sheet') }}</span>
                                <span wire:loading wire:target="check">{{ __('Reading the sheet…') }}</span>
                            </x-button>
                        </div>
                    </form>
                </div>
            </div>
        </x-card>
    @endif

    @if ($confirmingSave && $preview)
        <x-confirm
            variant="primary"
            :title="__('Save these fees?')"
            :body="trans_choice('{1}The fees of 1 class are saved.|[2,*]The fees of :count classes are saved.', count($preview['classes']), ['count' => count($preview['classes'])]).' '.trans_choice('{0}|{1}1 new fee group is made.|[2,*]:count new fee groups are made.', $preview['creates'], ['count' => $preview['creates']]).' '.trans_choice('{0}|{1}1 fee group is changed.|[2,*]:count fee groups are changed.', $preview['updates'], ['count' => $preview['updates']]).' '.__('Students already billed keep their bill.')"
            :confirm="__('Save fees')"
            action="save"
            cancel="$set('confirmingSave', false)"
        />
    @endif
</div>
