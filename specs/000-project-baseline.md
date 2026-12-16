# Spec 000 — Project baseline

## Metadata

- Status: Implemented
- Created: 2026-08-05
- Updated: 2026-09-03
- Owner: GastroFlow maintainers
- Related issue: Not applicable — this spec predates the issue-tracking workflow it documents
- Related branch: Not applicable — no branch; captured directly on `master`

## Context

This is not a feature spec. It is a one-time snapshot of GastroFlow as it existed when the spec-driven development workflow (`specs/`, `CLAUDE.md`, `/spec-plan`, `/spec-implement`) was introduced, so that future specs have a documented, code-verified baseline to reference instead of re-deriving it each time. Every claim below is labeled as one of: **confirmed in code**, **described only in README**, **partially implemented**, **not found**, or **not confirmed**.

## Problem

Not applicable — a baseline records current state, it does not describe a problem to fix.

## Goals

- Record the confirmed architecture, entities, endpoints, flows, and commands as of this date.
- Make gaps and inconsistencies explicit instead of letting them stay implicit.

## Non-goals

- Not a roadmap or backlog. An untracked `ROADMAP.md` already exists locally with planned architectural work (tests, CI, repository/validator completeness, hardcoded-secret removal); this baseline does not duplicate or supersede it.
- Not a proposal to change anything described here.

## Current behavior

### Purpose (confirmed in code + README)

A restaurant order-management web app covering cashier order entry, kitchen order display, menu/ingredient administration, sales reporting, and automatic thermal-receipt printing. Confirmed by the route map (`src/Routes.php`) and the module set under `public/` and `src/Controllers/`.

### Modules (confirmed in code)

- **Cashier** (`public/cashier/`) — static Alpine.js page, no dedicated backend controller; calls `/api/menu` and `/api/orders`.
- **Kitchen** (`public/kitchen/`) — Alpine.js page backed by `KitchenController`/`KitchenService` plus the generic orders endpoints and an SSE stream.
- **Admin** (`public/admin/`) — menu/ingredients/settings/logs/reports pages backed by `MenuController`, `IngredientController`, `AdminController`, `ReportController`. **Note 2026-10-02**: since this snapshot, `AdminController` was split into `Settings`/`Printer`/`Log` controllers (spec 028), an audit-log page was added (`AuditLogController`, spec 043), and spec 051 put all six pages on a shared layout (`public/admin/_partials/`) with a single login/session helper (`public/admin/auth.js`).
- **API** (`public/api/`) — `public/api/docs/` (static OpenAPI viewer, `openapi.yaml`) and `public/api/events/stream.php` (SSE endpoint, plain PHP script outside the Slim app).

### Architecture observed (confirmed in code)

