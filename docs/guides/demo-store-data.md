# Demo store data

Dummy school store data, so anyone can walk through the whole store process
on the real screens: masters, opening stock, orders to a shop, Stock in, Ask
for items, things given to staff to bring back, Damaged or lost, stock counts,
and the vouchers Accounts posts for all of it. Every name starts with **DEMO**,
so it is easy to tell apart and to take out again.

| File | What it is |
|---|---|
| `database/seeders/Demo/DemoStoreSeeder.php` | Puts the demo in a database by running the real store services, exactly as the screens would |
| `app/Console/Commands/DemoStoreData.php` | `php artisan demo:store` runs the seeder; `--sql` also writes the two SQL files below |
| `database/updates/demo-store-data-2026-12-13.sql` | Upload: the same rows, for the live site |
| `database/updates/demo-store-data-remove-2026-12-13.sql` | Removal: takes every DEMO row out again |

## What the demo contains

The story runs over the three weeks before 13/12/2026.

- **Store and masters**: store "DEMO Main Store"; categories DEMO Stationery,
  DEMO Uniform, DEMO Lab; nine items - DEMO Notebook 200 pages, DEMO Chalk box,
  DEMO Whiteboard marker, DEMO A4 paper ream (counted in reams), DEMO Glue
  stick, DEMO School tie (sizes S, M, L), DEMO School belt, DEMO Beaker 250 ml,
  DEMO Microscope (comes back after use); each with a "Remind me below" number.
- **Shops**: DEMO Sharma Stationers, DEMO City Uniforms (vendor ledgers in the
  default accounts company).
- **Opening stock** (23/11): notebooks, chalk, markers, beakers, microscopes.
- **Orders to a shop**:
  - ORD 0001, ₹5,950 (below the order limit): placed - passed at once - sent -
    all goods came (Stock in with bill DEMO-SS-1123).
  - ORD 0002, ₹12,400 (above the limit): waited, passed, sent, **some goods
    came** (bill DEMO-CU-778; belts and 20 size-L ties still to come).
  - ORD 0003, ₹13,200: **waiting to be passed**.
- **Stock in for cash**, no shop: 2 boxes of 10 markers and 10 chalk boxes.
- **Ask for items** (two teachers): one **given in full**, one **given in
  part** (15 of 20 chalk boxes), one **refused** with a reason, one **still
  waiting** (for glue sticks, which have run out).
- **Given to staff to bring back**: a microscope to each teacher; one came
  back, one is still out.
- **Stock out to a department**: all the glue sticks and 20 chalk boxes.
- **Damaged or lost**: 2 beakers (₹220, below the limit - done at once) and 6
  beakers (₹660, above the limit - **waiting to be passed**).
- **Stock counts**: one passed with a difference (2 notebooks short - a count
  correction entry), one sent today and **waiting to be passed** (1 A4 ream
  short).
