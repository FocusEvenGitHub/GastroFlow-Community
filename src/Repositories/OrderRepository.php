<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemComponent;
use App\Models\MenuItem;
use App\Models\OrderNumberCounter;
use App\Models\OrderPayment;
use App\Models\Setting;
use App\InvalidDiscountException;
use App\InvalidPaymentException;
use App\Money;
use App\OrderCancelledException;
use App\Services\PricingService;
use Illuminate\Database\Capsule\Manager as DB;

class OrderRepository
{
    // Category whose items can be chosen as build-your-own dish add-ons (spec 030).
    private const ADDON_CATEGORY = 'Adicionais';

    public function __construct(private readonly PricingService $pricingService)
    {
    }

    /**
     * Return orders with their items. Item name is the order-time snapshot
     * (spec 023); description/category_name are still live-joined from menu.
     * If $date is provided, filter by that date; otherwise use current day.
     */
    public function getOrdersByStatus(string $status, ?string $date = null): array
    {
        $date = $date ?? date('Y-m-d');
        // business_date, not whereDate('created_at', ...) (spec 025): the
        // latter wraps an indexed column in DATE(...), which MySQL can't use
        // an index to satisfy — business_date is the same concept as a plain,
        // already-indexed column (spec 019's uniq_order_number_per_day).
        $query = Order::with(['items.menuItem.category', 'items.components', 'payments'])->where('business_date', $date);
        if ($status === 'all') {
            $query->orderBy('created_at', 'desc');
        } else {
            $query->status($status)->orderBy('created_at', 'asc');
        }

        $orders = $query->get();

        return $orders->map(function ($order) {
            $items = $order->items->map(function ($item) {
                return [
                    'item_id'        => $item->id,
                    'name'           => $item->item_name,
                    'description'    => $item->menuItem->description ?? '',
                    'quantity'       => (int)$item->quantity,
                    'notes'          => $item->notes ?? '',
                    'dining_option'  => $item->dining_option ?? 'local',
                    'unit_price'     => (float) $item->unit_price,
                    'packaging_cost' => (float) $item->packaging_cost,
                    'discount'       => self::discountPayload($item),
                    'category_name'  => $item->menuItem->category->name ?? null,
                    // Lido ao vivo do cardápio: o Admin muda e a cozinha acompanha (spec 087).
                    'show_in_kitchen' => (bool) ($item->menuItem->show_in_kitchen ?? false),
                    'components'     => $item->components->map(fn ($c) => [
                        'menu_item_id' => (int) $c->menu_item_id,
                        'name'         => $c->item_name,
                        'quantity'     => (int) $c->quantity,
                        'unit_price'   => (float) $c->unit_price,
                    ])->values()->all(),
                ];
            })->all();

            return [
                'id'            => $order->id,
                'order_number'  => $order->order_number,
                'customer_name' => $order->customer_name,
                'status'        => $order->status,
                'created_at'    => $order->created_at->toDateTimeString(),
                // Same instant with its UTC offset (e.g. "...T12:00:00-03:00") — created_at
                // is local time with no offset, which the kitchen used to misread as UTC (spec 031).
                'created_at_iso' => $order->created_at->toIso8601String(),
                'updated_at'    => $order->updated_at->toDateTimeString(),
                'items'         => $items,
                'payment'       => $order instanceof Order ? $this->paymentPayload($order) : null,
                'fiscal_requested' => (bool) $order->getAttribute('fiscal_requested'),
            ];
        })->all();
    }

