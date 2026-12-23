<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\FinancialYear;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\YearEndService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Accounts → Year-end (M10-34): a financial year's checklist, the vendor
 * bills it hands over to the next year, and Close year / Reopen.
 *
 * Anybody with accounts.view sees where a year stands; closing and
 * reopening need accounts.lock (the principal's). The work is all in
 * YearEndService - this screen only asks and shows.
 */
class YearEnd extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    #[Url(as: 'year', except: null)]
    public ?int $yearId = null;

    public bool $confirmingClose = false;

    public bool $confirmingReopen = false;

    public string $reopenReason = '';

    public function mount(ChartOfAccountsService $chart, FinancialYearService $years): void
    {
        abort_unless(Gate::allows('accounts.yearend'), 403);

        $chart->ensureInstalled();

        if ($this->yearId === null || ! FinancialYear::query()->whereKey($this->yearId)->exists()) {
            $this->yearId = $this->defaultYear($years)->id;
        }
    }

    /**
     * The year that needs closing next: the oldest open year already over;
     * failing that, the year last closed; failing that, the current one.
     */
    private function defaultYear(FinancialYearService $years): FinancialYear
    {
        $today = CarbonImmutable::today()->toDateString();

        return FinancialYear::query()->where('status', FinancialYear::OPEN)->where('ends_on', '<', $today)->orderBy('starts_on')->first()
            ?? FinancialYear::query()->where('status', FinancialYear::CLOSED)->orderByDesc('starts_on')->first()
            ?? $years->current();
    }

    public function updatedYearId(): void
    {
        $this->confirmingClose = false;
        $this->confirmingReopen = false;
        $this->reopenReason = '';
        $this->resetErrorBag();
    }

    #[Can('accounts.lock')]
    public function confirmClose(): void
    {
        $this->confirmingClose = true;
    }

    #[Can('accounts.lock')]
    public function closeYear(YearEndService $yearEnd): void
    {
        $this->confirmingClose = false;
        $year = $this->year();

        try {
            $voucher = $yearEnd->close($year, auth()->id());
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($voucher !== null
            ? __(':year is closed. Closing Journal :number transferred the year’s result to Surplus.', ['year' => $year->name, 'number' => $voucher->number])
            : __(':year is closed. It had no income or expenses to move.', ['year' => $year->name]));
    }

    #[Can('accounts.lock')]
    public function confirmReopen(): void
    {
        $this->reopenReason = '';
        $this->resetErrorBag();
        $this->confirmingReopen = true;
    }

    #[Can('accounts.lock')]
    public function reopenYear(YearEndService $yearEnd): void
    {
        $this->reopenReason = trim($this->reopenReason);
        $this->validate(['reopenReason' => ['required', 'string', 'min:5', 'max:200']], [], ['reopenReason' => 'reason']);

        $year = $this->year();

        try {
            $yearEnd->reopen($year, $this->reopenReason, auth()->id());
        } catch (DomainRefusal $e) {
            $this->confirmingReopen = false;
            $this->toastError($e->getMessage());

            return;
        }

        $this->confirmingReopen = false;
        $this->reopenReason = '';
        $this->toast(__(':year is open again. Its closing Journal is cancelled; close it again once the changes are in.', ['year' => $year->name]));
    }

    private function year(): FinancialYear
    {
        return FinancialYear::query()->findOrFail($this->yearId);
    }

    #[Layout('components.layouts.app')]
    public function render(YearEndService $yearEnd)
    {
        $year = $this->year();
        $check = $yearEnd->checklist($year);

        return view('livewire.accounts.year-end', [
            'year' => $year,
            'years' => FinancialYear::query()->orderByDesc('starts_on')->get(),
            'check' => $check,
            'closedBy' => $year->closed_by ? User::query()->whereKey($year->closed_by)->value('name') : null,
            'canLock' => Gate::allows('accounts.lock'),
        ]);
    }
}
