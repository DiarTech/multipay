<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class PoolamServicesTest extends ServiceTestCase
{
    private function payment(array $answer): Payment
    {
        return $this->paymentWith('poolam', [$this->answer($answer)])->amount(1000)->transactionId('invoice-1');
    }

    public function testVerifyDoesNotNeedACodeOfTheBank(): void
    {
        $receipt = $this->payment(['status' => 1, 'amount' => 10000, 'verified' => 1])->verify();

        $this->assertSame('invoice-1', $receipt->getReferenceId());
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertNull($receipt->getFacts()->referenceNumber);
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment(['status' => 1, 'amount' => 1000]);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('failures')]
    public function testItSortsAFailure(string $step, int $code, string $kind): void
    {
        $payment = $this->payment(['status' => 0, 'errorCode' => $code, 'errorDescription' => 'no']);

        $this->assertSame($code, $this->assertFails($kind, static fn () => $payment->{$step}())->getCode());
    }

    public static function failures(): array
    {
        return [
            'an amount it does not take' => ['purchase', 113, self::REFUSED],
            'a wrong key' => ['purchase', 101, self::PLAIN],
            'not paid' => ['verify', 201, self::REFUSED],
            'canceled' => ['verify', 202, self::REFUSED],
            'an error of the bank' => ['verify', 301, self::UNCLEAR],
            'an unknown code' => ['verify', 999, self::PLAIN],
        ];
    }
}
