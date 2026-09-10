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

Local requirements, database creation, the dev port (**8001**, not 8000) and the
sign-in credentials are kept with the private plan, not here.

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
composer dev            # http://localhost:8001
```

## Documents

| File | What it is |
|---|---|
| [`PROJECT.md`](PROJECT.md) | What this is — the module list and the stack it is built on |
| [`docs/DEPLOY.md`](docs/DEPLOY.md) | Deploying to the live server |
| `docs/rules/` | Business rule specs with SME sign-off — the source of truth for fees, grading, promotion |
| `docs/schema/` | ER diagram, table map, index plan |
| `docs/help/` | Per-module task guides and error explanations — feeds the in-app help drawer today, and the teacher assistant later |
| `design/reference/` | The approved design reference — the source of truth for colour **and** layout |

The architecture record (ADR-001…020) and the task-level plan are kept outside
this repository. Code comments that cite `PROJECT_PLAN.md` by section are
pointing at that document; the reasoning is repeated at the call site, so the
comment still says what it needs to without it.

## Checks

```bash
./vendor/bin/pest        # tests, on MySQL - same engine as production
./vendor/bin/pint        # code style
```

## Status

In progress. The platform core, design system, students, staff, subjects and the
masters beneath them are built and running; examinations, attendance, fees and
the rest are not. `PROJECT.md` lists every module.
