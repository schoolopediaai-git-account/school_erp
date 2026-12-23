<?php

namespace App\Events;

/**
 * Sold to a student (inventory-module.md §5.3, M19-11): paid now at the store (payment now, mode and reference given) or added to the fees (payment fee_dues, feeDemandId). Also a size exchange's new size (payment exchange, no money, linkedEntryId -> the return).
 *
 * The Accounts listener (M19-03): income for a sale paid now, cost of goods for every sale; a fee_dues sale's income arrives through the fee receipt.
 * Payload: see StockEntryPosted.
 */
final class StockSold extends StockEntryPosted {}
