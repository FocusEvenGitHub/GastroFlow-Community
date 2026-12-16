<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MenuItem;
use App\Money;
use App\Services\PricingService;
use PHPUnit\Framework\TestCase;

/**
 * PricingService is pure calculation (no DB, no I/O) — this test constructs
 * MenuItem instances in memory only, never touching Eloquent's connection.
 */
class PricingServiceTest extends TestCase
{
    private PricingService $pricing;

    protected function setUp(): void
    {
        $this->pricing = new PricingService();
    }

    public function testPackagingFeeForViagemSimples(): void
    {
        $fee = $this->pricing->packagingFeeFor('viagem_simples', 3);
        $this->assertSame(3.0, $fee->toReais());
    }

    public function testPackagingFeeForViagemVip(): void
    {
        $fee = $this->pricing->packagingFeeFor('viagem_vip', 2);
        $this->assertSame(4.0, $fee->toReais());
    }

    public function testPackagingFeeUsesTheLinkedItemPriceWhenGiven(): void
    {
        $fee = $this->pricing->packagingFeeFor('viagem_vip', 2, Money::fromReais(2.5));
        $this->assertSame(5.0, $fee->toReais());
    }

    public function testLocalStaysFreeEvenWithAUnitFee(): void
    {
        $fee = $this->pricing->packagingFeeFor('local', 2, Money::fromReais(9.0));
        $this->assertSame(0.0, $fee->toReais());
    }

    public function testPackagingFeeForLocalIsZero(): void
    {
        $fee = $this->pricing->packagingFeeFor('local', 5);
        $this->assertSame(0.0, $fee->toReais());
    }

    public function testUnitPriceForReadsMenuItemPrice(): void
    {
        $menuItem = new MenuItem();
        $menuItem->price = 19.9;

        $unitPrice = $this->pricing->unitPriceFor($menuItem);

        $this->assertSame(19.9, $unitPrice->toReais());
    }

    public function testLineTotalCombinesUnitPriceQuantityAndPackaging(): void
    {
        $unitPrice = Money::fromReais(10.0);
        $packagingFee = Money::fromReais(2.0);

        $lineTotal = $this->pricing->lineTotal($unitPrice, 2, $packagingFee);

        $this->assertSame(22.0, $lineTotal->toReais());
    }

    public function testComposedUnitPriceAddsEachAddOnTimesItsQuantityToTheBase(): void
    {
        // Spec 030: base 5,00 + 2 x 13,00 + 1 x 4,00 + 3 x 0,10 = 35,30 (hand-computed in cents: 500 + 2600 + 400 + 30).
        $price = $this->pricing->composedUnitPrice(Money::fromReais(5.0), [
            ['price' => Money::fromReais(13.0), 'quantity' => 2],
            ['price' => Money::fromReais(4.0), 'quantity' => 1],
            ['price' => Money::fromReais(0.1), 'quantity' => 3],
        ]);

        $this->assertSame(3530, $price->getCents());
    }

    public function testComposedUnitPriceWithNoAddOnsIsTheBase(): void
    {
        $price = $this->pricing->composedUnitPrice(Money::fromReais(20.0), []);

        $this->assertSame(2000, $price->getCents());
    }

    public function testOrderTotalSumsLineTotals(): void
    {
        $lineTotals = [
            Money::fromReais(10.0),
            Money::fromReais(19.9),
            Money::fromReais(0.1),
        ];

        $total = $this->pricing->orderTotal($lineTotals);

        $this->assertSame(30.0, $total->toReais());
    }

    public function testOrderTotalOfEmptyListIsZero(): void
    {
        $total = $this->pricing->orderTotal([]);

        $this->assertSame(0.0, $total->toReais());
    }

    // ── Payment (spec 092) ──

    /** @param list<array{0: string, 1: int}> $entries */
    private function change(int $totalCents, array $entries): int
    {
        $payments = array_map(fn ($e) => ['method' => $e[0], 'amount' => Money::fromCents($e[1])], $entries);
        return $this->pricing->paymentChange(Money::fromCents($totalCents), $payments)->getCents();
    }

    public function testCashAboveTheTotalGivesChange(): void
    {
        $this->assertSame(1250, $this->change(3750, [['cash', 5000]]));
    }

    public function testExactSplitPaymentHasNoChange(): void
    {
        $this->assertSame(0, $this->change(3750, [['pix', 2000], ['meal_voucher', 1750]]));
    }

    public function testChangeUpToTheCashPartIsAccepted(): void
    {
        $this->assertSame(250, $this->change(3750, [['pix', 3000], ['cash', 1000]]));
    }

    /** @return array<string, array{0: int, 1: list<array{0: string, 1: int}>, 2: string}> */
    public static function invalidPayments(): array
    {
        return [
            'below the total' => [3750, [['debit_card', 3000]], 'não cobre o total'],
            'excess without cash' => [3750, [['credit_card', 5000]], 'Só pagamento em dinheiro'],
            'cash too small to cover' => [3750, [['pix', 3000], ['cash', 500]], 'não cobre o total'],
            'change above the cash part' => [3750, [['pix', 3800], ['cash', 100]], 'Só pagamento em dinheiro'],
            'change above R$ 300.000,00' => [100, [['cash', 30_000_101]], 'R$ 300.000,00'],
        ];
    }

    /** @param list<array{0: string, 1: int}> $entries */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPayments')]
    public function testInvalidPaymentIsRejected(int $totalCents, array $entries, string $message): void
    {
        $this->expectException(\App\InvalidPaymentException::class);
        $this->expectExceptionMessage($message);
        $this->change($totalCents, $entries);
    }

    public function testChangeOfExactlyR300000IsAccepted(): void
    {
        $this->assertSame(30_000_000, $this->change(100, [['cash', 30_000_100]]));
    }
}
