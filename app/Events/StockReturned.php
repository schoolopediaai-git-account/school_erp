<?php

namespace App\Events;

/**
 * Things came back (inventory-module.md §5.4, M19-27): from staff or a department (returnFrom staff/department - loans closed), from a student (returnFrom student; payment refund with a mode when money went back, else none), or went back to a vendor (returnFrom vendor, vendorLedgerId; stock OUT at average cost).
 *
 * The Accounts listener (M19-03): stock back in at cost (costIn), or for a vendor return a debit to the vendor at cost (costOut).
 * Payload: see StockEntryPosted.
 */
final class StockReturned extends StockEntryPosted {}
