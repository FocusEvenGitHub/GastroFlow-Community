<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Validators\OrderValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderValidatorTest extends TestCase
{
    public function testValidPayloadPasses(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'order_number' => '5',
            'items' => [
                ['id' => 1, 'quantity' => 2],
            ],
        ]);

        $this->assertTrue($result);
    }

    public function testCustomerNameOverLimitIsRejectedOnOrderCreation(): void
    {
        // Regression: validateOrderData() dropped this rule entirely during
        // spec 022's rewrite (code review) — customer_name is still present
        // in validateOrderUpdate() the whole time, which is what caught the
        // asymmetry.
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'customer_name' => str_repeat('a', 101),
            'items' => [['id' => 1, 'quantity' => 1]],
        ]);

        $this->assertFalse($result);
    }

    public function testCustomerNameAtLimitIsAcceptedOnOrderCreation(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'customer_name' => str_repeat('a', 100),
            'items' => [['id' => 1, 'quantity' => 1]],
        ]);

        $this->assertTrue($result);
    }

    public function testMissingOrderNumberIsAccepted(): void
    {
        // order_number is optional (spec 019): omitting it lets the server
        // auto-assign the next number for today under a lock.
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [
                ['id' => 1, 'quantity' => 2],
            ],
        ]);

        $this->assertTrue($result);
    }

    public function testMissingItemsIsRejected(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'order_number' => '5',
        ]);

        $this->assertFalse($result);
        $this->assertNotEmpty($validator->errors());
    }

    public function testItemMissingIdOrQuantityIsRejected(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'order_number' => '5',
            'items' => [
                ['id' => 1],
            ],
        ]);

        $this->assertFalse($result);
        $this->assertNotEmpty($validator->errors());
    }

    public function testInvalidDiningOptionIsRejected(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'order_number' => '5',
            'items' => [
                ['id' => 1, 'quantity' => 2, 'dining_option' => 'invalid_option'],
            ],
        ]);

        $this->assertFalse($result);
        $this->assertNotEmpty($validator->errors());
    }

    public function testEmptyItemsArrayIsRejected(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData(['items' => []]);

        $this->assertFalse($result);
    }

    #[DataProvider('invalidQuantities')]
    public function testInvalidQuantityIsRejectedOnOrderCreation($quantity): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [['id' => 1, 'quantity' => $quantity]],
        ]);

        $this->assertFalse($result);
    }

    public static function invalidQuantities(): array
    {
        return [
            'zero'          => [0],
            'negative'      => [-1],
            'non-integer'   => [2.5],
            'above-max'     => [51],
        ];
    }

    public function testNotesOverLimitIsRejectedOnOrderCreation(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [['id' => 1, 'quantity' => 1, 'notes' => str_repeat('a', 501)]],
        ]);

        $this->assertFalse($result);
    }

    public function testNonStringNotesIsRejectedOnOrderCreation(): void
    {
        // Code review fix: a non-string notes value used to skip the length
        // check entirely (is_string() was a prerequisite to even attempt it)
        // instead of being rejected.
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [['id' => 1, 'quantity' => 1, 'notes' => ['foo' => 'bar']]],
        ]);

        $this->assertFalse($result);
    }

    public function testNotesAtLimitIsAcceptedOnOrderCreation(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [['id' => 1, 'quantity' => 1, 'notes' => str_repeat('a', 500)]],
        ]);

        $this->assertTrue($result);
    }

    public function testOrderItemAddRejectsInvalidDiningOption(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderItemAdd([
            'menu_item_id' => 1,
            'dining_option' => 'mesa',
        ]);

        $this->assertFalse($result);
    }

    public function testOrderItemAddRejectsQuantityAboveMax(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderItemAdd([
            'menu_item_id' => 1,
            'quantity' => 51,
        ]);

        $this->assertFalse($result);
    }

    public function testOrderItemAddRejectsNotesOverLimit(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderItemAdd([
            'menu_item_id' => 1,
            'notes' => str_repeat('a', 501),
        ]);

        $this->assertFalse($result);
    }

    public function testOrderItemUpdateRejectsQuantityAboveMax(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderItemUpdate(['quantity' => 51]);

        $this->assertFalse($result);
    }

    public function testOrderItemUpdateRejectsNotesOverLimit(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderItemUpdate(['notes' => str_repeat('a', 501)]);

        $this->assertFalse($result);
    }

    public function testItemWithValidComponentsPasses(): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [
                ['id' => 1, 'quantity' => 1, 'components' => [['id' => 14, 'quantity' => 2], ['id' => 23, 'quantity' => 1]]],
            ],
        ]);

        $this->assertTrue($result);
    }

    public static function invalidComponentsProvider(): array
    {
        return [
            'not an array'          => ['abc'],
            'entry missing id'      => [[['quantity' => 1]]],
            'entry missing qty'     => [[['id' => 1]]],
            'non-numeric id'        => [[['id' => 'x', 'quantity' => 1]]],
            'zero quantity'         => [[['id' => 1, 'quantity' => 0]]],
            'quantity above max'    => [[['id' => 1, 'quantity' => 11]]],
            'fractional quantity'   => [[['id' => 1, 'quantity' => 1.5]]],
            'too many entries'      => [array_fill(0, 31, ['id' => 1, 'quantity' => 1])],
        ];
    }

    #[DataProvider('invalidComponentsProvider')]
    public function testInvalidComponentsAreRejected($components): void
    {
        $validator = new OrderValidator();

        $result = $validator->validateOrderData([
            'items' => [['id' => 1, 'quantity' => 1, 'components' => $components]],
        ]);

        $this->assertFalse($result);
    }

    public static function invalidOrderNumbers(): array
    {
        return [
            'letters' => ['ABC'],
            'mixed' => ['999-TESTE'],
            'leading zero' => ['07'],
            'zero' => ['0'],
            'negative' => ['-5'],
            'decimal' => ['4.2'],
            'leading space' => [' 42'],
            'trailing newline' => ["42\n"],
            'eight digits' => ['12345678'],
            'array' => [['42']],
            'float' => [4.2],
        ];
    }

    public static function validOrderNumbers(): array
    {
        return [
            'one' => ['1'],
            'string' => ['42'],
            'json integer' => [42],
            'seven digits' => ['9999999'],
        ];
    }

    #[DataProvider('invalidOrderNumbers')]
    public function testNonNumericOrderNumberIsRejectedOnCreateAndUpdate(mixed $orderNumber): void
    {
        $validator = new OrderValidator();

        $this->assertFalse($validator->validateOrderData([
            'order_number' => $orderNumber,
            'items' => [['id' => 1, 'quantity' => 1]],
        ]));
        $this->assertArrayHasKey('order_number', $validator->errors());
        $this->assertFalse($validator->validateOrderUpdate(['order_number' => $orderNumber]));
    }

    #[DataProvider('validOrderNumbers')]
    public function testNumericOrderNumberIsAcceptedOnCreateAndUpdate(mixed $orderNumber): void
    {
        $validator = new OrderValidator();

        $this->assertTrue($validator->validateOrderData([
            'order_number' => $orderNumber,
            'items' => [['id' => 1, 'quantity' => 1]],
        ]));
        $this->assertTrue($validator->validateOrderUpdate(['order_number' => $orderNumber]));
    }

    public function testUpdateWithoutOrderNumberIsAccepted(): void
    {
        $this->assertTrue((new OrderValidator())->validateOrderUpdate(['customer_name' => 'Ana']));
    }

    // ── Payment (spec 092) ──

    /** @param array<string, mixed> $extra */
    private static function create(array $extra): bool
    {
        return (new OrderValidator())->validateOrderData(['items' => [['id' => 1, 'quantity' => 1]]] + $extra);
    }

    public function testValidPaymentsAndFiscalFlagPass(): void
    {
        $this->assertTrue(self::create([
            'payments' => [['method' => 'cash', 'amount' => 50], ['method' => 'pix', 'amount' => '12.5']],
            'fiscal_requested' => true,
        ]));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function invalidPaymentShapes(): array
    {
        return [
            'unknown method' => [['payments' => [['method' => 'boleto', 'amount' => 10]]]],
            'zero amount' => [['payments' => [['method' => 'cash', 'amount' => 0]]]],
            'three decimals' => [['payments' => [['method' => 'cash', 'amount' => 1.234]]]],
            'eleven entries' => [['payments' => array_fill(0, 11, ['method' => 'pix', 'amount' => 1])]],
            'empty list' => [['payments' => []]],
            'not a list' => [['payments' => ['method' => 'cash', 'amount' => 10]]],
            'missing amount' => [['payments' => [['method' => 'cash']]]],
            'fiscal flag as text' => [['fiscal_requested' => '1']],
        ];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('invalidPaymentShapes')]
    public function testInvalidPaymentShapeIsRejected(array $extra): void
    {
        $this->assertFalse(self::create($extra));
    }

    public function testPaymentUpdateAcceptsAnEmptyListAndRequiresTheField(): void
    {
        $this->assertTrue((new OrderValidator())->validatePaymentUpdate(['payments' => []]));
        $this->assertTrue((new OrderValidator())->validatePaymentUpdate(['payments' => [['method' => 'debit_card', 'amount' => '37.50']]]));
        $this->assertFalse((new OrderValidator())->validatePaymentUpdate([]));
        $this->assertFalse((new OrderValidator())->validatePaymentUpdate(['payments' => null]));
    }
}
