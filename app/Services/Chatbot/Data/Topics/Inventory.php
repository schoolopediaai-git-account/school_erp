<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockMovement;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockListService;
use App\Services\Inventory\StockRequestService;
use App\Services\Inventory\StockService;
use App\Support\Chatbot\ChatReply;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/**
 * The store's data questions (inventory-module.md): how much of an item is
 * there, what is running low, what waits to be passed, what teachers asked
 * for, and what the store gave out in a month.
 *
 * Every answer reads what the matching page reads, behind the same ability
 * as its route (routes/inventory.php), and says it in the page's easy words
 * (§2.1): "Store", "Stock out", "Remind me below", "Pass", "Ask for items",
 * "Waiting". The licence's inventory module takes the abilities away, so
 * these go with it.
 */
final class Inventory extends Topic
{
    private const STORE = ['stock', 'store', 'inventory', 'item', 'items'];

    /** Words of the question that are never part of an item's name. */
    private const STOP = [
        'a', 'an', 'the', 'is', 'are', 'was', 'there', 'any', 'do', 'does', 'did', 'we', 'you', 'i', 'my', 'me', 'our', 'us',
        'of', 'in', 'on', 'at', 'to', 'for', 'from', 'by', 'with', 'and', 'or', 'it', 'this', 'that', 'has', 'have', 'had', 'left',
        'how', 'many', 'much', 'what', 'which', 'when', 'where', 'can', 'could', 'please', 'tell', 'show', 'check', 'all',
        'stock', 'stocks', 'store', 'stores', 'inventory', 'item', 'items', 'quantity', 'qty', 'balance', 'available', 'count', 'amount', 'now', 'currently', 'still',
    ];

