# GastroFlow Community Roadmap

> **Current version:** v2.0.1
> **Current milestone:** Community 2.x maintenance (`v2.0.1` released; the Verification Matrix closed by spec 086)
> **Edition:** GastroFlow Community
> **Scope:** Self-hosted restaurant management for a single restaurant/location.

---

# Vision

GastroFlow Community is a free, self-hosted restaurant management system designed to run the daily operation of **one restaurant location** reliably.

The goal of the v2 cycle is not to dramatically increase the number of features.

The goal is to transform the current working application into a **stable, secure, tested, documented and reproducible product**.

```text
GastroFlow v1.5.6
       │
       ▼
v1.6 — Baseline & Security
       │
       ▼
v1.7 — Domain & Architecture
       │
       ▼
v1.8 — Reliability & Quality
       │
       ▼
v1.9 — Community Productization
       │
       ▼
v2.0.0
GastroFlow Community
       │
       ▼
Post-v2 — optional NF-F7 integration
```

---

# Community Product Definition

GastroFlow Community is intentionally designed for:

> **One restaurant, one location, one self-hosted installation.**

Its primary responsibilities are:

* cashier ordering;
* kitchen operation;
* menu management;
* ingredient/component management;
* restaurant settings;
* thermal printing;
* reports;
* staff access;
* local network operation;
* reliable self-hosting.

Community should remain simple enough to install and operate without unnecessary infrastructure.

---

# Product Principles

## Reliability before features

Priority order:

```text
Correctness
    ↓
Security
    ↓
Tests
    ↓
Operational reliability
    ↓
Usability
    ↓
New features
```

A new feature should not be prioritized over an unreliable critical workflow.

---

## Single-location first

Community should not carry architectural complexity that does not benefit a single restaurant.

Avoid introducing infrastructure or abstractions only because they may be useful to another edition in the future.

Every architectural decision in Community must be justified by a Community requirement.

---

## Local-first operation

After installation, the restaurant's core workflow should not depend on external internet services.

Normal operation should remain available over the restaurant LAN whenever possible.

Priority workflows:

```text
Cashier
   ↓
Orders
   ↓
Kitchen
   ↓
Printing
   ↓
Reports
```

---

## Keep the stack proportional

Current core stack remains appropriate:

* PHP 8.2+
* Slim 4
* PHP-DI
* Eloquent
* MySQL 8
* Alpine.js
* Bootstrap
* Docker
* PHPUnit

Do not rewrite GastroFlow solely to adopt another framework.

Technology changes should solve concrete problems.

---

# Development Workflow

The roadmap defines **direction**.

Implementation details belong in `specs/`.

Non-trivial changes should continue using the project workflow:

```text
Problem
   ↓
/spec-plan
   ↓
Draft
   ↓
Human review
   ↓
Approved
   ↓
/spec-implement
   ↓
Tests
   ↓
/spec-review
   ↓
Verified
```

GitHub Issues should track individual pieces of work.

---

# Current Baseline — v1.6.0

GastroFlow already includes:

* cashier ordering workflow (pickup-ticket "Senha" numbering — never a physical table);
* kitchen workflow, including order edit/delete/reprint;
* menu administration, with search;
* ingredients/components;
* restaurant settings;
* ESC/POS thermal printing;
* asynchronous DB-backed jobs;
* reports;
* JWT authentication with self-service password change (no logout — stateless JWT, documented rationale);
* role-based authorization (`admin`/`manager`/`cashier`/`kitchen`) enforced on `/api/admin/*`;
* no default admin or database credentials — `bin/create-admin` and environment-provided DB config only;
* sanitized production error responses (`APP_ENV=production`);
* `.env` never baked into Docker images;
* configurable CORS;
* SQL migrations;
* Docker Compose;
* `composer.lock` tracked for reproducible builds;
* PHPUnit;
* GitHub Actions CI;
* spec-driven development;
* tagged releases;
* CHANGELOG.

`v1.6.0 — Baseline & Security` (below) is complete — see `CHANGELOG.md` and tag `v1.6.0`. The v2 cycle continues with `v1.7.0 — Domain & Architecture`.

---

# v1.6.0 — Baseline & Security

**Status: Complete.** Tagged `v1.6.0`, documented in `CHANGELOG.md`. Per-subsection status is noted inline below.

## Objective

Remove legacy assumptions, insecure defaults and documentation contradictions.

At the end of v1.6, the repository should accurately represent the real application and be safe to deploy outside a development-only environment.

---

## Project baseline synchronization

Create a code-verified baseline of the current project.

Review and synchronize:

* `README.md`
* `CLAUDE.md`
* architecture documentation
* technical decisions
* API documentation
* roadmap
* current project baseline spec

Remove documentation referring to functionality that no longer reflects the implementation.

**Status (spec 006)**: Verified — `README.md`, `CLAUDE.md`, `docs/architecture.md`, `docs/technical-decisions.md`, the API docs and `specs/000-project-baseline.md` synchronized with the real codebase. Follow-up doc-sync passes (README/ROADMAP updates) continued as later specs in this milestone landed.

---

## Order terminology cleanup

`order_number` is the canonical operational identifier for an order.

Review remaining usage of:

```text
table_number
```

and determine whether each occurrence is:

* obsolete;
* migration-related;
* documentation-only;
* or a genuine future table concept.

Do not use `table_number` as a replacement for order identification.

Any future restaurant table feature must be modeled independently.

### Completion criteria

Searching the active application for old table-based ordering assumptions should not reveal incorrect business behavior.

**Status (spec 010)**: Implemented — confirmed `table_number` is a customer-facing pickup ticket ("Senha"), never a physical table; unified `POST /api/orders`'s request field (was `table`) with `PUT`'s (`table_number`); corrected `README.md`/OpenAPI docs that described a physical-table model. Concurrency-safe numbering and the `order_number` rename itself are deferred to `v1.7.0`'s "Order number integrity".

---

## Application environment

Introduce explicit environment concepts:

```env
APP_ENV=development
APP_DEBUG=true
APP_TIMEZONE=America/Sao_Paulo
```

Supported environments should include at least:

```text
development
test
production
```

Production defaults must never silently enable insecure development behavior.

**Status (spec 011)**: Implemented — `APP_ENV`/`APP_DEBUG`/`APP_TIMEZONE` are now read via `Settings`, documented in `.env.example`; application timezone is configurable without editing Docker/OS config. *(Updated 2026-11-10, spec 080: `Verified` — its last open criterion, the `.env.example` read-back, now has evidence.)*

---

## Production error handling

Detailed application errors may remain available during development.

Production API responses must not expose:

* source paths;
* stack traces;
* SQL details;
* credentials;
* infrastructure information.

Example production response:

```json
{
    "success": false,
    "error": "Internal server error",
    "code": "INTERNAL_ERROR"
}
```

Full exceptions should remain available through application logs.

**Status (spec 012)**: Verified — `APP_ENV=production` responses no longer expose stack trace, file path or SQL detail; full exceptions still logged to `logs/app.log`.

---

## Docker secret handling

Ensure runtime secrets are not embedded into Docker images.

Review:

* Dockerfile;
* `.dockerignore`;
* Compose configuration;
* environment loading.

Production images must not contain:

* `.env`;
* database passwords;
* JWT secrets;
* development-only files;
* local logs.

**Status (spec 013)**: Verified — `.env` is no longer copied into the built Docker image.

---

## Database bootstrap cleanup

Remove globally known default database credentials from schema/bootstrap logic.

Database users and passwords should come from environment/deployment configuration.

Schema migrations should only manage application database structures and data required by GastroFlow itself.

**Status (spec 014)**: Verified — hardcoded DB credentials removed from schema/bootstrap; database users/passwords now come exclusively from environment/deployment configuration.

---

## Administrator bootstrap

Remove permanent default credentials such as:

```text
admin
admin123
```

Provide an explicit administrator creation process.

Suggested:

```bash
php bin/create-admin
```

Requirements:

* secure password hashing;
* duplicate-user validation;
* empty/invalid password rejection;
* no predictable production credentials.

**Status (spec 015)**: Verified — the seeded `admin`/`admin123` row is gone from `001_schema.sql`; `bin/create-admin` creates the first administrator (password confirmed twice, bcrypt hash, duplicate-username/empty-password rejection). Existing, already-initialized databases are unaffected — the schema only runs on a genuinely empty volume.

---

## Authentication hardening

Review the authentication lifecycle.

Define and test:

* token expiration;
* invalid tokens;
* expired tokens;
* logout behavior;
* password changes;
* password hashing;
* login throttling.

Document the authentication strategy clearly.

**Status (spec 016)**: token expiration/invalid/expired handling and password hashing were already correct, just undocumented — now written up in `docs/architecture.md`'s "Authentication" section. Password changes shipped (`PATCH /api/admin/account/password`). Logout was confirmed as a deliberate non-feature (stateless JWT, documented rationale) rather than a gap. **Login throttling is explicitly not done** — deferred to its own follow-up spec (not yet planned), since it needs its own design decisions (per-IP vs per-username tracking, storage mechanism — no Redis/cache exists in this project, so it likely needs a small schema addition — and lockout duration) that don't fit cleanly alongside the rest of this checklist. **Update 2026-10-02 (spec 053)**: login throttling is now done — 10 failures / 15 min per IP + username (30 per IP across usernames) → `429` with `Retry-After` for 15 minutes, stored in `login_attempts`. This closes the last open item of this subsection.

