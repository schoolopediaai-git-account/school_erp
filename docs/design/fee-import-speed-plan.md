# Fee payments import: speed plan

Status: plan only. Nothing here is built yet. 2026-11-25.

## Why

The live import of `fee-payments-simple 18.11.2026 (from master roll).xlsx` (5,436 rows, about 2,300
receipts) takes well over 30 minutes. Since 1.33.13–1.33.15 it no longer gets stuck, and it goes on with
the browser closed. But it is still slow: every receipt goes through the same code as the Collect fees
counter, and that code was written for one receipt at a time, not thousands.

## What was measured

All measurements were on the test database (`sbm_db_test`) or rolled back. Nothing was imported into the
dev database.

| Where | Rows | Receipts | Time | Queries | Per receipt |
|---|---|---|---|---|---|
| Dev DB, real school data, rolled back | 50 | ~30 | 11–18 s | 4,076–5,701 | ~160 queries, ~0.4 s |
| Test DB, 2 students, 4 instalments | 40 | 40 | 4.9 s | 4,863 | ~120 queries |

At ~0.4 s a receipt locally, 2,300 receipts take ~15 minutes. The live host is slower than this laptop,
so it takes 30+ minutes there.

### Where the queries go (test DB, 40 receipts)

| Query | Count | Per receipt | What it is |
|---|---|---|---|
| `sum(amount) from fee_ledger_entries where fee_demand_id = ?` | 1,672 | **~42** | FeeCalculationService asks each demand's figures one at a time: balance, rule concession, counter concession, RTE cover, RTE shortfall, waivers, adjustments, fine waived. It asks again in refresh(), allocate() and keepOrder(). |
| `insert into activity_logs` | 199 | ~5 | Activity log rows written by the ledger and the collection. |
| `sum(fine_amount) from fee_receipt_lines …` | 168 | ~4 | Late fee already paid, per demand. |
| `account_companies`, `account_company_boards`, `account_company_fee_charts` | 320 | ~8 | Which company the student belongs to. This is the same answer for the whole import. |
| `fee_heads`, `fee_assignments`, `fee_structure_versions`, `fee_structures`, `fee_plans` by id | ~450 | ~11 | Relations of the student's demands, loaded again for every receipt. |
| Accounts: `ledgers`, `payment_mode_ledgers`, `financial_years`, `account_periods`, `lookups` | ~360 | ~9 | Ledger and period lookups for each voucher. Mostly the same answer every time. |
| Receipt number, receipt, lines, ledger entry, voucher, voucher lines | ~10 | ~10 | The real writes. These have to stay. |

The "a new ledger on every receipt" seen in the test is an artifact of the test fixture, which has no
account company. The dev DB has no duplicate system ledgers (checked: 0 of 608).

## The plan

### Step 1: one read of a student's ledger per receipt (biggest win)

FeeCalculationService gets a **ledger snapshot** for one student. Two queries load what the ~42 `sum`
queries now ask:

- all ledger entries on the student's demands for the session, with whether each is reversed;
- the late fee already paid, per demand, from receipt lines.

`balance()`, `postedConcession()`, `counterConcession()`, `rteCovered()`, `rteShortfall()`,
`reliefSoFar()`, `fineWaivedSoFar()` and `standing()` read from the snapshot. FeeLedgerService throws the
snapshot away whenever it posts or reverses an entry for that student, so a figure is never stale inside
a receipt.

- To keep the risk low, the snapshot is used **only inside the import** at first:
  `FeeCalculationService::batch(fn () => …)`. Collect fees and every other screen work exactly as today.
- Expected: about 40 fewer queries per receipt (about 120 → about 80).

### Step 2: remember what does not change during an import

Within one import step, these are remembered (memoised) instead of asked again for every receipt:

- the student's company and the company tables (the same for the whole step);
- the fee head / assignment / structure / plan of the student's demands (eager-loaded once per student);
- system ledgers, payment mode ledgers, the financial year and locked periods for a date.

Expected: about 30–35 fewer queries per receipt (about 80 → about 45).

### Step 3: bigger steps once each step is quicker

Once a receipt costs about a third of what it does now, a step can take 25 rows instead of 10
(`STEP_ROWS`), and the import page's poll can work the queue a little longer. This needs no change in
how anything is counted.

### Step 4 (owner to decide): the activity log during an import

Today each receipt writes about 5 activity log rows. During an import this could be **one row per
receipt** (or one per step: "Imported 10 rows, receipts R-101 to R-110"). That saves about 4 inserts per
receipt. It changes what the activity log shows, so it needs the owner's yes.

## Expected result

| | Queries per receipt | Time for this file on live (estimate) |
|---|---|---|
| Now | ~120–160 | 30+ minutes |
| After step 1 | ~80–120 | ~20–25 minutes |
| After steps 1 + 2 | ~45–80 | ~12–15 minutes |
| After steps 1–4 | ~40–75 | ~10–12 minutes |

These are estimates from the query counts, not promises. The real figures come from the benchmark below.

## How it is checked

- A **benchmark test** (kept, not temporary), on `sbm_db_test`, with a realistic student: 12 monthly
  demands, a transport fee, a concession rule and a late fee rule. It imports 40 rows and fails if a
  receipt takes more queries than a set limit, so the speed cannot slip back unnoticed.
- The figures must not change: the same sheet imported before and after gives the same receipts,
  amounts, fines, concessions, ledger entries and vouchers. A test compares the two.
- After each step, only the related test files are run: the fee import (page + background), Collect
  fees, the late fee and concession tests. Never the full suite.
- No import into the dev database. Timing on real-shaped data uses a transaction that is rolled back,
  and only with the owner's go-ahead.

## Questions for the owner

1. Step 4: during an import, one activity log row per receipt (or per step) instead of ~5: yes or no?
2. Later, once the import has used the snapshot (step 1) for a while without a problem: also use it on
   Collect fees? It would make the counter a little quicker too. It is left out for now to keep the risk
   low.

## Order of work

1. Benchmark test (measure first).
2. Step 1, with the "same figures before and after" test.
3. Step 2.
4. Step 3.
5. Step 4, only if the owner says yes.
6. Deploy folder and UPDATE.md. No SQL is needed (no table changes).