- Framework: **Slim 4**, bootstrapped in `public/index.php` → `App\App::get()` (`src/App.php`): builds a PHP-DI container, boots Eloquent (`Database::boot()`), registers `JsonBodyParserMiddleware` and `CorsMiddleware`, sets a JSON-only error handler, then calls `App\Routes::register()` (`src/Routes.php`). Not Laravel, despite a leftover comment in `Dockerfile:19` ("Ajuste do DocumentRoot para a pasta public do Laravel/Framework").
- Request flow at the web-server level: `public/.htaccess` serves any existing file/directory directly and only routes everything else through `index.php` (the Slim front controller). This means `public/cashier/index.php`, `public/kitchen/index.php`, and `public/admin/*.php` are plain PHP/HTML view scripts executed directly by Apache — they are **not** Slim routes, only the JSON API under `/api/*` and the `/` redirect go through Slim.
- Layers under `src/`, matching what actually exists (not the idealized README description):
  - `Controllers/` — 8 classes: `AdminController`, `AuthController`, `DishController`, `IngredientController`, `KitchenController`, `MenuController`, `OrderController`, `ReportController`. *(Updated 2026-11-09, spec 078: `DishController` was removed; `src/Controllers/` now has 12 classes — see `docs/architecture.md`'s layers table.)*
  - `Services/` — 6: `JobService`, `KitchenService`, `MenuService`, `OrderService`, `PrintService`, `ReportService`.
  - `Repositories/` — only 2: `MenuRepository`, `OrderRepository`. **Partially implemented**: `IngredientController`/`DishController` talk to Eloquent models directly, with no `IngredientRepository`. *(Updated 2026-11-09: `IngredientRepository` exists since spec 029, and `DishController` was removed by spec 078.)*
  - `Validators/` — only 1: `OrderValidator` (wraps `Valitron\Validator`). No validator exists for menu items, ingredients, or settings — **partially implemented** relative to what the README's "Validators" bullet implies.
  - `Middleware/` — 3: `CorsMiddleware`, `JsonBodyParserMiddleware`, `JwtMiddleware` (PSR-15, applied only to the `/api/admin` route group).
  - `Models/` — 8 Eloquent models (see Entities below).
  - *(Updated 2026-11-10, spec 080: the counts above are this snapshot's; current ones — 12 Services, 3 Repositories, 5 Validators, 5 Middleware, 12 Models — are in `docs/architecture.md`'s layers table.)*
  - Bootstrap/support classes not mentioned in the README's structure diagram but present and load-bearing: `src/App.php`, `src/Routes.php`, `src/Settings.php`, `src/Database.php`, `src/Database/MigrationRunner.php`, `src/Jobs/PrintOrderJob.php`.
- `common/config.php` and `common/db.php` — **confirmed dead code**: they define a raw PDO connection helper (`getPDO()`), but a repo-wide search found no `require`/`include` of `common/config.php` anywhere, and `common/db.php` is only referenced by itself. The live app uses `src/Database.php` (Eloquent Capsule) exclusively. Not deleted as part of this baseline — flagged only. **Updated 2026-11-09 (spec 078)**: removed — their last callers were `legacy/api/*.php`, deleted in `b4c9573` (2026-07-11), and the owner confirmed nothing external used them. `DishController` was removed in the same spec (no route, and broken: `MenuItem` has no `ingredients()` relation).
- `legacy/` exists as an empty tracked directory. **Corrected 2026-11-09 (spec 078)**: its files were deleted in `b4c9573` (2026-07-11) and the directory is not in Git; the `Dockerfile`'s `COPY legacy/` was removed by specs 059/062.

### Order flow (confirmed in code)

`POST /api/orders` (`OrderController::store` → `OrderValidator` → `OrderService` → `OrderRepository`, `src/Repositories/OrderRepository.php`): validates payload (`table_number`, items with `dining_option` ∈ `local`/`viagem_simples`/`viagem_vip`) — **corrected 2026-09-03**: at the time this baseline was written the create endpoint's field was named `table`; spec 010 renamed it to `table_number` for consistency with the update endpoint, which already used that name; `table_number` itself is a customer-facing pickup ticket ("Senha"), not a physical restaurant table (see Implementation log) — writes the order and its items inside a DB transaction, dispatches an async print job (`JobService` + `PrintOrderJob`) when printing is enabled, and notifies the kitchen through `App\Services\EventPublisher` (`public/api/events/stream.php` polls the resulting `events` table for SSE) — **corrected 2026-09-25 (spec 042's doc pass)**: at the time this baseline was written, the mechanism was a JSON file written to `sys_get_temp_dir()`; that was confirmed broken across the `web`/`print-worker` container boundary and replaced by spec 041's MySQL-backed `EventPublisher` (see `docs/architecture.md`'s "Real-time kitchen updates" section). `GET /api/orders`, `POST /api/orders/{id}/complete`, `POST /api/orders/{id}/uncomplete`, `GET /api/orders/next-number` round out the flow. **Updated 2026-10-23 (spec 058)**: each item may carry a `discount` (`percent`/`fixed`, on `unit_price × quantity`, never on packaging), stored on `order_items` (`discount_type`, `discount_value`, `discount_amount`) and capped by `settings.discount_max_percent`; the kitchen's `PATCH /api/orders/{id}/items/{itemId}` can set/remove it, and recalculates it otherwise.