    /**
     * An order's payment as the API shows it (spec 092), or null when not
     * informed. balance_cents is total − paid: positive when a kitchen edit
     * raised the total after payment.
     *
     * @return array{methods: list<array{method: string, amount: float}>, paid_cents: int, change_cents: int, total_cents: int, balance_cents: int}|null
     */
    private function paymentPayload(Order $order): ?array
    {
        $payments = $order->payments->sortBy('id')->values();
        if ($payments->isEmpty()) {
            return null;
        }
        $paid = Money::zero();
        foreach ($payments as $payment) {
            $paid = $paid->plus(Money::fromReais($payment->amount));
        }
        $total = $this->orderTotal($order);
        return [
            'methods'       => $payments->map(fn ($p) => [
                'method' => (string) $p->method,
                'amount' => (float) $p->amount,
            ])->values()->all(),
            'paid_cents'    => $paid->getCents(),
            'change_cents'  => Money::fromReais($order->change_amount ?? 0)->getCents(),
            'total_cents'   => $total->getCents(),
            'balance_cents' => $total->minus($paid)->getCents(),
        ];
    }

    /** Current total of a stored order, from its lines (spec 092). */
    private function orderTotal(Order $order): Money
    {
        return $this->pricingService->orderTotal($order->items->map(fn ($item) => $this->pricingService->lineTotal(
            Money::fromReais($item->unit_price),
            (int) $item->quantity,
            Money::fromReais($item->packaging_cost),
            Money::fromReais($item->discount_amount ?? 0)
        )));
    }

    /**
     * Payment entries from validated input (spec 092), amounts as Money.
     *
     * @return list<array{method: string, amount: Money}>
     */
    private static function paymentEntries(array $payments): array
    {
        return array_map(fn ($p) => [
            'method' => (string) $p['method'],
            'amount' => Money::fromReais((string) $p['amount']),
        ], array_values($payments));
    }

