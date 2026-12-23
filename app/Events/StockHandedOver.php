<?php

namespace App\Events;

/**
 * A kit already paid for through fees was handed over against Dena baaki (inventory-module.md §5.9, M19-34). Type sale, payment fees_paid, no money of its own: the income came with the fee receipt.
 *
 * The Accounts listener (M19-03): cost of goods only (costOut).
 * Payload: see StockEntryPosted.
 */
final class StockHandedOver extends StockEntryPosted {}