- **Accounts**: 11 vouchers - 3 Purchase (PU) and 8 Journal (JV) - Dr = Cr =
  ₹36,590.50. The two shop bills (₹5,950 and ₹7,200) are open on Vendors.
  Opening stock posts nothing (it is the Stock ledger's opening balance).

### Figures to expect on the screens

| Screen | Expect |
|---|---|
| Store -> Stock | Stock value ₹39,209.50; Running low 3 (Chalk box 15 of 20, Glue stick 0, School belt 0); Out of stock 2 |
| Store -> Orders to shops | 3 orders: Waiting to be passed / Some goods came / All goods came; "1 order is waiting to be passed" |
| Store -> Asked for | Waiting (2): ASK 0002 part given, ASK 0004 waiting; Done: ASK 0001 given, ASK 0003 refused |
| Store -> Approvals | WO 0002 (₹660) and the stock count of DEMO Main Store |
| Store -> Stock count | 13/12 waiting to be passed; 10/12 passed |
| Store -> Damaged or lost | WO 0002 waiting, WO 0001 done |
| Dashboard | "Store: waiting for you" - Orders to pass 1, Items asked for 2, Entries to pass 2; "Low stock" card with the three items |
| Accounts -> Day Book (default company, 23/11 - 13/12) | PU 0001-0003, JV 0001-0008, each "Stock in ...", "Stock out ...", "Damaged or lost ...", "Returned ...", "Count correction ..." |

Numbers (ORD/2026-27/0001, PU/2026-27/0001 ...) continue each school's own
series, so on the live site they may be higher.

Accounts screens follow the company chosen in the top bar (Alt+F3): the demo's
vouchers are in the **default** company.

## Who it uses on the live site

The upload picks the same kind of users the seeder picks, by role - never by id:

- **Store keeper** (makes every entry): the first active login with the Store
  keeper role. When there is none, it makes a login **DEMO Store keeper**
  (`demo.storekeeper@demo.invalid`, Store keeper role, a random password nobody
  knows - set one on the Users page to sign in as the store keeper). Entries by
  somebody who may pass would pass themselves, so the "waiting to be passed"
  part of the story needs a store keeper who may not pass.
- **Passes** orders, write-offs and counts: the first active Principal, else
  Administrator, else Super admin, who holds "Pass or refuse store entries"
  (a role edited on Permissions must have it ticked; a person's own untick
  takes it away).
- **The two teachers who ask**: the first two active Teacher logins with a
  staff record (by login order). The department of the Stock out to a
  department is the first teacher's own.

On the dev database (sbm_db, 13/12/2026) that was: DEMO Store keeper (made),
School Admin (super admin - the administrator's store ticks are off),
Indrajeet Meena and Alveera Fatima. The import shows who it used in its last
result.

Teachers on this school do not have "Ask for items" ticked on Permissions. The
seeder let the two teachers ask for its run only (nothing saved). For teachers
to try it themselves, tick **Ask for items** for the Teacher role.

No notifications: nothing goes to the bell or to anybody's phone, neither from
the seeder nor from the upload.

## How to upload it to the live site

1. **Take a backup** of the live database (phpMyAdmin -> Export, or the host's
   backup).
2. Open **Store -> Stock** once on the live site if the store has never been
   opened - that makes the store units the demo needs. (Without them the
   import changes nothing and says so.)
3. phpMyAdmin -> the live database -> **Import** ->
   `database/updates/demo-store-data-2026-12-13.sql` -> Go.
4. Read the results: the first says "Adding the DEMO store data." and the last
   "Done: the DEMO store data is in." with the four users it used. If
   something it needs is missing, the second result lists it and nothing is
   changed.

Importing it twice is safe: when "DEMO Main Store" exists it changes nothing.
It is one transaction; if any statement fails, nothing stays.

It also switches on **Ask for items** and **Several stores** in Store setup ->
Settings (the demo needs both).

Not carried over: the activity log rows the seeder wrote (the upload is not
somebody using the screens).

## How to remove it

1. **Take a backup.**
2. phpMyAdmin -> Import -> `database/updates/demo-store-data-remove-2026-12-13.sql`.
3. The last result says "Done: the DEMO store data is out."

It removes exactly the DEMO rows - the store, its entries, stock, orders,
requests, counts, the DEMO items, categories and shops, the vouchers and voucher
lines of the store's entries, the shops' bills, and the DEMO Store keeper login
(if the demo made it) - found by those names and the links between rows, never
by id.

- If something real was added on top of the demo - a payment to a DEMO shop, a
  DEMO item used in a real store - the database refuses and **nothing** is
  removed. Cancel that first, then import the removal again.
- Number series move back over the DEMO numbers only when those are still the
  last ones taken. If real orders or vouchers were numbered after the demo, the
  DEMO numbers stay as a gap in the series.
- Ask for items and Several stores stay switched on; switch them off on Store
  setup -> Settings if you want.

## Making the SQL again

The SQL files are written by the command, never by hand:

```
php artisan demo:store --sql
```

It runs the seeder on the database in `.env` (careful: it adds the demo there),
watches every row it makes, and writes both files. The upload never names an
id: each row's new id is caught with `LAST_INSERT_ID()` into a variable, rows
that were already there (school, default company, ledgers by `system_key`,
units and lookups by `code`, financial year and session by name, users by
role) are found by stable keys, and numbers are taken from the live series.
It was checked by importing it into a copy of sbm_db taken just before the
seeder ran (every figure identical, numbers included) and into a fresh install
(same figures), then removing it (everything back, except the switched-on
settings and empty number-series rows).
