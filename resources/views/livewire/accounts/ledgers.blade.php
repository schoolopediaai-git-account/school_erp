@php
    use App\Services\Accounts\LedgerBalanceService;

    // "12,400.00 Dr" - Tally's way (LedgerBalanceService::drCr, M10-64).
    $drcr = fn (string $b) => LedgerBalanceService::drCr($b);
    $amt = fn (string $a) => LedgerBalanceService::grouped($a);
    $natures = [
        'asset' => __('Assets'),
        'liability' => __('Liabilities'),
        'income' => __('Income'),
        'expense' => __('Expenses'),
        'fund' => __('Capital'),
    ];
    $kinds = ['general' => __('General'), 'cash' => __('Cash'), 'bank' => __('Bank'), 'party' => __('Party')];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Ledgers')"
        :subtitle="__('Chart of Accounts — groups, ledgers and closing balance as on today.')"
    >
        <x-slot:actions>
            @can('accounts.opening-balances')
                <x-button variant="ghost" href="{{ route('accounts.opening-balances') }}" wire:navigate>{{ __('Opening Balance') }}</x-button>
            @endcan
            @if ($canManage)
                <x-button variant="ghost" wire:click="startAddingGroup" wire:loading.attr="disabled" wire:target="startAddingGroup">{{ __('Add group') }}</x-button>
                <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Add ledger') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- Filters: a name or code, and one of the five natures. --}}
    <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
        <x-form.field name="search" :label="__('Search')" :helper="__('Ledger name or code')" wire:model.live.debounce.400ms="search" />
        <x-form.select
            name="nature"
            :label="__('Nature')"
            :options="$natures"
            :placeholder="__('All natures')"
            keyed
            wire:model.live="nature"
        />
    </div>

    {{-- Shortcuts: one press shows a head (Current Liabilities, Fixed Assets)
         with every group and ledger under it; All shows the whole chart. --}}
    @if ($heads->isNotEmpty())
        <nav class="flex flex-col gap-2" aria-label="{{ __('Go to a head') }}" dusk="ledger-heads">
            <p class="t-overline text-ink-muted">{{ __('Go to') }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="$set('head', null)" aria-pressed="{{ $head === null ? 'true' : 'false' }}"
                    @class([
                        't-label border px-3 py-1.5 text-sm transition-colors',
                        'border-copper bg-copper text-ink-invert' => $head === null,
                        'border-line-strong text-ink hover:border-copper hover:text-copper-text' => $head !== null,
                    ])>{{ __('All') }}</button>
                @foreach ($heads as $h)
                    <button type="button" wire:key="head-{{ $h['id'] }}" wire:click="$set('head', {{ $h['id'] }})" aria-pressed="{{ $head === $h['id'] ? 'true' : 'false' }}"
                        @class([
                            't-label flex items-center gap-2 border px-3 py-1.5 text-sm transition-colors',
                            'border-copper bg-copper text-ink-invert' => $head === $h['id'],
                            'border-line-strong text-ink hover:border-copper hover:text-copper-text' => $head !== $h['id'] && $h['count'] > 0,
                            'border-line text-ink-muted hover:border-copper hover:text-copper-text' => $head !== $h['id'] && $h['count'] === 0,
                        ])>
                        {{ $h['name'] }}
                        <span @class(['t-num', 'text-ink-invert' => $head === $h['id'], 'text-ink-muted' => $head !== $h['id']])>{{ $h['count'] }}</span>
                    </button>
                @endforeach
            </div>
        </nav>
    @endif

    {{-- Group check (M10-61): what the school made itself, until the accountant confirms its Tally group. --}}
    @if ($groupCheck !== [])
        <section x-data="{ open: true }" class="flex flex-col gap-3 border-l-[3px] border-l-amber bg-surface-sunk p-4" aria-labelledby="group-check-heading">
            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div class="min-w-0">
                    <h2 id="group-check-heading" class="text-lg font-medium text-ink">
                        {{ trans_choice('{1}Group check: 1 to look at|[2,*]Group check: :count to look at', count($groupCheck), ['count' => count($groupCheck)]) }}
                    </h2>
                    <p class="pt-1 text-sm leading-6 text-ink-muted">{{ __('Ledgers and groups created by the school. Confirm each is under the right Tally group, or move it.') }}</p>
                </div>
                <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" class="t-label text-ink-muted transition-colors hover:text-copper">
                    <span x-show="open">{{ __('Hide') }}</span>
                    <span x-show="! open" x-cloak>{{ __('Show') }}</span>
                </button>
            </div>

            <div x-show="open" class="overflow-x-auto">
                <table class="w-full min-w-[40rem] border-collapse bg-surface text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Tally group') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Under') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($groupCheck as $item)
                            <tr wire:key="check-{{ $item['type'] }}-{{ $item['id'] }}" class="border-b border-line-soft last:border-0">
                                <td class="px-4 py-3 align-top" data-cell="identity">
                                    <span class="font-medium text-ink">{{ $item['name'] }}</span>
                                    <span class="t-overline block pt-0.5 text-ink-muted">{{ $item['type'] === 'group' ? __('Group') : __('Ledger') }}</span>
                                </td>
                                <td class="px-4 py-3 align-top text-ink" data-label="{{ __('Tally group') }}">
                                    {{ $item['tally'] }}
                                    @if ($item['suggested'])
                                        <span class="block pt-0.5 text-sm text-warning">{{ __('The name suggests :group', ['group' => $groups[$item['suggested']->id]['path'] ?? $item['suggested']->name]) }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 align-top text-sm text-ink-soft" data-label="{{ __('Under') }}">{{ $item['path'] }}</td>
                                <td class="px-4 py-3 align-top" data-cell="actions">
                                    <div class="flex flex-wrap items-center justify-end gap-x-5 gap-y-1">
                                        <button type="button" wire:click="confirmGroupCheck('{{ $item['type'] }}', {{ $item['id'] }})" wire:loading.attr="disabled" wire:target="confirmGroupCheck"
                                            class="t-label whitespace-nowrap text-copper-text transition-colors hover:text-copper">{{ __('Looks right') }}</button>
                                        @if ($item['type'] === 'group')
                                            <button type="button" wire:click="editGroup({{ $item['id'] }})" class="t-label whitespace-nowrap text-ink-muted transition-colors hover:text-copper">{{ __('Move') }}</button>
                                        @elseif ($item['suggested'])
                                            <button type="button" wire:click="moveToSuggested({{ $item['id'] }}, {{ $item['suggested']->id }})" class="t-label whitespace-nowrap text-ink-muted transition-colors hover:text-copper">{{ __('Move') }}</button>
                                        @else
                                            <button type="button" wire:click="edit({{ $item['id'] }})" class="t-label whitespace-nowrap text-ink-muted transition-colors hover:text-copper">{{ __('Move') }}</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <div class="flex flex-col gap-8" wire:loading.class="opacity-60" wire:target="search,nature,head">
        @forelse ($sections as $node)
            @php $group = $node['group']; @endphp
            <section wire:key="group-{{ $group->id }}" class="flex flex-col gap-3">
                <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2 border-b border-line pb-2">
                    <div class="min-w-0">
                        @if ($node['depth'] > 0)
                            <p class="t-overline truncate text-ink-muted">{{ \Illuminate\Support\Str::beforeLast($node['path'], ' › ') }}</p>
                        @endif
                        <h2 @class(['font-medium text-ink', 'text-xl' => $node['depth'] === 0, 'text-lg' => $node['depth'] > 0])>
                            {{ $group->name }}
                        </h2>
                    </div>
                    @if ($canManage)
                        <div class="flex flex-wrap gap-x-5 gap-y-1">
                            <button type="button" wire:click="startAdding({{ $group->id }})" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Add ledger here') }}</button>
                            <button type="button" wire:click="startAddingGroup({{ $group->id }})" class="t-label text-ink-muted transition-colors hover:text-copper">{{ __('Add group under') }}</button>
                            @unless ($group->is_primary)
                                <button type="button" wire:click="editGroup({{ $group->id }})" class="t-label text-ink-muted transition-colors hover:text-copper">{{ $group->is_system ? __('Rename') : __('Rename or move') }}</button>
                            @endunless
                        </div>
                    @endif
                </div>

                @if ($node['ledgers']->isEmpty())
                    @if ($node['depth'] > 0 && ! $filtering)
                        <p class="text-sm text-ink-muted">{{ __('No ledgers in this group yet.') }}</p>
                    @endif
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Ledger') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Type') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Closing Balance') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($node['ledgers'] as $ledger)
                                    @php $balance = $balances[$ledger->id] ?? '0.00'; @endphp
                                    <tr wire:key="ledger-{{ $ledger->id }}" class="u-row border-b border-line-soft last:border-0">
                                        <td class="px-4 py-3 align-top" data-cell="identity">
                                            <button type="button" wire:click="openStatement({{ $ledger->id }})"
                                                @class(['text-left font-medium underline-offset-4 hover:text-copper-text hover:underline', 'text-ink' => $ledger->is_active, 'text-ink-muted' => ! $ledger->is_active])>
                                                {{ $ledger->name }}
                                            </button>
                                            @php
                                                $isBank = $ledger->kind === 'bank';
                                                $subline = collect([$ledger->code, $isBank ? $ledger->bankName() : null, $isBank && $ledger->account_no ? __('A/c :no', ['no' => $ledger->account_no]) : null])->filter()->implode(' · ');
                                            @endphp
                                            @if ($subline !== '')
                                                <span class="t-num block text-sm text-ink-muted">
                                                    {{ $subline }}
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 align-top text-sm text-ink-soft" data-label="{{ __('Type') }}">{{ $kinds[$ledger->kind] ?? $ledger->kind }}</td>
                                        <td class="t-num px-4 py-3 text-right align-top whitespace-nowrap text-ink" data-label="{{ __('Closing Balance') }}">
                                            {{ LedgerBalanceService::drCr($balance, blankZero: true) }}
                                        </td>
                                        <td class="px-4 py-3 align-top" data-label="{{ __('State') }}">
                                            <span class="flex flex-wrap gap-1.5">
                                                @if ($ledger->is_active)
                                                    <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('Active') }}</span>
                                                @else
                                                    <span class="t-overline bg-warning-fill px-2 py-1 whitespace-nowrap text-warning">{{ __('Switched off') }}</span>
                                                @endif
                                                @if ($ledger->system_key)
                                                    <span class="t-overline bg-surface-sunk px-2 py-1 whitespace-nowrap text-ink-muted">{{ __('Built in') }}</span>
                                                @endif
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 align-top" data-cell="actions">
                                            <div class="flex items-center justify-end">
                                                <x-row-actions :actions="[
                                                    ['label' => __('Ledger Vouchers'), 'click' => 'openStatement('.$ledger->id.')'],
                                                    ['label' => __('Edit'), 'click' => 'edit('.$ledger->id.')', 'active' => $editing === $ledger->id, 'can' => 'accounts.settings'],
                                                    ($ledger->is_active && ! $master->maySwitchOff($ledger))
                                                        ? null
                                                        : ['label' => $ledger->is_active ? __('Switch off') : __('Switch on'), 'click' => 'toggleActive('.$ledger->id.')', 'can' => 'accounts.settings'],
                                                ]" />
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @empty
            <x-card :title="__('No ledger matches')" tone="raised" accent="stone" :lift="false">
                <p class="text-body leading-6 text-ink-soft">{{ __('No group or ledger matches this search.') }}</p>
            </x-card>
        @endforelse
    </div>

    {{-- ------------------------------------------------------ ledger form --}}
    @if ($editing !== null)
        <x-drawer wire:key="ledger-form-drawer" close="resetForm" :label="$editing ? __('Edit ledger') : __('Add ledger')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $editing ? __('Edit ledger') : __('Add ledger') }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $editingLedger?->name ?? __('New ledger') }}</h2>
                @if ($editingLedger?->system_key)
                    <p class="pt-1 text-sm text-ink-muted">{{ __('Predefined ledger — used in automatic postings. It can be renamed; its type stays.') }}</p>
                @endif
            </x-slot:header>

            <div class="flex flex-col gap-7">
                @if ($editing === 0)
                    <x-form.field name="form.name" :label="__('Name')" required :helper="__('e.g. SBI Current A/c, Electricity Charges. The group is suggested from the name.')" wire:model.live.debounce.400ms="form.name" autofocus />
                @else
                    <x-form.field name="form.name" :label="__('Name')" required :helper="__('e.g. SBI Current A/c, Electricity Charges')" wire:model="form.name" />
                @endif
                <div class="flex flex-col gap-2">
                    <x-form.select name="form.account_group_id" :label="__('Under')" :options="$groupOptions" keyed required
                        :placeholder="__('Choose a group')" :helper="$groupFromHint ? __('Suggested from the name.') : __('Cash under Cash-in-Hand, banks under Bank Accounts.')"
                        wire:model="form.account_group_id" />
                    @if ($suggestedGroup)
                        <p class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm text-ink-muted" wire:key="suggested-{{ $suggestedGroup->id }}">
                            <span>{{ __('The name suggests :group', ['group' => $groupOptions[(string) $suggestedGroup->id] ?? $suggestedGroup->name]) }}</span>
                            <button type="button" wire:click="useSuggestedGroup" wire:loading.attr="disabled" wire:target="useSuggestedGroup" class="t-label text-copper-text transition-colors hover:text-copper">{{ __('Use it') }}</button>
                        </p>
                    @endif
                </div>
                <x-form.field name="form.code" :label="__('Code')" :helper="__('Optional')" wire:model="form.code" />
                <x-form.radio-group name="form.kind" :label="__('Type')" :options="$kinds" required
                    :helper="__('Party: a Sundry Creditor or Sundry Debtor, maintained bill-wise.')"
                    wire:model.live="form.kind" />

                @if ($form['kind'] === 'bank')
                    <fieldset class="flex flex-col gap-7 border-l-[3px] border-l-amber bg-surface-sunk p-4">
                        <legend class="t-overline px-1 text-copper-text">{{ __('Bank details') }}</legend>
                        <x-form.select lookup="bank" name="form.bank_code" :label="__('Bank')" :options="$banks" :placeholder="__('Select bank')" wire:model="form.bank_code" />
                        <x-form.field name="form.account_no" :label="__('Account number')" wire:model="form.account_no" />
                        <x-form.field name="form.ifsc" :label="__('IFSC')" :helper="__('11 characters — SBIN0001234')" wire:model="form.ifsc" />
                        <x-form.field name="form.branch" :label="__('Branch')" wire:model="form.branch" />
                    </fieldset>
                @endif

                @if (! $editingLedger || $master->maySwitchOff($editingLedger))
                    <x-form.checkbox name="form.is_active" :label="__('Active')" :helper="__('Untick to stop it in new vouchers. Past vouchers stay in every report.')" wire:model="form.is_active" />
                @endif
                @error('form.is_active') <p class="font-mono text-sm text-error">{{ $message }}</p> @enderror
            </div>

            <x-slot:footer>
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ $editing ? __('Save ledger') : __('Add ledger') }}</x-button>
                <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                {{-- Remove is its own red button at the far end, never in the row menu. --}}
                @if ($editingLedger && ! $editingLedger->system_key)
                    <div class="ml-auto">
                        <x-button variant="ghost-danger" wire:click="confirmRemove({{ $editingLedger->id }})">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg>
                            {{ __('Remove ledger') }}
                        </x-button>
                    </div>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------------- group form --}}
    @if ($editingGroup !== null)
        @php $groupBeingEdited = $editingGroup ? ($groups[$editingGroup]['group'] ?? null) : null; @endphp
        <x-drawer wire:key="group-form-drawer" close="closeGroup" :label="$editingGroup ? __('Rename group') : __('Add group')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $editingGroup ? __('Rename group') : __('Add group') }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $groupBeingEdited?->name ?? __('New group') }}</h2>
            </x-slot:header>

            <div class="flex flex-col gap-7">
                @if ($editingGroup && $groupBeingEdited && ! $groupBeingEdited->is_system)
                    @php
                        $sameNature = collect($groupOptions)
                            ->filter(fn ($path, $id) => ($groups[$id]['group']->nature ?? null) === $groupBeingEdited->nature && (int) $id !== $groupBeingEdited->id)
                            ->all();
                    @endphp
                    <x-form.select name="groupForm.parent_id" :label="__('Under')" :options="$sameNature" keyed required
                        :placeholder="__('Choose a group')" :helper="__('Only groups of the same nature are listed.')"
                        wire:model="groupForm.parent_id" />
                @elseif ($editingGroup)
                    <p class="text-sm leading-6 text-ink-muted">{{ __('Under :path. Only the name can change.', ['path' => $groups[$editingGroup]['path'] ?? '']) }}</p>
                @else
                    <x-form.select name="groupForm.parent_id" :label="__('Under')" :options="$groupOptions" keyed required
                        :placeholder="__('Choose a group')" :helper="__('The nature is taken from this group.')"
                        wire:model="groupForm.parent_id" />
                @endif
                <x-form.field name="groupForm.name" :label="__('Name')" required :helper="__('e.g. Hostel Expenses, Canteen Income')" wire:model="groupForm.name" />
            </div>

            <x-slot:footer>
                <x-button wire:click="saveGroup" wire:loading.attr="disabled" wire:target="saveGroup">{{ $editingGroup ? __('Save group') : __('Add group') }}</x-button>
                <x-button variant="ghost" wire:click="closeGroup">{{ __('Cancel') }}</x-button>
                @if ($groupBeingEdited && ! $groupBeingEdited->is_system)
                    <div class="ml-auto">
                        <x-button variant="ghost-danger" wire:click="$set('confirmingGroupRemove', {{ $groupBeingEdited->id }})">{{ __('Remove group') }}</x-button>
                    </div>
                @endif
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- -------------------------------------------------------- statement --}}
    @if ($statementLedger && $statement)
        @php
            $rows = $statement['lines']->items();
            $statementSearching = trim($statementSearch) !== '';
            $d = fn (string $day) => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y');
        @endphp
        <x-drawer wire:key="statement-drawer" close="closeStatement" :label="__('Ledger Vouchers: :name', ['name' => $statementLedger->name])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Ledger Vouchers') }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $statementLedger->name }}</h2>
                <p class="t-num pt-1 text-sm text-ink-muted">{{ $statementLedger->group?->name }} · {{ $d($statementRangeFrom) }} – {{ $d($statementRangeTo) }}</p>
            </x-slot:header>

            @include('livewire.accounts.partials.statement-period', ['from' => $statementRangeFrom, 'to' => $statementRangeTo])

            <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="border-l-[3px] border-l-stone bg-surface-sunk px-4 py-3">
                    <dt class="t-overline text-ink-muted">{{ __('Opening Balance') }}</dt>
                    <dd class="t-num pt-1 text-lg text-ink">{{ $drcr($statement['opening']) }}</dd>
                </div>
                <div class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3">
                    <dt class="t-overline text-ink-muted">{{ __('Closing Balance') }}</dt>
                    <dd class="t-num pt-1 text-lg text-ink">{{ $drcr($statement['closing']) }}</dd>
                </div>
            </dl>

            @if ($statementSearching && $statement['total'] > 0)
                <p class="t-label text-ink-muted" role="status">
                    {{ __('Filtered: :count of :total entries. Opening and closing are for all entries.', ['count' => $statement['lines']->total(), 'total' => $statement['total']]) }}
                </p>
            @endif

            @if ($statement['total'] === 0)
                <p class="border-l-[3px] border-l-stone bg-surface-sunk px-4 py-3 text-body leading-6 text-ink-soft">{{ __('No vouchers for this ledger from :from to :to.', ['from' => $d($statementRangeFrom), 'to' => $d($statementRangeTo)]) }}</p>
            @elseif ($rows === [])
                <p class="border-l-[3px] border-l-stone bg-surface-sunk px-4 py-3 text-body leading-6 text-ink-soft">{{ __('No entries match ":term".', ['term' => trim($statementSearch)]) }}</p>
            @else
                <div class="overflow-x-auto" wire:loading.class="opacity-60" wire:target="statementSearch, statementFrom, statementTo, statementQuick, gotoPage, nextPage, previousPage">
                    <table class="w-full min-w-[34rem] border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Vch No.') }}</th>
                                <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Debit') }}</th>
                                <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Credit') }}</th>
                                <th class="t-overline px-3 py-3 text-right font-medium text-ink-muted">{{ __('Balance') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @php $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(collect($rows)->pluck('voucher_id')); @endphp
                            @foreach ($rows as $i => $row)
                                <tr wire:key="st-{{ $row['voucher_id'] }}-{{ $i }}" class="border-b border-line-soft last:border-0">
                                    <td class="t-num px-3 py-2.5 align-top whitespace-nowrap text-ink-soft" data-cell="identity">{{ $d($row['date']) }}</td>
                                    <td class="px-3 py-2.5 align-top" data-label="{{ __('Vch No.') }}">
                                        <span class="t-num text-ink">{{ $row['number'] }}</span>
                                        @if ($row['status'] === 'cancelled')
                                            <span class="t-overline ml-1 bg-warning-fill px-1.5 py-0.5 text-warning">{{ __('Cancelled') }}</span>
                                        @endif
                                        <x-fee-student-badge :student="$feeStudents[$row['voucher_id']] ?? null" />
                                        @if ($row['narration'])
                                            <span class="block text-sm text-ink-muted">{{ $row['narration'] }}</span>
                                        @endif
                                    </td>
                                    <td class="t-num px-3 py-2.5 text-right align-top whitespace-nowrap" data-label="{{ __('Debit') }}">{{ bccomp($row['debit'], '0', 2) ? $amt($row['debit']) : '' }}</td>
                                    <td class="t-num px-3 py-2.5 text-right align-top whitespace-nowrap" data-label="{{ __('Credit') }}">{{ bccomp($row['credit'], '0', 2) ? $amt($row['credit']) : '' }}</td>
                                    <td class="t-num px-3 py-2.5 text-right align-top whitespace-nowrap text-ink" data-label="{{ __('Balance') }}">{{ $drcr($row['balance']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($statement['lines']->hasPages())
                    <div class="border-t border-line-soft pt-5">{{ $statement['lines']->links() }}</div>
                @endif
            @endif
        </x-drawer>
    @endif

    @if ($confirming)
        <x-confirm
            :title="__('Remove :name?', ['name' => $confirming->name])"
            :body="__(':name will be removed from the Chart of Accounts. Refused while it has any voucher or a payment mode posts to it.', ['name' => $confirming->name])"
            :confirm="__('Remove ledger')"
            action="remove"
            cancel="$set('confirmingRemove', null)"
            wire:key="confirm-ledger-{{ $confirming->id }}"
        />
    @endif

    @if ($confirmingGroup)
        <x-confirm
            :title="__('Remove :name?', ['name' => $confirmingGroup->name])"
            :body="__('The group :name will be removed. This is refused while it still holds ledgers or groups.', ['name' => $confirmingGroup->name])"
            :confirm="__('Remove group')"
            action="removeGroup"
            cancel="$set('confirmingGroupRemove', null)"
            wire:key="confirm-group-{{ $confirmingGroup->id }}"
        />
    @endif
</div>
