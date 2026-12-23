<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\FixedAsset;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\FixedAssetService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The fixed asset register and depreciation (M10-33).
 *
 * The register for a financial year - cost, depreciation, written-down value
 * per asset and per ledger - with an asset's form in the side panel, and the
 * year's depreciation run: preview first, then one journal dated 31 March.
 * Thin (ADR-002): FixedAssetService works out and posts everything.
 */
class FixedAssets extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    #[Url(as: 'year')]
    public ?int $yearId = null;

    #[Url(except: '')]
    public string $search = '';

    /** 'form' (add / edit) or 'run' (depreciation preview). Null = closed. */
    public ?string $drawer = null;

    public ?int $assetId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $confirmingRemove = false;

    public bool $confirmingRun = false;

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.assets'), 403);

        $current = app(FinancialYearService::class)->current();
        if ($this->yearId === null || ! FinancialYear::query()->whereKey($this->yearId)->exists()) {
            $this->yearId = $current->id;
        }
    }

    public function startAdding(): void
    {
        $this->authorizeEdit();
        $this->resetPanel();
        $this->drawer = 'form';
        $cash = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderByRaw("system_key = 'bank' DESC")->orderBy('id')->value('id');
        $this->form = [
            'asset_tag' => '', 'name' => '', 'ledger_id' => '', 'location' => '',
            'purchased_on' => app(AccountsSessionWindow::class)->defaultDate(), 'cost_amount' => '', 'method' => FixedAsset::WDV,
            'rate_percent' => '', 'opening_depreciation' => '', 'disposed_on' => '', 'disposal_amount' => '',
            'notes' => '', 'post_purchase' => false, 'through_ledger_id' => $cash ? (string) $cash : '',
        ];
    }

    public function edit(int $id): void
    {
        $this->authorizeEdit();
        $asset = FixedAsset::query()->find($id);
        if ($asset === null) {
            return;
        }

        $this->resetPanel();
        $this->drawer = 'form';
        $this->assetId = $asset->id;
        $trim = fn (?string $v) => $v === null ? '' : rtrim(rtrim($v, '0'), '.');
        $this->form = [
            'asset_tag' => $asset->asset_tag, 'name' => $asset->name, 'ledger_id' => (string) $asset->ledger_id,
            'location' => (string) $asset->location, 'purchased_on' => $asset->purchased_on->toDateString(),
            'cost_amount' => $asset->cost_amount, 'method' => $asset->method, 'rate_percent' => $trim($asset->rate_percent),
            'opening_depreciation' => bccomp($asset->opening_depreciation, '0', 2) > 0 ? $asset->opening_depreciation : '',
            'disposed_on' => (string) $asset->disposed_on?->toDateString(), 'disposal_amount' => (string) $asset->disposal_amount,
            'notes' => (string) $asset->notes, 'post_purchase' => false, 'through_ledger_id' => '',
        ];
    }

    /** A new asset on a ledger with a default rate starts with that rate. */
    public function updatedFormLedgerId(): void
    {
        if ($this->assetId === null && trim((string) ($this->form['rate_percent'] ?? '')) === '' && is_numeric($this->form['ledger_id'] ?? null)) {
            $rate = app(FixedAssetService::class)->defaultRate((int) $this->form['ledger_id']);
            if ($rate !== null) {
                $this->form['rate_percent'] = rtrim(rtrim($rate, '0'), '.');
            }
        }
    }

    public function save(): void
    {
        abort_unless(Gate::allows($this->assetId ? 'accounts.assets:edit' : 'accounts.assets:add'), 403);

        $rules = [];
        foreach (FixedAssetService::rules() as $field => $rule) {
            $rules['form.'.$field] = array_map(fn ($r) => is_string($r) ? preg_replace('/^(required_if|after_or_equal):(\w+)/', '$1:form.$2', $r) : $r, $rule);
        }

        $data = $this->validate($rules, [
            'form.cost_amount.gt' => __('The cost must be more than zero.'),
            'form.through_ledger_id.required_if' => __('Choose where the purchase was paid from.'),
        ], [
            'form.asset_tag' => __('tag'), 'form.ledger_id' => __('asset ledger'), 'form.purchased_on' => __('purchase date'),
            'form.cost_amount' => __('cost'), 'form.rate_percent' => __('rate'), 'form.disposed_on' => __('disposal date'),
        ])['form'];

        $existing = $this->assetId ? FixedAsset::query()->find($this->assetId) : null;

        try {
            // Booking the purchase posts a voucher on the purchase date: a
            // voucher typed here, so that date falls inside the top-bar
            // session. A register-only asset may be years old.
            if ($existing === null && ! empty($data['post_purchase'])) {
                app(AccountsSessionWindow::class)->assertContains((string) $data['purchased_on'], 'purchased_on');
            }

            $asset = app(FixedAssetService::class)->save($data, auth()->user(), $existing);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal);

            return;
        }

        $this->toast($existing ? __(':tag saved.', ['tag' => $asset->asset_tag]) : __(':tag added to the register.', ['tag' => $asset->asset_tag]));
        $this->close();
    }

    public function confirmRemove(): void
    {
        $this->authorizeEdit();
        $this->confirmingRemove = $this->assetId !== null;
    }

    public function cancelRemove(): void
    {
        $this->confirmingRemove = false;
    }

    public function remove(): void
    {
        abort_unless(Gate::allows('accounts.assets:delete'), 403);
        $asset = $this->assetId ? FixedAsset::query()->find($this->assetId) : null;
        $this->confirmingRemove = false;

        if ($asset === null) {
            return;
        }

        try {
            app(FixedAssetService::class)->remove($asset);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':tag removed from the register.', ['tag' => $asset->asset_tag]));
        $this->close();
    }

    public function startRun(): void
    {
        abort_unless(Gate::allows('accounts.assets:edit'), 403);
        $this->resetPanel();
        $this->drawer = 'run';
    }

    public function askRun(): void
    {
        abort_unless(Gate::allows('accounts.assets:edit'), 403);
        $this->confirmingRun = true;
    }

    public function cancelRun(): void
    {
        $this->confirmingRun = false;
    }

    public function runDepreciation(): void
    {
        abort_unless(Gate::allows('accounts.assets:edit'), 403);
        $this->confirmingRun = false;

        try {
            $voucher = app(FixedAssetService::class)->run($this->year(), auth()->user());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__('Depreciation posted: :number · :amount', ['number' => $voucher->number, 'amount' => Money::rupees((float) $voucher->total_amount)]));
        $this->close();
    }

    public function close(): void
    {
        $this->resetPanel();
        $this->drawer = null;
    }

    private function resetPanel(): void
    {
        $this->assetId = null;
        $this->form = [];
        $this->confirmingRemove = false;
        $this->confirmingRun = false;
        $this->resetValidation();
    }

    private function refuse(DomainRefusal $refusal): void
    {
        if ($refusal->field !== null && array_key_exists($refusal->field, $this->form)) {
            $this->addError('form.'.$refusal->field, $refusal->getMessage());
        } else {
            $this->toastError($refusal->getMessage());
        }
    }

    private function authorizeEdit(): void
    {
        abort_unless(Gate::allows('accounts.assets:edit'), 403);
    }

    private function year(): FinancialYear
    {
        return FinancialYear::query()->findOrFail($this->yearId);
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(FixedAssetService::class);
        $year = $this->year();
        $register = $service->register($year);

        $register['rows'] = $service->matching($register['rows'], $this->search);

        $assetLedgers = $this->drawer === 'form' ? $service->assetLedgers()->pluck('name', 'id')->all() : [];

        return view('livewire.accounts.fixed-assets', [
            'year' => $year,
            'years' => FinancialYear::query()->orderByDesc('starts_on')->pluck('name', 'id')->all(),
            'register' => $register,
            'journal' => $service->journalFor($year),
            'preview' => $this->drawer === 'run' ? $service->preview($year) : [],
            'assetLedgers' => $assetLedgers,
            'moneyLedgers' => $this->drawer === 'form' && $this->assetId === null ? Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('name')->pluck('name', 'id')->all() : [],
            'editing' => $this->assetId ? FixedAsset::query()->find($this->assetId) : null,
            'canEdit' => Gate::allows('accounts.assets:edit'),
            'canAdd' => Gate::allows('accounts.assets:add'),
            'canRemove' => Gate::allows('accounts.assets:delete'),
        ]);
    }
}