### Cashier flow (confirmed in code, frontend-only)

`public/cashier/` is an Alpine.js SPA-style page with no dedicated backend module: it reads the menu via `GET /api/menu` and posts orders via `POST /api/orders`. There is no `CashierController`/`CashierService` — "cashier" is a UI role, not a backend concept.

### Kitchen flow (confirmed in code)

`public/kitchen/` polls `GET /api/orders?status=pending` and `GET /api/kitchen/food-summary` (`KitchenController::foodCategorySummary` → `KitchenService`, which aggregates pending order items into a per-category production summary, resolving dish "components"), and listens to the SSE stream for near-real-time updates. **Updated 2026-11-24 (spec 087)**: an order card lists only the items whose menu item has `show_in_kitchen` on (Admin switch "Aparece na Cozinha"; migration 023), no longer a hard-coded category list, and the kitchen also reloads on the `menu.updated` event. Orders are marked done/reopened via `/api/orders/{id}/complete` and `/api/orders/{id}/uncomplete`.

### Menu administration (confirmed in code)

`MenuController` + `MenuService` + `MenuRepository` under `/api/admin/menu`, `/api/admin/items`, `/api/admin/items/{id}` (update/delete), and `/api/admin/items/{id}/components` (get/update) for dish composition. `IngredientController` (route not present in the reviewed `src/Routes.php` group list beyond the ones enumerated below — **not confirmed** whether ingredient CRUD routes are registered elsewhere; only the routes literally present in `src/Routes.php` are listed in "Endpoints" below). All admin menu routes sit behind `JwtMiddleware`.

### Authentication (confirmed in code)

`POST /api/login` (unauthenticated, outside the `/api` group, wired directly in `src/Routes.php`) → `AuthController::login`: looks up `App\Models\User` by `username`, checks `password_verify()`, issues an HS256 JWT (8h expiry) via `firebase/php-jwt` containing `sub`/`username`/`role`. `JwtMiddleware` guards the entire `/api/admin` route group. **Corrected 2026-09-03**: at the time this baseline was written, `src/Routes.php:19` fell back to a hardcoded secret (`'your-secret-key-change-me'`) when `$_ENV['JWT_SECRET']` was unset; that fallback was removed by spec 002 (shipped `v1.5.6`) and `src/Routes.php:22` now throws a `RuntimeException` instead (see Implementation log). **Corrected 2026-09-03 (spec 015)**: at the time this baseline was written, a default `admin`/`admin123` user (bcrypt hash) was seeded by `common/sql/001_schema.sql`, matching the README's then-stated default credentials. That seed was removed by spec 015 — a fresh installation now has zero users until an explicit `php bin/create-admin <username>` is run (see Implementation log).

### Reports (confirmed in code)

`ReportController` + `ReportService`, routes: `sales`, `top-items`, `dining-options`, `summary`, `peak-hours`, `prep-time`, `month-comparison`, all under `/api/admin/reports/*` behind JWT. **Updated 2026-10-23 (spec 058)**: plus `discounts`; every revenue figure is now net of `order_items.discount_amount` (also `main-dishes`, added by spec 032 without this line being updated). This is the most recently touched module (commit history) and the only one using constructor property promotion and a shared private `json()` response helper consistently.

### Thermal printing (confirmed in code)

