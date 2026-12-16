# Architecture

Deep dive into how GastroFlow is actually built — not an idealized version. See the [README](../README.md) for the short version, and [`specs/000-project-baseline.md`](../specs/000-project-baseline.md) for the code-verified snapshot this document is derived from.

## Request lifecycle

Slim bootstraps in `public/index.php` → `App\App::get()` (`src/App.php`) → `App\Routes::register()` (`src/Routes.php`). The detail that matters most: **not everything goes through Slim**. `public/.htaccess` serves any existing file or directory directly, so `public/cashier/`, `public/kitchen/`, and `public/admin/*.php` are plain PHP/Alpine.js view scripts executed directly by Apache. Only `/api/*` and the `/` redirect are actual Slim routes.

```mermaid
flowchart TD
    Client(["Browser<br/>Cashier / Kitchen / Admin"]) --> Htaccess{"public/.htaccess<br/>file or dir exists?"}

    Htaccess -->|"yes"| Views["Static PHP view<br/>public/cashier, public/kitchen,<br/>public/admin/*.php (Alpine.js, outside Slim)"]
    Htaccess -->|"no, fall through"| Front["public/index.php<br/>Slim front controller"]

    Views -->|"fetch() JSON calls"| Front

    Front --> Boot["App::get() — src/App.php<br/>DI container, Eloquent boot,<br/>CORS + JSON body middleware"]
    Boot --> Routes["Routes::register() — src/Routes.php"]

    Routes --> PublicRoutes["Public routes<br/>/api/menu, /api/orders,<br/>/api/kitchen/*, /api/login"]
    Routes --> Guard{"JwtMiddleware<br/>/api/admin/*"}

    PublicRoutes --> Controllers["Controllers"]
    Guard -->|"valid JWT"| Controllers

    Controllers --> Services["Services"]
    Services --> Data["Repositories /<br/>Eloquent Models"]
    Data --> DB[("MySQL 8.0")]

    Services -.->|"async on order create"| Jobs["jobs table + bin/worker"]
    Jobs --> Printer["ESC/POS thermal printer<br/>mike42/escpos-php"]

    Services -.->|"EventPublisher"| SSE["public/api/events/stream.php<br/>SSE, polls the events table (spec 041)"]
    SSE -.->|"near real-time update"| Views
```

Two things worth stating explicitly:

- **Only `/api/admin/*` requires a JWT.** `/api/orders*`, `/api/menu`, `/api/kitchen/*` are intentionally unauthenticated — a deliberate choice for a single-location, trusted-network deployment, not an oversight.
- **`public/.htaccess` bypassing Slim is deliberate**, not incidental: the three panels are static Alpine.js shells that only call the JSON API, so there's no reason to pay routing/middleware overhead for them. The cost is that two separate request-handling paths exist, and anything needing CORS/auth middleware has to live under `/api/*`.

## Authentication

