# Spec 090 — Mensagem ao remover o último item do pedido

Reduced spec: a wording fix, no behavior change.

## Metadata

- Status: Implemented
- Created: 2026-12-13
- Updated: 2026-12-13
- Owner: FocusEven
- Related issue: relato do cliente piloto em 2026-12-13
- Related branch: `fix/090-last-item-message`

## Context

On 2026-12-13 the pilot client could not remove an item in the kitchen's "Editar Pedido". The operator wanted to **swap** the order's only item for another one. They clicked the item's trash button first, and the screen answered only "Não é possível remover o último item. Exclua o pedido inteiro."

## Problem

The rule is correct: an order cannot end up with zero items. The message is the problem:

- it does not say that swapping works if you add the new item first, which is the common case;
- it says "Exclua o pedido inteiro", but the kitchen's button is "Cancelar Pedido" and orders are no longer deleted (spec 020).

The operator saw no way out except dropping the whole order.

## Goals

- Tell the operator, in plain words, how to swap the only item and how to drop the order.

## Non-goals

- Changing the rule (an order still needs at least one item).
- An automatic "swap" action in the modal.

## Current behavior

- `public/kitchen/app.js` `removeItemFromModal()` stops when `editingOrder.items.length <= 1` and shows "Não é possível remover o último item. Exclua o pedido inteiro."
- `src/Repositories/OrderRepository.php` `removeOrderItem()` returns `false` when the order has one row in `order_items`. `src/Services/OrderService.php` then throws a `DomainException` with "Não é possível remover o último item do pedido. Cancele o pedido inteiro.", and `OrderController::removeItem` returns it as 409 `LAST_ORDER_ITEM`. The kitchen shows that message if its own check did not run, for example when another screen changed the order in the meantime.

## Proposed behavior

Both places use the same message:

> Este é o único item do pedido. Para trocar, adicione o novo item primeiro e depois remova este. Para desistir do pedido, use Cancelar Pedido.

## Functional requirements

1. FR1: the kitchen's local check shows the message above.
2. FR2: `DELETE /api/orders/{id}/items/{itemId}` on the only item still answers 409 `LAST_ORDER_ITEM`, now with the message above.

## Non-functional requirements

Not applicable: text only, no performance or compatibility impact.

## User flows

Kitchen, "Editar Pedido", order with one item: the operator taps the item's trash button and sees the new message. They add the new item, and then the trash button removes the old one.

## API changes

Only the `error.message` text of the 409 `LAST_ORDER_ITEM` changes. Status and code are unchanged.

## Data model and migrations

Not applicable: no data change.

## Architecture and affected components

`public/kitchen/app.js`, `src/Services/OrderService.php`, `tests/Unit/OrderServiceTest.php`.

## Security considerations

Not applicable: text only.

## Backward compatibility

Clients that branch on the status or on the `LAST_ORDER_ITEM` code are unaffected. No test or doc depended on the old text (checked with grep).

## Acceptance criteria

- AC1: in "Editar Pedido", with an order of one item, the trash button shows the new message (FR1).
- AC2: `OrderService::removeOrderItem()` throws a `DomainException` with the new message when the repository refuses (FR2).

## Implementation plan

1. Replace the literal in `public/kitchen/app.js` and in `src/Services/OrderService.php`.
2. Add a unit test for the server message.
3. Add the CHANGELOG entry and run the docs pass.

## Testing and validation strategy

- AC2: a new unit test, `OrderServiceTest::testRemovingTheLastItemExplainsHowToSwapIt`.
- AC1: the change is a single string literal in `app.js`, checked by reading the diff. No e2e test was added for one string.

## Rollout and rollback

It ships with the next update. Rollback is reverting the commit.

## Open questions

None.

## Task checklist

- [x] New message in `public/kitchen/app.js`
- [x] New message in `src/Services/OrderService.php`
- [x] Unit test for the server message
- [x] CHANGELOG entry ("Não lançado" › Correções)
- [x] Docs pass: no doc quotes the old text (`docs/`, `README.md`, baseline, OpenAPI)

## Implementation log

- 2026-12-13: investigation confirmed this is not a logic bug. The server blocks only when `order_items` has a single row, and the modal lists every row of the order, including the ones hidden from the kitchen cards by spec 087, so the count is right. The pilot's case was swapping the only item. Only the wording was fixed.

## Validation evidence

Run against the branch inside the `gastroflow-web` image (PHP 8.2.35):

- `vendor/bin/phpunit --filter OrderServiceTest` → `OK (3 tests, 13 assertions)` (AC2).
- `vendor/bin/phpunit --testsuite Unit` → `OK (283 tests, 624 assertions)`.
- `vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no` → `Found 0 of 125 files that can be fixed`.
- AC1: the `public/kitchen/app.js` diff swaps the literal in `removeItemFromModal()`. It was not exercised in a browser.
