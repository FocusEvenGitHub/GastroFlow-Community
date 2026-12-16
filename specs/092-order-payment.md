# Spec 092 — Forma de pagamento no pedido

## Metadata

- Status: Verified
- Created: 2026-12-14
- Updated: 2026-12-15 (owner answers: Q1, "Nota fiscal" switch, Q6; approved and implemented the same day)
- Owner: FocusEven
- Related issue: Trello "Checkout/pagamento — fronteira para solicitação fiscal" (list 🔌 Pós-v2 — Integração NF-F7)
- Related branch: `spec/092-order-payment`

## Context

The NFC-e requires the payment group (`pag`/`detPag`): at least one payment, with its method and amount. GastroFlow will request NFC-e from NF-F7 (ADR 0001, `docs/ROADMAP.md` › "Post-v2.0 — Optional NF-F7 integration"), and the ROADMAP lists "Checkout / payment boundary" as one of the open items. Today GastroFlow does not know how an order was paid. That is the largest gap on the GastroFlow side before an NFC-e can be requested from an order (analysis of 2026-12-14).

NF-F7's `POST /api/v1/nfce` (NF-F7 spec 025, research R-35 in its `docs/FISCAL-RESEARCH.md`) already defines what it accepts. Payments come by name: `cash` (01), `credit_card` (03), `debit_card` (04), `food_voucher` (10), `meal_voucher` (11) and `pix` (17), as integer cents. The sum of payments must be ≥ the total, and `change` must equal that sum minus the total exactly (at most R$ 300.000,00). This spec only records that information. It does not call NF-F7 and adds no fiscal logic (CLAUDE.md, "Fiscal").

## Problem

- The cashier creates an order (`POST /api/orders`) with items, discounts and a ticket number, and the order goes straight to the kitchen. No payment information exists anywhere: not in `orders` (`common/sql/001_schema.sql`, `src/Models/Order.php`), not in the API and not in the screens.
- A future NFC-e request would have to invent the payment, which NF-F7 rejects. Rejections 865 and 866 cover a payment sum below the total, and a sum above it without change.

## Goals

- The cashier can record, when confirming the order, how it was paid: one or more methods, each with an amount, and the change.
- The server validates the payment against the order total with the rules NF-F7 will apply, so a valid order here is a valid payment there.
- The order API exposes the recorded payment, so a later spec can send it to NF-F7 unchanged.
- Without a payment, everything works as today.
- The cashier chooses, per order, whether it should get a fiscal receipt ("Nota fiscal" switch, like "Imprimir"). The choice is stored with the order for the emission spec to act on.

## Non-goals

- Calling NF-F7 or requesting an NFC-e. That is the spec "emitir a partir do pedido". Here the "Nota fiscal" switch only records the choice.
- Payment gateways, TEF/POS integration, card brand/acquirer data (`card` group, `tpIntegra`). NF-F7 sends `tpIntegra=2` itself (R-35).
- A payment-method report or cash-register closing. Possible follow-up.
- Printing the payment on the non-fiscal ticket. Possible follow-up.
- Payment methods beyond the six NF-F7 accepts.
- Showing payment on the kitchen screen.

## Current behavior

Confirmed in code on 2026-12-14:

- `orders` has `order_number`, `business_date`, `customer_name`, `status` and timestamps (`src/Models/Order.php`, `common/sql/001_schema.sql` + migrations 012/013). The total is not stored. It is the sum of each line's `unit_price × quantity + packaging_cost − discount_amount` (`PricingService::lineTotal()` / `orderTotal()`, used by `PrintService` and the reports).
- `public/cashier/app.js` computes the same total in `get total()`, shows the confirmation modal (`openConfirmModal()`, spec 046) and posts in `submitOrder()`.
- `POST /api/orders` → `OrderController::store()` → `OrderValidator::validateOrderData()` (shape) → `OrderService::createOrder()` → `OrderRepository::createOrder()`, which runs in a transaction, resolves prices and discounts before allocating the ticket number, and creates `Order` + `OrderItem` + components.
- After creation, the kitchen's "Editar Pedido" can change quantities, discounts and items (`PATCH`/`POST`/`DELETE /api/orders/{id}/items…`), so **the total can change after the order is created**.
- The `/api/orders*` routes have no JWT (`src/Routes.php`). Cashier and kitchen have no login, by design (see `docs/technical-decisions.md`, spec 058 row).
- `GET /api/orders` (`OrderRepository::getOrdersByStatus()`) returns orders with items but without the total.
- `specs/000-project-baseline.md` confirms "no payment gateway … anywhere" (line 124). It is still true.