`PrintService` builds an ESC/POS receipt (header, items, packaging labels, total, footer) via `mike42/escpos-php` over `NetworkPrintConnector`, plus a `printTestPage()` diagnostic used by `POST /api/admin/settings/test-print`. Printing is dispatched asynchronously through a custom DB-backed job queue: `src/Jobs/PrintOrderJob.php` + `src/Services/JobService.php` + `src/Models/Job.php` (table `jobs`, migrations `common/migrations/007_jobs.sql` and `016_job_reliability.sql`), processed by the long-running `bin/worker` CLI script. **Corrected 2026-09-25 (spec 042's doc pass)**: at the time this baseline was written, print failures were "best effort" — logged but never thrown. Spec 038 changed this: `printOrder()` now rethrows on failure so the job queue can retry it and the order is never silently recorded as printed; print (and job-failure) logs also now carry structured `order_id`/`job_id`/`event`/`request_id` context via Monolog, not just a message string (spec 042). *(Corrected 2026-10-27, spec 065: the logo branch of the receipt never worked — no GD in the image, and escpos-php 2.2 can't read PHP 8 `GdImage`s; `PrintService::loadLogo()` now does it, with GD added to the `Dockerfile`.)*

### Persistence (confirmed in code)

Eloquent (`illuminate/database ^10`) via `Illuminate\Database\Capsule\Manager`, booted in `src/Database.php` from `Settings` (`DB_HOST`, `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`; MySQL, `utf8mb4`). Initial schema: `common/sql/001_schema.sql`, mounted into the `db` container's `docker-entrypoint-initdb.d` (only executes on first volume init — confirmed in `docker-compose.yml`). Incremental changes: 8 files in `common/migrations/*.sql` (`001_ingredients.sql` … `008_order_items_price.sql`), applied by the custom `App\Database\MigrationRunner` (`src/Database/MigrationRunner.php`) through `bin/migrate`, which tracks applied files in a `migrations` table. There is no ORM-style migration framework (no up/down classes) and no formal seeding mechanism beyond the one admin row in `001_schema.sql`. *(Corrected 2026-10-26, spec 061: the admin row was removed by spec 015; the menu was seeded by `001_schema.sql` **and** by migrations 001/003/009/010/015/019 until spec 061, which reduced `001_schema.sql` to the structural categories + two packaging items + a `fresh_install` marker consumed by `022_clean_fresh_install.sql`. Demo data: `bin/seed-demo` (spec 054; demo menu since 061).)*

### Main entities (confirmed in code, via `$table`/`$fillable` on each Eloquent model)

| Model | Table | Key fillable fields |
|---|---|---|
| `User` | `users` | `username`, `password`, `role` |
| `Category` | `categories` | `name`, `type` |
| `MenuItem` | `menu_items` | `category_id`, `name`, `description`, `price`, `available` — **note 2026-10-02**: columns added since this snapshot include `position`, `food_category`, `is_customizable` and `packaging_option` (spec 050: links the item whose price is the `viagem_simples`/`viagem_vip` packaging fee) |
| `Ingredient` | `ingredients` | `name`, `unit`, `category` |
| `Order` | `orders` | `table_number`, `customer_name`, `status` |
| `OrderItem` | `order_items` | `order_id`, `menu_item_id`, `quantity`, `notes`, `dining_option`, `unit_price`, `packaging_cost` |
| `Setting` | `settings` | `key`, `value` |
| `Job` | `jobs` | (queue bookkeeping fields; not enumerated in full here) |

### Main endpoints (confirmed in code, from `src/Routes.php`)

Public (no auth):
- `GET /` → 302 redirect to `/cashier/`
- `GET /api/menu`, `GET /api/orders`, `POST /api/orders`, `POST /api/orders/{id}/complete`, `POST /api/orders/{id}/uncomplete`, `GET /api/orders/next-number`
- `GET /api/kitchen/food-summary`
- `POST /api/login`

Behind `JwtMiddleware` (`/api/admin/*`):
- `GET /api/admin/menu`, `POST /api/admin/items`, `PATCH /api/admin/items/{id}`, `DELETE /api/admin/items/{id}`, `GET /api/admin/items/{id}/components`, `PUT /api/admin/items/{id}/components`
- `GET/PUT /api/admin/settings`, `POST /api/admin/settings/logo`, `POST /api/admin/settings/test-print`, `GET /api/admin/logs`
- `GET /api/admin/fiscal/status` — *added 2026-11-16, spec 084*: connectivity test of the optional external fiscal service (NF-F7); `{"enabled": false}` unless `NF_F7_URL`/`NF_F7_API_KEY` are set
- `GET /api/admin/reports/{sales,top-items,dining-options,summary,peak-hours,prep-time,month-comparison}`