---

## Authorization / RBAC

Move beyond:

```text
authenticated
vs
unauthenticated
```

toward simple role-based authorization.

Suggested roles:

```text
ADMIN
MANAGER
CASHIER
KITCHEN
```

Examples:

* administrative configuration requires admin-level permission;
* cashier mutations require appropriate permission;
* kitchen mutations require appropriate permission;
* reports require authorized access;
* intentionally public endpoints must be explicitly documented.

Avoid over-engineering the permission system.

**Status (spec 018)**: implemented, scoped to `/api/admin/*` only — an explicit decision made before implementation, not an omission. Taken literally, "cashier/kitchen mutations require appropriate permission" would mean moving `/api/orders*`/`/api/kitchen/*` behind login, but those are deliberately public, trusted-network endpoints (see Current Baseline and `docs/architecture.md`) with no login UI; reversing that was judged a much larger, riskier change than adding role checks, and wasn't requested. `users.role` now supports the full suggested set (`admin`, `manager`, `cashier`, `kitchen`), but `cashier`/`kitchen` don't yet gate anything — their operational domain remains the public endpoints above. Within `/api/admin/*`: settings/logs/printer config require `admin`; menu management and reports allow `admin` or `manager`; changing one's own password is open to any authenticated role.

---

## Dependency reproducibility

* version `composer.lock`;
* run `composer validate --strict`;
* run `composer audit`;
* ensure development, CI and Docker use the same dependency graph.

**Status (spec 017)**: Verified — `composer.lock` is now tracked and committed (as of tag `v1.6.0`); `composer validate --strict` and `composer audit` both pass clean.

---

# v1.6 Exit Gate

v1.6 is complete when:

> GastroFlow no longer depends on insecure development defaults and the repository documentation accurately describes the current application.

**Met.** No default admin or database credentials remain, production error responses are sanitized, `.env`/secrets are excluded from Docker images, dependencies are reproducible (`composer.lock` tracked), and `README.md`/`CLAUDE.md`/this roadmap are synchronized with the actual `v1.6.0` implementation.

---

# v1.7.0 — Domain & Architecture

**Status: Complete.** Tagged `v1.7.0`, documented in `CHANGELOG.md`. Per-subsection status is noted inline below (specs 019-029).

## Objective

Make critical restaurant business rules explicit, predictable and testable.

---

## Order number integrity

Define the exact behavior of `order_number`.

Decide whether numbering:

* increases continuously; or
* resets according to an explicit restaurant/business-day rule.

The implementation must be safe under concurrent requests.

Avoid relying on unsafe:

```text
MAX(order_number) + 1
```

behavior without concurrency protection.

Enforce the approved uniqueness rule at database level.

Add concurrency-focused tests.

**Status (spec 019)**: Verified — `order_number` is generated safely under concurrency, scoped per business day (`business_date`), with uniqueness enforced by a database-level unique index rather than an unsafe `MAX(order_number) + 1`. Concurrency tests added.

---

## Order lifecycle

Document and enforce the real order state machine.

Possible model:

```text
PENDING
   ↓
PREPARING
   ↓
READY
   ↓
DONE
```

Cancellation and reopening must be explicit business operations.

Invalid state transitions must fail predictably.

Examples:

```text
CANCELED → READY
```

should not happen unless explicitly supported.

Statuses that are not actually used should not remain merely for theoretical completeness.

**Status (spec 020)**: Verified — the real, minimal state machine is `pending ⇄ done`, `pending → cancelled`, `done → cancelled`, `cancelled` terminal; the unused `preparing`/`ready` enum values (no real kitchen workflow ever implemented them) were dropped rather than kept for theoretical completeness. Soft cancellation (`POST /api/orders/{id}/cancel`) replaced the old hard `DELETE /api/orders/{id}`, preserving the row for history/reporting instead of destroying it. Every transition is guarded: an invalid one (out of `cancelled`) fails with `409`, and a nonexistent order returns `404` consistently.

---

## Pricing domain

Move pricing rules away from persistence code.

Preferred direction:

```text
OrderService
     ↓
PricingService
     ↓
OrderRepository
```

Pricing should explicitly calculate:

* items subtotal;
* packaging;
* discounts, if applicable;
* final total.

Repositories should persist values, not decide restaurant pricing policy.

**Status (spec 026)**: Verified — `PricingService` now centralizes subtotal/packaging/total calculation, previously spread across `OrderRepository` and `PrintService`.

---

## Money representation

Financial calculations must use exact arithmetic.

Avoid binary floating-point arithmetic for money.

Use:

* integer cents; or
* another tested exact Money representation.

MySQL may continue using appropriate `DECIMAL` fields.

Financial rules require dedicated tests.

**Status (spec 021)**: Verified — financial calculations now use `App\Money` (integer cents), eliminating binary floating-point arithmetic for money.

---

## Historical order snapshots

Historical orders must remain accurate after menu changes.

Order items should preserve information required for history, such as:

```text
item name
unit price
packaging value
```

Reports and receipts for old orders should not depend on current menu prices.

**Status (spec 023)**: Verified — item name, unit price and packaging cost are captured at sale time; historical orders/receipts no longer change value when the menu changes later. **Note 2026-10-02**: by client decision, an order the kitchen saves through "Editar Pedido" is re-priced at current menu prices (packaging since spec 050, item and add-on prices since spec 052); names stay snapshotted and orders nobody edits keep their sale-time values.

---

## Order validation

Orders should be rejected before persistence when:

* there are no items;
* a menu item does not exist;
* a menu item is unavailable;
* quantity is invalid;
* quantity is zero or negative;
* quantity exceeds a reasonable limit;
* dining option is invalid;
* notes exceed defined limits.

An invalid menu item must never silently become a zero-price item.

**Status (spec 022)**: Verified — orders with no items, a nonexistent/unavailable menu item, invalid quantity, or an invalid dining option are rejected before persistence. **Known gap, not covered by spec 022**: `order_number` (the manually-typed "Senha") only enforces `lengthMax: 50` — it accepts any string (`"ABC"`, `"999-TESTE"`), even though the cashier UI and the printed/kitchen-facing ticket assume a plain number. Tighten `OrderValidator` to a numeric-only rule and constrain the cashier's `<input type="text" id="orderNumber">` (`public/cashier/index.php`) accordingly — small, self-contained fix, deferred rather than bundled here.

**Status (2026-11-09): gap closed — spec 076.** `order_number`, when sent, must match `^[1-9][0-9]{0,6}$` on create and update (400 otherwise); the cashier and kitchen inputs accept digits only, and the kitchen omits `order_number` from its PATCH when unchanged, so orders saved earlier with a non-numeric senha stay editable. Existing rows are not rewritten.

---

## API error standardization

Create one consistent API error format.

Example:

```json
{
    "success": false,
    "error": "Menu item not found",
    "code": "MENU_ITEM_NOT_FOUND"
}
```

Avoid each controller inventing its own error response shape.

**Status (spec 024)**: Verified — every controller now returns the same `{"success": false, "error": ..., "code": ...}` shape.

---

## Input validation

Add dedicated validation where external input modifies application state.

Priority domains:

* orders;
* menu items;
* ingredients;
* settings;
* authentication;
* users.

Validators validate input shape.

Services enforce business rules.

**Status (spec 027)**: Verified — dedicated validators added for menu items, ingredients, settings and authentication (`MenuItemValidator`, `IngredientValidator`, `SettingsValidator`, `AuthValidator`, joining the existing `OrderValidator` — 5 total, all wrapping `vlucas/valitron`); `/api/admin/ingredients*` routes, previously unwired, are now registered and functional.

---

## Controller responsibilities

Review oversized or unrelated controller responsibilities.

Split controllers when multiple unrelated domains are being handled together.

Example:

```text
AdminController
     ↓
SettingsController
PrinterController
LogController
```

Do not split merely to increase the number of files.

**Status (spec 028)**: Verified — the former `AdminController` was split into `SettingsController`, `PrinterController` and `LogController`, each depending only on what it actually uses.

---

## Persistence boundaries

HTTP concerns and persistence logic should remain separated where useful.

Preferred direction:

```text
Controller
    ↓
Service
    ↓
Repository / Model
```

Repositories should exist when they provide a useful persistence/domain boundary.

Do not introduce empty abstraction layers only for architectural symmetry.

**Status (spec 029)**: Verified — `IngredientController` now goes through `IngredientService`/`IngredientRepository` instead of calling Eloquent directly, closing the last persistence-boundary gap this milestone named. `Dish` remains unreachable dead code (no route references it anywhere) and was intentionally left untouched — reintroducing it, if ever wanted, is new scope, not a gap in this item.

---

## Query performance

Review queries used by growing operational data.

Priority indexes/queries include:

```text
orders.order_number
orders.status
orders.created_at
order_items.order_id
jobs.status
```

Add indexes based on real query patterns.

Avoid speculative optimization.