The full lifecycle, documented in one place (`docs/ROADMAP.md`'s `v1.6.0 — Baseline & Security` phase, "Authentication hardening"):

- **Admin UI session (spec 051)**: the six `public/admin/*.php` pages share one layout (`public/admin/_partials/`) and one client-side session helper, `public/admin/auth.js` (`GFAdmin`). Login happens only at `/admin/`; the JWT, username and role are kept in `localStorage` (`admin_token`/`admin_username`/`admin_role`); every admin call goes through `GFAdmin.authFetch`, which turns a `401` into "clear session → back to the login with `?next=`" and a `403` into an in-page "Sem permissão" panel. Hiding admin-only pages from a `manager`'s sidebar is cosmetic — `RoleMiddleware` remains the actual gate. *(Corrected 2026-10-05, spec 056: `authFetch` is now `GFAdmin.api`, built on the shared `GF.api` below, and returns parsed JSON instead of a raw `Response`; the 401/403 behavior is unchanged.)*
- **Shared frontend infrastructure (spec 056)**: `public/assets/js/gf.js` defines a global `GF` (plain script, no build) used by the cashier, kitchen and every admin page. `GF.api(url, options)` is the only place that calls `fetch` for `/api/*`: it returns the parsed body or throws an `Error` whose message is ready for a toast — the API's own `error` string, `"Sem conexão com o servidor."` (with `network: true`) when the server can't be reached, or `"Erro do servidor (HTTP N)."` for a non-JSON error page — plus `status`/`code`. `GF.ui()` holds the toasts and the theme toggle, spread into each screen's `x-data`; the toast markup is one partial, `public/_partials/toasts.php`. Layering: `GF` (any screen, no credentials) ← `GFAdmin` (Admin only: session, Bearer, 401/403, confirm dialog). The cashier/kitchen screens never send a token — their endpoints are public by design (above).
- **Connection awareness (spec 057)**: `GF.ui()` also holds `connection` (`connected`/`reconnecting`/`lost`). `startConnectionWatch(onRestore)` — called by the cashier and kitchen only — polls `GET /health/ready` every 5 s *(since spec 063 it also answers 503 `MIGRATIONS_PENDING` while a migration is pending, so a half-finished upgrade shows as "Reconectando…"/"Conexão perdida"; **corrected 2026-10-31, spec 069**: a 503 whose body has `code: MIGRATIONS_PENDING` now gives a fourth state, `outdated` — pill "Atualização incompleta", yellow banner in plain words, entered at once (the server answered); any other non-200 or no answer is still a drop, and the kitchen with its stream down is still `reconnecting`/`lost`. `onRestore` runs when the server becomes reachable again after a real drop, into `connected` or `outdated`)* (10 s timeout, one check in flight at a time); the browser's `online`/`offline` events and any `GF.api` network failure trigger an immediate check. The kitchen also reports its `EventSource` through `setStreamUp()`, so it is "connected" only when both the heartbeat and the stream are up. Unhealthy < 15 s = `reconnecting`, ≥ 15 s = `lost` (nav pill from `public/_partials/connection-status.php` plus a per-screen banner); back to healthy calls `onRestore` once — the kitchen refetches its orders (a fresh `EventSource` carries no `Last-Event-ID`, so events from the gap only arrive that way), the cashier reloads an empty menu.
- **Issuance**: `POST /api/login` (`AuthController::login`) looks up the user by username, verifies the password with `password_verify()`, and issues an HS256 JWT via `firebase/php-jwt` containing `sub`/`username`/`role`, valid for 8 hours (`'exp' => time() + 3600 * 8`).
- **Verification**: `JwtMiddleware`, applied to the `/api/admin` route group (plus the standalone `PATCH /api/admin/account/password` route — see below), distinguishes three outcomes: no `Authorization: Bearer ...` header → `401` `"Token não fornecido."`; a syntactically valid but expired token → `401` `"Token expirado."`; anything else that fails to decode (bad signature, malformed, wrong algorithm) → `401` `"Token inválido."`. On success, the decoded payload is attached to the request as the `user` attribute for downstream handlers.
- **Password hashing**: `password_hash($password, PASSWORD_BCRYPT)` everywhere a password is stored (`bin/create-admin`, `AuthController::changePassword`), verified with `password_verify()`. No custom hashing scheme.
- **Password changes**: `PATCH /api/admin/account/password` (JWT-protected), added to close the "password changes" item in the roadmap's authentication checklist. Requires the correct `current_password` before accepting a `new_password` (minimum 8 characters) — this stops a leaked/stolen JWT alone from letting an attacker lock out the legitimate user, since there is no server-side session to separately invalidate. Changing a password does **not** invalidate the JWT used to make the request, or any other JWT already issued to that user — it remains valid until its own 8-hour expiry. This is a deliberate limitation, not an oversight: revoking it would require a server-side token-revocation mechanism (see next point).
- **Logout**: there is no `POST /api/logout` route and no server-side token-revocation mechanism of any kind. JWTs are stateless and self-contained — nothing in `Middleware/` queries a database or cache to validate a token beyond its signature and expiry. "Logging out" today means the client discards its own token; the worst case of a leaked token is bounded by its 8-hour expiry. This is a deliberate choice matching the project's "Keep the stack proportional" principle (`docs/ROADMAP.md`) — a revocation list would need a shared store (Redis, a DB table) for a single-location deployment that doesn't otherwise need one. If this stops being acceptable (e.g., multi-location deployments, longer token lifetimes), it would need its own dedicated design, not a small addition here.
- **Login throttling** (spec 053; **corrected 2026-10-02** — this bullet previously said "not implemented"): `AuthController::login` asks `App\Services\LoginThrottleService` before checking the password. 10 failures within 15 minutes for the same client IP + normalized username, or 30 failures from one IP across usernames, answer `429 TOO_MANY_LOGIN_ATTEMPTS` with `Retry-After` until 15 minutes after the failure that reached the limit. Blocked attempts aren't recorded (no self-extension); a successful login clears that IP + username. Failures live in the `login_attempts` table (migration 020), pruned by the service itself on each recorded failure; each 429 logs `auth.login_throttled`. The client IP is `REMOTE_ADDR` — proxy headers are not trusted. Caveat measured during spec 053: under Docker Desktop every request from the host arrives as the Docker gateway (`172.18.0.1`), so per-IP keys collapse to one IP there; Linux Docker keeps real client IPs. The original text of this bullet follows, kept for history: `POST /api/login` has no rate limiting, failed-attempt counting, or lockout today. This is a known, tracked gap (`docs/ROADMAP.md`'s "Authentication hardening" item lists it explicitly) — deliberately deferred to its own follow-up spec rather than bundled into the work above, since it needs its own design decisions (per-IP vs per-username tracking, storage mechanism — this project has no Redis/cache, so it likely needs a small schema addition — and lockout duration).

## Order lifecycle

`orders.status` (`common/sql/001_schema.sql`, migrated by `common/migrations/013_order_cancellation.sql`) is a 3-value enum, each reachable through an actual code path — the schema previously also had unused `preparing`/`ready` values (spec 020 removed them, per `docs/ROADMAP.md`'s "Order lifecycle" item: don't keep statuses "merely for theoretical completeness").

```mermaid
stateDiagram-v2
    [*] --> pending: POST /api/orders
    pending --> done: POST /api/orders/{id}/complete
    done --> pending: POST /api/orders/{id}/uncomplete
    pending --> cancelled: POST /api/orders/{id}/cancel
    done --> cancelled: POST /api/orders/{id}/cancel
    cancelled --> [*]
```

