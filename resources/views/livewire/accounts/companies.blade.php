{{--
 | Accounts › Setup › Companies (multi-company plan §3.1, §4.1, §5, §6).
 | The list of companies with their badges, the add / edit drawer, and the
 | school's own multi-company settings below.
--}}
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Companies')"
        :subtitle="__('Each company keeps its own books: ledgers, cash, bank, voucher numbers and financial years. A student’s fees go into the books of their company.')"
    >
        <x-slot:actions>
            <x-button wire:click="add" wire:loading.attr="disabled" wire:target="add" dusk="add-company">{{ __('Add company') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($unmapped > 0)
        <p class="border-l-[3px] border-l-amber bg-surface-sunk px-4 py-3 text-body leading-6 text-ink-soft" role="status" dusk="unmapped-warning">
            {{ trans_choice('{1}1 student has no company yet, so their fees go into the default company. Map their board or fee chart below.|[2,*]:count students have no company yet, so their fees go into the default company. Map their board or fee chart below.', $unmapped, ['count' => $unmapped]) }}
        </p>
    @endif

    {{-- ---------------------------------------------------------- the list --}}
    <div class="overflow-x-auto border border-line-soft bg-surface-raised">
        <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
            <thead>
                <tr class="bg-surface-sunk text-left">
                    <th class="t-overline px-5 py-3 font-medium text-ink-muted">{{ __('Company') }}</th>
                    <th class="t-overline px-5 py-3 font-medium text-ink-muted">{{ __('Kind') }}</th>
                    <th class="t-overline px-5 py-3 text-right font-medium text-ink-muted">{{ __('Vouchers') }}</th>
                    <th class="t-overline px-5 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                    <th class="px-5 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($companies as $company)
                    <tr wire:key="company-{{ $company->id }}" class="border-b border-line-soft last:border-0" dusk="company-row-{{ $company->id }}">
                        <td class="px-5 py-3 align-top" data-cell="identity">
                            <span class="font-medium text-ink">{{ $company->name }}</span>
                            <span class="t-num block pt-1 text-sm text-ink-muted">{{ $company->short_name }}</span>
                            {{-- The default company was named from the school code; a bare number
                                 or the full name reads badly on the chip. Only a hint - nothing changes. --}}
                            @if (preg_match('/^\d*$/', trim((string) $company->short_name)) || trim((string) $company->short_name) === trim((string) $company->name))
                                <span class="block pt-1 text-sm text-copper-text" dusk="short-name-hint">{{ __('Give it a short name people know, like “SJ CBSE” — it shows on the company chip.') }}</span>
                            @endif
                        </td>
                        <td class="px-5 py-3 align-top text-ink-soft" data-label="{{ __('Kind') }}">{{ $kinds[$company->kind_code] ?? '—' }}</td>
                        <td class="t-num px-5 py-3 text-right align-top" data-label="{{ __('Vouchers') }}">{{ number_format($vouchers[$company->id] ?? 0) }}</td>
                        <td class="px-5 py-3 align-top" data-label="{{ __('Status') }}">
                            <div class="flex flex-wrap gap-2">
                                @if ($company->is_default)
                                    <span class="t-overline bg-copper px-2 py-1 text-ink-invert">{{ __('Default') }}</span>
                                @endif
                                @if ($company->is_active)
                                    <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Active') }}</span>
                                @else
                                    <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Switched off') }}</span>
                                @endif
                            </div>
                        </td>
                        <td class="px-5 py-2 align-top" data-label="{{ __('Actions') }}">
                            <div class="flex flex-wrap justify-end gap-2">
                                <x-button variant="ghost" size="sm" wire:click="edit({{ $company->id }})" wire:loading.attr="disabled">{{ __('Edit') }}</x-button>
                                @if (! $company->is_default && $company->is_active)
                                    <x-button variant="ghost" size="sm" wire:click="ask('default', {{ $company->id }})">{{ __('Make default') }}</x-button>
                                    <x-button variant="ghost-danger" size="sm" wire:click="ask('deactivate', {{ $company->id }})">{{ __('Switch off') }}</x-button>
                                @elseif (! $company->is_active)
                                    <x-button variant="ghost" size="sm" wire:click="ask('activate', {{ $company->id }})">{{ __('Switch on') }}</x-button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- ------------------------------------------------- school settings --}}
    <x-card :title="__('School settings for Accounts')" tone="raised" accent="amber" :lift="false">
        <form wire:submit="saveSettings" class="flex flex-col gap-8">
            <x-form.radio-group
                name="settings.by"
                :label="__('Student’s school decided by')"
                :options="['board' => __('Board'), 'fee_chart' => __('Fee chart'), 'manual' => __('By hand, on each student')]"
                :helper="__('Which company a student’s fees go into.')"
                wire:model.live="settings.by"
            />

            @if ($settings['by'] === 'board')
                <div class="flex flex-col gap-3">
                    <p class="t-overline text-ink-muted">{{ __('Each board → company') }}</p>
                    @forelse ($boards as $boardId => $boardName)
                        <div wire:key="board-{{ $boardId }}" class="grid grid-cols-1 items-end gap-2 border-b border-line-soft pb-3 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)] sm:gap-6">
                            <span class="text-body text-ink">{{ $boardName }}</span>
                            <x-form.select name="boardMap.{{ $boardId }}" :label="__('Company for :board', ['board' => $boardName])" hide-label
                                :options="$companyOptions" :keyed="true" :placeholder="__('No company (default)')" wire:model="boardMap.{{ $boardId }}" />
                        </div>
                    @empty
                        <p class="text-body text-ink-muted">{{ __('No board is set for the school yet. Add them on Settings → School details.') }}</p>
                    @endforelse
                </div>
            @elseif ($settings['by'] === 'fee_chart')
                <div class="flex flex-col gap-3">
                    <p class="t-overline text-ink-muted">{{ __('Each fee chart → company') }}</p>
                    @forelse ($charts as $chartId => $chartName)
                        <div wire:key="chart-{{ $chartId }}" class="grid grid-cols-1 items-end gap-2 border-b border-line-soft pb-3 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)] sm:gap-6">
                            <span class="text-body text-ink">{{ $chartName }}</span>
                            <x-form.select name="chartMap.{{ $chartId }}" :label="__('Company for :chart', ['chart' => $chartName])" hide-label
                                :options="$companyOptions" :keyed="true" :placeholder="__('No company (default)')" wire:model="chartMap.{{ $chartId }}" />
                        </div>
                    @empty
                        <p class="text-body text-ink-muted">{{ __('No fee chart yet. Make them on Fees → Fee charts.') }}</p>
                    @endforelse
                </div>
            @else
                <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-body leading-6 text-ink-soft">
                    {{ __('Pick the company on each student’s form. A student with none goes into the default company.') }}
                </p>
            @endif
            @error('settings.by') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
            @error('settings.boards') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
            @error('settings.charts') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror

            <div class="grid grid-cols-1 gap-8 md:grid-cols-2">
                <x-form.radio-group
                    name="settings.board_rule"
                    :label="__('When a student’s board changes')"
                    :options="['forward' => __('New receipts go to the new company'), 'move' => __('Move this session’s receipts too')]"
                    :helper="__('The usual choice. You can still pick the other one when you change a student.')"
                    wire:model="settings.board_rule"
                />
                <x-form.radio-group
                    name="settings.cashier_scope"
                    :label="__('Cashier collects for')"
                    :options="['all' => __('All students'), 'own' => __('Only their companies’ students')]"
                    :helper="__('Only theirs: for schools with a separate fee counter for each company.')"
                    wire:model="settings.cashier_scope"
                />
            </div>

            <div>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="saveSettings" dusk="save-settings">
                    <span wire:loading.remove wire:target="saveSettings">{{ __('Save settings') }}</span>
                    <span wire:loading wire:target="saveSettings">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </form>
    </x-card>

    {{-- ------------------------------------------------------- the drawer --}}
    @if ($drawer === 'form')
        <x-drawer wire:key="companies-drawer" close="close" :label="$companyId ? __('Edit company') : __('Add company')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Company') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $companyId ? ($editing?->name ?? __('Edit company')) : __('Add company') }}</h2>
            </x-slot:header>

            <form wire:submit="saveCompany" id="company-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Name')">
                    <x-form.field name="form.name" :label="__('Name')" wire:model="form.name" required autofocus />
                    <x-form.field name="form.short_name" :label="__('Short name')" wire:model="form.short_name"
                        :helper="__('Shown on the chip at the top of Accounts. Blank: the name.')" />
                    <x-form.select name="form.kind_code" :label="__('Kind')" :options="$kinds" wire:model="form.kind_code" />
                    <x-form.date name="form.books_from" range="any" :value="($form['books_from'] ?? '') ?: null" :label="__('Books from')" wire:model="form.books_from" />
                </x-fieldset>

                <x-fieldset :title="__('Contact')">
                    <x-form.textarea name="form.address" :label="__('Address')" rows="2" wire:model="form.address" />
                    <div class="flex flex-col gap-7">
                        <x-form.phone name="form.phone" :label="__('Phone')" wire:model="form.phone" />
                        <x-form.field name="form.email" type="email" :label="__('Email')" wire:model="form.email" />
                    </div>
                </x-fieldset>

                <x-fieldset :title="__('Registration')" :note="__('PAN, 12A and 80G print on donation receipts when the company uses its own letterhead.')">
                    <x-form.field name="form.pan" :label="__('PAN')" wire:model="form.pan" maxlength="10" />
                    <x-form.field name="form.registration_no" :label="__('Registration no.')" wire:model="form.registration_no" />
                    <x-form.field name="form.reg_12a" :label="__('12A registration')" wire:model="form.reg_12a" />
                    <x-form.field name="form.reg_80g" :label="__('80G registration')" wire:model="form.reg_80g" />
                </x-fieldset>

                <x-fieldset :title="__('Receipts and letterhead')" :columns="1">
                    <x-form.radio-group name="form.receipt_series" :label="__('Receipt numbers')"
                        :options="['shared' => __('Same series as the school'), 'own' => __('Own series')]"
                        :helper="__('A change applies from the next session; receipts already made keep their numbers.')"
                        wire:model.live="form.receipt_series" />
                    @if (($form['receipt_series'] ?? '') === 'own')
                        <div class="max-w-xs">
                            <x-form.field name="form.receipt_prefix" :label="__('Receipt prefix')" wire:model="form.receipt_prefix" maxlength="10"
                                :helper="__('Like CB/ or RB/.')" required />
                        </div>
                    @endif
                    <x-form.checkbox name="form.own_letterhead" :label="__('Print receipts with this company’s own letterhead')"
                        :helper="__('Off: the school’s letterhead.')" wire:model="form.own_letterhead" />

                    <div class="flex flex-col gap-3">
                        <span class="t-overline text-ink-muted">{{ __('Logo') }}</span>
                        <div class="flex flex-wrap items-start gap-5">
                            <div class="grid h-24 w-24 place-items-center border border-line bg-surface-sunk">
                                @if ($logo)
                                    <img src="{{ $logo->temporaryUrl() }}" alt="{{ __('Selected logo') }}" class="max-h-20 max-w-20 object-contain">
                                @elseif ($editingLogo)
                                    <img src="{{ $editingLogo }}" alt="{{ __('Logo') }}" class="max-h-20 max-w-20 object-contain">
                                @else
                                    <span class="t-overline px-2 text-center text-ink-muted">{{ __('No logo') }}</span>
                                @endif
                            </div>
                            <div class="flex min-w-0 flex-col gap-2">
                                <input type="file" wire:model="logo" accept=".jpg,.jpeg,.png,.webp"
                                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize" />
                                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="logo">{{ __('Reading file…') }}</p>
                                @error('logo') <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>
                </x-fieldset>

                @if (! $companyId)
                    <x-fieldset :title="__('Chart of accounts')" :columns="1">
                        <x-form.radio-group name="form.chart" :label="__('Start the books with')"
                            :options="['school' => __('The school chart (recommended)'), 'tally' => __('Only Tally’s 28 groups')]"
                            :helper="__('Cannot be changed later. Opening balances go in on Accounts → Opening balances.')"
                            wire:model="form.chart" />
                    </x-fieldset>
                @endif
            </form>

            <x-slot:footer>
                <x-button type="submit" form="company-form" wire:loading.attr="disabled" wire:target="saveCompany,logo" dusk="save-company">
                    <span wire:loading.remove wire:target="saveCompany">{{ $companyId ? __('Save company') : __('Add company') }}</span>
                    <span wire:loading wire:target="saveCompany">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($asking && $askingCompany)
        <x-confirm
            :title="match ($asking) {
                'default' => __('Make :name the default company?', ['name' => $askingCompany->name]),
                'deactivate' => __('Switch :name off?', ['name' => $askingCompany->name]),
                default => __('Switch :name on?', ['name' => $askingCompany->name]),
            }"
            :body="match ($asking) {
                'default' => __('Anything that does not name a company — staff salary, store, students with no company — will go into :name from now on. Entries already made stay where they are.', ['name' => $askingCompany->name]),
                'deactivate' => __('Its books and its :count vouchers stay. No new voucher or receipt can go into it, and its students’ fees go into the default company.', ['count' => number_format($vouchers[$askingCompany->id] ?? 0)]),
                default => __('Its students’ fees go into it again, and it can be opened in Accounts.'),
            }"
            :confirm="match ($asking) {
                'default' => __('Make default'),
                'deactivate' => __('Switch off'),
                default => __('Switch on'),
            }"
            :variant="$asking === 'deactivate' ? 'danger' : 'primary'"
            action="confirmAsk"
            cancel="cancelAsk"
        />
    @endif
</div>
