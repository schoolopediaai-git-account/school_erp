<?php

namespace App\Events;

/**
 * A stock count was approved and its differences posted as one adjustment entry (inventory-module.md §5.6, M19-12): plus lines found more (costIn), minus lines found less (costOut).
 *
 * The Accounts listener (M19-03): a gain and a loss at cost.
 * Payload: see StockEntryPosted.
 */
final class StockAdjusted extends StockEntryPosted {}