## Proposed behavior

1. **Data.** A new table `order_payments` (`order_id`, `method`, `amount`) and a new column `orders.change_amount`, nullable. An order without rows in `order_payments` is "pagamento não informado", which is every existing order.
2. **Creating an order.** `POST /api/orders` accepts an optional `payments` field: a list of `{ method, amount }`, with `amount` in reais with up to 2 decimals, as the cashier already sends discounts. The cashier records it in the confirmation modal that already opens before sending (spec 046), since the pilot is paid at the counter when the order is placed (owner answer to Q1, 2026-12-14). The server computes the order total from the resolved lines, applies the rules in FR3, and computes the change itself; the client does not send it. Invalid payment → 400, no order created and no ticket number used, as for discounts (spec 058).
3. **Replacing the payment later.** `PUT /api/orders/{id}/payment` with the same `payments` list replaces the recorded payment and recomputes the change against the current total. `payments: []` clears it. Cancelled orders refuse it (409, as other edits do).
4. **When the total changes after payment** (kitchen edit), nothing is blocked. The API exposes `payment.balance_cents`, the total minus the sum of payments, so the screen can say the payment no longer matches. Correcting it is a new `PUT`.
5. **Cashier screen.** The confirmation modal gets a "Pagamento" section: method buttons (Dinheiro, Cartão de crédito, Cartão de débito, Vale-alimentação, Vale-refeição, PIX), the amount defaulting to the remaining balance, "Adicionar outra forma" for split payment, and for cash a "Valor recebido" field with the change shown live. The cashier can also confirm without payment, unless FR7's setting requires it.
6. **"Nota fiscal" switch (owner decision, 2026-12-14).** Next to "Imprimir" in the cashier header, with the same look: it is sent with each order as `fiscal_requested`. It is usable only when GastroFlow has a working connection to NF-F7 (FR9); without one it does not appear. It starts **off**; once the cashier changes it, the choice is saved on that computer and kept across orders and page reloads (owner answer to Q6, 2026-12-15). The cashier asks FR9 in the background after the page loads, so a slow NF-F7 (the client gives up after 5 s) only delays the switch appearing, never the order screen. With it on, the payment becomes required for that order, because an NFC-e cannot be issued without one. The order stores `fiscal_requested`.
7. **Reading.** Each order in `GET /api/orders` gains `payment`: `null` when not informed, otherwise `{ methods: [{method, amount}], paid_cents, change_cents, total_cents, balance_cents }`.

## Functional requirements

1. FR1: `order_payments` and `orders.change_amount` are created by a new migration `common/migrations/024_order_payments.sql`, idempotent like 021. Existing orders get no rows and `change_amount` NULL.
2. FR2: `payments` is optional in `POST /api/orders`. If present, it is a list of 1 to 10 entries. Each `method` is one of `cash`, `credit_card`, `debit_card`, `food_voucher`, `meal_voucher`, `pix`, and each `amount` is > 0 with at most 2 decimals. Wrong shape → 400 `VALIDATION_FAILED`.
3. FR3: with payments present, after resolving the lines, the server rejects with 400 `INVALID_PAYMENT` and a Portuguese message, creating no order and using no ticket number, when:
   - Σ amounts < total ("O pagamento não cobre o total do pedido.");
   - Σ amounts > total and there is no `cash` entry, or the excess is greater than the sum of the `cash` entries ("Só pagamento em dinheiro pode ter troco.");
   - change > R$ 300.000,00.
   Otherwise it stores the entries and `change_amount = Σ − total`, which is 0.00 when exact.