**Status (spec 025)**: Implemented — investigation found `orders.order_number`, `order_items.order_id` and the `jobs` queue's real filter columns were already adequately indexed; the actual gap was every date filter being written as a non-sargable `whereDate(created_at, ...)`/`DATE(created_at)`, which no index (existing or new) could serve. Fixed by switching every such filter to a direct `business_date` comparison (already indexed since spec 019) — confirmed via a real `EXPLAIN`: full table scan before, index lookup after. No new index or migration was needed.

---

## Pagination

Paginate endpoints that may grow indefinitely.

Example:

```http
GET /api/orders?page=2&per_page=50
```

Suggested metadata:

```json
{
    "page": 2,
    "per_page": 50,
    "total": 830,
    "last_page": 17
}
```

Operational kitchen views may use status/date filtering instead when that better fits the workflow.

**Status (spec 025)**: Investigated, not implemented — no endpoint in the app currently has a reachable code path to an unbounded result set (orders/kitchen views are always scoped to one business day; report endpoints return one row per day/hour or use an explicit `limit`; menu/ingredient lists are small, operator-curated data). Adding `?page=&per_page=` today would be exactly the speculative optimization this milestone's own "Query performance" item warns against. Deferred to the `v2.1.0` Admin Order History feature's own spec, if that feature removes today's implicit one-day bound. *(Updated 2026-11-16, spec 083: the `v2.1.0` fiscal milestone was retired; the deferral now points at the order-history item under "Post-v2.0 — Optional NF-F7 integration".)*

---

# v1.7 Exit Gate

v1.7 is complete when:

> Critical rules involving orders, money and permissions are explicit, testable and no longer depend on incidental controller or repository behavior.

**Met.** Order numbering, lifecycle, pricing, money representation, historical snapshots, input validation and error-format standardization are all now explicit and covered by specs 019-029 (all `Verified`); controller/persistence-boundary cleanup and the query-performance/pagination investigation closed the milestone's remaining architectural items. See `CHANGELOG.md`'s `v1.7.0` entry.

---

# v1.7.1 — client work, outside the milestones

**Status: Released.** Tagged `v1.7.1`, documented in `CHANGELOG.md`.

Not part of any milestone above or below — client-requested features and fixes that landed on `master` between `v1.7.0` and the start of `v1.8.0`: "Monte Seu Prato" (dish assembled at the cashier from the Adicionais, priced server-side, snapshotted per order item), the kitchen side-panel *Ingredientes | Pratos* toggle, the *Pratos Principais Vendidos* report (`GET /api/admin/reports/main-dishes`), and the kitchen order-age timezone fix (specs 030-032, all `Implemented`).

Numbered `v1.7.1` rather than the strict-SemVer `v1.8.0` that its `feat` commits would imply, so that `v1.8.0` stays reserved for the milestone below. Milestone numbers take precedence over the SemVer bump table for out-of-milestone work.

---

# v1.8.0 — Reliability & Quality

**Status: Complete.** Tagged `v1.8.0`, documented in `CHANGELOG.md`. Per-subsection status is noted inline below (specs 033-049, excluding the out-of-milestone client work in 036, 046 and 047). The v2 cycle continues with `v1.9.0 — Community Productization`.

## Objective

Make GastroFlow reliable enough for daily restaurant operation.

---

## Static analysis

Introduce PHPStan.

Start from a realistic baseline.

Increase strictness gradually.

CI should reject new analysis regressions after the baseline is established.

**Status (spec 034)**: Implemented — PHPStan level 5 (`phpstan.neon`), chosen by measurement (107 findings at level 5 vs. 215 at level 6, where the jump is missing type hints on Eloquent models); the 16 remaining findings are frozen in `phpstan-baseline.neon`. CI rejects any new finding beyond that baseline. **Not fully `Verified`**: acceptance criterion AC10 (a deliberate style violation failing CI specifically at the style step, observed on a real PR) was only partially exercised — a real PR's steps were read back confirming all named stages ran in order and passed, but the *failing* case was never pushed to a real PR to observe. Documented as a disclosed gap in `specs/034-static-analysis-and-ci-pipeline.md`, not silently skipped.

---

## Code style

Introduce deterministic style validation.

Possible tools:

* PHP-CS-Fixer;
* PHP_CodeSniffer.

CI should validate formatting/style without silently modifying production code.

**Status (spec 034)**: Implemented (same disclosed gap as "Static analysis" above) — PHP-CS-Fixer with PSR-12 + `declare_strict_types` (`.php-cs-fixer.dist.php`), read-only in CI; one-time reformat applied to 29 files with no logic change (confirmed: `vendor/bin/phpunit` before/after the reformat produced identical results, `OK (133 tests, 231 assertions)`). `.gitattributes` (`eol=lf`) was added in the same spec because without it the style check reported 69 files needing fixes on a Windows checkout and 0 in CI — CI and local results contradicted each other. That line-ending policy was later found incomplete and extended in spec 049.

---

## CI quality pipeline

Target pipeline:

```text
composer validate
        ↓
dependency/security audit
        ↓
static analysis
        ↓
code style
        ↓
unit tests
        ↓
integration tests
```

Failures should clearly indicate their cause.

**Status (spec 034)**: Implemented — `.github/workflows/ci.yml` runs `composer validate --strict` → `composer audit` → PHPStan → PHP-CS-Fixer → PHPUnit, as separately named steps, none with `continue-on-error`, confirmed by reading the file and by a real PR's steps read back from the GitHub API (all ran in order, each under its own name). Spec 035 later added the Integration-suite stage after Unit tests, and spec 048/049 added two more named steps ahead of it (fresh-install labeling, line-ending check) — the ordering principle (fast checks first) held.

---

## Integration tests

Add MySQL-backed integration tests for critical workflows.

Priority:

* authentication;
* authorization;
* order creation;
* order numbering;
* pricing;
* order completion;
* order reopening;
* menu mutations;
* reports;
* job creation.

**Status (spec 035)**: Verified — 26 tests against real MySQL 8.0, covering every priority workflow listed above plus the full cashier → order → kitchen → completion → report journey, exercised through the HTTP layer (no browser automation). Genuine multi-process concurrency tested for real (four separate OS processes contending for the same job and the same order numbering) — the gap spec 033 itself declared and deferred, since `lockForUpdate()` is a no-op under the SQLite the Unit suite uses. Found, as a side effect, the job-completion deadlock fixed by spec 037. The suite refuses to run against a real database (skips if `MYSQL_DATABASE_TEST` is unset, fails loud if it equals `MYSQL_DATABASE`) and runs as its own named CI stage after Unit tests.

---

## End-to-end smoke tests

Use targeted E2E tests for the most important user journey.

Example:

```text
Cashier
   ↓
Create order
   ↓
Kitchen receives order
   ↓
Order progresses
   ↓
Order completes
   ↓
Report reflects operation
```

Do not attempt to test the entire frontend through browser automation — the integration suite
(spec 035) covers the workflows through the HTTP layer, which is faster and far less brittle.

**Amended 2026-09-24 (spec 040).** The original wording banned browser automation outright, and
that turned out to be too broad. Reserve the browser for **what only breaks in a browser**:
interactions between Alpine and Bootstrap's utility classes, enabled/disabled states that depend
on a binding, and elements that appear or disappear by condition.

The cost of not having it was measured, not argued: during spec 039 a block notice **never
disappeared from the screen** because Alpine's `x-show` loses to Bootstrap's
`.d-flex { display: flex !important }`. The API answered "unblocked", the button worked again,
and only the text on screen lied — invisible to all 187 backend tests. A second defect (a toggle
that was disabled without looking disabled) was found the same way.

So: still no sweeping frontend automation, and no duplicating in the browser what the HTTP suite
already proves. A small, justified set of browser tests, with "it only breaks in a browser" as
the admission criterion.

**Status (specs 035, 040)**: Verified — the cashier → order → kitchen → completion → report journey is covered by spec 035's integration suite through the HTTP layer. A separate five-test Playwright suite (spec 040) covers only what breaks exclusively in a browser: the Alpine/Bootstrap interaction that produced spec 039's invisible defect (an API-confirmed "unblocked" state whose banner never disappeared, because Alpine's `x-show` loses to Bootstrap's `.d-flex { display: flex !important }`), enabled/disabled bindings, and elements that appear by condition. Runs against a second app instance on port 8081 (`docker-compose.e2e.yml`) pointed at `restaurant_test`, so it never touches the development database.

---

## Job reliability

The database-backed queue may remain part of GastroFlow Community.

Improve it before replacing it.

**Known failure mode (high priority for this milestone):** `JobService::processNext()` sets `reserved_at = now()` before executing the job, and the claiming query only pulls `whereNull('reserved_at')`. If the worker process dies between reservation and completion — crash, OOM, container killed — the job keeps `reserved_at` set forever. It is claimed but never finishes and is never retried: a silently stuck job with no operator-visible signal.

Jobs should support:

* atomic claiming;
* attempt count;
* retries;
* backoff;
* **stale reservation recovery** — a job reserved longer than a defined timeout must become eligible for re-claiming again (e.g. `reserved_at < now() - N minutes`, or an explicit `reserved_until` column checked by the claiming query instead of a hardcoded window);
* failed state;
* last error information;
* timestamps;
* safe worker execution;
* idempotency where critical.

The `jobs` table itself is currently missing fields needed to observe and diagnose the above; add:

