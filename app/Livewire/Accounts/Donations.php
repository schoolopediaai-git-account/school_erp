<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Donation;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\DonationService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Donations (M10-27): record one - donor, PAN, purpose, 80G - and print its
 * receipt. Thin (ADR-002): DonationService posts the receipt voucher and
 * takes the receipt number.
 */
class Donations extends Component
{
    use InteractsWithToasts, WithPagination;
    use UsesAccountsCompany;

    #[Url(except: '')]
    public string $search = '';

    public bool $adding = false;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $cancellingId = null;

    public string $cancelReason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.donations'), 403);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function startAdding(): void
    {
        abort_unless(Gate::allows('accounts.donations:add'), 403);

        $service = app(DonationService::class);
        $this->resetValidation();
        $this->adding = true;
        $this->form = [
            'date' => app(AccountsSessionWindow::class)->defaultDate(),
            'donor_name' => '', 'donor_pan' => '', 'donor_address' => '', 'purpose' => '',
            'amount' => '',
            'ledger_id' => (string) ($service->creditLedgers()->first()->id ?? ''),
            'through_id' => (string) (Ledger::query()->active()->where('system_key', 'cash')->value('id') ?? ''),
            'reference' => '',
            'is_80g' => false,
            'registration_80g' => '',
        ];
    }

    public function close(): void
    {
        $this->adding = false;
        $this->form = [];
        $this->resetValidation();
    }

    public function save(): void
    {
        abort_unless(Gate::allows('accounts.donations:add'), 403);

        $rules = [];
        foreach (DonationService::rules() as $field => $rule) {
            $rules['form.'.$field] = array_map(fn ($r) => is_string($r) ? preg_replace('/^required_if:(\w+)/', 'required_if:form.$1', $r) : $r, $rule);
        }

        $data = $this->validate($rules, [
            'form.donor_pan.regex' => __('A PAN is 10 characters: five letters, four digits, one letter (ABCDE1234F).'),
            'form.registration_80g.required_if' => __('Type the school’s 80G registration number for an 80G receipt.'),
            'form.amount.gt' => __('The amount must be more than zero.'),
        ], [
            'form.donor_name' => __('donor’s name'), 'form.ledger_id' => __('ledger'), 'form.through_id' => __('account'),
        ])['form'];

        try {
            // Typed by a person: the date falls inside the top-bar session.
            app(AccountsSessionWindow::class)->assertContains((string) $data['date']);

            $donation = app(DonationService::class)->record($data, auth()->user());
        } catch (DomainRefusal $refusal) {
            $field = $refusal->field === 'voucher_date' ? 'date' : $refusal->field;
            $field !== null && array_key_exists($field, $this->form)
                ? $this->addError('form.'.$field, $refusal->getMessage())
                : $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':no recorded · :amount', ['no' => $donation->receipt_no, 'amount' => Money::rupees((float) $donation->voucher?->total_amount)]));
        $this->close();
    }

    public function askCancel(int $id): void
    {
        abort_unless(Gate::allows('accounts.approve'), 403);
        $this->cancellingId = $id;
        $this->cancelReason = '';
        $this->resetValidation();
    }

    public function keepDonation(): void
    {
        $this->cancellingId = null;
    }

    public function cancelDonation(): void
    {
        abort_unless(Gate::allows('accounts.approve'), 403);
        $donation = $this->cancellingId ? Donation::query()->with('voucher')->find($this->cancellingId) : null;
        if ($donation === null) {
            return;
        }

        $this->validate(['cancelReason' => ['required', 'string', 'max:200']], [], ['cancelReason' => __('reason')]);

        try {
            app(DonationService::class)->cancel($donation, $this->cancelReason, auth()->user());
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancellingId = null;
        $this->toast(__(':no cancelled.', ['no' => $donation->receipt_no]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $donations = app(DonationService::class)->listQuery($this->search)->paginate(25);

        $cancelling = $this->cancellingId ? Donation::query()->with('voucher')->find($this->cancellingId) : null;

        return view('livewire.accounts.donations', [
            'donations' => $donations,
            'creditLedgers' => $this->adding ? app(DonationService::class)->creditLedgers()->pluck('name', 'id')->all() : [],
            'moneyLedgers' => $this->adding ? Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('kind')->orderBy('name')->pluck('name', 'id')->all() : [],
            'cancelling' => $cancelling,
            'canCancel' => Gate::allows('accounts.approve'),
            'posted' => Voucher::POSTED,
        ]);
    }
}