4. FR4: `PUT /api/orders/{id}/payment` applies FR2/FR3 against the order's current total and replaces the entries in one transaction. `payments: []` deletes them and sets `change_amount` to NULL. Missing order → 404. Cancelled order → 409 `ORDER_CANCELLED`. Success → 200 with the new `payment` object, and an `order.updated` event so open screens refresh.
5. FR5: `GET /api/orders` exposes `payment` as in "Proposed behavior" item 7, plus `fiscal_requested` (bool), in integer cents, computed with `Money`/`PricingService`, never with floats.
6. FR6: every `PUT /api/orders/{id}/payment` that changes the payment writes one `audit_log` row, `order.payment_changed`, with the old and new list. Payment at creation is not audited, since it is part of creating the order.
7. FR7: a setting `payment_required` (Admin › Configurações, "Exigir forma de pagamento no caixa", default **off**). When on, the cashier modal does not confirm without a complete payment, and `POST /api/orders` without `payments` → 400 `PAYMENT_REQUIRED`. When off, nothing changes for whoever does not use payment.
8. FR8: no order path calls NF-F7 over the network: creating an order only reads `Nff7Client::isConfigured()` (FR10). The only network call this spec adds is FR9's, for showing the switch. *(Corrected 2026-12-15 during implementation: the draft said nothing called NF-F7, which contradicted the owner's Q6 answer that FR9 checks the real connection.)*
9. FR9: a new public `GET /api/fiscal/enabled` → `{ "enabled": bool }`, true only when `Nff7Client::status()` reports `connected: true` (both variables set and NF-F7 answers the ping). It returns only that boolean: no URL, no key, no client name, no error code. NF-F7 down or misconfigured → `false`, never an error status. The cashier uses it to show the "Nota fiscal" switch. It is outside the JWT group, like the other cashier routes.
10. FR10: `POST /api/orders` accepts optional `fiscal_requested` (bool, default false), stored in `orders.fiscal_requested`. With `fiscal_requested: true`: fiscal not configured → 400 `FISCAL_DISABLED`; no `payments` → 400 `PAYMENT_REQUIRED`, whatever FR7's setting says. The `FISCAL_DISABLED` check reads only the configuration, so creating an order never waits on NF-F7; the connection check of FR9 is only for showing the switch.

## Non-functional requirements

- Money: amounts stored as `DECIMAL(10,2)` like `unit_price`/`discount_amount`, and all arithmetic through `Money` (integer cents), as specs 026/058 established.
- Creating an order without `payments` keeps exactly today's queries and response.
- Operator text in plain words, no technical terms (memory "operator-text-non-technical").

## User flows

- **Cashier, paid with one card.** Adds items → "Enviar" → the modal shows the total → taps "Cartão de débito" (amount fills with the total) → "Confirmar". The order goes to the kitchen with the payment recorded.
- **Cashier, cash with change.** Taps "Dinheiro", types "Valor recebido" R$ 50,00 for a R$ 37,50 order → sees "Troco: R$ 12,50" → "Confirmar".
- **Cashier, split.** R$ 20,00 PIX + "Adicionar outra forma" → the rest in "Vale-refeição".
- **Cashier, no payment (setting off).** Confirms as today.
- **Cashier, with "Nota fiscal" on.** The switch is on in the header. The modal does not confirm until the payment covers the total. The order is stored with `fiscal_requested = 1`, and for now nothing else happens.
- **Restaurant without NF-F7.** The "Nota fiscal" switch does not appear.
- **Kitchen edits after payment.** Adds an item. The total goes up and `balance_cents` > 0. Where this is shown and fixed is an open question (Q3).

## API changes