```text
status          (e.g. pending / reserved / failed / completed)
last_error
failed_at
completed_at
```

Reserving without a recovery path is a classic hand-rolled-queue defect — this is precisely what this milestone's reliability objective exists to close before v2.0.

**Status (spec 033)**: Verified — the known failure mode above is closed. A claim now stamps an explicit `reserved_until` deadline, and a sweep before every claim returns an expired reservation to the queue (or marks it `failed` when no attempt remains), without refunding the attempt already consumed, so a job that reliably kills its worker cannot loop forever. `status` (`pending`/`reserved`/`completed`/`failed`), `last_error`, `failed_at` and `completed_at` were added by migration `016`; successful jobs are no longer deleted, and are pruned by retention instead (`QUEUE_RETENTION_DAYS`, default 7). `bin/jobs-status` gives the operator-visible signal this item asked for, and job failures now reach `logs/app.log` via Monolog — so they appear in the Admin log viewer, which the previous `error_log()` call never did. Two corrections to this item's own wording: **atomic claiming was already satisfied** before the spec (`DB::transaction` + `lockForUpdate()`), so no work was needed there; and **idempotency where critical is explicitly not done** — it is deferred to `v2.1.0`'s fiscal issuance job, which carries its own duplicate-prevention acceptance criteria, since reprinting a ticket twice is cosmetic while issuing an NFC-e twice is not. *(Updated 2026-11-16, spec 083: that fiscal job will never exist in Community — issuance and its idempotency belong to NF-F7; GastroFlow's side becomes an idempotency key on the request it sends. Spec 037 has since stopped a completed job from re-running.)* Also still open: concurrent claiming by two workers remains untested, because `lockForUpdate()` is a no-op under the SQLite used by the unit suite — that belongs to this milestone's "Integration tests" item.

---

## Printing reliability

Thermal printing is a core product capability.

Support:

* test printing;
* clear printer configuration;
* connection failure handling;
* retries;
* failed print-job visibility;
* reprinting;
* duplicate-print prevention where practical;
* useful operator error messages.

A printer failure must never remove or invalidate the restaurant order.

**Status (specs 038, 039)**: Verified — an unconfigured printer no longer reports a job as `completed`; `printOrder()` and `printTestPage()` now agree, using a shared error constant. The test-print endpoint responds `503 PRINTER_UNAVAILABLE` with an actionable message (missing IP, or the address that was tried) instead of a sanitized "Internal server error." Three consecutive permanent failures block further printing (counting jobs that failed for good, not attempts — spec 008 already gives 3 attempts per job, so counting attempts would block the printer over one order) until an operator explicitly reactivates it, via two new public endpoints (`GET /api/printer/status`, `POST /api/printer/reset` — public for the same reason `/api/orders*` already is: these screens have no login). **The order is always created regardless of print outcome**, per this item's own hard rule. Duplicate-print prevention on retry is covered by spec 037 (job reliability), not by 038/039 directly — a retried job whose print already succeeded no longer repeats it, closed as a side effect of that spec's completion-phase fix.

---

## Realtime reliability

The kitchen realtime mechanism should be reliable for Community's single-instance model.

Do not introduce additional infrastructure unless required.

Move toward a clear abstraction such as:

```text
OrderService
     ↓
EventPublisher
     ↓
Community event implementation
     ↓
SSE
```

The implementation should support:

* reliable event IDs;
* reconnect behavior where practical;
* event cleanup/retention;
* appropriate kitchen latency;
* safe concurrent operation.

The business domain should not depend directly on the event transport mechanism.

**Status (spec 041)**: Verified — replaced a signal-file SSE mechanism (a per-container temp file, invisible across the `web`/`print-worker` boundary — confirmed broken three times across specs 038-040 before it was the actual subject of any of them) with a MySQL-backed `events` table behind an `EventPublisher` interface; `OrderService` depends only on that interface, never the transport. The SSE stream now emits an `id:` line per event, enabling `EventSource`'s native `Last-Event-ID` reconnection — a kitchen screen that drops for a minute recovers what it missed instead of going stale until a full reload. Retention via `bin/events-prune` (default 2 days, `EVENTS_RETENTION_DAYS`), reusing the same hourly hook that already prunes completed jobs.

---

## Structured logging

Introduce request/correlation IDs.

Important logs should carry relevant context such as:

```text
request_id
user_id
order_id
job_id
event
```

This should make it possible to trace:

```text
HTTP Request
     ↓
Order
     ↓
Job
     ↓
Printing
```

Never log passwords, tokens or secrets.

**Status (spec 042)**: Verified — every HTTP request gets a `request_id` (propagated from an incoming `X-Request-Id` header, or generated as 32 hex characters), present in every log line that request causes — including the global error handler's — and echoed back in the response header. An authenticated request's logs also carry `user_id` (the JWT's `sub`); an anonymous one omits the key entirely rather than logging it empty. The chain survives the async hop: the `request_id` of whoever created an order travels inside the print job's own `payload` (no migration needed — just another JSON key) and reaches the print-outcome log line written minutes later by a fully separate process (`bin/worker`), making `HTTP Request → Order → Job → Printing` traceable end to end in one `app.log`. No password, token, or secret is logged — confirmed by design (no such field is ever passed to the logger context) rather than by a runtime scan.

---

## Audit history

Add business-level audit logging for sensitive administrative operations.

Examples:

```text
User changed menu price
User changed restaurant settings
User changed printer configuration
User reopened an order
User created another user
```

Technical logs and audit history should remain conceptually separate.

**Status (spec 043)**: Verified — a durable, queryable `audit_log` table (its own migration, never pruned, unlike `jobs`/`events`) records actor, action, affected entity, and relevant details for: menu item price changes (`PATCH /api/admin/items/{id}`), settings changes including printer configuration (`PUT /api/admin/settings` — already the same single endpoint for both, no separate endpoint existed to split), order reopening (`POST /api/orders/{id}/uncomplete`), and user creation via `bin/create-admin` (no HTTP endpoint exists for this; covered anyway, with a null actor — there is genuinely no authenticated user in a CLI process, not merely a missing one). New `GET /api/admin/audit-log` endpoint plus `public/admin/audit-log.php`, matching the existing technical-log viewer's pattern. Kept conceptually and physically separate from `app.log`/Monolog, per this item's own explicit instruction.

---

## Health checks

Provide at least:

```http
GET /health/live
GET /health/ready
```

Readiness should reflect important dependencies such as database availability.

**Status (spec 044)**: Verified — `GET /health/live` always returns `200` with no dependency check; `GET /health/ready` runs a real query through the existing Eloquent/Capsule connection and returns `200`/`503 DB_UNAVAILABLE` accordingly, verified manually against the local Docker Compose stack (stopped `db`, observed `503`, restarted `db`, observed `200` again). Both are unauthenticated, matching the existing `/api/printer/status` precedent. Deliberately **not done** as part of this item: wiring a Docker Compose `HEALTHCHECK` directive to these endpoints — the current image has no `curl`/`wget` installed, and adding one is an unrequested dependency change; left as an explicit, non-blocking follow-up if wanted.

---

## Migration reliability

Keep the custom migration system if it remains reliable.

Ensure:

* deterministic migration order;
* migration tracking;
* clear failure behavior;
* fresh-install testing;
* upgrade testing;
* CI migration validation.

Do not replace it solely for framework consistency.

**Refined 2026-09-26 (external review of this milestone's remaining items).** `App\Database\MigrationRunner` already orders `.sql` files deterministically (`strcmp` on filename) and records each applied file's name + md5 in a `migrations` table, aborting on the first failure. What it does **not** do today, and what this item should actually close:

* **Hash-divergence detection**: the md5 is recorded but never compared afterward — an already-applied migration file edited in place (accidentally or otherwise) goes undetected. At minimum, `bin/migrate` should refuse to proceed (or loudly warn) when a tracked migration's current file hash no longer matches what was recorded at apply time.
* **Fresh-install test**: CI already runs `common/sql/001_schema.sql` + `bin/migrate` against an empty database (see `.github/workflows/ci.yml`), which covers this reasonably well — worth confirming explicitly as a named, intentional test rather than an incidental side effect of the CI job ordering.
* **A real upgrade test, `v1.7.x → HEAD`**: distinct from the fresh-install case above — start from a database at the last `v1.7.x` tag's schema state, run every migration since, and confirm both success and that historical data survives. CI's current setup always starts empty; it does not exercise this path.
* **Rollback sophistication is explicitly de-prioritized.** The above three points matter more for Community than a `down()`/rollback mechanism — forward-only remains the right choice per this item's own existing instruction not to replace the system for framework consistency alone.

Tracked in Trello card "[v1.8] Migration reliability".

**Status (spec 048)**: Verified — `MigrationRunner` now refuses to proceed when an already-tracked migration file's current content no longer matches what was recorded at apply time, comparing line-ending-normalized hashes so a `.gitattributes` normalization (spec 034) is never mistaken for tampering; confirmed necessary in practice, since 10 of the 14 migrations that existed at `v1.7.1` differ from today's checkout by line endings alone. An explicit, non-default `bin/migrate --trust-current-hashes` reconciles the one-time consequence for a database migrated before this shipped — exercised for real against both the shared `restaurant_test` database and this project's own development database. CI's fresh-install steps are now named as such. A new `tests/Integration/MigrationUpgradeTest.php` builds the exact `v1.7.1`-tagged schema/migration state (via `git show`, requiring CI's checkout to fetch full history/tags now), seeds a historical row, runs the current `MigrationRunner`, and confirms both success and that the row survives to `HEAD`. Rollback sophistication remains explicitly out of scope, per this item's own instruction. **Not covered by this item**: the pre-existing duplicate migration-number filenames (`009`/`010` collisions) found during investigation — unsafe to rename retroactively, left as a separate follow-up; and a tracked migration whose file was deleted (rather than edited) is not detected.

---

## Line endings (LF vs CRLF)

`.gitattributes` (spec 034) declares `*.php text eol=lf`, but `core.autocrlf=true` on a Windows
clone still wins in practice: files are checked out as CRLF, git then reports them permanently
modified against the `eol=lf` normalization, and `checkout`/`pull`/branch switching get blocked
by changes that contain **no content difference at all**. This was hit for real on 2026-09-24
and cost a working session several minutes of unblocking.

Two blobs had also been committed with CRLF while every sibling file was LF, depending on which
tool wrote them — so the inconsistency reaches the repository, not just the working tree.

Decide and document one policy, then make it hold without relying on each developer's local
git config:

* whether `core.autocrlf` should be set (and to what) for this repository, or whether
  `.gitattributes` alone is meant to govern;
* whether a check belongs in CI, so a CRLF blob cannot be committed again;
* how a Windows clone is expected to be set up, in the installation docs.

A rule that only works when each person configures their machine correctly is not a rule.

**Status (spec 049)**: Verified — `.gitattributes` alone governs, extended to cover every tracked text path a full-repo audit (`git ls-files --eol`, 255 tracked files) found ungoverned (38 paths: extensionless `bin/*` scripts, `.dockerignore`, `Dockerfile`, `.gitignore`, `composer.lock`, `*.js`/`*.css`/`*.html`/`*.yaml`/`*.ini`/`*.webmanifest`/`*.sh`). A dedicated renormalization commit fixed the real, pre-existing problem — 8 files genuinely committed with CRLF blobs plus one (`.gitignore`) with mixed CRLF/LF, all predating spec 034 and never re-committed since — confirmed line-ending-only via `git diff --ignore-space-at-eol` before committing. A new CI step (no new dependency, pure `git`) now fails the build if any tracked file's blob has CRLF/mixed line endings, tested against both the real fixed repository and a deliberately forced CRLF blob (bypassing the clean filter, the same way the original 9 files became CRLF). `README.md` documents the recommended `core.autocrlf false` and the local re-checkout remediation for an already-affected working tree. That remediation was itself exercised for real: this session's own machine was confirmed affected (75 tracked files with working-tree-only CRLF despite correct LF blobs) and the assistant's own attempt to run it was refused by this repository's AI-safety hook (`git reset --hard` blocked as destructive, even with prior explicit user confirmation) — the user ran the documented commands manually instead, and the result was confirmed directly afterward: 75 → 0 affected files, `vendor/bin/php-cs-fixer` dropped from 3 flagged files (`bin/migrate`, `bin/worker`, `bin/create-admin`) to 0.

---

## Backup & restore

Document and test database recovery.

Provide clear procedures for:

```text
backup
restore
```

Before v2.0, perform an actual restore test.

A backup that has never been restored is not considered verified.

**Status (spec 045)**: Verified — `bin/backup-db` and `bin/restore-db` (host-run, not inside the `web` container, which has no MySQL client — only `pdo_mysql`) shell out to the `db` container's own `mysqldump`/`mysql`/`gzip` (already in the official `mysql:8.0` image), with credentials read from that container's own environment, never from the host `.env`. `bin/restore-db` defaults to the most recent file under `backups/`, accepts a named file otherwise, and requires typing `RESTAURAR` (or `--yes`) before running — a plain `mysqldump` output drops and recreates every table (`--opt`'s default `--add-drop-table`), so this isn't optional. The restore path was actually exercised: a real backup of the development database was restored into a throwaway database created for the purpose (never `restaurant`/`restaurant_test`), and row counts matched exactly. That throwaway database itself was **not** dropped afterward — the cleanup `DROP DATABASE` was refused by this repo's own AI-safety hook, and the decision (disclosed, not forced through) was to leave it rather than route around the hook; it holds only a copy of already-backed-up data and isn't referenced anywhere in the app. **Not covered by this item**: a written disaster-recovery runbook/doc page — that belongs to `v1.9.0`'s "Documentation structure" item, which already lists a future Backup & Restore doc; this item only delivers the two commands plus their own usage-header documentation and a `CLAUDE.md` entry.

---

# v1.8 Exit Gate

v1.8 is complete when:

> Failures involving printing, jobs, realtime, database access or application code can be detected, understood and recovered from without corrupting restaurant operations.

**Met (audited 2026-09-27).** Every subsection of this milestone now carries a `Status` line above, each backed by real validation evidence in its own spec: printing failures are detected and blocked without ever invalidating the order (specs 038-039); job failures are retried, time out safely, and are operator-visible (spec 033, tested under real concurrency by spec 035); realtime delivery survives a container restart or reconnect (spec 041); database unavailability is detected (`/health/ready`, spec 044) and recoverable (`bin/backup-db`/`bin/restore-db`, spec 045, exercised for real); application-code regressions are caught by CI (PHPStan + PHP-CS-Fixer + PHPUnit, spec 034) before they reach `master`. Migration integrity (spec 048) and a reproducible line-ending policy (spec 049) close out the milestone's remaining infrastructure debt.

Two honest caveats, neither blocking the gate's own substantive claim: spec 034's acceptance criterion for a *deliberately failing* CI run was only partially exercised (a passing run was observed on a real PR; a genuine style-violation failure was not) — a gap in how thoroughly that one check was proven, not in whether the pipeline itself works, which every other spec's own CI run since has continued to confirm. And this milestone's items were investigated and closed one at a time across many specs and sessions rather than audited as a whole until this pass — this note exists precisely so that gap doesn't recur silently for `v1.9.0`.

---

# v1.8.1 — client work, outside the milestones

**Status: Released.** Tagged `v1.8.1` (2026-10-02), documented in `CHANGELOG.md`.

Not part of any milestone — client-requested work landing on `master` after `v1.8.0`:

- Packaging fee for `viagem_simples`/`viagem_vip` taken from the price of the linked Admin menu item instead of hardcoded R$ 1,00/2,00 (spec 050, `Verified`, PR #29).
- Admin UI redesign: shared layout/sidebar for the 6 admin pages, one login + session helper (`public/admin/auth.js`), Cardápio toolbar and modals (spec 051, `Verified`, PR #31).

Numbered as a `v1.8.x` patch, same rule as `v1.7.1`: `v1.9.0` stays reserved for the milestone below.

# v1.8.2 — client work, outside the milestones

**Status: Released.** Tagged `v1.8.2` (2026-10-02), documented in `CHANGELOG.md`.

- Saving the kitchen's "Editar Pedido" re-prices each item from the current Admin menu — item price, "Monte Seu Prato" add-ons, packaging fee on every save; names stay snapshotted (spec 052, `Verified`, PR #34).
- Process: at most one pull request per spec, carrying its changelog entry and docs pass (`CLAUDE.md`, PR #35).

---

# v1.8.3 — security follow-up, outside the milestones

**Status: Released.** Tagged `v1.8.3` (2026-10-03), documented in `CHANGELOG.md`.

- Login throttling: 10 failures / 15 min per client IP + username (30 per IP across usernames) → `429 TOO_MANY_LOGIN_ATTEMPTS` with `Retry-After` for 15 minutes, stored in `login_attempts` (migration 020). Closes the last open item of `v1.6.0`'s "Authentication hardening" (spec 053, `Verified`, PR #37).

---

# v1.8.4 — security follow-up, outside the milestones

**Status: Released.** Tagged `v1.8.4` (2026-11-01), documented in `CHANGELOG.md`. Cut from `v1.8.3` on the `release/1.8.x` branch (PR #60), without the v1.9 work on `master`, so the tag is not in `master`'s history. It predates the release workflow on that branch, so it published no image. *(Corrected 2026-11-02: this also said it published no GitHub Release, but one exists, created by hand.)*

- PHP pinned to `php:8.2.35-apache` against PHP2Shell (spec 059), and the `COPY legacy/` line that broke the image build on a fresh clone removed (same fix as spec 062).

---

# v1.8.5 — security follow-up, outside the milestones

**Status: Released.** Tagged `v1.8.5` (2026-11-02), documented in `CHANGELOG.md`. Cut from `v1.8.4` on the `release/1.8.x` branch (PR #63), without the v1.9 work on `master`, so the tag is not in `master`'s history. Like `v1.8.4`, it published no image, because the release workflow is not on that branch, and its GitHub Release was created by hand. *(Corrected 2026-11-02: this first said it published no GitHub Release.)*

- PHP errors out of the response and argument values out of stack traces (specs 073 and 074, advisory GHSA-rp7v-47mr-x2wx): a failed database connection exposed the database user and the first 15 characters of its password.

---

# v1.8.6 — client work, outside the milestones

**Status: Released.** Tagged `v1.8.6` (2026-11-09), documented in `CHANGELOG.md`. Unlike `v1.8.4` and `v1.8.5`, cut from `master` (owner's decision, 2026-11-09): the three items below were built on top of the v1.9 work (spec 070 needs the locally served Tom Select from spec 055; migrations 021/022 come after spec 061), so a backport to `release/1.8.x` was not viable. The tag therefore also carries the v1.9.0 items already on `master`, while `v1.9.0` stays reserved for the milestone itself. Being on `master`, it is the first `v1.8.x` published by the release workflow (spec 072).

- Per-item discount in the cashier and the kitchen's "Editar Pedido", with an Admin cap, net reports and the discount on the ticket (spec 058, `Verified`, PR #44).
- Add-on search in "Monte Seu Prato" (spec 070, `Verified`, PR #57).
- "Imprimir a logo no cupom" switch in the Admin (spec 075, `Verified`, PRs #66 and #67).

---

# v1.9.0 — Community Productization

**Status: Complete.** Tagged `v1.9.0` (2026-11-09), documented in `CHANGELOG.md`. Per-item status is noted inline below (the out-of-milestone client work in specs 058, 070 and 075 was released as `v1.8.6`); the Exit Gate was closed by the owner's decision — see its status. The v2 cycle continues with `v2.0.0 Release Candidate`.

## Objective

Turn GastroFlow from a project primarily operated by its developer into a product another person can install and run.

---

## Local frontend dependencies

Remove critical runtime dependency on third-party CDNs.

Bundle operational dependencies locally.

Candidates:

* Alpine.js;
* Bootstrap;
* Chart.js;
* icons;
* frontend assets.

Introduce an appropriate frontend build process such as Vite.

After installation, core restaurant operation should not require internet access.

**Status (2026-10-03): implemented by spec 055.** All operational assets are served from `public/vendor/<lib>-<version>/`, pinned and byte-identical to upstream (inventory, licenses and SHA-256 in `public/vendor/README.md`); a Playwright test blocks every off-origin request and checks the cashier, kitchen and admin screens. **The "build process such as Vite" above was deliberately not adopted** (user decision, 2026-10-03): every library already ships a ready-to-serve minified file, so copying it reaches the goal — offline operation — without putting Node in every install and upgrade, and `public/` keeps its no-build rule (`CLAUDE.md`, spec 051). Swagger UI at `/api/docs/` stays on a CDN (developer page, not operation).

---

## Shared frontend infrastructure

Centralize repeated frontend behavior.

Examples:

```text
API client
authentication
401 handling
network errors
loading states
toast/messages
theme
```

Avoid each screen implementing independent network behavior.

**Status (2026-10-05): implemented by spec 056.** `public/assets/js/gf.js` (`GF.api` + `GF.ui()`) is the single API client, toast and theme implementation for the cashier, kitchen and admin; `GFAdmin` keeps only the Admin's session, Bearer token, 401/403 and confirm dialog. "Authentication / 401 handling" stays in `GFAdmin` on purpose: the cashier and kitchen endpoints are unauthenticated by design. "Loading states" were deliberately not centralized (per-action page state; see `docs/technical-decisions.md`). Network errors carry `network: true` for the next item, "Connection awareness".

---

## Connection awareness

Cashier and kitchen interfaces should clearly communicate backend/network status.

Examples:

```text
Connected
Reconnecting...
Connection lost
```

A stale kitchen interface should never silently look healthy.

**Status (2026-10-07): implemented by spec 057.** `GF.ui()` (`public/assets/js/gf.js`) keeps a `connection` state fed by a 5 s heartbeat on `GET /health/ready` (so "database down" also reads as lost) and, in the kitchen, by the `EventSource`; the nav pill (`public/_partials/connection-status.php`) shows Conectado / Reconectando… / Conexão perdida, with a banner after 15 s. On recovery the kitchen refetches its orders and the cashier reloads an empty menu. Known gap, left as a follow-up: a stream that hangs while staying open is not detected (needs a server-side ping event).

---

## LAN operation without internet

Verify GastroFlow's core workflow with WAN access disabled.

Test:

* cashier;
* kitchen;
* administration;
* database;
* printing;
* local assets.

Goal:

> A restaurant with a functioning local network can continue normal GastroFlow operation during an internet outage.

**Status (2026-10-07): spec 060.** Investigation found no runtime internet dependency left (no outbound calls in the backend, local assets since spec 055, printer by IP, no secure-context-only browser APIs). Spec 060 extends the offline browser test to every Admin page, adds `restart: unless-stopped` to `db`/`web`, and documents LAN operation in `README.md`. The verification itself — the full workflow from a second device with the WAN actually disconnected — is recorded in the spec's Validation evidence.

---

## Clean initial database

The default installation must not contain restaurant-specific production information.

Separate:

```text
schema
```

from:

```text
optional demo data
```

If useful, provide:

```bash
php bin/seed-demo
```

A fresh production installation should start clean.

**Status (2026-10-26): spec 061.** `001_schema.sql` seeds only the structural categories and the two packaging items, plus a `fresh_install` marker; migration `022_clean_fresh_install.sql` removes the client menu older migrations still insert — only on a database carrying that marker, so existing installs are untouched (proven by `MigrationUpgradeTest`). `bin/seed-demo` creates a fictional menu when there is none.

---

## Installation experience

A new user should be able to follow documentation similar to:

```text
Clone repository
      ↓
Copy environment template
      ↓
Configure application
      ↓
Start Docker
      ↓
Run migrations
      ↓
Create administrator
      ↓
Open GastroFlow
```

No source-code editing should be required for normal installation.

**Status (2026-10-26): spec 062.** `docs/installation.md` (13 steps + troubleshooting) and `docs/commands.md`; README quickstart fixed (it lacked `composer install` and `bin/migrate`, so following it gave HTTP 500); `001_schema.sql` no longer hard-codes the `restaurant` database; `.env.example` production defaults; MySQL published on `127.0.0.1` only; the image no longer fails to build on a fresh clone (dead `COPY legacy/`, found by the clean-room run). The pass/fail test below — someone else installing — remains the v1.9 Exit Gate.

**Added 2026-09-26.** The concrete test for this milestone: someone other than the person who wrote GastroFlow can download it, configure it, create an administrator, bring up `web` + MySQL + `print-worker`, configure the printer, take a backup, and upgrade to a newer version — all without the original author touching their terminal. Not a new requirement, just this milestone's existing goal stated as a pass/fail scenario, so it doesn't get diluted into a checklist of smaller, individually-satisfiable items that miss the real test.

---

## Upgrade process

Document the supported update procedure.

Example:

```text
Backup
   ↓
Update source/image
   ↓
Install dependencies
   ↓
Run migrations
   ↓
Restart services
   ↓
Validate installation
```

Existing restaurant data must remain intact.

**Status (2026-10-27): spec 063.** `docs/upgrading.md` (backup → `git pull` on `master` *(corrected 2026-10-27, spec 064: `git fetch --tags` + `git checkout <release tag>` — restaurants run releases, `master` is development)* → `.env` → `up -d --build` → `composer install` → `bin/migrate` → validate; rollback with the backup). `bin/migrate --status` (read-only, exit 1 when pending) and `GET /health/ready` → 503 `MIGRATIONS_PENDING` while a migration is pending. Rehearsed from an old `master` with the pilot menu and orders (spec's Validation evidence).

---

## Printer documentation

Create practical documentation for thermal printing.

Include:

* supported ESC/POS expectations;
* network configuration;
* printer address configuration;
* test print;
* common failures;
* troubleshooting.

**Status (2026-10-27): spec 065.** `docs/printing.md` (what works — raw TCP 9100, no USB, 32 columns —, network, Admin setup and test print, queue/retry/block/reactivate, troubleshooting, commands). Writing it found that **the logo never printed on any install**: the image had no GD (escpos-php needs GD or Imagick), and even with GD, escpos-php 2.2 rejects PHP 8's `GdImage` objects. Fixed: GD in the image and in CI, the logo decoded and rastered by `PrintService` (scaled to 384 dots), uploads stored as real PNG, and Admin warns when the logo can't print. Pending: the owner's test print with the logo on real hardware.

---

## Separate deployment: development × Community production

*Added 2026-10-27 (owner's v1.9 closing plan).* `docker-compose.yml` bind-mounts the source into the containers, so code goes live the moment `git checkout` finishes — before `bin/migrate` runs (`docs/upgrading.md` › "Why the order matters"). That is right for development and wrong for a restaurant.

* a production compose that runs the built image — code, `vendor/` and assets inside it — with only data (database volume, logo, logs, backups) mounted;
* the development compose keeps the bind mounts;
* installation and upgrade guides move to the production one.

**Status (2026-10-30): spec 066.** `docker-compose.yml` is now the production compose: `web`/`print-worker` run the built image (code, `vendor/`, assets inside; only `.env:ro` and the `uploads`/`logs` volumes mounted) and wait for a one-shot `migrate` service, so new code can never serve before its migrations; `/version` reads a `VERSION` file baked in at build time. The old compose is `docker-compose.dev.yml` (`COMPOSE_FILE` in `.env`). Uploaded logos moved to `public/uploads/` — before, they overwrote the tracked GastroFlow logo, leaving every install that set one with a modified working tree. Installation, upgrading and commands guides rewritten for it; validated on a separate Compose project (fresh install, failed migration, data surviving recreation, an existing database switched over).

---

## Documentation structure

Before Community v2, documentation should cover at least:

```text
README
Installation
Configuration
Architecture
Security
Printing
Backup & Restore
Upgrading
API
Troubleshooting
Contributing
```

Documentation should reflect actual behavior.

**Status (2026-10-31): spec 067.** New `docs/configuration.md` (every `.env` variable and Admin setting), `docs/security.md` (trusted-LAN model, what needs a login, roles, sessions and `JWT_SECRET` rotation, secrets, known limitations), `docs/backup-and-restore.md` (database + logo + `.env`, off-server copies, scheduling, same-server and new-server restore) and `docs/troubleshooting.md` (first checks, symptom tables, links to each guide's own table); README's Documentation table lists them with the API reference (`/api/docs/`). Existing: Installation, Upgrading, Printing (specs 062, 063, 065), Architecture, README. Contributing is closing-order item 5. Writing them found that `bin/backup-db` saves the database only (logo and `.env` documented as manual steps) and that `logs/app.log` is never rotated — both on the Backlog.

---

## Open-source readiness

Before the official Community release:

* choose an explicit license;
* create/update `CONTRIBUTING.md`;
* create `SECURITY.md`;
* document vulnerability reporting;
* define contribution expectations;
* define support expectations.

The license must be an intentional project decision.

**Status (2026-10-31): license done — spec 068.** The owner chose the **Apache License 2.0**: `LICENSE` (the ASF text, unmodified), `NOTICE` (Copyright 2025-2026 FocusEven (Henry Sampaio)), `composer.json` `"license": "Apache-2.0"` (was `"proprietary"`), README › License, and each library in `public/vendor/` with its own license file from the pinned version. Every surviving line in `git blame` is the owner's, so no one else's consent was needed. `CONTRIBUTING.md`, `SECURITY.md` and the support expectations remain — closing order item 5.

**Status (2026-10-31): done — spec 071.** `SECURITY.md` (one channel: GitHub private vulnerability reporting, now enabled on the repository; no response deadline promised; fixes only for the latest release, always as a new tag; scope), `CONTRIBUTING.md` (setup on the development compose, the checks CI runs with the real commands, conventions, commits/branches/specs/PRs, Apache-2.0 contributions without a CLA) and `SUPPORT.md` (support policy, below). The new-issue page links to the private report form.

---

## Community support policy

GastroFlow Community should define what maintainers commit to supporting.

Community 2.x may continue receiving:

* security fixes;
* critical bug fixes;
* dependency updates;
* compatibility improvements;
* documentation;
* selected community contributions.

No promise should be made that every future GastroFlow capability will be added to Community.

**Status (2026-10-31): done — spec 071.** Published as `SUPPORT.md`: where to ask (issues; security via `SECURITY.md`; no private or paid channel), only the latest release supported (fixes as new tags; until `v2.0.0` the most recent tag, then the latest `2.x` minor), the list above, and what is not promised (response times, every future capability, older releases, `master`, modified installations).

---

## Release automation

*Note 2026-10-27 (spec 064): the install and upgrade guides now check out release tags, so a restaurant only ever runs a tagged release. This item is what makes publishing a release (and therefore shipping a fix to restaurants) cheap.*

For official release tags:

```text
Git tag
   ↓
CI
   ↓
Quality checks
   ↓
Tests
   ↓
Build
   ↓
Release artifacts
   ↓
GitHub Release
```

If Docker images are published, use versioned tags.

Example:

```text
2.0.0
2.0
2
```

Avoid relying only on:

```text
latest
```

**Status (2026-10-31): done — spec 072.** `.github/workflows/release.yml`: a pushed `v*` tag runs the full CI (`ci.yml`, now reusable) on the tagged commit → refuses to go on unless `CHANGELOG.md` has a dated section for the tag → builds the amd64 image (with `/version` answering the tag) and pushes it to `ghcr.io/focusevengithub/gastroflow` as `X.Y.Z`, plus `X.Y`/`X` only when it is the highest of its line (pre-releases only the exact tag; no `latest`) → creates the GitHub Release with that CHANGELOG section as notes. Write permissions only on the two publishing jobs. A PR touching the workflow, its scripts or the `Dockerfile` runs a dry-run that publishes nothing. The procedure is in `docs/COMMIT_CONVENTION.md` › "Release & Changelog Workflow" (rewritten). The install/upgrade guides keep building from source; the first real run is the `v1.9.0` tag. *(Corrected 2026-11-09: the first real run was the `v1.8.6` tag — run 42728097358, every job green.)*

---

## Closing order

*Agreed with the owner on 2026-10-27.* The remaining v1.9 items, in this order:

1. Printer documentation — spec 065;
2. Separate deployment: development × Community production — spec 066;
3. Documentation structure — the docs still missing (security, configuration, backup & restore, troubleshooting);
4. License (Open-source readiness — an owner decision);
5. `SECURITY.md`, `CONTRIBUTING.md` and the Community support policy — spec 071;
6. Release automation (release artifacts, versioned image) — spec 072;
7. The Exit Gate below: someone who didn't write GastroFlow installs it from the docs;

then `v1.9.0` → `v2.0.0-rc.1` → release blockers only → `v2.0.0`. "Stable = release tag, `master` = development" is already done (spec 064).

---

# v1.9 Exit Gate

v1.9 is complete when:

> A developer unfamiliar with GastroFlow can install the project from the documentation, create an administrator, configure the restaurant, create an order, operate the kitchen and print successfully without modifying application source code.

**Status (2026-11-09): closed by the owner's decision, printing not covered by this run.** Someone who did not write GastroFlow, describing himself as a layperson, installed it on his own machine from the repository and the documentation, on 2026-11-09 (link sent at 19:32, working at 20:08), and found it easy. As reported by the owner (not observed here), he then created the administrator, configured the restaurant and its menu, created an order in the cashier and operated it in the kitchen, without touching source code. Two gaps, accepted by the owner: **he did not print** — no thermal printer was used in this run; printing on real hardware rests on the owner's own test prints at a client (specs 065 and 075) — and he installed `master`, not a tag; at that hour `master` differed from `v1.8.6` only in documentation. His one question, how to uninstall, had no answer in the docs; `docs/installation.md` › "Uninstalling" now gives it.

---

# v2.0.0 Release Candidate

**Status: Complete.** `v2.0.0-rc.1` tagged 2026-11-23 (spec 086), with no new feature since `v1.9.0` other than the inert NF-F7 connection test (spec 084). Validation against it found no blocker, so `rc.2` was not needed and `v2.0.0` was cut from the same code, with documentation corrections only.

Once v1.9 is complete, development enters release-candidate mode.

During the RC cycle, only the following should normally be accepted:

* bug fixes;
* security fixes;
* documentation corrections;
* release blockers;
* dependency fixes.

Avoid introducing significant new product features during the release candidate.

Possible progression:

```text
v2.0.0-rc.1
      ↓
validation
      ↓
v2.0.0-rc.2
      ↓
final fixes
      ↓
v2.0.0
```

---

# v2.0 Verification Matrix

**Status (2026-11-24): complete — spec 086.** Passed against `v2.0.0-rc.1` (tag on `97ced23`, published as a pre-release on 2026-11-23). Every item names its evidence in `specs/086-v2-verification-matrix.md`: an automated test by name, a command run against the rc.1 (Quality, E2E, a clean install from `docs/installation.md`, a real backup → restore), or the owner's validation (pilot upgraded to the rc.1, a real ticket printed, the cashier without WAN on 2026-11-24; the 2026-11-10 run for the rest). No release blocker was found, so there is no `rc.2`.

## Fresh installation

* [x] Clone/install from a clean environment
* [x] Follow documented configuration only
* [x] Containers/services start successfully
* [x] Database migrations succeed
* [x] Administrator can be created
* [x] No private restaurant data exists in the default database
* [x] Application becomes usable without source-code modifications

---

## Authentication

* [x] Valid login works
* [x] Invalid login fails safely
* [x] Expired authentication fails safely
* [x] Invalid tokens are rejected
* [x] Roles are enforced
* [x] Unauthorized operations are blocked
* [x] Password changes work

---

## Ordering

* [x] Order creation succeeds
* [x] `order_number` is generated correctly
* [x] Concurrent order creation does not produce duplicate numbers
* [x] Invalid items are rejected
* [x] Invalid quantities are rejected
* [x] Pricing is exact
* [x] Historical item name remains correct
* [x] Historical price remains correct

---

## Kitchen

* [x] New orders appear correctly
* [x] Order status transitions work
* [x] Invalid transitions fail
* [x] Reopening behaves as documented
* [x] Realtime reconnection works
* [x] Network failure is visible to the operator

---

## Printing

* [x] Test print works
* [x] Order printing works
* [x] Printer failure does not lose the order
* [x] Failed prints are visible
* [x] Retry works
* [x] Reprint works

---

## Reports

* [x] Sales totals match actual orders
* [x] Historical prices are respected
* [x] Date filtering works
* [x] Timezone boundaries behave correctly
* [x] Pagination works where applicable — *not applicable: no endpoint returns an unbounded result (spec 025)*

---

## Jobs

* [x] Jobs are claimed safely
* [x] Failed jobs can retry
* [x] Attempt count is tracked
* [x] Failed jobs expose meaningful diagnostics
* [x] Multiple worker execution does not duplicate critical work

---

## Recovery

* [x] Database backup succeeds
* [x] Database restore succeeds
* [x] GastroFlow works after restore
* [x] Recovery procedure matches documentation

---

## Network

* [x] Cashier works without WAN access
* [x] Kitchen works without WAN access
* [x] Printing works without WAN access
* [x] Local frontend dependencies work without WAN access

---

## Upgrade

* [x] Supported v1.x installation can be upgraded
* [x] Existing orders survive
* [x] Existing users survive
* [x] Existing settings survive
* [x] Migrations preserve historical information

---

## Quality

* [x] `composer validate` passes
* [x] Dependency audit passes or exceptions are documented
* [x] Static analysis passes
* [x] Code style validation passes
* [x] Unit tests pass
* [x] Integration tests pass
* [x] Core E2E smoke flow passes

---

## Documentation

* [x] README reflects actual functionality
* [x] CLAUDE.md reflects actual tooling/workflow
* [x] Architecture documentation reflects code
* [x] Technical decisions reflect current implementation
* [x] Installation instructions were tested
* [x] Backup instructions were tested
* [x] Printing instructions were tested
* [x] CHANGELOG is complete

---

# GastroFlow Community v2.0.0

When all release gates are satisfied:

```bash
git tag -a v2.0.0 -m "GastroFlow Community 2.0"
```

v2.0.0 represents:

> **The first official stable release of GastroFlow Community.**

The Community v2 promise is:

> A secure, tested, documented and self-hostable restaurant management system intentionally designed to operate one restaurant location reliably.

---

# Community 2.x Maintenance

After v2.0.0, GastroFlow Community enters a stable maintenance lifecycle.

Examples of appropriate Community 2.x releases:

```text
v2.0.1 — critical bug fix
v2.0.2 — security/dependency fix
v2.1.0 — small feature release
v2.1.1 — regression fix
```

Community may continue evolving, but stability takes priority over rapid feature expansion.

*(Updated 2026-11-16, spec 083: the example above used to read `v2.1.0 — Fiscal / NFC-e`, and this paragraph announced it as the first 2.x feature milestone. That milestone was retired — see the next section.)*

## v2.0.1 — client work

**Status: Released.** Tagged `v2.0.1` (2026-12-14), documented in `CHANGELOG.md`. It is a patch number because this is client work, not a milestone: `2.1` stays reserved for the fiscal area (see below).

- Per-item "Aparece na Cozinha" switch in the Admin, with migration `023_menu_item_show_in_kitchen.sql` (spec 087, issue #80, PR #84).
- Repository links point to `FocusEvenGitHub/GastroFlow-Community` (spec 088, PR #85).
- Clearer message when the kitchen removes an order's only item (spec 090, PR #86).
- `composer audit` ignores the two Carbon 2 advisories until Illuminate is upgraded (spec 091, PR #87).

---

# Post-v2.0 — Optional NF-F7 integration

**Decision (owner, 2026-11-10; recorded here 2026-11-16, spec 083): the fiscal engine does not belong to GastroFlow Community.** This section replaces the former `v2.1.0 — Fiscal / NFC-e` milestone, which planned to issue NFC-e directly against SEFAZ from inside GastroFlow (NFePHP, A1 certificate upload, CSC, XML signing, a `fiscal_documents` table, DANFE printing). None of that was ever implemented — no fiscal code, dependency, table or setting exists in the repository. The retired plan remains readable in the Git history: `git show v1.9.0:docs/ROADMAP.md`.

## Boundary

* **GastroFlow Community** — restaurant, cashier, kitchen, orders, reports, printing, and an *optional* integration with an external fiscal service.
* **NF-F7 (FocusEven Fiscal)** — a separate product: fiscal issuance, certificates, NFC-e/NFS-e, layouts/XSD, official providers, fiscal documents, idempotency/reconciliation, DANFE and fiscal rules.

*(Updated 2026-11-21, [ADR 0001](adr/0001-descontinuacao-nf-f7.md) — owner decision: NF-F7 is no longer a separate product; it is only **GastroFlow's fiscal module**, closed, running in GastroFlow's Compose project as today. Its scope is the restaurant's NFC-e; any other use outside GastroFlow is out. The boundary below — HTTP only, no fiscal logic in Community — is unchanged.)*

```text
GastroFlow
    │ HTTP API
    ▼
NF-F7
```

No shared database. No imported classes. **No NFC-e/NFS-e/SEFAZ logic and no fiscal certificate inside Community.**

## What stays true from the retired plan

* Fiscal issuance is **optional and disabled by default**; a restaurant that doesn't need it is unaffected.
* It is the one workflow that cannot be local-first. The order, the kitchen and the non-fiscal receipt must keep working when the fiscal service or the internet is unavailable: a fiscal failure never invalidates or loses an order.
* Printing the non-fiscal receipt and requesting a fiscal document are independent responsibilities.

## Future items (not planned in detail, not scheduled)

Each one gets its own `/spec-plan` when its time comes. Nothing here starts before `v2.0.0`, and the integration itself waits for a stable NF-F7 public API.

*(Updated 2026-11-16, spec 084 — owner decision of the same day: the first slice below started before `v2.0.0`. NF-F7 now ships a private image and an API-key-authenticated `GET /api/v1/ping`, and runs inside GastroFlow's Compose project through a local `compose.override.yml` that only a fiscal install has; the public `docker-compose.yml` is unchanged. The slice ships in `v2.0.0` inert: off unless two `.env` variables are set.)*

* **Integration contract and configuration** — NF-F7 URL + credential, an isolated HTTP client, a connectivity test, an order-based external reference, an idempotency key, timeouts and errors that never block local operation. The credential is a secret setting: keep its key out of `SettingsController::AUDITABLE_KEYS` (spec 081 then records it as `[REDACTED]`), and note that `GET /api/admin/settings` returns every key's value today, so a write-only secret needs its own handling there. *(Updated 2026-11-16, spec 084: **partly done** — `NF_F7_URL` + `NF_F7_API_KEY`, the isolated client (`Nff7Client`) and the connectivity test (`GET /api/admin/fiscal/status`, a card in Admin › Configurações). The credential went to `.env`, not to the `settings` table, so neither the audit log nor `GET /api/admin/settings` ever sees it. Still open, waiting for NF-F7's `POST /api/v1/nfce`: the external reference and the idempotency key.)*
* **Checkout / payment boundary** — the minimum payment information GastroFlow must model to request a fiscal document. Orders today go from creation to the kitchen with no payment step. *(Updated 2026-12-15, spec 092: **done on the GastroFlow side** — the cashier records methods/amounts/change in the confirmation modal, validated with NF-F7's payment rules, and a "Nota fiscal" switch marks the order (`fiscal_requested`). Requesting the NFC-e from that order is the next item, waiting for NF-F7's `POST /api/v1/nfce`.)*
* **Fiscal status in an order history** — only the summarized state NF-F7 returns for an order, with minimal external references; GastroFlow never duplicates the fiscal domain. An Admin order history over more than one business day is also where pagination (deferred by spec 025) would be decided.
* **Fiscal artifacts / DANFE** — fetching already-authorized artifacts from NF-F7 and, if it makes sense, sending a DANFE to the thermal printer. GastroFlow does not build XML, sign documents or decide SEFAZ rules.

**No version number is reserved for this.** Which `2.x` release carries the integration is decided after `v2.0.0`, once the NF-F7 API is stable. *(Corrected 2026-11-16, spec 084 — owner decision: the fiscal area is the closed area of GastroFlow **2.1**. Closed means NF-F7, which is private; the small client in this repository is public and does nothing without NF-F7.)*

---

# Future Editions

GastroFlow Community represents the open-source, self-hosted edition focused on single-location restaurants.

Other GastroFlow editions may evolve independently with different product goals.

Their roadmap, architecture and implementation are outside the scope of this repository.

No feature parity between editions is implied.

---

# Definition of Done — Community v2

GastroFlow Community v2 is ready when it is:

## Functional

A restaurant can perform its core ordering workflow using GastroFlow.

## Secure

Normal operation does not depend on development credentials or unsafe debug behavior.

## Correct

Orders, pricing and permissions follow explicit business rules.

## Tested

Critical operational and financial behavior has automated coverage.

## Reliable

Printing, jobs and realtime failures do not corrupt restaurant operations.

## Recoverable

Backup and restore procedures have been executed successfully.

## Self-hostable

Installation can be completed using documentation rather than source-code knowledge.

## Local-first

Core restaurant operations remain usable over the LAN without WAN connectivity.

## Maintainable

The codebase, tests and documentation describe the same application.

## Community-ready

Licensing, contribution, security and maintenance expectations are explicit.

---

# Final Principle

GastroFlow Community does not need to solve every possible restaurant problem.

It needs to become exceptionally good at its defined purpose:

> **Running one restaurant reliably.**
