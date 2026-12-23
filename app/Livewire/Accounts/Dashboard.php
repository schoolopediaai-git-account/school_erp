<?php

namespace App\Livewire\Accounts;

use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\DayBookService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The accounts front page (M10-35).
 *
 * Cash-in-Hand and Bank Accounts balances today (Dr / Cr), this month's
 * income against its expenses, vouchers pending approval - and the four
 * voucher buttons (Receipt, Payment, Contra, Journal) into Voucher entry.
 */
class Dashboard extends Component
{
    use UsesAccountsCompany;

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('accounts.dashboard'), 403);
    }

    /** A voucher was just posted from the drawer: the next render reads the new figures. */
    #[On('voucher-posted')]
    public function refreshFigures(): void {}

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.accounts.dashboard', [
            'summary' => app(DayBookService::class)->summary(CarbonImmutable::parse(app(AccountsSessionWindow::class)->defaultDate())),
        ]);
    }
}