    public function questions(): array
    {
        return [
            'inventory_low_stock' => [
                'label' => 'Which store items are running low?',
                'abilities' => ['inventory.view'],
                'words' => [self::STORE, ['below', 'low', 'short', 'reorder', 'remind me below', 'running out', 'finishing']],
                'examples' => ['Which items are running low?', 'Low stock items', 'Items below reorder level'],
                'description' => 'The store items at or below their "Remind me below" number, lowest first, across every store.',
                'properties' => [],
            ],
            'inventory_item_stock' => [
                'label' => 'How much of an item is in stock?',
                'abilities' => ['inventory.view'],
                'words' => [['stock', 'store', 'inventory'], ['amount', 'count', 'left', 'quantity', 'qty', 'balance', 'of', 'available', 'have']],
                'examples' => ['Stock of chalk', 'How many school shirts are in stock?', 'Chalk stock left'],
                'description' => 'How much of an item each store holds now, size by size, by the item\'s name or code.',
                'properties' => ['name' => ['type' => 'string', 'description' => 'the item name the person typed, e.g. chalk or school shirt']],
                'required' => ['name'],
            ],
            'inventory_requests_waiting' => [
                'label' => 'Which items have teachers asked the store for?',
                'abilities' => ['inventory.entry'],
                'words' => [['request', 'requests', 'asked', 'ask for items', 'requisition'], self::STORE],
                'examples' => ['Item requests waiting', 'What have teachers asked the store for?', 'Pending store requests'],
                'description' => 'The "Ask for items" requests still waiting at the store (nothing or part given), the soonest needed first.',
                'properties' => [],
            ],
            'inventory_my_requests' => [
                'label' => 'What happened to the items I asked for?',
                'abilities' => ['inventory.request'],
                'words' => [['my', 'mine', 'i'], ['request', 'requests', 'asked', 'ask'], self::STORE],
                'examples' => ['Status of my item requests', 'Did I get the items I asked the store for?', 'My store requests'],
                'description' => 'The person\'s own latest "Ask for items" requests and whether each is waiting, given, refused or cancelled.',
                'properties' => [],
            ],
            'inventory_waiting_approval' => [
                'label' => 'What is waiting for me to pass in the store?',
                'abilities' => ['inventory.approve'],
                'words' => [['stock', 'store', 'inventory', 'write off', 'writeoff', 'damaged', 'stock count', 'order to a shop'], ['approve', 'approval', 'approvals', 'pass', 'waiting', 'pending']],
                'examples' => ['Store entries waiting for approval', 'What do I need to pass in the store?', 'Pending stock approvals'],
                'description' => 'Damaged or lost entries and stock counts waiting to be passed or refused, and orders to shops waiting to be passed.',
                'properties' => [],
            ],
            'inventory_given_month' => [
                'label' => 'What did the store give out this month?',
                'abilities' => ['inventory.view'],
                'words' => [self::STORE, ['given', 'gave', 'issued', 'stock out', 'used', 'give'], ['month', 'thismonth', 'lastmonth']],
                'examples' => ['Items given out this month', 'What did the store issue last month?', 'Stock out this month'],
                'description' => 'The Stock out entries of a month (this month unless another is given): how many, and the items given most.',
                'properties' => ['month' => DataTopics::PROPERTIES['month']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'inventory_low_stock' => $this->low($ask),
            'inventory_item_stock' => $this->itemStock($ask),
            'inventory_requests_waiting' => $this->requestsWaiting($ask),
            'inventory_my_requests' => $this->myRequests($ask),
            'inventory_waiting_approval' => $this->approvals($ask),
            'inventory_given_month' => $this->givenInMonth($ask),
            default => $this->denied($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function low(Ask $ask): ChatReply
    {
        $low = app(StockListService::class)->lowStock((int) config('chatbot.max_names', 30));

        if ($low['count'] === 0) {
            return $this->answered($ask, 'No store item is running low.');
        }

        $lines = array_map(fn (array $r) => $this->label($r['item'], $r['size']).': '.StockListService::qty($r['qty']).' '.$r['unit']
            .($r['store'] ? ' in '.$r['store'] : '').' (remind me below '.StockListService::qty($r['reorder']).')', $low['items']);

        $text = $low['count'].' '.($low['count'] === 1 ? 'item is' : 'items are')." running low:\n".implode("\n", $lines)
            .($low['count'] > count($lines) ? "\nand ".($low['count'] - count($lines)).' more' : '');

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Open Stock', 'inventory.stock', ['low' => 1], 'inventory.view'),
            $this->link($ask->user, 'What to order', 'inventory.shortfall', [], 'inventory.view'),
        ]);
    }

    private function itemStock(Ask $ask): ChatReply
    {
        $term = $this->rest($ask);

        if ($term === '') {
            return $this->clarify($ask, 'Which item? Type its name, for example: stock of chalk.');
        }

        $rows = collect(app(StockListService::class)->page(['search' => $term], 40)->items());

        // "school shirts" for School shirt.
        $singular = implode(' ', array_map(fn (string $w) => mb_strlen($w) > 3 ? (string) preg_replace('/s$/u', '', $w) : $w, explode(' ', $term)));

        if ($rows->isEmpty() && $singular !== $term) {
            $rows = collect(app(StockListService::class)->page(['search' => $singular], 40)->items());
        }

        if ($rows->isEmpty()) {
            return $this->answered($ask, "I could not find an item called “{$term}” in the store.", [
                $this->link($ask->user, 'Open Stock', 'inventory.stock', [], 'inventory.view'),
            ]);
        }

        $lines = $rows->groupBy('variant_id')->map(function ($places) {
            $first = $places->first();
            $total = $places->reduce(fn (string $sum, array $r) => bcadd($sum, $r['qty'], 3), '0');
            $held = $places->filter(fn (array $r) => $r['store'] !== null && bccomp($r['qty'], '0', 3) !== 0);
            $where = $held->count() > 1 || ($held->count() === 1 && $places->count() === 1)
                ? ' ('.$held->map(fn (array $r) => StockListService::qty($r['qty']).' in '.$r['store'])->implode(', ').')'
                : '';

            return $this->label($first['item'], $first['size']).': '.StockListService::qty($total).' '.$first['unit'].$where
                .($first['low'] ? ' - running low' : '');
        })->values();

        return $this->answered($ask, $lines->implode("\n"), [
            $this->link($ask->user, 'Open Stock', 'inventory.stock', ['search' => $term], 'inventory.view'),
        ]);
    }

    private function requestsWaiting(Ask $ask): ChatReply
    {
        $query = app(StockRequestService::class)->waiting();
        $count = (clone $query)->count();

        if ($count === 0) {
            return $this->answered($ask, 'No “Ask for items” requests are waiting at the store.');
        }

        $lookups = app(LookupCatalogue::class);
        $lines = $query->limit(10)->get()->map(function (StockRequest $r) use ($lookups) {
            $who = (string) ($r->staff?->fullName() ?? $r->asker->name ?? '');
            $department = $r->department_id !== null ? (string) $lookups->label($r->department_id) : null;

            return $r->number.' - '.$who.($department ? " ({$department})" : '').': '.$this->requestLines($r)
                .($r->needed_by ? ', needed by '.$r->needed_by->format('d/m/Y') : '')
                .($r->status === StockRequest::PART_GIVEN ? ' - part given' : '');
        });

        return $this->answered($ask, $count.' '.($count === 1 ? 'request is' : 'requests are')." waiting:\n".$lines->implode("\n")
            .($count > $lines->count() ? "\nand ".($count - $lines->count()).' more' : ''), [
                $this->link($ask->user, 'Open Asked for', 'inventory.requests', [], 'inventory.entry'),
            ]);
    }

    private function myRequests(Ask $ask): ChatReply
    {
        $mine = app(StockRequestService::class)->mine($ask->user, 8);

        if ($mine->isEmpty()) {
            return $this->answered($ask, 'You have not asked the store for anything yet.', [
                $this->link($ask->user, 'Ask for items', 'inventory.ask', [], 'inventory.request'),
            ]);
        }

        $lines = $mine->map(fn (StockRequest $r) => $r->number.' ('.$r->created_at?->format('d/m/Y').'): '.$this->requestLines($r).' - '.$r->statusLabel()
            .($r->status === StockRequest::REFUSED && $r->refused_reason ? ' ('.$r->refused_reason.')' : ''));

        return $this->answered($ask, "Your latest requests:\n".$lines->implode("\n"), [
            $this->link($ask->user, 'Open Ask for items', 'inventory.ask', [], 'inventory.request'),
        ]);
    }

    private function approvals(Ask $ask): ChatReply
    {
        $pending = app(StockService::class)->pendingApprovals();
        $orders = app(PurchaseOrderService::class)->waitingCount();

        if ($pending['total'] === 0 && $orders === 0) {
            return $this->answered($ask, 'Nothing in the store is waiting for you to pass.');
        }

        $lines = [];

        foreach ($pending['entries'] as $entry) {
            /** @var StockEntry $entry */
            $lines[] = $entry->number.' - '.$entry->typeLabel().', '.$entry->store->name.', '.$entry->entry_date->format('d/m/Y');
        }

        foreach ($pending['counts'] as $count) {
            /** @var StockCount $count */
            $lines[] = 'Stock count of '.$count->store->name.', '.$count->counted_on->format('d/m/Y').' - '
                .(int) $count->getAttribute('differences_count').' '.((int) $count->getAttribute('differences_count') === 1 ? 'item counted differently' : 'items counted differently');
        }

        $text = $pending['total'] > 0
            ? $pending['total'].' '.($pending['total'] === 1 ? 'thing is' : 'things are')." waiting for you to pass or refuse:\n".implode("\n", array_slice($lines, 0, 15))
            : '';

        if ($orders > 0) {
            $text .= ($text !== '' ? "\n\n" : '').$orders.' '.($orders === 1 ? 'order to a shop is' : 'orders to shops are').' waiting to be passed.';
        }

        return $this->answered($ask, $text, [
            $pending['total'] > 0 ? $this->link($ask->user, 'Open Approvals', 'inventory.approvals', [], 'inventory.approve') : null,
            $orders > 0 ? $this->link($ask->user, 'Open Orders', 'inventory.orders', [], 'inventory.entry') : null,
        ]);
    }

    private function givenInMonth(Ask $ask): ChatReply
    {
        $month = $ask->month();
        $today = Carbon::today();

        if ($month === null && str_contains(mb_strtolower($ask->text), 'last month')) {
            $month = [$today->copy()->subMonthNoOverflow()->year, $today->copy()->subMonthNoOverflow()->month];
        }

        [$year, $m] = $month ?? [$today->year, $today->month];
        $from = Carbon::create($year, $m, 1)->startOfDay();
        $to = $from->copy()->endOfMonth();
        $label = $from->format('F Y');

        // Posted Stock out entries only: one corrected later is `reversed`,
        // so neither it nor its correction counts.
        $entries = StockEntry::query()->where('type', StockEntry::ISSUE)->where('status', StockEntry::POSTED)
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()]);
        $count = (clone $entries)->count();

        if ($count === 0) {
            return $this->answered($ask, "The store gave nothing out (Stock out) in {$label}.");
        }

        $items = StockMovement::query()
            ->whereIn('stock_entry_id', (clone $entries)->select('id'))
            ->join('item_variants as v', 'v.id', '=', 'stock_movements.item_variant_id')
            ->join('items as i', 'i.id', '=', 'v.item_id')
            ->join('units as u', 'u.id', '=', 'i.unit_id')
            ->groupBy('stock_movements.item_variant_id', 'i.name', 'v.size', 'u.code')
            ->selectRaw('i.name as item, v.size as size, u.code as unit, -SUM(stock_movements.qty) as qty')
            ->orderByRaw('-SUM(stock_movements.qty) DESC')
            ->orderBy('i.name')
            ->limit(10)
            ->toBase()->get();

        $lines = $items->map(fn ($r) => $this->label((string) $r->item, (string) $r->size).': '.StockListService::qty((string) $r->qty).' '.$r->unit);

        return $this->answered($ask, "In {$label} the store made {$count} Stock out ".($count === 1 ? 'entry' : 'entries').".\nGiven most:\n".$lines->implode("\n"), [
            $this->link($ask->user, 'Open All entries', 'inventory.entries', [], 'inventory.view'),
        ]);
    }

    // ------------------------------------------------------------ helpers

    private function label(string $item, string $size): string
    {
        return $size === '' ? $item : $item.' · '.$size;
    }

    private function requestLines(StockRequest $request): string
    {
        return $request->lines->map(fn (StockRequestLine $l) => $l->label().' '.StockListService::qty((string) $l->qty).' '.($l->item->unit->code ?? ''))
            ->map(fn (string $s) => trim($s))
            ->implode(', ');
    }

    /** The item the question names: the AI's `name`, else the typed words that are not question words. */
    private function rest(Ask $ask): string
    {
        $typed = $ask->string('name');

        if ($typed !== null) {
            return mb_substr($typed, 0, 100);
        }

        $words = $ask->text !== ''
            ? preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($ask->text)) ?: []
            : array_map(fn (string $w) => mb_strtolower($w), $ask->nameWords());
        $words = array_filter($words, fn (string $w) => $w !== '' && ! in_array($w, self::STOP, true));

        return mb_substr(implode(' ', $words), 0, 100);
    }
}
