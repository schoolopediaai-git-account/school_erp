<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\OpeningBillService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Go-live opening bills (M10-41): the unpaid bills behind each vendor's
 * opening balance, entered bill by bill so Pay vendor can settle them and
 * ageing counts from their own dates.
 *
 * The list shows every vendor the opening journal credits, with what is
 * entered against it. A side panel takes one vendor's bills; the difference
 * from the opening balance shows live, and OpeningBillService refuses a list
 * that does not match it exactly.
 */
class OpeningBills extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** The list's search box: vendor name, bill number or amount. */
    #[Url(except: '')]
    public string $search = '';

    /** The vendor whose bills are open in the panel. */
    public ?int $vendorId = null;

    /** @var list<array{bill_no: string, bill_date: string, amount: string}> */
    public array $rows = [];

    public function mount(ChartOfAccountsService $chart): void
    {
        abort_unless(Gate::allows('accounts.opening-bills'), 403);

        $chart->ensureInstalled();
    }

    public function open(int $vendorId, OpeningBillService $bills): void
    {
        abort_unless(Gate::allows('accounts.opening-bills'), 403);
        $this->resetValidation();

        $this->vendorId = $vendorId;
        $this->rows = array_map(fn (array $b) => [
            'bill_no' => $b['bill_no'], 'bill_date' => $b['bill_date'], 'amount' => $b['amount'],
        ], $bills->bills($vendorId));

        if ($this->rows === []) {
            $this->addRow();
        }
    }

    public function close(): void
    {
        $this->vendorId = null;
        $this->rows = [];
        $this->resetValidation();
    }

    public function addRow(): void
    {
        $this->rows[] = ['bill_no' => '', 'bill_date' => '', 'amount' => ''];
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows);

        if ($this->rows === []) {
            $this->addRow();
        }
    }

    /** What the typed rows add up to; a box that is not an amount counts as 0. */
    public function typedTotal(): string
    {
        $total = '0.00';

        foreach ($this->rows as $row) {
            $amount = OpeningBalances::clean((string) ($row['amount'] ?? ''));
            $total = bcadd($total, $amount ?? '0', 2);
        }

        return $total;
    }

    public function save(OpeningBillService $bills): void
    {
        abort_unless(Gate::allows('accounts.opening-bills:edit'), 403);
        $this->resetValidation();

        if ($this->vendorId === null) {
            return;
        }

        $this->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.OpeningBillService::MAX_BILLS],
            'rows.*.bill_no' => ['required', 'string', 'max:60'],
            'rows.*.bill_date' => ['required', 'date_format:Y-m-d'],
            'rows.*.amount' => ['required', 'string', 'max:20'],
        ], [], [
            'rows.*.bill_no' => __('bill number'),
            'rows.*.bill_date' => __('bill date'),
            'rows.*.amount' => __('amount'),
        ]);

        $clean = [];
        foreach ($this->rows as $i => $row) {
            $amount = OpeningBalances::clean((string) $row['amount']);

            if ($amount === null) {
                $this->addError("rows.$i.amount", __('Type an amount in rupees, like 12000 or 12000.50.'));

                continue;
            }

            $clean[] = ['bill_no' => $row['bill_no'], 'bill_date' => $row['bill_date'], 'amount' => $amount];
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        try {
            $made = $bills->save($this->vendorId, $clean);
        } catch (DomainRefusal $e) {
            $field = $e->field === null ? null : preg_replace('/^bills\b/', 'rows', $e->field);
            if ($field !== null) {
                $this->addError($field, $e->getMessage());
            }
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice('{1}1 opening bill saved.|[2,*]:count opening bills saved.', count($made), ['count' => count($made)]));
        $this->close();
    }

    #[Layout('components.layouts.app')]
    public function render(OpeningBillService $bills)
    {
        $all = $bills->vendors();
        $vendors = $bills->matching($all, $this->search);
        $current = null;

        // The open panel stays open even when the search hides its row.
        if ($this->vendorId !== null) {
            foreach ($all as $row) {
                if ($row['vendor']->id === $this->vendorId) {
                    $current = $row;
                }
            }
        }

        $total = $this->typedTotal();

        return view('livewire.accounts.opening-bills', [
            'journal' => $bills->journal(),
            'goLiveOn' => $bills->goLiveOn(),
            'vendors' => $vendors,
            'anyVendor' => $all !== [],
            'current' => $current,
            'typedTotal' => $total,
            'typedDifference' => $current === null ? '0.00' : bcsub($current['opening'], $total, 2),
        ]);
    }
}