- **`cancelled` is terminal.** No route transitions an order out of it — `OrderRepository::completeOrder()`/`::uncompleteOrder()`/`::cancelOrder()` each check the current status first and throw `\DomainException` (→ `409`) if it's already `cancelled`. This is a deliberate design choice (nothing in this project's real workflow needs "un-cancel"), not a roadmap requirement — see `specs/020-order-lifecycle.md`'s Non-goals.
- **Cancellation preserves the row.** `POST /api/orders/{id}/cancel` replaced the old `DELETE /api/orders/{id}` (hard delete, no trace left) — a cancelled order stays in `orders`, just excluded from the kitchen's `pending`/`done` views and from `ReportService`'s revenue queries (both already filtered by exact status value, unaffected by adding a third one).
- **Payment (added 2026-12-15, spec 092).** Optional, orthogonal to status: `order_payments` (method by NF-F7's names — `cash`, `credit_card`, `debit_card`, `food_voucher`, `meal_voucher`, `pix` — and amount) plus `orders.change_amount` (NULL = not informed) and `orders.fiscal_requested` (the cashier's "Nota fiscal" switch, only recorded for now). Sent with `POST /api/orders` or replaced by `PUT /api/orders/{id}/payment`; `PricingService::paymentChange()` applies NF-F7's rules (sum ≥ total, change only from cash, at most R$ 300.000,00), and `GET /api/orders` exposes `payment` in integer cents with `balance_cents` (the total can change in the kitchen after payment).
- **`preparing`/`ready` were never implemented** as a real kitchen workflow (no UI, no code path) — removed from the schema rather than kept as dead options. Reintroducing a multi-stage kitchen flow would be new scope, not a gap in what's documented here.

## Layers under `src/`

Coverage is real but uneven — this reflects what's actually implemented, not a target architecture:

| Layer | What exists | Gap |
|---|---|---|
| `Controllers/` | 10: Auth, Dish, Ingredient, Kitchen, Log, Menu, Order, Printer, Report, Settings *(Updated 2026-11-16, spec 084: also `FiscalController`.)* | `Dish` has **no route registered anywhere** in `src/Routes.php` — entirely unreachable dead code (confirmed by grep, spec 027). `Ingredient` was the same until spec 027 wired `/api/admin/ingredients*` up. `AdminController` (formerly Settings+Printer+Log combined) was split into `Settings`/`Printer`/`Log` controllers in spec 028, per the roadmap's own worked example. *(Updated 2026-11-09, spec 078: `DishController` was **removed** — besides having no route it was broken (it used a `MenuItem::ingredients()` relation that does not exist); dish editing is `MenuController`'s `PATCH /api/admin/items/{id}` and `/items/{id}/components`. The list now has 12: AuditLog, Auth, Health, Ingredient, Kitchen, Log, Menu, Order, Printer, Report, Settings, Version — the count of 10 had already missed AuditLog, Health and Version.)* |
| `Services/` | 8: Ingredient, Job, Kitchen, Menu, Order, Pricing, Print, Report *(Updated 2026-11-10, spec 080: 12 files — also `AuditLogger` (spec 043), `EventPublisher` (interface) + `DatabaseEventPublisher` (spec 041) and `LoginThrottleService` (spec 053).)* *(Updated 2026-11-16, spec 084: 13 — also `Nff7Client`.)* | `PricingService` (spec 026) centralizes pricing policy previously embedded in `OrderRepository`/`PrintService` (since spec 050 the packaging fee's unit price comes from the menu item linked by `menu_items.packaging_option`, looked up by `OrderRepository` and passed in — `PricingService` stays I/O-free; since spec 058 it also owns the per-line discount rules — `chosenDiscount()` for a person's choice, `adjustedDiscount()` for the automatic recalculation after a kitchen edit — with the admin's maximum read by `OrderRepository` from `settings.discount_max_percent` and passed in); `IngredientService` (spec 029) is a thin pass-through to `IngredientRepository`, mirroring `MenuService` |
| `Repositories/` | 3: Ingredient, Menu, Order | `Dish` controller still calls the Eloquent model directly — moot while unreachable (dead code, not fixed by spec 029, which only covers reachable `Ingredient`). *(Updated 2026-11-09, spec 078: moot for good — `DishController` was removed.)* |
| `Validators/` | 5: `OrderValidator`, `MenuItemValidator`, `IngredientValidator`, `SettingsValidator`, `AuthValidator` (all wrap `vlucas/valitron`) — spec 027 | — |
| `Middleware/` | 4 (PSR-15): Cors, JsonBodyParser, Jwt, Role *(Updated 2026-11-10, spec 080: 5 — also `CorrelationId`, spec 042, applied to every request.)* | `Jwt`/`Role` apply only to the `/api/admin` route group |
| `Models/` | 9 Eloquent models: User, Category, MenuItem, Ingredient, Order, OrderItem, OrderNumberCounter, Setting, Job *(Updated 2026-11-10, spec 080: 12 — also `AuditLog` (spec 043), `Event` (spec 041) and `OrderItemComponent`.)* | — |

Every subsection `docs/ROADMAP.md`'s `v1.7.0 — Domain & Architecture` phase names has a corresponding `Verified` spec as of spec 029 (specs 019–029) — whether that satisfies the phase's own Exit Gate is `docs/ROADMAP.md`'s determination to make, not asserted here. `Dish` remains dead code, untouched by any of these (no route references it — reintroducing it, if ever wanted, is new scope). *(Updated 2026-11-09, spec 078: removed.)*

## Real-time kitchen updates (SSE)

**Rebuilt on a MySQL-backed `EventPublisher` (spec 041).** `OrderService` depends only on the
`App\Services\EventPublisher` interface — never on how an event actually reaches the kitchen —
and publishes through `DatabaseEventPublisher`, which inserts a row into the `events` table
(migration `017_realtime_events.sql`). `public/api/events/stream.php` polls that table
(`WHERE id > :lastId`) and emits each row as an SSE frame with a real `id:` line, so the
browser's native `EventSource` reconnection (`Last-Event-ID`) works without any client code.

This replaces an earlier signal-file mechanism (`OrderService` writing a JSON file to
`sys_get_temp_dir()`) that was confirmed broken across containers: the print worker and the web
container never shared a filesystem, so an event from one was invisible to the other — found
while investigating specs 038-040, and fixed here rather than worked around again. `events` rows
are pruned after `EVENTS_RETENTION_DAYS` (default 2 — these rows exist for reconnect catch-up,
not as an audit trail) by the same hourly hook `bin/worker` already runs for the job queue
(spec 033), or on demand via `bin/events-prune`.

*(Updated 2026-11-24, spec 087: `MenuService` publishes too — `menu.updated` on every item create/edit/delete in the Admin — and the kitchen refetches on it. Which items a kitchen order card lists is `menu_items.show_in_kitchen`, set per item in the Admin and read live into each item of `GET /api/orders`; before, `public/kitchen/app.js` filtered by the hard-coded category names "Pratos Principais"/"Adicionais", which migration `023_menu_item_show_in_kitchen.sql` turned on so existing installs see the same cards.)*

## Background jobs and printing

`PrintService` builds an ESC/POS receipt (header, items, packaging labels, per-item discount labels since spec 058, total, footer) via `mike42/escpos-php` over `NetworkPrintConnector`. *(Note 2026-10-27, spec 065: the logo had never printed — the image had no GD, and escpos-php 2.2's `GdEscposImage` rejects PHP 8's `GdImage` objects anyway. `PrintService::loadLogo()` now decodes the file by content with GD, scales it to 384 dots and fills the raster itself; `logoProblem()` feeds `logo_printable`/`logo_problem` in `GET /api/admin/settings`, and uploads are re-encoded to PNG. Operator guide: `docs/printing.md`.)* *(Note 2026-11-07, spec 075: `PrintService::logoEnabled()` skips the logo on the ticket and the test page when `settings.print_logo` is `'0'`; a missing row means on.)* Printing is dispatched asynchronously: `src/Jobs/PrintOrderJob.php` + `src/Services/JobService.php` write to a DB-backed `jobs` table (migrations `common/migrations/007_jobs.sql` and `016_job_reliability.sql`), processed by the long-running `bin/worker` CLI script, which runs as the `print-worker` service in `docker-compose.yml` (added by spec 008; since spec 066 also in `docker-compose.dev.yml`, and as `www-data` in production — see "Deployment" below). *(Note 2026-10-07, spec 060: `db`, `web` and `print-worker` all use `restart: unless-stopped`; before, only `print-worker` did.)* A print failure propagates out of `PrintService` so the queue can retry it, but never fails the order itself — order creation and printing are decoupled.

**Job state machine** (spec 033). `jobs.status` is the explicit state; every value is reachable by a real code path:

```text
pending ──claim──> reserved ──success──> completed ──prune (7d)──> deleted
   ^                   │
   │                   ├──throw, attempts < max──> pending (backoff 2^attempts)
   │                   ├──throw, attempts = max──> failed
   └──reservation expired, attempts left──┘
                       └──reservation expired, no attempts left──> failed
```

Claiming is atomic (`DB::transaction` + `lockForUpdate()`), and a claim stamps `reserved_until = now + QUEUE_RESERVATION_TIMEOUT` (default 300s). `reclaimStaleReservations()` recovers jobs whose `reserved_until` has passed — this is what stops a worker that dies mid-job from leaving a row claimed forever. The attempt consumed at claim time is never refunded, so a job that reliably kills its worker exhausts `max_attempts` instead of looping. The sweep runs at most once every 10s per process rather than on every claim (spec 037): its two unbounded `UPDATE`s over the same index ranges concurrent claims lock were **measured** to be what produced MySQL deadlocks under contention.

**`processNext()` runs in two phases** (spec 037), and the split is the point. Phase 1 runs the handler; a failure there is the job's failure and takes the retry/backoff path. Phase 2 records the result and **can never return the job to `pending`** — before this, a deadlock on the completion `UPDATE` (i.e. *after* the handler had already done its work) was caught by the same `catch` and re-queued the job, so the work was done twice. If the result cannot be recorded even after deadlock-aware retries, the job is parked in `failed` with a `last_error` saying the handler already ran. The queue therefore guarantees **at-most-once dispatch**, not exactly-once printing.

Successful jobs are kept as history (`completed_at`) and pruned after `QUEUE_RETENTION_DAYS` (default 7) by the worker hourly or by `bin/jobs-prune`. Failed jobs are never pruned automatically — they carry `last_error` and `failed_at` as the diagnostic record, and `bin/jobs-status [queue]` lists them alongside any expired reservations. Job failures are logged through Monolog to `logs/app.log`, so they appear in the Admin log viewer.

**Printer failure handling** (specs 038, 039). An unconfigured `printer_ip` makes `printOrder()` throw, like `printTestPage()` already did — it used to return silently, which marked the job `completed` and recorded an order as printed when nothing was. `POST /api/admin/settings/test-print` answers a printing failure with `503 PRINTER_UNAVAILABLE` and a message built from known facts (the configured address, or "IP not configured"), never echoed from the exception, which can carry vendor paths.

Three **permanently failed** print jobs in a row block printing globally. The counter lives in `settings` rather than being derived from the `jobs` table, because `bin/jobs-prune` deletes completed rows and keeps failed ones — after retention, a real `fail, fail, success, fail` sequence would read as three consecutive failures that never happened. Blocking is enforced **server-side** in `OrderService` (`createOrder()` and `printOrder()` skip the dispatch), not only in the UI, so an API client cannot keep piling up doomed jobs. **The order is still created and still returns `201`**: the roadmap's rule that a printer failure must never invalidate an order takes precedence over the block. Reactivation is manual, through `POST /api/printer/reset`, and touches no job.

The kitchen and cashier screens poll `GET /api/printer/status` every 15s, rather than using the SSE stream below, because this predates it (spec 039) and nothing has since needed to unify the two. **Corrected 2026-09-25 (spec 042): this paragraph used to justify the choice by the SSE mechanism being a per-container temp file, which stopped being true when spec 041 moved it to the `events` table** — that specific cross-container argument no longer applies, but polling here was never revisited since, so it remains a separate endpoint. The `jobs` table is the only state both screens and the worker share for printer failures. Both endpoints are public for the same reason `/api/orders*` is (spec 018): neither screen has a login.

## Logging and request tracing

**`request_id`/`user_id` correlation, and a traceable HTTP → Order → Job → Printing chain
(spec 042).** `App\Middleware\CorrelationIdMiddleware`, added globally in `src/App.php`, runs
first: it accepts an incoming `X-Request-Id` header when it matches `^[A-Za-z0-9._-]{1,64}$`
(rejecting anything else, since a header is attacker-controlled input a log line shouldn't
trust verbatim), or generates a 32-character hex id otherwise, stores it on
`App\Logging\RequestContext`, and echoes it back on the response header. `App\Logging\RequestIdProcessor`,
attached to the DI-bound `LoggerInterface`, then stamps `request_id` (and `user_id`, once
`JwtMiddleware` decodes a token) onto **every** log record for that request automatically — no
call site needs to pass them explicitly, including the global error handler.

That mechanism only reaches the synchronous HTTP path. Printing happens later, in a genuinely
separate OS process (`bin/worker`, no DI container, no shared `RequestContext`), so `request_id`
instead rides inside the job's own `payload` JSON: `JobService::dispatch()` stamps it onto the
job's `data` when a `RequestContext` with one is available, and `PrintOrderJob` reads it back out
to build the context `PrintService` logs with. This is the same technique the `events` table uses
to cross the container boundary (spec 041) — the shared MySQL row, not the process, is what
survives. `PrintService` and `JobService`'s own failure logging carry `order_id`/`job_id`/`event`
as structured Monolog context rather than string-concatenated messages, so an operator can follow
one `request_id` from the HTTP summary line through to the print attempt in one `app.log`.

**A PHP-DI pitfall worth knowing if this pattern is reused**: autowiring never resolves a
constructor parameter that already has a default value — regardless of its type hint or
nullability — it just uses the default. `JobService`'s `?RequestContext $requestContext = null`
(kept optional so `new JobService()` still works in `bin/worker`) would otherwise have silently
stayed `null` even when resolved through the container in the HTTP path; `src/App.php` overrides
just that one parameter with `\DI\autowire(JobService::class)->constructorParameter('requestContext',
\DI\get(RequestContext::class))`, verified empirically before relying on it.

## Audit history

**Business-level trail of sensitive administrative actions, deliberately separate from
`app.log` (spec 043).** The roadmap asks for the two to stay conceptually distinct, so this is
its own table (`audit_log`, migration `018_audit_log.sql`), append-only and never pruned —
unlike `jobs`/`events`, whose whole point is short-lived operational state, an audit trail's
whole point is to persist. `App\Services\AuditLogger` (a plain concrete class — nothing here
needs more than one implementation, unlike `EventPublisher`) reuses the same `RequestContext`
spec 042 built for request correlation to identify the actor (`user_id`/`username`, snapshotted
at write time so a later username change never rewrites history), rather than re-deriving it
from `$request->getAttribute('user')` at each call site.

Four call sites, deliberately not uniform in which layer they live in — each matches the real
layering of its own domain rather than forcing one rule: `MenuService::updateItem()` (the
Service layer that domain already has), `SettingsController::updateSettings()` and
`OrderController::uncomplete()` (Controllers directly — `SettingsController` has no Service
layer at all, and inventing one just for this would violate `CLAUDE.md`'s own rule against
layering for symmetry), and `bin/create-admin` (the only way to create a user — there is no
HTTP endpoint for it — with a never-populated `RequestContext` correctly producing a `null`
actor, not a fake one, since no authenticated actor exists in a CLI process).

Two of the roadmap's five named examples turned out to be one endpoint: "changed restaurant
settings" and "changed printer configuration" both go through the same
`PUT /api/admin/settings`, since `printer_ip`/`printer_port` are just two more keys in the
generic `settings` table (confirmed via `PrintService::getPrinterConfig()`) — there was never a
separate printer-configuration endpoint to instrument.

Read path mirrors `LogController`/`logs.php` (spec 033) exactly: `GET /api/admin/audit-log`
(admin-only, stricter than `manager` — matching that same existing bar, not a new one) and
`public/admin/audit-log.php`.

~~**Known gap, flagged 2026-09-26 (external review), not yet fixed:** `SettingsController::updateSettings()` (`src/Controllers/SettingsController.php`) records every changed setting key's `old`/`new` value verbatim into `audit_log`, with no redaction or allowlist — confirmed in code, no filtering exists today. This is fine for the current field set (restaurant name, printer IP, etc.), but `v2.1.0`'s fiscal settings (certificate password, CSC — see `docs/ROADMAP.md`'s "Fiscal settings + secure A1 certificate handling") are explicitly write-only secrets that must **never** be logged anywhere, per that same milestone's own stated security rules. If fiscal settings are added to the generic `settings` table without also updating `SettingsController::updateSettings()`'s audit-log call, a certificate password or CSC would land permanently in `audit_log` the first time someone changes it. This needs a sensitive-field redaction rule (`[REDACTED]`) or an explicit allowlist of auditable keys, put in place *before* fiscal settings exist, not discovered after. Tracked in Trello, linked from the "[v2.1] Fiscal settings + secure A1 certificate" card.~~ *(Resolved 2026-11-10, spec 081: `SettingsController::AUDITABLE_KEYS` is an explicit allowlist — `restaurant_name`, `printer_ip`, `printer_port`, `discount_max_percent`, `print_logo`, the five keys the Admin sends. Those keep their real `old`/`new`; any other key is still audited as changed, but with `[REDACTED]` for both values. A future fiscal key is therefore redacted by default; adding a key to the list is a deliberate statement that its value is never a secret. Rows written before this change are untouched — none held a secret, since no secret setting existed.)* *(Updated 2026-11-16, spec 083: the `v2.1.0` fiscal settings named above will never exist in Community — the fiscal engine belongs to NF-F7, see `docs/ROADMAP.md` › "Post-v2.0 — Optional NF-F7 integration". The allowlist still matters for any future secret setting, such as that integration's credential.)*

## Optional fiscal service (NF-F7)

Added 2026-11-16, spec 084. GastroFlow issues no fiscal document; a restaurant that has NF-F7 (a separate, private FocusEven product) points GastroFlow at it with `NF_F7_URL` + `NF_F7_API_KEY` in `.env`. Both empty, the default, means off.

*(Updated 2026-11-21, [ADR 0001](adr/0001-descontinuacao-nf-f7.md): NF-F7 is no longer a product of its own — it is only GastroFlow's closed fiscal module, for the restaurant's NFC-e, still run through GastroFlow's Compose project and reached over HTTP as described here.)*

`Services/Nff7Client` is the only class that talks to NF-F7, over HTTP (`curl`, 2 s to connect, 5 s total, no redirects) with `Authorization: Bearer`. It knows one call, `GET /api/v1/ping`, exposed as `GET /api/admin/fiscal/status` (admin only, always 200: `enabled`, `connected`, and a fixed `reason`/`message` on failure — never the key, the transport error or NF-F7's body). Nothing in the order, kitchen or print paths uses it. No shared database, no shared code, no fiscal logic here. *(Updated 2026-12-15, spec 092: two more uses, neither of which can block an order. The public `GET /api/fiscal/enabled` runs the same ping and answers only `{"enabled": bool}`, for the cashier's "Nota fiscal" switch, fetched in the background. `OrderService::createOrder()` calls `Nff7Client::isConfigured()` — configuration only, no request — to refuse `fiscal_requested` with 400 `FISCAL_DISABLED`.)*

## Persistence

Eloquent (`illuminate/database ^10`) via `Illuminate\Database\Capsule\Manager`, booted in `src/Database.php`. Initial schema: `common/sql/001_schema.sql`, mounted into the `db` container's `docker-entrypoint-initdb.d` (only runs on first volume init). Incremental changes: 21 files under `common/migrations/*.sql` (currently up to `022_clean_fresh_install.sql`; **corrected 2026-11-10** for spec 080 — `ls common/migrations` counts 23 files: there is no `004`, and `009`/`010` each have two files; **updated 2026-10-26** for spec 061 — `001_schema.sql` now seeds only structural rows plus a `fresh_install` marker, and `022` removes the client menu that older migrations still insert, only when that marker exists; **updated 2026-10-23** for spec 058 — this line had also missed spec 053's `020_login_attempts.sql`; **updated 2026-10-02** for spec 050, previously 17 files up to `018_audit_log.sql`; **corrected 2026-09-26**, was previously stated as 13 files up to `014_order_item_name_snapshot.sql` — several specs had landed migrations since without this line being updated), applied by the custom `App\Database\MigrationRunner` through `bin/migrate`, which tracks applied files in a `migrations` table. There is no ORM-style migration framework — migrations are forward-only, with no `down()`/rollback semantics.

`common/config.php` and `common/db.php` are legacy raw-PDO helpers with no callers found anywhere in `src/` or `public/` — dead code, not yet removed (open question in `specs/000-project-baseline.md`: whether something external still depends on them). *(Updated 2026-11-09, spec 078: **removed**. Their last callers were `legacy/api/*.php`, deleted in `b4c9573` (2026-07-11), and the owner confirmed nothing outside the repository used them. They carried hard-coded default credentials and shipped in the production image.)*

`bin/backup-db`/`bin/restore-db` (spec 045) back up and restore this same database via the `db` container's own `mysqldump`/`mysql` — see "Known architectural limitations" below for what they deliberately don't cover.

## Project structure

```
GastroFlow
├── public/                  # DocumentRoot. Slim entry point AND static view scripts.
│   ├── index.php            # Slim front controller — only path that goes through App::get()
│   ├── .htaccess             # Routes existing files/dirs directly, everything else to index.php
│   ├── cashier/, kitchen/, admin/   # Alpine.js views, executed as plain PHP outside Slim
│   ├── api/docs/             # Static OpenAPI viewer (openapi.yaml)
│   ├── api/events/stream.php # SSE endpoint, plain PHP script, also outside Slim
│   ├── assets/               # CSS, JS, images
│   └── vendor/               # Bootstrap, Alpine, Font Awesome, Chart.js, Tom Select, Inter — pinned, served locally, no CDN (spec 055)
├── src/                      # PSR-4 application code (App\)
│   ├── Controllers/, Services/, Repositories/, Validators/, Middleware/, Models/   # see table above
│   ├── Jobs/                   # PrintOrderJob — processed by bin/worker
│   └── App.php, Routes.php, Settings.php, Database.php, Database/MigrationRunner.php
├── common/
│   ├── sql/001_schema.sql     # Initial schema — mounted into MySQL's first-init only
│   ├── migrations/*.sql       # Incremental migrations, applied via bin/migrate
│   └── seeds/client-1.sql     # Pilot client's menu, loaded by bin/seed-client-1 (config.php/db.php removed by spec 078)
├── bin/                        # migrate, worker, create-admin, jobs-status, jobs-prune,
│                                #   events-prune (all run inside `web`) + backup-db, restore-db
│                                #   (host-run — the `web` container has no MySQL client)
│                                # (legacy/ is gone: deleted in b4c9573, 2026-07-11 — tree corrected 2026-11-09, spec 078)
├── specs/                       # Spec-driven development: baseline, template, and one file per change
├── docs/                         # This directory
├── .claude/skills/               # /spec-plan and /spec-implement skill definitions
├── CLAUDE.md, ROADMAP.md, CHANGELOG.md, COMMIT_CONVENTION.md
├── Dockerfile                    # php:8.2.35-apache (pinned — spec 059); code + vendor/ baked in, VERSION from a build arg (spec 066)
├── docker-compose.yml             # PRODUCTION: db + migrate (one-shot) + web (restaurant_web) + print-worker, from the built image (spec 066)
├── docker-compose.dev.yml         # Development: same services, source bind-mounted (the pre-066 docker-compose.yml)
└── docker-compose.e2e.yml         # Browser-test instance on 8081, merged with docker-compose.dev.yml (spec 040)
```

### Deployment: production vs development (spec 066)

Two compose files share one `Dockerfile` and one database volume name (`<folder>_db_data`):

- **`docker-compose.yml` (production, the default).** `web`, `print-worker` and the one-shot `migrate` run the image as built — code, `vendor/` (no dev packages) and assets inside it. The only mounts are `.env` (read-only) and two named volumes: `uploads` → `public/uploads/` (the uploaded logo) and `logs` → `logs/` (`app.log`, shared by `web` and `print-worker`, both writing as `www-data`). Start order is enforced with health/completion conditions: `db` healthy (`mysqladmin ping` over TCP, so MySQL's first-init temporary server doesn't count) → `migrate` (`bin/migrate`) exits 0 → `web` + `print-worker`. Observed behavior (spec 066's validation): on `up -d --build` Compose stops the old `web`/`print-worker` *before* running `migrate`, so nothing serves during the migration; if it fails, the new containers stay `Created` and `up` exits non-zero. `GET /version` reads the `VERSION` file the build wrote (`GASTROFLOW_VERSION` build arg), since the image has no `.git`.
- **`docker-compose.dev.yml` (development).** Bind-mounts `public/`, `src/`, `common/`, `bin/`, `tests/`, `vendor/`, the quality-tool configs and `.git` (read-only, for `git describe`), so edits are live; `composer install` and `bin/migrate` are manual. Selected with `COMPOSE_FILE=docker-compose.dev.yml` in `.env`.

The uploaded logo moved out of the tracked `public/assets/img/logo.png` (which uploads used to overwrite) into `public/uploads/logo.png`; `Settings::getLogoPath()` prefers the upload and falls back to the shipped GastroFlow logo.

## Known architectural limitations

Named, not hidden — tracked in `specs/000-project-baseline.md` and `docs/ROADMAP.md`:

- ~~CORS defaults to `*` when `CORS_ALLOWED_ORIGIN` is unset; configurable per spec 001, but the permissive default is still an open gap (`docs/ROADMAP.md`'s `v1.6.0 — Baseline & Security` phase doesn't yet name a fix for the default itself). **Consciously accepted as v1.8 debt** (Community assumes a trusted LAN, so this isn't a milestone blocker) — **but flagged for `v2.0`'s release-candidate hardening pass**: `APP_ENV=production` should not silently fall back to `*` the way it does today. Tracked in Trello ("CORS: default permissivo `*`").~~ *(Resolved 2026-11-09, spec 079: unset/empty `CORS_ALLOWED_ORIGIN` now sends no CORS header at all — same-origin only, which is all the GastroFlow screens need; an explicit value, `*` included, is still honored.)*
- ~~No lint/static-analysis tooling~~ — closed by spec 034: PHPStan level 5 (`phpstan.neon`, findings frozen in `phpstan-baseline.neon`) and PHP-CS-Fixer (PSR-12, `.php-cs-fixer.dist.php`), both gating CI. The hardcoded JWT-secret fallback and the lack of a test suite/CI pipeline, also previously listed here, were fixed by specs 002, 004 and 005 (`v1.5.6`).
- Concurrency between two workers is exercised by `tests/Integration/ConcurrencyTest.php` against real MySQL (spec 035), but the race is **not deterministic** — a green run proves it did not happen that time, not that it cannot. *(Updated 2026-11-09, spec 077: the same file now also drains 200 jobs with 4 worker processes and checks, from the handler's own execution record, that every handler ran exactly once. Locally that load reproduces real `1213` deadlocks — 1 to 3 per run, on `claim` and `complete` — all recovered by spec 037's retry; `1205` was never observed. Still not deterministic, but no longer a single-job race only. Community still runs one `print-worker`.)*
- The frontend's automated coverage is **deliberately narrow** (spec 040): `tests/e2e/` holds a five-test Playwright suite covering only what breaks exclusively in a browser — the Alpine/Bootstrap interaction that produced spec 039's invisible defect, enabled/disabled bindings, and elements that appear by condition. *(Corrected 2026-10-03, spec 055: the suite is no longer five tests — spec 041 added `realtime-events.spec.ts` and spec 055 added `offline-assets.spec.ts`, which blocks every off-origin request and checks the cashier, kitchen and admin screens still load; 12 tests in all. Spec 056 added `api-errors.spec.ts` — network failure and HTML 502 messages in the cashier, silent printer polling in the kitchen — for 15. Spec 057 added `connection-status.spec.ts`, 7 tests (2 skipped on the CI built-in server, which refuses SSE), for 22. Spec 058 added `item-discount.spec.ts`, 8 tests, for 30. Spec 060 extended `offline-assets.spec.ts` to the four remaining Admin pages, for 34.)* *(Updated 2026-11-24, spec 087: added `show-in-kitchen.spec.ts`, 3 tests; the whole suite is 51 tests today — the specs between 060 and 087 that added the rest didn't update this count.)* Layout and visual regression remain human checks. The suite runs against a **second app instance on port 8081** (`docker-compose.e2e.yml`) pointed at `restaurant_test`, so it never writes to the development database; the isolation works because `variables_order=EGPCS` populates `$_ENV` from the process environment and `public/index.php` uses immutable Dotenv, which does not overwrite it.
- Migrations are forward-only; no rollback mechanism.
- ~~Signal-file SSE~~ — replaced by a MySQL-backed `EventPublisher` (spec 041), which fixed the
  cross-container defect the file had; the realtime events table and the job queue both still
  assume Community's single-location model (`docs/ROADMAP.md`'s "Single-location first"), which
  is a deliberate scope boundary, not a gap.
- `bin/restore-db` (spec 045) always restores into whatever `MYSQL_DATABASE` the `db` container
  reports — there is no `--database` override. This is safe for its one real use (restoring a
  backup into the same database it came from) but means the script itself can't be pointed at a
  throwaway database for testing; validating it required reproducing its exact pipeline by hand
  with `docker compose exec -e MYSQL_DATABASE=<throwaway>`, not running the shipped script
  end-to-end. A future change to add such a flag should keep the default target implicit — an
  operator recovering from data loss should not have to name the database on top of everything
  else they're already dealing with.
- `bin/backup-db`/`bin/restore-db` are POSIX shell (bash), matching this session's own Windows
  development setup (Git Bash) but not tested under a plain PowerShell/cmd.exe host with neither
  Git Bash nor WSL — a real, disclosed limitation, not silently assumed away (see spec 045's
  Non-goals). Also: `mysqldump` against `MYSQL_USER` (which has no global `PROCESS` privilege by
  design — it's scoped to its own database only) prints an "Access denied ... PROCESS
  privilege(s) ... when trying to dump tablespaces" warning unless `--no-tablespaces` is passed;
  `bin/backup-db` already passes it, but anyone hand-running `mysqldump` against this database
  outside the script will hit the same warning and should know it's expected, not a sign of a
  misconfigured user.
