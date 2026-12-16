<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\Setting;
use Illuminate\Database\Capsule\Manager as Db;
use Psr\Http\Message\ResponseInterface;

/**
 * Order payment end to end against real MySQL (spec 092): creation with
 * payments, the rules, PUT /payment, payment_required and "Nota fiscal".
 */
class OrderPaymentTest extends IntegrationTestCase
{
    private int $prato;
    private int $extra;
    private ?string $previousRequired = null;
    /** @var array<string, ?string> */
    private array $previousEnv = [];
    private bool $saved = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prato = $this->menuItem('Prato Pagamento (teste)', 37.50);
        $this->extra = $this->menuItem('Extra Pagamento (teste)', 5.00);
        $this->previousRequired = Setting::getValue('payment_required');
        foreach (['NF_F7_URL', 'NF_F7_API_KEY'] as $name) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
            unset($_ENV[$name]);
        }
        $this->saved = true;
        Setting::setValue('payment_required', '0');
    }

    protected function tearDown(): void
    {
        if ($this->saved) {
            Setting::setValue('payment_required', $this->previousRequired ?? '0');
            foreach ($this->previousEnv as $name => $value) {
                if ($value === null) {
                    unset($_ENV[$name]);
                } else {
                    $_ENV[$name] = $value;
                }
            }
        }
        parent::tearDown();
    }

    private function menuItem(string $name, float $price): int
    {
        $categoryId = (int) Db::table('categories')->where('name', 'Pratos Principais')->value('id');
        $id = Db::table('menu_items')->where('name', $name)->value('id')
            ?? Db::table('menu_items')->insertGetId(['category_id' => $categoryId, 'name' => $name, 'description' => '', 'price' => $price]);
        Db::table('menu_items')->where('id', $id)->update(['price' => $price, 'available' => 1, 'is_customizable' => 0]);
        return (int) $id;
    }

    /** @param array<string, mixed> $extra */
    private function post(array $extra = []): ResponseInterface
    {
        return $this->request('POST', '/api/orders', [
            'items' => [['id' => $this->prato, 'quantity' => 1]],
            'print_ticket' => false,
        ] + $extra);
    }

    /** @param list<array{method: string, amount: mixed}> $payments */
    private function create(array $payments, array $extra = []): int
    {
        $response = $this->post(['payments' => $payments] + $extra);
        $body = $this->decode($response);
        $this->assertSame(201, $response->getStatusCode(), json_encode($body));
        return (int) $body['id'];
    }

    /** @return array<string, mixed> */
    private function order(int $id): array
    {
        foreach ($this->decode($this->request('GET', '/api/orders?status=all')) as $order) {
            if ($order['id'] === $id) {
                return $order;
            }
        }
        $this->fail("Order {$id} not in GET /api/orders");
    }

    private function assertRejected(ResponseInterface $response, string $code): void
    {
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($code, $this->decode($response)['code'] ?? null, (string) $response->getBody());
    }

    public function testAc1MigrationCreatedTheTableAndColumns(): void
    {
        $this->assertTrue(Db::schema()->hasTable('order_payments'));
        $this->assertTrue(Db::schema()->hasColumn('orders', 'change_amount'));
        $this->assertTrue(Db::schema()->hasColumn('orders', 'fiscal_requested'));
    }

    public function testAc2WithoutPaymentNothingChanges(): void
    {
        $response = $this->post();
        $this->assertSame(201, $response->getStatusCode());
        $id = (int) $this->decode($response)['id'];

        $this->assertSame(0, Db::table('order_payments')->count());
        $order = $this->order($id);
        $this->assertNull($order['payment']);
        $this->assertFalse($order['fiscal_requested']);
    }

    public function testAc3CashWithChange(): void
    {
        $id = $this->create([['method' => 'cash', 'amount' => 50.00]]);

        $this->assertSame('12.50', Db::table('orders')->where('id', $id)->value('change_amount'));
        $payment = $this->order($id)['payment'];
        $this->assertEquals([['method' => 'cash', 'amount' => 50.0]], $payment['methods']);
        $this->assertSame([5000, 1250, 3750, -1250], [$payment['paid_cents'], $payment['change_cents'], $payment['total_cents'], $payment['balance_cents']]);
    }

    public function testAc4ExactSplit(): void
    {
        $id = $this->create([['method' => 'pix', 'amount' => 20], ['method' => 'meal_voucher', 'amount' => '17.50']]);

        $this->assertSame('0.00', Db::table('orders')->where('id', $id)->value('change_amount'));
        $this->assertSame(2, Db::table('order_payments')->where('order_id', $id)->count());
    }

    public function testAc5ShortPaymentCreatesNothingAndKeepsTheNumber(): void
    {
        $next = $this->decode($this->request('GET', '/api/orders/next-number'))['next'];

        $this->assertRejected($this->post(['payments' => [['method' => 'debit_card', 'amount' => 30]]]), 'INVALID_PAYMENT');

        $this->assertSame(0, Db::table('orders')->count());
        $this->assertSame($next, $this->decode($this->request('GET', '/api/orders/next-number'))['next']);
    }

    public function testAc6ExcessWithoutCash(): void
    {
        $this->assertRejected($this->post(['payments' => [['method' => 'credit_card', 'amount' => 50]]]), 'INVALID_PAYMENT');
    }

    public function testAc7ChangeOnlyFromTheCashPart(): void
    {
        $this->assertRejected(
            $this->post(['payments' => [['method' => 'pix', 'amount' => 30], ['method' => 'cash', 'amount' => 5]]]),
            'INVALID_PAYMENT'
        );
        $id = $this->create([['method' => 'pix', 'amount' => 30], ['method' => 'cash', 'amount' => 10]]);
        $this->assertSame(250, $this->order($id)['payment']['change_cents']);
    }

    public function testAc8BadShapes(): void
    {
        foreach ([
            [['method' => 'boleto', 'amount' => 10]],
            [['method' => 'cash', 'amount' => 0]],
            [['method' => 'cash', 'amount' => 1.234]],
            array_fill(0, 11, ['method' => 'pix', 'amount' => 5]),
        ] as $payments) {
            $this->assertRejected($this->post(['payments' => $payments]), 'VALIDATION_FAILED');
        }
    }

    public function testAc9ReplacePaymentAfterAKitchenEdit(): void
    {
        $id = $this->create([['method' => 'debit_card', 'amount' => 37.50]]);
        $added = $this->request('POST', "/api/orders/{$id}/items", ['menu_item_id' => $this->extra, 'quantity' => 1]);
        $this->assertSame(201, $added->getStatusCode());
        $this->assertSame(500, $this->order($id)['payment']['balance_cents']);
        Db::table('events')->delete();

        $response = $this->request('PUT', "/api/orders/{$id}/payment", ['payments' => [['method' => 'debit_card', 'amount' => 42.50]]]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $payment = $this->decode($response)['payment'];
        $this->assertSame([4250, 0, 0], [$payment['paid_cents'], $payment['change_cents'], $payment['balance_cents']]);

        $audit = Db::table('audit_log')->where('action', 'order.payment_changed')->get();
        $this->assertCount(1, $audit);
        $details = json_decode((string) $audit[0]->details, true);
        $this->assertEquals([['method' => 'debit_card', 'amount' => 37.5]], $details['old']);
        $this->assertEquals([['method' => 'debit_card', 'amount' => 42.5]], $details['new']);
        $this->assertSame(1, Db::table('events')->where('type', 'order.updated')->where('order_id', $id)->count());

        $cleared = $this->request('PUT', "/api/orders/{$id}/payment", ['payments' => []]);
        $this->assertSame(200, $cleared->getStatusCode());
        $this->assertNull($this->decode($cleared)['payment']);
        $this->assertNull(Db::table('orders')->where('id', $id)->value('change_amount'));

        $this->assertSame(404, $this->request('PUT', '/api/orders/999999/payment', ['payments' => []])->getStatusCode());
        $this->request('POST', "/api/orders/{$id}/cancel");
        $this->assertSame(409, $this->request('PUT', "/api/orders/{$id}/payment", ['payments' => []])->getStatusCode());
    }

    public function testAc10PaymentRequiredSetting(): void
    {
        Setting::setValue('payment_required', '1');

        $this->assertRejected($this->post(), 'PAYMENT_REQUIRED');
        $this->assertTrue($this->decode($this->request('GET', '/api/settings/discount'))['payment_required']);
        $this->create([['method' => 'pix', 'amount' => 37.50]]);
    }

    public function testAc12AnUnreachableFiscalServiceNeverBlocksAnOrder(): void
    {
        $_ENV['NF_F7_URL'] = 'http://127.0.0.1:9';
        $_ENV['NF_F7_API_KEY'] = 'nff7_integration-test-key';

        $id = $this->create([['method' => 'cash', 'amount' => 40]], ['fiscal_requested' => true]);
        $this->assertTrue($this->order($id)['fiscal_requested']);
    }

    public function testAc13FiscalEnabledIsOnlyABoolean(): void
    {
        $off = $this->request('GET', '/api/fiscal/enabled');
        $this->assertSame(200, $off->getStatusCode());
        $this->assertSame(['enabled' => false], $this->decode($off));

        $_ENV['NF_F7_URL'] = 'http://127.0.0.1:9';
        $_ENV['NF_F7_API_KEY'] = 'nff7_integration-test-key';
        $unreachable = $this->request('GET', '/api/fiscal/enabled');
        $this->assertSame(200, $unreachable->getStatusCode());
        $this->assertSame(['enabled' => false], $this->decode($unreachable));
    }

    public function testAc14FiscalRequested(): void
    {
        $this->assertRejected(
            $this->post(['fiscal_requested' => true, 'payments' => [['method' => 'pix', 'amount' => 37.50]]]),
            'FISCAL_DISABLED'
        );

        $_ENV['NF_F7_URL'] = 'http://127.0.0.1:9';
        $_ENV['NF_F7_API_KEY'] = 'nff7_integration-test-key';
        $this->assertRejected($this->post(['fiscal_requested' => true]), 'PAYMENT_REQUIRED');

        $id = $this->create([['method' => 'pix', 'amount' => 37.50]], ['fiscal_requested' => true]);
        $this->assertTrue($this->order($id)['fiscal_requested']);
        $this->assertSame(0, Db::table('orders')->where('id', '<>', $id)->count());
    }
}
