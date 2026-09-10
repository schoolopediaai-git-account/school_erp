# Local setup

School ERP — Laravel 12 · PHP 8.4 · MySQL 8.4 LTS · Blade + Livewire 3 + Alpine + Tailwind 4.

See [`PROJECT_PLAN.md`](PROJECT_PLAN.md) for why the stack is what it is, and [`TASKS.md`](TASKS.md) for what is being built next.

---

## Ports

| Service | Port | Why |
|---|---|---|
| **App (dev server)** | **8001** | Laravel's default 8000 is deliberately not used — another project on this machine already listens there |
| Vite dev server | 5173 | Default |
| MySQL (target) | **3307** | Keeps the ERP database off the default 3306 instance |

The port lives in two places, and both are already set: `SERVER_PORT` in `.env`, and the `dev` script in `composer.json`. Change both together if it ever moves.

---

## Requirements

| Tool | Required | Installed here |
|---|---|---|
| PHP | **8.4** | ⚠️ **8.2.12** — see Known gaps |
| Composer | 2.x | 2.8.9 ✅ |
| Node | 22 | 22.17.0 ✅ |
| MySQL | **8.4 LTS**, InnoDB, `utf8mb4_0900_ai_ci` | ⚠️ **MariaDB 10.11 on 3306** — see Known gaps |

PHP extensions needed: `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `curl`, `fileinfo`, `zip`, `gd`, `intl`, `bcmath` — all present.

---

## First run

```bash
composer install
npm install

cp .env.example .env
php artisan key:generate
```

Create the two databases (application + tests):

```sql
CREATE DATABASE school_erp      CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE DATABASE school_erp_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
```

> On the MariaDB instance currently installed here, use `utf8mb4_unicode_ci` — `utf8mb4_0900_ai_ci` is a MySQL collation and does not exist in MariaDB. That substitution is a temporary workaround, not the target (see Known gaps).

Then:

```bash
php artisan migrate --seed
npm run build
```

## Running

```bash
composer dev          # server (8001) + queue + logs + vite, all together
```

or individually:

```bash
php artisan serve --port=8001
npm run dev
```

Open **<http://localhost:8001>**.

## Sign in

| Email | Password |
|---|---|
| `admin@school.test` | `password` |

Seeded by `DatabaseSeeder`. This is a local development account only — real users and roles arrive with M01 (auth + abilities) and M03 (staff and students).

---

## Checks

```bash
./vendor/bin/pest          # tests - run against MySQL, same engine as production
./vendor/bin/pint          # code style (--test to check without writing)
php artisan dusk           # browser tests, against the running dev server
```

**Browser tests need their own environment file.** Copy it once and give it a key:

```bash
cp .env.dusk.local.example .env.dusk.local
php artisan key:generate --env=dusk.local
```

`.env.dusk.local` is not in the repository because it carries a real `APP_KEY`.
Dusk runs against the **development** database, not the test one, so a browser
test has to put back anything it changes — several of them do exactly that.

Run browser tests with `php artisan dusk`, never `./vendor/bin/pest tests/Browser`:
the second reads `phpunit.xml`, which points the test process at
`school_erp_test` while the browser is looking at `school_erp`, and the failures
that produces are fiction.

Tests use the `school_erp_test` database and `RefreshDatabase`. They deliberately do **not** run on SQLite: testing on a different engine hides exactly the differences ADR-014 is about — strict mode, generated columns, collation, `ONLY_FULL_GROUP_BY`.

---

## Known gaps

These are real differences between this machine and what `PROJECT_PLAN.md` specifies. The app runs today regardless, but **both must be closed before M00/M01 schema work begins** — not after.

### 1. PHP 8.2 installed, plan requires 8.4

Laravel 12 accepts `^8.2`, so everything runs. What is missing is PHP 8.4 language features and performance, and — more importantly — local and production would be on different majors, which is how "works on my machine" bugs are born.

**Action:** install PHP 8.4 before M01.

### 2. MariaDB 10.11 on 3306, plan requires MySQL 8.4 LTS on 3307

This is the bigger one. MariaDB is not a drop-in stand-in for MySQL 8.4 for **this specific plan**, because several ADRs depend on MySQL behaviour:

| Depends on | Why MariaDB differs |
|---|---|
| ADR-014 — `utf8mb4_0900_ai_ci` | That collation does not exist in MariaDB. Sorting and comparison of names will differ |
| ADR-017 — `school_scope BIGINT AS (COALESCE(school_id, 0)) STORED` unique key | Generated-column semantics and index behaviour differ |
| §6.5 — strict mode baseline | `sql_mode` defaults differ; silent-truncation behaviour is exactly what strict mode is there to prevent |
| §8.5 — `rpt_*` summary tables | Optimiser and `ONLY_FULL_GROUP_BY` behaviour differ |
| ADR-010 — `SELECT … FOR UPDATE` | Works on both, but lock behaviour under concurrency is worth verifying on the real target |

Developing the schema against MariaDB and deploying to MySQL 8.4 means every one of these is discovered in production. **This is R-18 in the plan, arriving early.**

**Action:** install MySQL 8.4 LTS on port 3307 before the M00 schema tasks. Until then, treat anything schema-shaped built on this machine as provisional.

---

## What is built so far

| | |
|---|---|
| ✅ | Laravel 12 skeleton at the repo root, Livewire 3, Sanctum, Tailwind 4, Pest, Pint |
| ✅ | Design tokens (ADR-016) — square, flat, underlined inputs, mono uppercase labels, three palettes |
| ✅ | First Blade components — `<x-button>`, `<x-form.field>`, `<x-card>`, `<x-page-header>`, `<x-stat>` |
| ✅ | App shell — drawer nav below `lg`, fixed sidebar above, header band, max-width container |
| ✅ | Sign-in screen (plain Blade + POST, session guard) and sign-out |
| ✅ | Dashboard (Livewire) with placeholder figures, clearly labelled as such |
| ⬜ | Everything else — see `TASKS.md` |
