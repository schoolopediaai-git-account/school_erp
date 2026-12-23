<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Support\Navigation\Menu;
use App\Support\Navigation\MenuOrder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settings -> Menu order (owner, 2026-12-04): pick a main menu group, drag
 * its pages into the order the school wants; a dropdown's pages are dragged
 * inside the dropdown. A page never leaves its group. The order is saved on
 * drop and every sidebar shows it.
 *
 * A System tick on Settings -> Permissions, the principal's by default; the
 * route's `can:settings.menu-order` guards the page and every click.
 */
class MenuOrderPage extends Component
{
    use InteractsWithToasts;

    /** The main menu group being arranged (its heading). */
    public string $group = '';

    public bool $resetting = false;

    public function mount(): void
    {
        $this->authorize(MenuOrder::ABILITY);

        $this->group = (string) array_key_first($this->sections());
    }

    /**
     * Saves a new order dropped on the page: the keys of one group's pages,
     * or of one dropdown's pages. Anything else - a page of another group, a
     * page missing - is refused, so nothing moves out of its group.
     *
     * @param  list<string>  $keys
     */
    #[Can('settings.menu-order')]
    public function arrange(array $keys): void
    {
        $keys = array_values(array_map('strval', $keys));
        $list = $this->listHolding($keys[0] ?? '');

        if ($list === null || count($keys) !== count($list) || array_diff($list, $keys) !== []) {
            $this->toastError(__('That order could not be saved. Please try again.'));

            return;
        }

        MenuOrder::save($keys, auth()->id());
        $this->toast(__('Menu order saved.'));
    }

    /** One place up (-1) or down (1), for the arrow buttons and the keyboard. */
    #[Can('settings.menu-order')]
    public function move(string $key, int $by): void
    {
        $list = $this->listHolding($key);
        $from = $list === null ? false : array_search($key, $list, true);
        $to = $from === false ? null : $from + ($by < 0 ? -1 : 1);

        if ($to === null || ! isset($list[$to])) {
            return;
        }

        [$list[$from], $list[$to]] = [$list[$to], $list[$from]];
        $this->arrange($list);
    }

    #[Can('settings.menu-order')]
    public function askReset(): void
    {
        $this->resetting = true;
    }

    public function cancelReset(): void
    {
        $this->resetting = false;
    }

    /** The chosen group, and its dropdowns, back to the shipped order. */
    #[Can('settings.menu-order')]
    public function confirmReset(): void
    {
        $this->resetting = false;
        $items = $this->sections()[$this->group] ?? [];

        MenuOrder::forget(collect($items)
            ->flatMap(fn (array $item) => [$item['key'], ...array_column($item['children'] ?? [], 'key')])
            ->all());

        $this->toast(__(':group is back to the usual order.', ['group' => $this->group]));
    }

    public function updatedGroup(): void
    {
        if (! isset($this->sections()[$this->group])) {
            $this->group = (string) array_key_first($this->sections());
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $sections = $this->sections();

        return view('livewire.settings.menu-order', [
            'groups' => array_combine(array_keys($sections), array_keys($sections)),
            'items' => $sections[$this->group] ?? [],
        ])->title(__('Menu order'));
    }

    /**
     * Every group as the sidebar draws it, in the school's order: the pages
     * the sidebar shows, whoever may open them.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function sections(): array
    {
        return collect(MenuOrder::apply(Menu::sections()))
            ->map(fn (array $items) => array_values(array_filter($items, fn (array $item) => $item['sidebar'] ?? true)))
            ->filter()
            ->all();
    }

    /**
     * The keys of the list this page is in - its group's pages, or its
     * dropdown's pages - within the chosen group only.
     *
     * @return list<string>|null
     */
    private function listHolding(string $key): ?array
    {
        $items = $this->sections()[$this->group] ?? [];
        $top = array_column($items, 'key');

        if (in_array($key, $top, true)) {
            return $top;
        }

        foreach ($items as $item) {
            $kids = array_column($item['children'] ?? [], 'key');

            if (in_array($key, $kids, true)) {
                return $kids;
            }
        }

        return null;
    }
}