- `POST /api/orders`: new optional fields `payments: [{ "method": "cash", "amount": 50.00 }]` and `fiscal_requested: true|false`. New errors: 400 `INVALID_PAYMENT`, 400 `PAYMENT_REQUIRED` (FR7 or FR10), 400 `FISCAL_DISABLED`.
- New `GET /api/fiscal/enabled` → `{ "enabled": bool }` (FR9). Success response unchanged.
- New `PUT /api/orders/{id}/payment`, same `/api` group without JWT as the other order routes. Body `{ "payments": [...] }` → 200 `{ "success": true, "payment": {...} }`, 400, 404 or 409.
- `GET /api/orders`: each order gains `payment` (null or object) and `fiscal_requested`.
- `public/api/docs/openapi.yaml` documents all of them.

## Data model and migrations

`common/migrations/024_order_payments.sql`:

- `CREATE TABLE IF NOT EXISTS order_payments (id BIGINT UNSIGNED AUTO_INCREMENT PK, order_id BIGINT UNSIGNED NOT NULL, method ENUM('cash','credit_card','debit_card','food_voucher','meal_voucher','pix') NOT NULL, amount DECIMAL(10,2) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FK order_id → orders(id) ON DELETE CASCADE, INDEX(order_id))`.
- `orders.fiscal_requested TINYINT(1) NOT NULL DEFAULT 0`. Existing orders get 0.
- `orders.change_amount DECIMAL(10,2) NULL DEFAULT NULL`, added with the `information_schema` guard pattern of migration 021.
- `settings`: insert `payment_required = '0'` if missing.
- New model `src/Models/OrderPayment.php` and `Order::payments()` (hasMany).

The number 024 assumes no other migration lands first. Check `ls common/migrations` before implementing.

## Architecture and affected components

Following the real layering, with no new layer for "payment": it is part of the orders domain.

- `src/Validators/OrderValidator.php`: `payments` shape on create, and `validatePaymentUpdate()` for the PUT.
- `src/Repositories/OrderRepository.php`: in `createOrder()`, check the payment after the lines are resolved and before `allocateNextNumber()`, using the same total the lines will have; store it after the items. New `replacePayment()`. `getOrdersByStatus()` eager-loads `payments` and builds `payment`.
- `src/Services/PricingService.php`: a pure function to check a payment against a total and return the change, with no DB access, so it can be unit-tested.
- `src/Services/OrderService.php`: `replacePayment()` publishes `order.updated` and audits (FR6).
- `src/Controllers/OrderController.php`: `store()` maps the new exceptions, plus a new `updatePayment()`.
- `src/Routes.php`: `PUT /orders/{id}/payment`.
- `src/Controllers/SettingsController.php` / `src/Validators/SettingsValidator.php`: the `payment_required` key, auditable because it is not a secret (spec 081 allowlist).
- `public/cashier/index.php` + `app.js`: the "Pagamento" section in the confirmation modal.
- `public/admin/` settings page: the switch.
- `src/Controllers/FiscalController.php` + `src/Services/Nff7Client.php`: `enabled()`, configuration only, for FR9. `src/Routes.php` gets the public route.
- `public/cashier/index.php` + `app.js`: the "Nota fiscal" switch next to "Imprimir", shown when FR9 says enabled.
- New `src/` exception for invalid payment, like `InvalidDiscountException`.

## Security considerations

- The same trust boundary as other order writes: LAN, no login for cashier/kitchen (an accepted decision in `docs/technical-decisions.md`). Anyone on the LAN who can edit an order can also edit its payment. FR6's audit row is the record of later changes.
- Server-side validation of every amount, so the client is never trusted for the total or the change.
- No card data, no personal data. CPF on the receipt belongs to the future NFC-e spec.
- `GET /api/fiscal/enabled` is public, but returns only a boolean. It never returns the NF-F7 URL, the key or the connection details, which stay behind the admin route (spec 084).

## Backward compatibility

