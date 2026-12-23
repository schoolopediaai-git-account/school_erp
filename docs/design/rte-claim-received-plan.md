# RTE claims: show what the government has paid and what is still due

Status: **built and tested, 2026-10-18.** All questions in §6 answered on
2026-10-17.

- **Accounts half: done and tested.** `voucher_lines.academic_session_id`
  (migration 2026_10_17_120000), "RTE claim for session" on Receipt lines,
  `RteReceiptQuery`, RTE fee income kept out of the Add income drawer, session
  in the Alter edit log, help in docs/help/accounts.md (+ hinglish).
  Tests: tests/Feature/Accounts/RteReceiptTest.php, EntryFormTest,
  tests/Browser/RteReceiptFieldTest.php.
- **Fees half: built.** RTE claims page (received, still due, adjust to
  students, mark submitted), `RteAdjustmentService`, migration
  2026_10_17_120100, tests/Feature/RteClaimReceivedTest.php, help (+ hinglish),
  lang/hi.json, `npm run build` done.
- **Tests (2026-10-18): green.** Full suite ~3,300 passed, then hit PHP's
  512 MB limit in ReportCardPrintTest; the 52 files after it ran on their own
  (memory_limit 1536M): 721 passed, 2 skipped. PageGuidesFeesDuesTest updated
  for the 4 new tour steps. PushNotificationsTest skipped (unfinished code).
- **Dev DB migrated** (2026-10-18).
- **Live SQL:** database/update-rte-received-2026-10-18.sql (checked: same
  schema as the migrations, safe to run twice). Plus
  database/fix-rte-claim-vouchers-2026-10-17.sql for the old RTE vouchers.
  Not staged in a deploy folder yet.

## Today

- Marking an instalment "Govt pays (RTE)" moves it off the parent's dues and
  onto the session's RTE claim. Since 2026-10-17 this posts **nothing** to
  Accounts: a claim is not income until the government pays.
- When the money comes, the accountant enters it in **Accounts → Vouchers →
  Receipt**: Bank Dr / **RTE fee income** Cr.
- **Student fees → RTE claims** shows the claim (and the shortfall) per session
  and per student. It does not know what has been received, so nobody can see
  what the government still owes. The status is always "Draft".

## What the owner wants

On **Student fees → RTE claims**, next to the claim: how much the government
has **paid**, and how much is **still due**. The accountant keeps entering the
money in Accounts; the claims page reads it from there. No second entry.

## The plan

### 1. Where "received" comes from

Every **posted Receipt voucher** (type RV) with a credit line on the
**RTE fee income** ledger counts as money from the government. Cancelled
vouchers and their reversals do not count. A Journal on that ledger does not
count either (the old RTE claim journals are cancelled by
`database/fix-rte-claim-vouchers-2026-10-17.sql`).

The fee side does not read the voucher tables itself (ADR-008). Accounts gets
one new read method, e.g. `LedgerBalanceService::receiptsOn('rte_fee_income')`,
returning date, amount, voucher number and narration of each such receipt.
RTE claims calls that method.

### 2. Which session's claim a receipt pays (owner: B)

**The accountant picks the session on the Receipt.**

- On **Accounts → Vouchers → Receipt**, a line on the **RTE fee income** ledger
  gets one more field: **RTE claim for session** (a dropdown of academic
  sessions that have an RTE claim, newest first). It is required on that line
  and hidden on every other ledger.
- Money for two years in one bank credit: two lines on RTE fee income in the
  same Receipt, one per session.
- Stored as a nullable `academic_session_id` on `voucher_lines`. Accounts only
  keeps the id; it never reads the fee tables.
- Alter on such a Receipt keeps and lets you change the session; Cancel takes the
  money off that session's Received.
- A Receipt on RTE fee income made **before** this is built has no session.
  The RTE claims page lists it under **"Not linked to a session"** with a link to
  Alter it and pick the session.

### 3. What the screen shows

**Student fees → RTE claims**, for the session in the header:

| Tile today | New |
|---|---|
| RTE students · Covered fee · Claim · Shortfall | **Received** · **Still due** |

- **Still due** = Claim − Received, never below zero.
- A small table under the tiles, **"All sessions"**: one row per session that has
  a claim: Claim · Received · Still due · Status. This answers "how much does the
  government owe us in total", and shows when the oldest money is from.
- A **Receipts** link opens a side panel listing the receipts behind
  "Received" (date, voucher no., amount, narration). Clicking a voucher number
  prints it, for users with `accounts.view`.
- The Excel export gets the same columns.

**Per student (owner: session total, but show which students are adjusted).**
The government pays per session, so Received and Still due are session totals.
The accountant and the principal must still see **how many students' fees are
adjusted and how many are pending**. So each session's received money is
**adjusted to students**:

- RTE claims gets an **Adjust to students** panel per session. It shows the
  received money not yet adjusted, and the students with a claim still pending.
- The system ticks students for you in order (class → section → roll no.)
  until the money runs out; the last one may be partly adjusted. The accountant
  can untick and tick others to match the government's letter / sanction list,
  then presses **Save**.
- Each student row then shows **Received** and a tag: **Adjusted** (full claim
  received), **Part** or **Pending**.
- New tiles: **Students adjusted: 18 of 30** · **Pending: 12**.
- Filter: Adjusted / Part / Pending, with Class and Section as today.
- Adjusting writes to the fee side only (a new `rte_claim_adjustments` table:
  session, student, amount, who, when). It moves no money and posts nothing to
  Accounts. Undo is allowed while the session's claim is not closed.
- Adjusted money can never be more than the session's Received; a cancelled
  Receipt that leaves too much adjusted shows a warning and the newest
  adjustments must be undone first.

### 4. Claim status (owner: Mark submitted now; Close claim later)

The `rte_claims` table already has `submitted_on` and `portal_ref`.

- **Mark submitted** on the RTE claims page: date sent and portal reference.
  The status shows "Submitted on 12 Nov 2026 · ref …". It can be edited.
- **Received** is shown by itself when Still due reaches zero.
- **Close claim** (government will not pay the rest): later, not in this build.

### 5. Who sees it

The same people who see RTE claims today (`fees.rte`: admin, principal,
accountant). **Mark submitted** and **Adjust to students** need `fees.rte:edit`.
The voucher links need `accounts.view`, as today. The session field on the
Receipt is part of voucher entry (`accounts.entry`).

### 6. Questions for the owner

Answered 2026-10-17:

1. Which session does a receipt pay? **B: the accountant picks it on the Receipt.**
2. Received per student? **Session total, but show how many students are
   adjusted and how many are pending** (§3).
3. Buttons? **Mark submitted now; Close claim later.**
4. Adjusting to students? **The system pre-ticks students in class → section →
   roll order until the money runs out; the accountant changes the ticks to
   match the government's list, then saves** (§3).

### 7. Work (after the go-ahead)

| Part | Files |
|---|---|
| `voucher_lines.academic_session_id` (nullable) | migration |
| "RTE claim for session" on the RTE fee income line | voucher entry (`VoucherEntryService`, `voucher-entry.blade.php`, entry form) |
| Accounts read method: RTE receipts by session | `app/Services/Accounts/` (small query class) |
| `rte_claim_adjustments` table + model | migration, `app/Models/` |
| Received / Still due / adjusted per student | `app/Services/RteClaimService.php`, `RteService` |
| Tiles, "All sessions" table, Receipts panel, Adjust panel, Mark submitted, filters, export | `app/Livewire/Fees/RteClaims.php`, `resources/views/livewire/fees/rte-claims.blade.php` |
| Help text, English + Hinglish | `docs/help/rte-claims.md`, `docs/help/hinglish/rte-claims.md`, voucher help |
| Tests | `tests/Feature/RteFeesTest.php`, voucher entry tests |

Two migrations, so the next live update needs an update SQL (ADD COLUMN IF NOT
EXISTS, CREATE TABLE IF NOT EXISTS with utf8mb4).