**Not confirmed**: no `/api/admin/ingredients*` routes were found in `src/Routes.php`, even though `src/Controllers/IngredientController.php` exists — either ingredient management is invoked another way not identified during this investigation, or its routes are not yet wired up. Flagged as an open question below rather than guessed at.

### Integrations (confirmed in code / not found)

- **Confirmed**: ESC/POS network thermal printer (`mike42/escpos-php`, `NetworkPrintConnector`), configured via the `settings` table/admin UI.
- **Confirmed, internal only**: Server-Sent Events at `public/api/events/stream.php`, driven by a temp-file signal written by `OrderService`, not an external broker. *(Corrected 2026-10-07, spec 060's doc pass: since spec 041 the stream polls the MySQL `events` table written by `DatabaseEventPublisher`; the temp-file signal no longer exists.)*
- **Not found**: no payment gateway, SMS/email, or third-party POS integration anywhere in `src/` or `public/`. *(Note 2026-12-15, spec 092: still true — orders now record how they were paid (`order_payments`), entered by the cashier, but nothing talks to a payment gateway or POS.)*

### Known commands (confirmed in code/config)

- `docker compose up -d` — starts `db` (MySQL 8.0, port 3306) and `web` (built from `Dockerfile`, `php:8.2-apache`, port `8080:80`, container name **`restaurant_web`**). *(Corrected 2026-10-26, spec 062: it also starts `print-worker` (spec 008); MySQL is published on `127.0.0.1:3306` only, no longer on every interface; the image is `php:8.2.35-apache` since spec 059. Operator command reference: `docs/commands.md`.)* *(Corrected 2026-10-30, spec 066: `docker-compose.yml` is now the **production** compose — `web`/`print-worker` run the built image with no source bind mounts, a one-shot `migrate` service applies migrations before they start, and `db` has a healthcheck. The compose described above, with the source mounted, is now `docker-compose.dev.yml`, selected with `COMPOSE_FILE` in `.env`.)*
- `docker compose exec web composer install|update|require|remove` — Composer inside the running `web` container (bind-mounted `composer.json`/`composer.lock`). *(Corrected 2026-10-30, spec 066: true of the development compose only; in production the image's `vendor/` is built in and nothing is bind-mounted.)*
- `bin/migrate` — runs pending `common/migrations/*.sql` via `MigrationRunner`. *(Note 2026-10-30, spec 066: in production it runs automatically as the `migrate` service on every `docker compose up`.)*
- `bin/worker [--once] [queue]` — processes the `jobs` table (e.g. print jobs); handles `SIGINT`/`SIGTERM`.
- `composer start` — `php -S 0.0.0.0:80 -t public` (the only script in `composer.json`).
- ~~**No test or lint command exists** in `composer.json`~~ — **corrected 2026-09-24**: `composer.json` now defines `analyse`, `style` and `style:fix` (spec 034), and the suites run through `vendor/bin/phpunit` (`tests/Smoke`, `tests/Unit`, `tests/Integration`).
- **Added 2026-09-26 (spec 045)**: `bin/backup-db` / `bin/restore-db` — the only two `bin/*` scripts that run on the **host**, not inside `web` (which has no MySQL client, only `pdo_mysql`), shelling out to `docker compose exec db mysqldump`/`mysql` instead.

## Proposed behavior

Not applicable — this document describes existing behavior only.

## Functional requirements

Not applicable in the feature-spec sense — the confirmed functional behavior is documented above under "Current behavior" and serves as the reference point for future specs.

## Non-functional requirements

Not applicable as a forward-looking requirement list. Confirmed gaps relevant to non-functional quality at the time this baseline was written: no automated tests, no static analysis/lint tooling, and one confirmed hardcoded-secret fallback (see Security considerations). **Corrected 2026-09-03**: the hardcoded-secret fallback and the lack of automated tests were both fixed since (specs 002, 004, 005). **Corrected 2026-09-24**: static analysis and lint tooling were added by spec 034 (PHPStan level 5 + PHP-CS-Fixer, both gating CI), so none of the three gaps named here remains open.

## User flows

Covered above under "Order flow", "Cashier flow", and "Kitchen flow" in Current behavior, to avoid duplication.

## API changes

Not applicable — no change proposed. The current API surface is documented under "Main endpoints" above.

## Data model and migrations

Covered above under "Persistence" and "Main entities" in Current behavior.

## Architecture and affected components

Covered above under "Architecture observed" in Current behavior.

## Security considerations

- **Corrected 2026-09-03**: this baseline originally confirmed a hardcoded JWT secret fallback at `src/Routes.php:19` (`$_ENV['JWT_SECRET'] ?? 'your-secret-key-change-me'`). That fallback was removed by spec 002 (shipped `v1.5.6`) — `src/Routes.php:22` now throws a `RuntimeException` if `JWT_SECRET` is unset, instead of falling back to a publicly known string. *(Updated 2026-11-16, spec 082: an empty or whitespace-only `JWT_SECRET` now throws too; before, only a missing key did.)*
- **Confirmed**: only the `/api/admin/*` group requires a JWT; `/api/orders*`, `/api/menu`, `/api/kitchen/*` are unauthenticated by design (consistent with a single-location, trusted-network deployment model, but worth naming explicitly).
- **Confirmed**: passwords are stored bcrypt-hashed (`password_verify()` in `AuthController`).
- **Not confirmed**: whether `.env` values are enforced/rotated in any deployed environment — out of scope to check (would require reading `.env`, which this workflow must never do).

## Backward compatibility

Not applicable — baseline snapshot, not a change.

## Acceptance criteria

This baseline is considered accurate if every claim above either cites a specific file (and, where shown, a line range) or is explicitly labeled `not confirmed`/`not found`. Any future discrepancy discovered between this document and the code must be reported and this file corrected, per the sync rule in `specs/README.md`.

## Implementation plan

Not applicable — no implementation, this is a documentation-only spec.

## Testing and validation strategy

Not applicable in the usual sense — see Validation evidence below for how this document's claims were checked (direct file reads and repo-wide searches, not runtime execution).

## Rollout and rollback

Not applicable — no code changes.

## Open questions

- **Not blocking**: `IngredientController.php` exists but no `/api/admin/ingredients*` (or similar) route was found in `src/Routes.php`. Is ingredient management reachable today, and if so, how?
- **Not blocking**: `common/config.php`/`common/db.php` appear to be dead code (no callers found). Should they be removed in a future spec, or are they intentionally kept for some external/manual use not visible in `src/`? **Resolved 2026-11-09 (spec 078)**: no external use (owner); removed.
- **Not blocking**: the README's curl example uses `docker exec -it gastroflow_web composer update`, but `docker-compose.yml` sets `container_name: restaurant_web` — the container name in the README example does not match the actual compose file.
- **Not blocking**: `composer.lock` is gitignored and not tracked, while the Dockerfile and README workflow assume it exists and is meaningful for reproducible installs — its actual reproducibility across machines is not confirmed. *(Corrected 2026-10-26, spec 062: `composer.lock` is tracked today — `git ls-files composer.lock` lists it and `git check-ignore` does not match it.)*

## Task checklist

Not applicable — this is a documentation snapshot, not a unit of implementation work.

## Implementation log

- 2026-08-05 — Initial baseline written by direct investigation: full reads of `README.md`, `composer.json`, `COMMIT_CONVENTION.md`, `.gitignore`, `docker-compose.yml`, `Dockerfile`, `src/Routes.php`, `src/App.php`, `src/Database.php`, `src/Settings.php`, `common/config.php`, `common/db.php`, `src/Controllers/AuthController.php`, `public/.htaccess`, `public/cashier/index.php`, `common/sql/001_schema.sql` (grep for seed data); repo-wide greps for `common/config`/`common/db` usage and for `$table`/`$fillable` across `src/Models/`; `git status`, `git log`, `git ls-files`, and `git check-ignore -v composer.lock` to confirm tracked/untracked state. No containers were started and no database was queried — all findings are static-code confirmations.
- 2026-09-24 (spec 039's doc pass) — Corrected two stale claims measured against the repository, not assumed: "No test or lint command exists in composer.json" (spec 034 added `analyse`/`style`/`style:fix`) and "no static analysis/lint tooling remains the one still-open gap" (closed by the same spec). The audit that found them also showed this baseline mentioned **none** of specs 033-039 and `docs/architecture.md` mentioned only one of the seven — the gap was never a missing document, it was documents nobody was updating. `CLAUDE.md` now makes the doc pass part of finishing a spec, alongside the changelog rule.
- 2026-09-03 (spec 006) — Corrected three stale claims left over from this baseline's original snapshot, confirmed against the current `src/Routes.php:22` (reads `$_ENV['JWT_SECRET'] ?? throw new \RuntimeException(...)`, no hardcoded fallback): the Authentication paragraph, the Security considerations bullet, and the Non-functional requirements sentence all previously asserted a hardcoded JWT-secret fallback that was actually removed by spec 002 and shipped in `v1.5.6`. Corrected in place with dated notes rather than silently rewritten, per this baseline's own "confirmed in code" discipline. The Non-functional requirements sentence's "no automated tests" claim was also corrected (specs 004/005 added PHPUnit + CI) since it was adjacent to the same sentence being fixed.
- 2026-09-03 (spec 010) — Corrected the Order flow paragraph's mention of the create endpoint's `table` field: spec 010 renamed `POST /api/orders`'s request field from `table` to `table_number` (unifying it with the update endpoint, which already used `table_number`), and confirmed `table_number` is a customer-facing pickup ticket ("Senha"), not a physical restaurant table. Corrected in place with a dated note rather than silently rewritten.
- 2026-09-03 (spec 015) — Corrected the Authentication paragraph's mention of the seeded `admin`/`admin123` user: spec 015 removed that seed from `common/sql/001_schema.sql` and introduced `bin/create-admin` as the explicit replacement process. Corrected in place with a dated note rather than silently rewritten.

- 2026-10-23 (spec 058's doc pass) — Added dated notes to the Order flow and Reports paragraphs for the per-item discount (new `order_items` columns, the kitchen's discount editing, net revenue in reports, the `discounts` report). Noted in passing that the Reports route list had never gained spec 032's `main-dishes`.
- 2026-10-26 (spec 061's doc pass) — Corrected the Persistence paragraph's seeding sentence (stale since spec 015 and incomplete about migration seeds) with a dated note.
- 2026-10-26 (spec 062's doc pass) — Dated notes on the `docker compose up -d` command (print-worker, MySQL bound to localhost, PHP image) and on the `composer.lock` gap (it is tracked now).
- 2026-10-30 (spec 066's doc pass) — Dated notes on the Known commands: `docker-compose.yml` is the production compose now, the old one is `docker-compose.dev.yml`, and `bin/migrate` runs as a service in production.

## Validation evidence

- `git status` → confirms `.github/` and `ROADMAP.md` are untracked; everything else at root is tracked.
- `git ls-files` → confirms no `tests/`, `phpunit.xml`, `.claude/`, `CLAUDE.md`, or `specs/` existed prior to this workflow being added.
- `git check-ignore -v composer.lock` → confirms `composer.lock` is ignored per `.gitignore:55` and not tracked.
- Direct file reads listed in Implementation log above back every "confirmed in code" claim; anything not backed by a direct read is explicitly marked `not confirmed`/`not found` rather than asserted.
- **Status is `Implemented`, not `Verified`**: this baseline was validated entirely through static reading of the repository, not by running `docker compose up -d`, hitting the live API, or querying the database. No claim here should be read as runtime-verified.
