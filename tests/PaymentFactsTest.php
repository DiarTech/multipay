<?php

namespace Shetabit\Multipay\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;

class PaymentFactsTest extends TestCase
{
    public function testWhatIsMissingOrMalformedIsNoFact(): void
    {
        $facts = PaymentFacts::read(
            amount: 'a lot',
            referenceNumber: ' ',
            cardNumber: ['603799'],
            cardHash: null,
            fee: -1,
            paidAt: 'yesterday',
        );

        $this->assertEquals(new PaymentFacts(), $facts);
    }

    public function testItReadsNumbersOfAnyType(): void
    {
        $facts = PaymentFacts::read(amount: '10000.00', referenceNumber: 12, fee: 99.6);

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('12', $facts->referenceNumber);
        $this->assertSame(100, $facts->fee);
        $this->assertSame(1000000, PaymentFacts::read(amount: '1,000,000')->amount);
        $this->assertNull(PaymentFacts::read(amount: '1,00')->amount);
    }

    #[DataProvider('times')]
    public function testItReadsTheTimeOfThePayment(mixed $time, string|null $expected): void
    {
        $this->assertSame($expected, PaymentFacts::read(paidAt: $time)->paidAt?->utc()->format('Y-m-d H:i'));
    }

    public static function times(): array
    {
        return [
            'the time of Tehran' => ['2026-12-26 18:30:00', '2026-12-26 15:00'],
            'a time with a zone' => ['2026-12-26T18:30:00Z', '2026-12-26 18:30'],
            'slashes' => ['2026/12/26 18:30', '2026-12-26 15:00'],
            'a timestamp' => [1798300800, gmdate('Y-m-d H:i', 1798300800)],
            'a date' => [new DateTimeImmutable('2026-12-26 18:30:00 UTC'), '2026-12-26 18:30'],
            'a Persian year' => ['1405-10-05 18:30:00', null],
            'an impossible day' => ['2026-13-45', null],
        ];
    }

    public function testAReceiptWithoutFactsTellsNothing(): void
    {
        $this->assertEquals(new PaymentFacts(), new Receipt('bar', 1)->getFacts());
    }
}
