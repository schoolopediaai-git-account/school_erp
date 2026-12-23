<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Services\Inventory\StockRequestService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Ask for items (inventory-module.md §5.8, M19-31) - a teacher's own page,
 * made for a phone. "Ask for items" opens a drawer: find each thing by name,
 * say how many (and the size, if they know it), optionally the department,
 * the date it is needed by and a note, and send. Below, what they asked for
 * and what became of it.
 *
 * No stock figures and no money anywhere on this page: a teacher asks, the
 * store decides. Every rule is StockRequestService's; this holds the form.
 *
 * When the school has not switched asking on (Store setup -> Settings,
 * staff_requests) the page says so in plain words and offers nothing.
 */
class AskForItems extends Component
{
    use InteractsWithToasts;

    public bool $showForm = false;

    /** @var array{department_code: string, needed_by: ?string, note: string} */
    public array $form = ['department_code' => '', 'needed_by' => null, 'note' => ''];

    /**
     * What is being asked for: key, item_id, name, unit, sizes (id => size,
     * empty for one size), item_variant_id ('' = not sure), qty.
     *
     * @var list<array<string, mixed>>
     */
    public array $askLines = [];

    public string $itemSearch = '';

    /** The request whose "Cancel" dialog is open. */
    public ?int $cancelling = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('inventory.request'), 403);
    }

    public function start(StockRequestService $requests): void
    {
        if (! $requests->isOn()) {
            return;
        }

        $this->resetForm($requests);
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->showForm = false;
    }

    /** Add an item from the search. Picking one already listed adds one more to it. */
    public function addItem(int $itemId, StockRequestService $requests): void
    {
        $match = $requests->askable($itemId);

        if ($match === null) {
            $this->toastError(__('That item is no longer on the list.'));

            return;
        }

        foreach ($this->askLines as $i => $line) {
            if ((int) $line['item_id'] === $itemId && $match['sizes'] === []) {
                $this->askLines[$i]['qty'] = (string) ((is_numeric($line['qty']) ? (float) $line['qty'] : 0) + 1);
                $this->itemSearch = '';

                return;
            }
        }

        $this->askLines[] = [
            'key' => uniqid('a', false),
            'item_id' => $itemId,
            'name' => $match['name'],
            'unit' => $match['unit'],
            'sizes' => $match['sizes'],
            'item_variant_id' => '',
            'qty' => '1',
        ];
        $this->itemSearch = '';
        $this->dispatch('ask-line-added', index: count($this->askLines) - 1);
    }

    public function removeLine(int $index): void
    {
        unset($this->askLines[$index]);
        $this->askLines = array_values($this->askLines);
        $this->resetValidation();
    }

    public function send(StockRequestService $requests): void
    {
        abort_unless(Gate::allows('inventory.request'), 403);
        $this->resetValidation();

        try {
            $request = $requests->ask([
                'department_code' => $this->form['department_code'] !== '' ? $this->form['department_code'] : null,
                'needed_by' => $this->form['needed_by'] ?: null,
                'note' => $this->form['note'],
                'lines' => array_map(fn (array $l) => [
                    'item_id' => $l['item_id'],
                    'item_variant_id' => $l['item_variant_id'] !== '' ? $l['item_variant_id'] : null,
                    'qty' => $l['qty'],
                ], $this->askLines),
            ], auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($this->errorKey($field), $messages[0]);
            }

            return;
        } catch (DomainRefusal $e) {
            if ($e->field !== null) {
                $this->addError($this->errorKey($e->field), $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }

            return;
        }

        $this->toast(__(':number sent to the store.', ['number' => $request->number]));
        $this->showForm = false;
        $this->resetForm($requests);
    }

    public function askCancel(int $id): void
    {
        $this->cancelling = $id;
    }

    public function closeDialogs(): void
    {
        $this->cancelling = null;
    }

    public function cancelRequest(StockRequestService $requests): void
    {
        $request = $this->cancelling !== null ? $requests->find($this->cancelling) : null;
        $this->cancelling = null;

        if ($request === null) {
            return;
        }

        try {
            $requests->cancel($request, auth()->user());
            $this->toast(__(':number cancelled.', ['number' => $request->number]));
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());
        }
    }

    private function errorKey(string $field): string
    {
        if (str_starts_with($field, 'lines.')) {
            return 'askLines.'.substr($field, 6);
        }

        return $field === 'lines' ? 'askLines' : 'form.'.$field;
    }

    private function resetForm(StockRequestService $requests): void
    {
        $this->form = [
            'department_code' => (string) ($requests->departmentCodeOf(auth()->user()) ?? ''),
            'needed_by' => null,
            'note' => '',
        ];
        $this->askLines = [];
        $this->itemSearch = '';
        $this->resetValidation();
    }

    /** "2 pcs", "1.5 kg" - a quantity without its trailing zeros. */
    public static function qty(string $qty, string $unit = ''): string
    {
        $qty = str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;

        return trim($qty.' '.$unit);
    }

    /**
     * My requests, as the page shows them.
     *
     * @return list<array<string, mixed>>
     */
    private function myRows(StockRequestService $requests, LookupCatalogue $lookups): array
    {
        return $requests->mine(auth()->user())->map(fn (StockRequest $r) => [
            'id' => (int) $r->id,
            'number' => $r->number,
            'date' => $r->created_at,
            'needed_by' => $r->needed_by,
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'for' => $r->department_id !== null ? (string) $lookups->label($r->department_id) : __('Myself'),
            'note' => $r->note,
            'refused_reason' => $r->refused_reason,
            'can_cancel' => $r->status === StockRequest::WAITING,
            'lines' => $r->lines->map(fn (StockRequestLine $l) => [
                'label' => $l->label(),
                'asked' => self::qty((string) $l->qty, (string) ($l->item->unit->code ?? '')),
                'given' => bccomp((string) $l->qty_given, '0', 3) > 0 ? self::qty((string) $l->qty_given, (string) ($l->item->unit->code ?? '')) : null,
            ])->all(),
        ])->values()->all();
    }

    #[Layout('components.layouts.app')]
    public function render(StockRequestService $requests, LookupCatalogue $lookups)
    {
        $on = $requests->isOn();

        return view('livewire.inventory.ask-for-items', [
            'on' => $on,
            'mine' => $this->myRows($requests, $lookups),
            'departments' => $this->showForm ? $lookups->options('department') : [],
            'matches' => $this->showForm ? $requests->itemMatches($this->itemSearch) : [],
            'forMyself' => $this->showForm && $requests->hasStaffRecord(auth()->user()),
        ]);
    }
}
