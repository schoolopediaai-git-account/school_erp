<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Somebody tried to change or delete a financial record (ADR-009, M08-04).
 *
 * Deliberately **not** a DomainRefusal. A refusal is a rule of the school
 * saying no to a request a user was entitled to make, and it is shown to them
 * as a message. This is not that: no screen offers to edit a ledger entry, so
 * reaching here means code went around the service that was supposed to post a
 * reversal. That is a bug, it should be loud, and it should land in the log
 * with a stack trace rather than in a toast.
 *
 * The model guard is the first of two locks. The second is that the production
 * database user holds no UPDATE or DELETE grant on these tables - because a
 * guard that lives only in the application is one `DB::table()` away from being
 * no guard at all.
 */
class LedgerIsAppendOnly extends RuntimeException {}
