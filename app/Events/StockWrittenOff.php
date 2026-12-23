<?php

namespace App\Events;

/**
 * Damaged or lost, posted (inventory-module.md §5.5, M19-12) - straight away under the approval limit, or when approved. A pending write-off raises nothing until then.
 *
 * The Accounts listener (M19-03): the loss at cost (costOut), per line with reason_code.
 * Payload: see StockEntryPosted.
 */
final class StockWrittenOff extends StockEntryPosted {}