- `POST /api/orders` without `payments` and with FR7 off behaves exactly as today. Existing consumers, the e2e suite and `bin/seed-demo` are unaffected.
- `GET /api/orders` only gains a field.
- Existing orders show `payment: null`. Reports do not change.
- Migration is additive. Rollback leaves an unused table and column.

## Acceptance criteria

- AC1: `bin/migrate` on a database at 023 creates `order_payments` and `orders.change_amount`. Running it again changes nothing. Existing orders have no payment rows.
- AC2: `POST /api/orders` without `payments` (setting off) → 201, no row in `order_payments`, and `GET` shows `payment: null`.
- AC3: order totalling R$ 37,50 with `payments: [{cash, 50.00}]` → 201, one row `cash 50.00`, `change_amount = 12.50`, `GET` shows `paid_cents 5000, change_cents 1250, balance_cents 0`.
- AC4: R$ 37,50 with `[{pix, 20.00}, {meal_voucher, 17.50}]` → 201, `change_amount = 0.00`.
- AC5: R$ 37,50 with `[{debit_card, 30.00}]` → 400 `INVALID_PAYMENT`, no order created, and the next ticket number is unchanged.
- AC6: R$ 37,50 with `[{credit_card, 50.00}]` → 400 `INVALID_PAYMENT` (excess without cash).
- AC7: R$ 37,50 with `[{pix, 30.00}, {cash, 5.00}]` → 400. With `[{pix, 30.00}, {cash, 10.00}]` → 201, change 2.50.
- AC8: `method: "boleto"`, `amount: 0`, `amount: 1.234`, or 11 entries → 400 `VALIDATION_FAILED`.
- AC9: `PUT /api/orders/{id}/payment` on a paid order whose total went up after a kitchen edit → 200 with the new `payment`; one `order.payment_changed` audit row with old and new; one `order.updated` event. On a cancelled order → 409. On a missing id → 404. `payments: []` → `payment: null`.
- AC10: with `payment_required` on, `POST /api/orders` without `payments` → 400 `PAYMENT_REQUIRED`, and the cashier modal's "Confirmar" stays disabled until the payment covers the total.
- AC11 (browser): in the cashier modal, choosing "Dinheiro" and typing R$ 50,00 on a R$ 37,50 order shows "Troco: R$ 12,50", and the order is created with that payment.
- AC12: no order code path calls `Nff7Client::status()` or makes any HTTP request to NF-F7 (FR8); the only new caller of `status()` is `FiscalController::enabled()` (FR9). Checked with grep and with an integration test where NF-F7 is configured but unreachable: the order is still created.
- AC13: `GET /api/fiscal/enabled` returns `{"enabled":false}` with the two variables empty and with NF-F7 unreachable (200, not an error), and `{"enabled":true}` when NF-F7 answers the ping (unit test with a fake transport, as spec 084's tests do). The body has no other field.
- AC14: `fiscal_requested: true` with fiscal disabled → 400 `FISCAL_DISABLED`. With fiscal enabled and no `payments` → 400 `PAYMENT_REQUIRED`, even with `payment_required` off. With a valid payment → 201 and `fiscal_requested: true` on `GET`.
- AC15 (browser): with fiscal disabled, the cashier shows no "Nota fiscal" switch. With it enabled and on, "Confirmar" stays disabled until the payment covers the total.
- AC16 (browser): with fiscal enabled, the switch starts off on a fresh browser. Turned on and the page reloaded, it is still on; turned off and reloaded, still off.

## Implementation plan

1. Migration 024 + `OrderPayment` model + `Order::payments()`.
2. `PricingService` pure payment check + unit tests for FR3's rules (AC3–AC7 at unit level).
3. `OrderValidator` shapes (AC8) + unit tests.
4. `OrderRepository::createOrder()` integration + `getOrdersByStatus()` payload + controller exception mapping (AC2–AC7).
5. `PUT /api/orders/{id}/payment`: route, controller, service, audit, event (AC9).
6. `payment_required` setting: settings validator/controller, Admin switch, server check (AC10).
6b. `GET /api/fiscal/enabled` + `fiscal_requested` on create (AC13, AC14).
7. Cashier: modal "Pagamento" section and "Nota fiscal" switch (AC10 UI, AC11, AC15, AC16).
8. OpenAPI, CHANGELOG, docs pass (`architecture.md`, baseline, README if it lists features, `docs/upgrading.md` mentions migration 024).

## Testing and validation strategy

`specs/000-project-baseline.md` says there is no automated test infrastructure. That is outdated: PHPUnit (Unit + MySQL Integration, spec 035) and Playwright (spec 040) exist and run in CI. This spec uses them:

- Unit: `PricingService` payment check (every FR3 branch), `OrderValidator` shapes.
- Integration (`tests/Integration`, real MySQL `restaurant_test`): AC1–AC10 through the HTTP layer, in the style of `ItemDiscountTest`/`OrderWorkflowTest`; AC1 also covered by `MigrationUpgradeTest`.
- e2e (`tests/e2e`, port 8081): AC11, AC15, AC16, and the disabled "Confirmar" of AC10.
- AC12: grep.
- Full CI: composer validate/audit, PHPStan, PHP-CS-Fixer, the suites.

## Rollout and rollback

Ships in a normal release, with migration 024 applied by the `migrate` service in production. With the setting off, the only visible change is the optional "Pagamento" section in the cashier modal. Rollback: redeploy the previous tag. The table and column stay unused.

## Open questions

- ~~Q1: when does the pilot get paid?~~ Answered by the owner on 2026-12-14: at the cashier, when the order is placed. Payment goes in the confirmation modal.
- ~~Q2: should payment be required from day one?~~ The `payment_required` setting ships off (it is Community, and other restaurants may not register payment). The "Nota fiscal" switch already requires payment for each order that has it on. Turning the setting on for the pilot is the owner's call in Admin.
- ~~Q6: should the "Nota fiscal" switch start on or off?~~ Owner answer (2026-12-15): off by default; once changed, the choice is saved (browser `localStorage`, key `cashierFiscalRequested`, as `cashierViewMode` already is) and restored on the next page load. If NF-F7 is not connected when the page loads, the switch is hidden and orders go with `fiscal_requested: false` regardless of the saved choice.
- **Q3: where is a mismatched payment shown and fixed after a kitchen edit?** The kitchen's "Editar Pedido" (it already edits money: discounts) or a future cashier order list? The proposal delivers only the API (`PUT`), plus `balance_cents` on `GET`. The screen can come in this spec or a follow-up.
- Q4: is "Valor recebido" the right label for the pilot's cashier? Confirm with the operator.
- Q5: should refunds/cancellations of a paid order record anything? The proposal: cancelling keeps the payment rows as history and nothing else. Fiscal cancellation belongs to NF-F7.

## Task checklist

- [x] Migration 024 + model
- [x] PricingService payment check + unit tests
- [x] OrderValidator shapes + unit tests
- [x] createOrder + GET payload + controller errors
- [x] PUT /api/orders/{id}/payment + audit + event
- [x] payment_required setting + Admin switch
- [x] GET /api/fiscal/enabled + fiscal_requested
- [x] Cashier modal "Pagamento" + "Nota fiscal" switch
- [x] Integration tests AC1–AC10
- [x] e2e AC10/AC11/AC15/AC16
- [x] OpenAPI + CHANGELOG + docs pass

## Implementation log

2026-12-15 — approved by the owner ("sim, aprova e implementa") and implemented in the worktree of branch `spec/092-order-payment`.

- **Layering.** No new layer: payment lives in the orders domain. New `App\InvalidPaymentException` (carries the API code: `INVALID_PAYMENT`, `PAYMENT_REQUIRED` or `FISCAL_DISABLED`), new model `OrderPayment` with `METHODS`, `Order::payments()`.
- **Where each check runs.** Shape in `OrderValidator` (`validPaymentsShape()`, shared by create and PUT). Business rule in `PricingService::paymentChange()`, pure. `fiscal_requested` checks in `OrderService::createOrder()` through `Nff7Client::isConfigured()` (new, configuration only). `payment_required` in `OrderRepository::createOrder()`, which already reads settings, so `OrderServiceTest` stays free of the database.
- **Packaging computed earlier.** To check the payment against the real total before the ticket number is allocated, `createOrder()` now computes each line's packaging fee in the resolve loop instead of the insert loop. Same values, same query cache.
- **Valitron skips custom rules on empty values**, so `payments: []`, `payments: null` or a missing `payments` on PUT would have passed. The payment checks call `Validator::error()` directly instead of `rule()`.
- **Deviation: how the cashier learns `payment_required`.** The spec did not say. It is a new field of the existing public `GET /api/settings/discount`, which the cashier already reads on load, instead of a new route. `GF.discount.loadMax()` (used by the kitchen) is unchanged.
- **Deviation: FR8/AC12 wording** corrected, see FR8.
- **Cashier UI.** Method buttons add a row with the missing amount prefilled; cash's field is labelled "Valor recebido". "Pago / Falta / Troco" and the error line mirror `paymentChange()`'s messages; "Confirmar e enviar" is disabled while there is an error, or while payment is needed (setting on, or "Nota fiscal" on) and none was given. The modal starts with no payment each time it opens. The switch is hidden with `style="display: none"` until `GET /api/fiscal/enabled` (fetched after load, in the background) says true; its value lives in `localStorage.cashierFiscalRequested`. With the switch hidden, orders go with `fiscal_requested: false`.
- **Payment order.** Payments are listed by id (`sortBy('id')`) — an ordered `hasMany` fails PHPStan on this codebase's Eloquent stubs.
- **Tests touched for the new shape.** `OrderServiceTest` (new constructor argument), `OrderRepositoryTest` (SQLite schema gains the columns/table), `ItemDiscountTest::testDiscountMaximumSettingIsValidatedAndPublic` (asserted the whole `/api/settings/discount` body; now asserts `discount_max_percent` only), `IntegrationTestCase::VOLATILE_TABLES` (+ `order_payments`).
- **Docs.** OpenAPI (POST changes, PUT payment, `/api/fiscal/enabled`, `payment_required`, `Order.payment`/`fiscal_requested`), CHANGELOG ("Não lançado" › Novidades), `docs/architecture.md` (order lifecycle + fiscal section), `docs/ROADMAP.md` (checkout item), `specs/000-project-baseline.md` (integrations note), `CLAUDE.md` (Nff7Client uses). `docs/upgrading.md` unchanged: migrations apply by themselves and the CHANGELOG names 024, as for 023.
- **Open questions Q3–Q5 stay open** and did not block: the mismatch after a kitchen edit is exposed by the API (`balance_cents`, `PUT`) but no screen shows or fixes it yet.

## Validation evidence

All commands run on 2026-12-15 against the worktree, in the project's `gastroflow-web` image (`docker run … -v <worktree>:/app -v <repo>/vendor:/app/vendor:ro`).

- **Unit** — `vendor/bin/phpunit --testsuite Unit` → `OK (302 tests, 651 assertions)` (307/663 after the AC13 tests below). New: `PricingServiceTest` (change from cash, exact split, change limited to the cash part, 5 rejected cases incl. R$ 300.000,01 change, exactly R$ 300.000,00 accepted), `OrderValidatorTest` (valid shape; 8 rejected shapes; PUT accepts `[]` and refuses missing/null).
- **Whole PHPUnit with MySQL** (`--network gastroflow_default`, `MYSQL_DATABASE_TEST=restaurant_test`) → `Tests: 410, Assertions: 1153, Failures: 1, Skipped: 2`. The one failure is `Tests\Smoke\HealthTest::testHealthReadyReturns200WhenDatabaseIsReachable` (503): the Smoke suite reads the **development** database, which has not had this branch's migration 024 applied, so `/health/ready` reports a pending migration — expected, not a defect; CI builds a fresh database. Every Unit and Integration test passed in that run.
- **Integration, `tests/Integration/OrderPaymentTest.php`** (real MySQL, through the Slim app): AC1 (table + columns exist), AC2, AC3 (`change_amount` 12.50; `paid/change/total/balance` 5000/1250/3750/−1250), AC4, AC5 (400 `INVALID_PAYMENT`, 0 orders, next number unchanged), AC6, AC7, AC8 (four bad shapes → `VALIDATION_FAILED`), AC9 (kitchen adds R$ 5,00 → `balance_cents` 500; PUT → 200, one `order.payment_changed` row with old/new, one `order.updated` event; `[]` → null and `change_amount` NULL; 404; 409 after cancel), AC10 (setting on → `PAYMENT_REQUIRED`; `/api/settings/discount` shows `payment_required: true`), AC12 (NF-F7 configured but unreachable on port 9 → order with `fiscal_requested` still 201), AC13 (`{"enabled":false}` with variables empty and with NF-F7 unreachable, 200 both times), AC14 (`FISCAL_DISABLED`; `PAYMENT_REQUIRED` with the setting off; 201 with payment).
  - First run found 3 test-side issues, fixed: JSON decode turns 50.0 into 50 and MySQL's JSON reorders keys (→ `assertEquals`), and `ItemDiscountTest` asserted the whole discount-settings body.
- **AC1 re-run** — `024_order_payments.sql` executed a second time on `restaurant_test` with the `mysql` client: no error; `change_amount decimal(10,2) NULL`, `fiscal_requested tinyint(1) NOT NULL DEFAULT 0`, one `payment_required` row, `order_payments` present.
- **AC13 `enabled: true`** — added after `/spec-review` flagged it as missing: `Nff7ClientTest::testEnabledRouteIsOnlyABoolean` calls `FiscalController::enabled()` with a fake transport — connected → `{"enabled":true}`; not configured, unreachable, key rejected → `{"enabled":false}`; always 200 and no other field. `testIsConfiguredNeedsBothVariablesAndMakesNoRequest` covers FR10's configuration-only check. Unit suite after it: `OK (307 tests, 663 assertions)`; PHPStan and PHP-CS-Fixer clean.
- **AC12 grep** — `grep -rn "Nff7Client\|->status()\|isConfigured" src public` (outside the client): `OrderService` (only `isConfigured()`), `FiscalController::status()` (admin, spec 084) and `FiscalController::enabled()` (FR9). No order, kitchen or print path calls `status()`.
- **Browser (Playwright 1.63, `mcr.microsoft.com/playwright:v1.63.0-noble`)** against a temporary `php -S … tests/e2e/router.php` of the worktree on `restaurant_test` (the CI setup): `specs/order-payment.spec.ts` + item-discount, order-number, build-dish-search, api-errors, offline-assets, show-in-kitchen → `38 passed`. The new file covers AC11 (Dinheiro prefilled 37,50 → 50,00 → "Troco: R$ 12,50", payload `[{cash, "50.00"}]`, `fiscal_requested: false`), excess without cash disables "Confirmar", AC10 UI, AC15 (no switch without fiscal; switch on → "Confirmar" needs payment) and AC16 (starts off; on → reload → on; off → reload → off).
  - The full browser suite in that setup also had failures in `connection-status` (real SSE), `realtime-events` and `printer-block`: the test router refuses SSE and `printer-block` shells out to `docker compose`, neither available in that container. Those specs do not touch the cashier's payment code; CI runs them in its own setup.
- **PHPStan** → `[OK] No errors`. **PHP-CS-Fixer** `--dry-run` → `Found 0 of 128 files that can be fixed`. `openapi.yaml` parses (`yaml.safe_load`).
