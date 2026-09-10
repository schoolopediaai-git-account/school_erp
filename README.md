# School ERP

A school management ERP for Indian CBSE and ICSE/ISC schools — admissions, academics, attendance, fees, examinations, results, HR and communication.

**One Laravel 12 application, two delivery surfaces:** screens rendered with Blade + Livewire 3, and a `/api/v1` JSON surface for a future mobile app. Both are thin layers over the same service classes — business logic never lives in either.

| | |
|---|---|
| **Stack** | Laravel 12 · PHP 8.4 · MySQL 8.4 LTS · Blade + Livewire 3 + Alpine + Tailwind 4 |
| **Shape** | Modular monolith, domain events, append-only financial ledger |
| **Deployment** | One school, one deployment — but `school_id` and `academic_session_id` are on every business table from day 1 |
| **Boards** | CBSE and ICSE/ISC, driven by a configurable board profile — never hardcoded |
| **Responsive** | Every page works at 360 / 768 / 1280. Not a later pass |

## Getting started

See **[SETUP.md](SETUP.md)** — local requirements, database creation, the dev port (**8001**, not 8000), sign-in credentials, and the two known environment gaps that must be closed before schema work begins.

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
composer dev            # http://localhost:8001
```

## Documents

| File | What it is |
|---|---|
| [`PROJECT_PLAN.md`](PROJECT_PLAN.md) | The *why and what* — architecture decisions (ADR-001…020), phase plan, cross-cutting rules, conventions, risks, open questions |
| [`TASKS.md`](TASKS.md) | The *what next* — every task with an ID, points, dependencies, MVP tier, and each module's exit gate |
| [`SETUP.md`](SETUP.md) | Local development environment |
| `docs/rules/` | Business rule specs with SME sign-off — the source of truth for fees, grading, promotion |
| `docs/schema/` | ER diagram, table map, index plan |
| `docs/help/` | Per-module task guides and error explanations — feeds the in-app help drawer today, and the teacher assistant later |
| `design/reference/` | The approved design reference — the source of truth for colour **and** layout |

If `PROJECT_PLAN.md` and `TASKS.md` disagree, the plan wins and the task file gets fixed.

## Checks

```bash
./vendor/bin/pest        # tests, on MySQL - same engine as production
./vendor/bin/pint        # code style
```

## Status

Early. The app shell, design tokens, first Blade components, sign-in and a placeholder dashboard exist so the design language can be reviewed. No domain module has been built yet — `TASKS.md` tracks all of it.