    /**
     * Replace an order's payment (spec 092 FR4), checked against its current
     * total. [] clears it. Returns the old and new method lists, for the audit.
     *
     * @return array{old: list<array{method: string, amount: float}>, new: list<array{method: string, amount: float}>}
     */
    public function replacePayment(int $orderId, array $payments): array
    {
        return DB::transaction(function () use ($orderId, $payments) {
            $order = Order::where('id', $orderId)->lockForUpdate()->firstOrFail();
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new OrderCancelledException('Não é possível editar um pedido cancelado.');
            }
            $old = $order->payments->sortBy('id')->map(fn ($p) => ['method' => (string) $p->method, 'amount' => (float) $p->amount])->values()->all();

            $entries = self::paymentEntries($payments);
            $change = $entries === [] ? null : $this->pricingService->paymentChange($this->orderTotal($order), $entries);

            OrderPayment::where('order_id', $orderId)->delete();
            foreach ($entries as $entry) {
                OrderPayment::create(['order_id' => $orderId, 'method' => $entry['method'], 'amount' => $entry['amount']->toReais()]);
            }
            $order->change_amount = $change?->toReais();
            $order->save();

            $new = array_map(fn ($e) => ['method' => $e['method'], 'amount' => $e['amount']->toReais()], $entries);
            return ['old' => $old, 'new' => $new];
        });
    }

    /** The order's payment payload as GET shows it, after a change (spec 092). */
    public function getPayment(int $orderId): ?array
    {
        /** @var Order $order */
        $order = Order::with(['items', 'payments'])->findOrFail($orderId);
        return $this->paymentPayload($order);
    }

    /**
     * An item's discount as the API shows it (spec 058), or null when none.
     *
     * @return array{type: string, value: float, amount: float}|null
     */
    private static function discountPayload(OrderItem $item): ?array
    {
        if ($item->discount_type === null) {
            return null;
        }
        return [
            'type'   => (string) $item->discount_type,
            'value'  => (float) $item->discount_value,
            'amount' => (float) $item->discount_amount,
        ];
    }

    /**
     * The order's discounted lines (spec 058), for the audit log.
     *
     * @return list<array{name: string, type: string, value: float, amount: float}>
     */
    public function getDiscountedItems(int $orderId): array
    {
        return OrderItem::where('order_id', $orderId)
            ->whereNotNull('discount_type')
            ->orderBy('id')
            ->get()
            ->map(fn ($i) => [
                'name'   => (string) $i->item_name,
                'type'   => (string) $i->discount_type,
                'value'  => (float) $i->discount_value,
                'amount' => (float) $i->discount_amount,
            ])->values()->all();
    }

    /**
     * Create an order and its items inside a transaction.
     *
     * Every item's menu item is resolved and validated (exists, available)
     * *before* the Order row is created or an order_number is allocated —
     * spec 022: an invalid/unavailable item must reject the whole order, not
     * silently become a zero-price line, and a doomed request shouldn't
     * consume a ticket number.
     */
    public function createOrder(array $data): Order
    {
        return DB::transaction(function () use ($data) {
            // Locked (spec 023 code review): without this, a concurrent
            // availability toggle in the gap between this check and the
            // OrderItem inserts below (same transaction, but an unlocked read)
            // could let an order reference an item that became unavailable a
            // moment later. The lock blocks that concurrent update until this
            // transaction commits or rolls back.
            //
            // Batched into one whereIn()+lockForUpdate() query, sorted by id,
            // instead of one locked query per item (code review fix): besides
            // avoiding N+1 queries, locking in a consistent (ascending id)
            // order across every concurrent order is what actually prevents a
            // classic lock-ordering deadlock — two orders locking the same
            // two menu items in opposite sequence (e.g. [20,10] vs [10,20])
            // would otherwise each hold one lock while waiting on the other.
            //
            // Build-your-own dish add-ons (spec 030) are locked in the same
            // single sorted query, so the lock-ordering guarantee still holds.
            $itemIds = [];
            foreach ($data['items'] as $item) {
                $itemIds[] = (int) $item['id'];
                foreach ($item['components'] ?? [] as $component) {
                    $itemIds[] = (int) $component['id'];
                }
            }
            $itemIds = array_values(array_unique($itemIds));
            sort($itemIds);
            $menuItemsById = MenuItem::whereIn('id', $itemIds)->lockForUpdate()->orderBy('id')->get()->keyBy('id');

            $resolvedItems = [];
            $maxDiscount = null;
            $unitFees = [];
            foreach ($data['items'] as $item) {
                $menuItem = $menuItemsById->get((int) $item['id']);
                if (!$menuItem) {
                    throw new \DomainException("Item de cardápio não encontrado: #{$item['id']}");
                }
                if (!$menuItem->available) {
                    throw new \DomainException("Item indisponível: {$menuItem->name}");
                }
                $components = $this->resolveComponents($menuItem, $item['components'] ?? [], $menuItemsById);
                $unitPrice = $this->pricingService->composedUnitPrice(
                    $this->pricingService->unitPriceFor($menuItem),
                    array_map(fn ($c) => ['price' => $c['price'], 'quantity' => $c['quantity']], $components)
                );

                // Item discount (spec 058), checked here — before the Order row
                // exists and before a ticket number is allocated — so a rejected
                // discount rejects the whole order without consuming a number.
                $discount = null;
                if (isset($item['discount']) && is_array($item['discount'])) {
                    $maxDiscount ??= $this->discountMaxHundredths();
                    $discount = $this->chooseDiscount(
                        $item['discount'],
                        $this->pricingService->lineProductValue($unitPrice, (int) $item['quantity']),
                        $maxDiscount,
                        $menuItem->name
                    );
                }

                $diningOption = $item['dining_option'] ?? 'local';
                // array_key_exists, not ??=: a cached null (no linked item) must not re-query.
                if (!array_key_exists($diningOption, $unitFees)) {
                    $unitFees[$diningOption] = $this->packagingUnitFee($diningOption);
                }
                $packagingCost = $this->pricingService->packagingFeeFor($diningOption, (int) $item['quantity'], $unitFees[$diningOption]);

                $resolvedItems[] = [
                    'input'      => $item,
                    'menuItem'   => $menuItem,
                    'components' => $components,
                    'unitPrice'  => $unitPrice,
                    'discount'   => $discount,
                    'packaging'  => $packagingCost,
                ];
            }

            // Payment (spec 092), checked against the same total the lines
            // will have and before a ticket number is allocated, like discounts.
            $payments = self::paymentEntries($data['payments'] ?? []);
            if ($payments === [] && Setting::getValue('payment_required') === '1') {
                throw new InvalidPaymentException('Informe a forma de pagamento.', 'PAYMENT_REQUIRED');
            }
            $change = null;
            if ($payments !== []) {
                $change = $this->pricingService->paymentChange(
                    $this->pricingService->orderTotal(array_map(fn ($r) => $this->pricingService->lineTotal(
                        $r['unitPrice'],
                        (int) $r['input']['quantity'],
                        $r['packaging'],
                        $r['discount']['amount'] ?? null
                    ), $resolvedItems)),
                    $payments
                );
            }

            $customerName = null;
            if (isset($data['customer_name']) && is_string($data['customer_name'])) {
                $trimmed = trim($data['customer_name']);
                if ($trimmed !== '') {
                    $customerName = $trimmed;
                }
            }

            $businessDate = date('Y-m-d');
            $manualOrderNumber = isset($data['order_number']) && $data['order_number'] !== ''
                ? (string) $data['order_number']
                : null;
            $orderNumber = $manualOrderNumber ?? $this->allocateNextNumber($businessDate);

            $order = Order::create([
                'order_number'  => $orderNumber,
                'business_date' => $businessDate,
                'customer_name' => $customerName,
                'status'        => Order::STATUS_PENDING,
                'change_amount' => $change?->toReais(),
                'fiscal_requested' => !empty($data['fiscal_requested']),
            ]);

            foreach ($resolvedItems as $resolved) {
                $item = $resolved['input'];
                $menuItem = $resolved['menuItem'];
                $components = $resolved['components'];
                $unitPrice = $resolved['unitPrice'];
                $discount = $resolved['discount'];
                $diningOption = $item['dining_option'] ?? 'local';
                $packagingCost = $resolved['packaging'];

                $orderItem = OrderItem::create([
                    'order_id'       => $order->id,
                    'menu_item_id'   => $item['id'],
                    'item_name'      => $menuItem->name,
                    'quantity'       => $item['quantity'],
                    'notes'          => $item['notes'] ?? '',
                    'dining_option'  => $diningOption,
                    'unit_price'     => $unitPrice->toReais(),
                    'packaging_cost' => $packagingCost->toReais(),
                    'discount_type'   => $discount['type'] ?? null,
                    'discount_value'  => $discount === null ? null : $discount['value'] / 100,
                    'discount_amount' => $discount === null ? 0.0 : $discount['amount']->toReais(),
                ]);

                foreach ($components as $component) {
                    OrderItemComponent::create([
                        'order_item_id' => $orderItem->id,
                        'menu_item_id'  => $component['menuItem']->id,
                        'item_name'     => $component['menuItem']->name,
                        'quantity'      => $component['quantity'],
                        'unit_price'    => $component['price']->toReais(),
                    ]);
                }
            }

            foreach ($payments as $payment) {
                OrderPayment::create([
                    'order_id' => $order->id,
                    'method'   => $payment['method'],
                    'amount'   => $payment['amount']->toReais(),
                ]);
            }

            return $order;
        });
    }

    /**
     * Price of the menu item linked to a "viagem" dining option (spec 050),
     * or null when none is linked — PricingService then falls back to its
     * defaults, so a deleted packaging item never blocks an order. The
     * item's availability is irrelevant: only its price is used.
     */
    private function packagingUnitFee(string $diningOption): ?Money
    {
        if (!isset(PricingService::DEFAULT_PACKAGING_FEES[$diningOption])) {
            return null;
        }
        $price = MenuItem::where('packaging_option', $diningOption)->value('price');
        return $price === null ? null : Money::fromReais($price);
    }

    /**
     * Admin's maximum item discount (spec 058), in hundredths of a percent
     * (3000 = 30%). A missing or unreadable setting falls back to the
     * fresh-install default of 100% rather than blocking orders.
     */
    private function discountMaxHundredths(): int
    {
        $raw = Setting::getValue('discount_max_percent');
        if ($raw === null || !is_numeric($raw)) {
            return 10000;
        }
        return max(0, min(10000, PricingService::toHundredths($raw)));
    }

    /**
     * Validate a discount chosen by a person against one line's product value
     * (spec 058). The item name prefixes the message so the cashier knows
     * which line to fix.
     *
     * @param array{type: string, value: int|float|string} $input
     * @return array{type: string, value: int, amount: Money}
     */
    private function chooseDiscount(array $input, Money $lineProductValue, int $maxHundredths, string $itemName): array
    {
        $type = (string) $input['type'];
        $value = PricingService::toHundredths($input['value']);
        try {
            $amount = $this->pricingService->chosenDiscount($type, $value, $lineProductValue, $maxHundredths);
        } catch (InvalidDiscountException $e) {
            throw new InvalidDiscountException("{$itemName}: {$e->getMessage()}");
        }
        return ['type' => $type, 'value' => $value, 'amount' => $amount];
    }

    /**
     * Resolve a build-your-own dish's chosen add-ons (spec 030) against the
     * already-locked menu items. A customizable dish needs at least one
     * add-on; any other dish accepts none. Each add-on must exist, be
     * available, and belong to the Adicionais category. Repeated ids are
     * merged by summing their quantities.
     *
     * @return list<array{menuItem: MenuItem, quantity: int, price: \App\Money}>
     */
    private function resolveComponents(MenuItem $dish, array $inputComponents, $menuItemsById): array
    {
        if (!$dish->is_customizable) {
            if (count($inputComponents) > 0) {
                throw new \DomainException("{$dish->name} não aceita adicionais.");
            }
            return [];
        }
        if (count($inputComponents) === 0) {
            throw new \DomainException("Escolha ao menos um adicional para {$dish->name}.");
        }

        $quantities = [];
        foreach ($inputComponents as $input) {
            $id = (int) $input['id'];
            $quantities[$id] = ($quantities[$id] ?? 0) + (int) $input['quantity'];
        }

        $resolved = [];
        foreach ($quantities as $id => $quantity) {
            $component = $menuItemsById->get($id);
            if (!$component) {
                throw new \DomainException("Adicional não encontrado: #{$id}");
            }
            if (!$component->available) {
                throw new \DomainException("Adicional indisponível: {$component->name}");
            }
            if ($component->is_customizable || ($component->category->name ?? null) !== self::ADDON_CATEGORY) {
                throw new \DomainException("{$component->name} não é um adicional.");
            }
            $resolved[] = [
                'menuItem' => $component,
                'quantity' => $quantity,
                'price'    => $this->pricingService->unitPriceFor($component),
            ];
        }
        return $resolved;
    }

    /**
     * Mark order as done. Throws DomainException if the order is cancelled
     * (terminal — spec 020). Row-locked (spec 023 code review) so a
     * concurrent cancel/complete/uncomplete on the same order can't read a
     * stale pre-transition status and silently overwrite the other's result.
     */
    public function completeOrder(int $id): void
    {
        DB::transaction(function () use ($id) {
            $order = Order::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new \DomainException('Não é possível concluir um pedido cancelado.');
            }
            $order->status = Order::STATUS_DONE;
            $order->save();
        });
    }

    /**
     * Reopen a completed order (undo "dar baixa"). Throws DomainException if
     * the order is cancelled (terminal — spec 020). Row-locked — see
     * completeOrder().
     */
    public function uncompleteOrder(int $id): void
    {
        DB::transaction(function () use ($id) {
            $order = Order::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new \DomainException('Não é possível reabrir um pedido cancelado.');
            }
            $order->status = Order::STATUS_PENDING;
            $order->save();
        });
    }

    /**
     * Cancel an order (replaces the old hard-delete-as-cancellation
     * behavior — spec 020). Preserves the row for history/audit. Throws
     * DomainException if already cancelled. Row-locked — see completeOrder().
     */
    public function cancelOrder(int $id): void
    {
        DB::transaction(function () use ($id) {
            $order = Order::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new \DomainException('Este pedido já está cancelado.');
            }
            $order->status = Order::STATUS_CANCELLED;
            $order->save();
        });
    }

    /**
     * Non-consuming preview of what the next auto-assigned order_number for
     * today would be. Does not lock or increment order_number_counters —
     * actual allocation only happens inside createOrder()'s transaction, so
     * calling this repeatedly without creating an order returns the same
     * value each time (spec 019).
     */
    public function getNextNumber(): int
    {
        $counter = OrderNumberCounter::where('business_date', date('Y-m-d'))->first();
        return ($counter ? $counter->last_number : 0) + 1;
    }

    /**
     * Atomically allocate the next order_number for $businessDate, under a
     * row lock on its order_number_counters entry. Never called for a
     * manually-overridden order_number — automatic generation is
     * concurrency-safe and independent of manual overrides (spec 019).
     *
     * Locks the row directly instead of unconditionally upserting first:
     * an unconditional INSERT ... IGNORE immediately followed by SELECT ...
     * FOR UPDATE on the same, already-existing row (the common case, every
     * day after the first order) makes every concurrent request take a
     * shared lock (the IGNORE's duplicate check) and then try to upgrade to
     * exclusive — a lock-upgrade cycle that MySQL reports as a deadlock
     * under real concurrency (confirmed while validating this spec).
     */
    private function allocateNextNumber(string $businessDate): string
    {
        $counter = OrderNumberCounter::where('business_date', $businessDate)->lockForUpdate()->first();

        if (!$counter) {
            // First order of a new business_date: its counter row doesn't exist
            // yet. A concurrent request racing to create the same row gets a
            // duplicate-key error here, not a deadlock (neither side holds a
            // lock on an existing row yet) — safe to ignore and re-read below.
            try {
                OrderNumberCounter::create(['business_date' => $businessDate, 'last_number' => 0]);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
            $counter = OrderNumberCounter::where('business_date', $businessDate)->lockForUpdate()->first();
        }

        // A manually-typed order_number can "poison" a future auto-assigned
        // value (code review fix): without this check, if a manual entry
        // happens to match counter+1, every subsequent auto-assign attempt
        // recomputes that same doomed value, collides, and rolls back —
        // including the counter increment itself — forever. Reproduced live
        // during review: two auto-assign attempts after a colliding manual
        // entry both failed identically because the counter never advanced.
        // Skipping past any already-taken number (still under this row's
        // lock, so safe against concurrent auto-assigns) closes that.
        do {
            $counter->last_number += 1;
            $candidate = (string) $counter->last_number;
            $taken = Order::where('business_date', $businessDate)
                ->where('order_number', $candidate)
                ->exists();
        } while ($taken && $counter->last_number < 1_000_000);

        $counter->save();

        return $candidate;
    }

    /**
     * Update editable order-level fields (senha / customer name). Throws
     * OrderCancelledException if the order is cancelled — a terminal,
     * audit-preserved record (spec 020) shouldn't still be silently editable
     * (code review fix).
     */
    public function updateOrder(int $id, array $data): void
    {
        $order = Order::findOrFail($id);
        if ($order->status === Order::STATUS_CANCELLED) {
            throw new OrderCancelledException('Não é possível editar um pedido cancelado.');
        }

        if (isset($data['order_number'])) {
            $order->order_number = $data['order_number'];
        }
        if (array_key_exists('customer_name', $data)) {
            $trimmed = is_string($data['customer_name']) ? trim($data['customer_name']) : null;
            $order->customer_name = ($trimmed !== '' ? $trimmed : null);
        }

        $order->save();
    }

    /**
     * Add a new item to an existing order (kitchen-side correction, e.g. a
     * cashier forgot an add-on). Returns the item in the same shape used by
     * getOrdersByStatus(), so the frontend can append it directly.
     */
    public function addOrderItem(int $orderId, array $data): array
    {
        return DB::transaction(function () use ($orderId, $data) {
            $order = Order::findOrFail($orderId);
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new OrderCancelledException('Não é possível adicionar itens a um pedido cancelado.');
            }
            // Locked (spec 023 code review) — same TOCTOU concern as
            // createOrder(): without it, a concurrent availability toggle
            // between this check and the OrderItem insert below could let an
            // item be added right after it became unavailable.
            $menuItem = MenuItem::with('category')
                ->where('id', (int) $data['menu_item_id'])
                ->lockForUpdate()
                ->firstOrFail();
            if (!$menuItem->available) {
                throw new \DomainException("Item indisponível: {$menuItem->name}");
            }
            // This endpoint carries no add-on list, so a build-your-own dish
            // can't be priced or prepared from it (spec 030).
            if ($menuItem->is_customizable) {
                throw new \DomainException("{$menuItem->name} só pode ser montado pelo Caixa.");
            }

            $quantity = (int) ($data['quantity'] ?? 1);
            $diningOption = $data['dining_option'] ?? 'local';
            $packagingCost = $this->pricingService->packagingFeeFor(
                $diningOption,
                $quantity,
                $this->packagingUnitFee($diningOption)
            );

            $item = OrderItem::create([
                'order_id'       => $orderId,
                'menu_item_id'   => $menuItem->id,
                'item_name'      => $menuItem->name,
                'quantity'       => $quantity,
                'notes'          => $data['notes'] ?? '',
                'dining_option'  => $diningOption,
                'unit_price'     => $this->pricingService->unitPriceFor($menuItem)->toReais(),
                'packaging_cost' => $packagingCost->toReais(),
            ]);

            return [
                'item_id'        => $item->id,
                'name'           => $menuItem->name,
                'description'    => $menuItem->description,
                'quantity'       => (int) $item->quantity,
                'notes'          => $item->notes ?? '',
                'dining_option'  => $item->dining_option,
                'unit_price'     => (float) $item->unit_price,
                'packaging_cost' => (float) $item->packaging_cost,
                'discount'       => null,
                'category_name'  => $menuItem->category->name ?? null,
                'show_in_kitchen' => (bool) $menuItem->show_in_kitchen,
                'components'     => [],
            ];
        });
    }

    /**
     * Update quantity/notes/dining_option of one existing order item, and
     * re-price it from the current menu (spec 052): unit price, add-on prices
     * of a build-your-own dish and packaging fee. The kitchen's "Editar
     * Pedido" sends one such call per item on save, so saving an order
     * refreshes every item's price — the client's explicit choice. Names
     * stay the order-time snapshot (spec 023).
     * Throws ModelNotFoundException if the item doesn't belong to $orderId.
     *
     * Item discount (spec 058): `discount` as an object sets it (every rule,
     * including the admin's maximum, against the re-priced value); null
     * removes it; absent keeps it, recomputed by adjustedDiscount().
     *
     * @return array<string, mixed>|null what an explicit discount change did —
     *   ['action' => 'applied'|'removed', ...] for the audit log — or null.
     */
    public function updateOrderItem(int $orderId, int $itemId, array $data): ?array
    {
        return DB::transaction(function () use ($orderId, $itemId, $data) {
            $order = Order::findOrFail($orderId);
            if ($order->status === Order::STATUS_CANCELLED) {
                throw new OrderCancelledException('Não é possível editar itens de um pedido cancelado.');
            }
            $item = OrderItem::where('id', $itemId)->where('order_id', $orderId)->firstOrFail();

            if (isset($data['quantity'])) {
                $item->quantity = (int) $data['quantity'];
            }
            if (array_key_exists('notes', $data)) {
                $item->notes = $data['notes'] ?? '';
            }
            if (isset($data['dining_option'])) {
                $item->dining_option = $data['dining_option'];
            }

            $this->repriceItem($item);

            // Packaging uses the linked item's CURRENT price (spec 050) and, since
            // spec 052, is recomputed on every save — not only when quantity or
            // dining_option change (spec 046).
            $item->packaging_cost = $this->pricingService
                ->packagingFeeFor(
                    $item->dining_option,
                    (int) $item->quantity,
                    $this->packagingUnitFee($item->dining_option)
                )
                ->toReais();

            $change = $this->applyItemDiscount($item, $data);

            $item->save();

            return $change;
        });
    }

    /**
     * Discount part of updateOrderItem() (spec 058). Runs after the line was
     * re-priced, so every amount refers to its new product value.
     *
     * @return array<string, mixed>|null
     */
    private function applyItemDiscount(OrderItem $item, array $data): ?array
    {
        $lineValue = $this->pricingService->lineProductValue(
            Money::fromReais($item->unit_price),
            (int) $item->quantity
        );

        if (array_key_exists('discount', $data) && $data['discount'] === null) {
            $hadDiscount = $item->discount_type !== null;
            $item->discount_type = null;
            $item->discount_value = null;
            $item->discount_amount = 0.0;
            return $hadDiscount
                ? ['action' => 'removed', 'item_id' => (int) $item->id, 'name' => $item->item_name]
                : null;
        }

        if (array_key_exists('discount', $data) && is_array($data['discount'])) {
            $discount = $this->chooseDiscount(
                $data['discount'],
                $lineValue,
                $this->discountMaxHundredths(),
                (string) $item->item_name
            );
            $item->discount_type = $discount['type'];
            $item->discount_value = $discount['value'] / 100;
            $item->discount_amount = $discount['amount']->toReais();
            return [
                'action'  => 'applied',
                'item_id' => (int) $item->id,
                'name'    => $item->item_name,
                'type'    => $discount['type'],
                'value'   => $discount['value'] / 100,
                'amount'  => $discount['amount']->toReais(),
            ];
        }

        if ($item->discount_type !== null) {
            $item->discount_amount = $this->pricingService->adjustedDiscount(
                (string) $item->discount_type,
                PricingService::toHundredths((float) $item->discount_value),
                $lineValue
            )->toReais();
        }
        return null;
    }

    /**
     * Refresh an order item's unit price — and, for a build-your-own dish,
     * each add-on's unit price — from the current menu (spec 052). A dish or
     * add-on that no longer exists in the menu keeps its stored price, so an
     * edit never fails over price data; availability is ignored, only the price
     * is read.
     */
    private function repriceItem(OrderItem $item): void
    {
        $menuItem = MenuItem::find($item->menu_item_id);
        if (!$menuItem) {
            // Dish gone from the menu: leave its price AND its add-ons alone, so
            // the stored add-on prices keep adding up to the stored unit price.
            return;
        }
        $components = $item->components()->get();

        $currentPrices = $components->isEmpty()
            ? collect()
            : MenuItem::whereIn('id', $components->pluck('menu_item_id'))->pluck('price', 'id');

        foreach ($components as $component) {
            if ($currentPrices->has($component->menu_item_id)) {
                $component->unit_price = Money::fromReais($currentPrices->get($component->menu_item_id))->toReais();
                $component->save();
            }
        }

        $item->unit_price = $this->pricingService->composedUnitPrice(
            $this->pricingService->unitPriceFor($menuItem),
            $components->map(fn ($c) => [
                'price'    => Money::fromReais($c->unit_price),
                'quantity' => (int) $c->quantity,
            ])
        )->toReais();
    }

    /**
     * Remove a single item from an order.
     * Returns false without deleting anything if it's the order's last item.
     */
    public function removeOrderItem(int $orderId, int $itemId): bool
    {
        $order = Order::findOrFail($orderId);
        if ($order->status === Order::STATUS_CANCELLED) {
            throw new OrderCancelledException('Não é possível remover itens de um pedido cancelado.');
        }
        $item = OrderItem::where('id', $itemId)->where('order_id', $orderId)->firstOrFail();

        $remaining = OrderItem::where('order_id', $orderId)->count();
        if ($remaining <= 1) {
            return false;
        }

        $item->delete();
        return true;
    }
}
