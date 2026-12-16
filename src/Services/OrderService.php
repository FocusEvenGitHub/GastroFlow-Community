<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\OrderRepository;
use App\InvalidPaymentException;
use App\Models\Order;

class OrderService
{
    private OrderRepository $orderRepo;
    private PrintService $printService;
    private JobService $jobService;
    private EventPublisher $events;
    private AuditLogger $auditLogger;
    private Nff7Client $fiscal;

    public function __construct(
        OrderRepository $orderRepo,
        PrintService $printService,
        JobService $jobService,
        EventPublisher $events,
        AuditLogger $auditLogger,
        Nff7Client $fiscal
    ) {
        $this->orderRepo = $orderRepo;
        $this->printService = $printService;
        $this->jobService = $jobService;
        $this->events = $events;
        $this->auditLogger = $auditLogger;
        $this->fiscal = $fiscal;
    }

    public function getOrders(string $status, ?string $date = null): array
    {
        return $this->orderRepo->getOrdersByStatus($status, $date);
    }

    public function createOrder(array $data): Order
    {
        $this->checkPaymentRequirements($data);
        $order = $this->orderRepo->createOrder($data);
        $this->auditCashierDiscounts($order);

        // Dispara job de impressão assíncrono (apenas se print_ticket for true).
        // Com a impressora bloqueada o job NÃO é enfileirado — sem isso o bloqueio seria
        // cosmético, e qualquer cliente da API continuaria empilhando jobs condenados.
        // O pedido em si é criado normalmente: a regra dura do roadmap diz que uma falha de
        // impressora nunca invalida um pedido (spec 008 FR8, spec 039).
        $printTicket = isset($data['print_ticket']) ? (bool) $data['print_ticket'] : true;
        if ($printTicket && !$this->printService->isPrintingBlocked()) {
            $this->jobService->dispatch('print', \App\Jobs\PrintOrderJob::class, [
                'order_id' => $order->id,
            ]);
        }

        // Dispara evento SSE para a cozinha
        $this->events->publish('order.created', ['order_id' => $order->id]);

        return $order;
    }

    /**
     * Spec 092: "Nota fiscal" needs NF-F7 configured (configuration only, so
     * creating an order never waits on NF-F7) and a payment. The Admin's
     * payment_required setting is checked in OrderRepository::createOrder().
     */
    private function checkPaymentRequirements(array $data): void
    {
        if (($data['fiscal_requested'] ?? false) !== true) {
            return;
        }
        if (!$this->fiscal->isConfigured()) {
            throw new InvalidPaymentException('A nota fiscal não está disponível neste sistema.', 'FISCAL_DISABLED');
        }
        if (empty($data['payments'])) {
            throw new InvalidPaymentException('Para emitir nota fiscal, informe a forma de pagamento.', 'PAYMENT_REQUIRED');
        }
    }

    /**
     * Replace an order's payment (spec 092 FR4/FR6).
     *
     * @return array<string, mixed>|null the new payment payload, null when cleared
     */
    public function replacePayment(int $orderId, array $payments): ?array
    {
        $change = $this->orderRepo->replacePayment($orderId, $payments);
        if ($change['old'] !== $change['new']) {
            $this->auditLogger->record('order.payment_changed', 'order', $orderId, $change);
        }
        $this->events->publish('order.updated', ['order_id' => $orderId]);
        return $this->orderRepo->getPayment($orderId);
    }

    public function completeOrder(int $id): void
    {
        $this->orderRepo->completeOrder($id);
        $this->events->publish('order.completed', ['order_id' => $id]);
    }

    public function uncompleteOrder(int $id): void
    {
        $this->orderRepo->uncompleteOrder($id);
        $this->events->publish('order.uncompleted', ['order_id' => $id]);
    }

    public function cancelOrder(int $id): void
    {
        $this->orderRepo->cancelOrder($id);
        $this->events->publish('order.cancelled', ['order_id' => $id]);
    }

    public function getNextNumber(): int
    {
        return $this->orderRepo->getNextNumber();
    }

    public function updateOrder(int $id, array $data): void
    {
        $this->orderRepo->updateOrder($id, $data);
        $this->events->publish('order.updated', ['order_id' => $id]);
    }

    public function addOrderItem(int $orderId, array $data): array
    {
        $item = $this->orderRepo->addOrderItem($orderId, $data);
        $this->events->publish('order.updated', ['order_id' => $orderId]);
        return $item;
    }

    public function updateOrderItem(int $orderId, int $itemId, array $data): void
    {
        $change = $this->orderRepo->updateOrderItem($orderId, $itemId, $data);
        // Only an explicit change made in the kitchen's "Editar Pedido" is
        // audited; the automatic recalculation is deterministic (spec 058).
        if ($change !== null) {
            $action = $change['action'] === 'removed' ? 'order.discount_removed' : 'order.discount_applied';
            unset($change['action']);
            if ($action === 'order.discount_applied') {
                $change = ['source' => 'kitchen'] + $change;
            }
            $this->auditLogger->record($action, 'order', $orderId, $change);
        }
        $this->events->publish('order.updated', ['order_id' => $orderId]);
    }

    /**
     * One audit row per order created with at least one item discount
     * (spec 058) — a permanent record of money given away at the cashier.
     */
    private function auditCashierDiscounts(Order $order): void
    {
        $items = $this->orderRepo->getDiscountedItems((int) $order->id);
        if ($items === []) {
            return;
        }
        $this->auditLogger->record('order.discount_applied', 'order', (int) $order->id, [
            'source' => 'cashier',
            'items'  => $items,
        ]);
    }

    public function removeOrderItem(int $orderId, int $itemId): void
    {
        $removed = $this->orderRepo->removeOrderItem($orderId, $itemId);
        if (!$removed) {
            throw new \DomainException('Este é o único item do pedido. Para trocar, adicione o novo item primeiro e depois remova este. Para desistir do pedido, use Cancelar Pedido.');
        }
        $this->events->publish('order.updated', ['order_id' => $orderId]);
    }

    /**
     * Enfileira a reimpressão de um pedido.
     *
     * @return bool false quando a impressão está bloqueada e nada foi enfileirado (spec 039).
     */
    public function printOrder(int $id): bool
    {
        // Garante que o pedido existe antes de enfileirar a impressão.
        Order::findOrFail($id);

        if ($this->printService->isPrintingBlocked()) {
            return false;
        }

        $this->jobService->dispatch('print', \App\Jobs\PrintOrderJob::class, [
            'order_id' => $id,
        ]);

        return true;
    }
}
