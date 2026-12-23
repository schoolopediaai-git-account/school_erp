<?php

namespace App\Livewire\Staff;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Services\StaffOrderService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Staff -> Staff order (owner, 2026-12-07): the school puts its departments
 * in order, and its designations in order, by dragging a row or typing its
 * number. The Staff directory then lists people by department, then by
 * designation, in that order.
 *
 * Thin (ADR-002): the order is StaffOrderService's. View to read it, Edit
 * (staff.order:edit) to change it.
 */
class StaffOrder extends Component
{
    use InteractsWithToasts;

    /**
     * The number boxes, a list each: type => lookup id => number typed.
     *
     * @var array<string, array<int, string>>
     */
    public array $numbers = [];

    public function mount(StaffOrderService $order): void
    {
        abort_unless(Gate::allows('staff.order'), 403);

        $this->loadNumbers($order);
    }

    /** One row's number typed: it moves there. Called when its box is left. */
    #[Can('staff.order:edit')]
    public function saveNumber(string $type, int $lookupId, StaffOrderService $order): void
    {
        if (! in_array($type, StaffOrderService::TYPES, true)) {
            return;
        }

        $typed = trim((string) ($this->numbers[$type][$lookupId] ?? ''));

        if (! ctype_digit($typed) || (int) $typed < 1) {
            $this->addError("numbers.{$type}.{$lookupId}", __('Type a number, 1 or more.'));

            return;
        }

        $this->resetErrorBag();
        $order->move($type, $lookupId, (int) $typed);
        $this->loadNumbers($order);
        $this->toast(__('Order saved.'));
    }

    /**
     * The order a list's rows were dragged into, first first.
     *
     * @param  list<int|string>  $lookupIds
     */
    #[Can('staff.order:edit')]
    public function reorder(string $type, array $lookupIds, StaffOrderService $order): void
    {
        if (! in_array($type, StaffOrderService::TYPES, true)) {
            return;
        }

        $this->resetErrorBag();
        $order->reorder($type, $lookupIds);
        $this->loadNumbers($order);
        $this->toast(__('Order saved.'));
    }

    /** Back to the list's own order (Settings -> Lists). */
    #[Can('staff.order:edit')]
    public function resetOrder(string $type, StaffOrderService $order): void
    {
        if (! in_array($type, StaffOrderService::TYPES, true)) {
            return;
        }

        $this->resetErrorBag();
        $order->reset($type);
        $this->loadNumbers($order);
        $this->toast(__('Order reset.'));
    }

    /** Every box shows its saved number again - after a save, every row's moved. */
    private function loadNumbers(StaffOrderService $order): void
    {
        foreach (StaffOrderService::TYPES as $type) {
            $this->numbers[$type] = array_map('strval', array_column($order->list($type), 'number', 'id'));
        }
    }

    /** @return list<array{target?: string, title: string, body: string}> */
    private function guideSteps(bool $canEdit): array
    {
        return array_values(array_filter([
            [
                'target' => '[data-guide="departments"]',
                'title' => __('Departments in order'),
                'body' => __('The Staff directory shows staff department by department, in this order.'),
            ],
            [
                'target' => '[data-guide="designations"]',
                'title' => __('Designations in order'),
                'body' => __('Inside each department, staff are shown designation by designation, in this order, then by name.'),
            ],
            $canEdit ? [
                'target' => '[data-guide="departments"]',
                'title' => __('Change the order'),
                'body' => __('Drag a row by its handle, or type its number and press Enter. It is saved at once.'),
            ] : null,
        ]));
    }

    #[Layout('components.layouts.app')]
    public function render(StaffOrderService $order)
    {
        $lists = [];

        foreach (StaffOrderService::TYPES as $type) {
            $lists[$type] = $order->list($type);
        }

        $canEdit = Gate::allows('staff.order:edit');

        return view('livewire.staff.staff-order', [
            'lists' => $lists,
            'canEdit' => $canEdit,
            'guide' => $this->guideSteps($canEdit),
        ]);
    }
}
