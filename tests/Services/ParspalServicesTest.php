<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

class ParspalServicesTest extends ServiceTestCase
{
    private function payment(array $answer): Payment
    {
        return $this->paymentWith(
            'parspal',
            [$this->answer($answer)],
            ['cachePath' => sys_get_temp_dir().'/multipay-parspal'],
            ['status' => '100', 'receipt_number' => 'receipt-1']
        )->amount(1000)->transactionId('payment-1');
    }

    public function testVerifyKnowsAPaymentThatWasVerifiedBefore(): void
    {
        $payment = $this->payment(['status' => 'VERIFIED', 'message' => 'verified before']);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        // the receipt number is the one of the payer, and may belong to another payment
        $this->assertNull($exception->getReceipt());
    }

    #[DataProvider('paidAmounts')]
    public function testVerifyRefusesALowerAmount(int|string|null $paid, bool $isTaken): void
    {
        $payment = $this->payment(['status' => 'SUCCESSFUL', 'id' => '1', 'paid_amount' => $paid]);

        if ($isTaken) {
            $this->assertSame('receipt-1', $payment->verify()->getReferenceId());

            return;
        }

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public static function paidAmounts(): array
    {
        return [
            'not told' => [null, true],
            'the same' => [10000, true],
            'with the fee' => ['10100', true],
            'with separators' => ['10,000', true],
            'less' => [1000, false],
            'less, with separators' => ['1,000', false],
            'no number' => ['abc', false],
        ];
    }

    #[DataProvider('failures')]
    public function testItSortsAFailure(string $step, array $answer, string $kind): void
    {
        $payment = $this->payment($answer);

        $this->assertFails($kind, static fn () => $payment->{$step}());
    }

    public static function failures(): array
    {
        return [
            'an amount it does not take' => ['purchase', ['error_code' => 'INVALID_AMOUNT'], self::REFUSED],
            'a wrong key' => ['purchase', ['error_code' => 'INVALID_APIKEY', 'message' => 'no'], self::PLAIN],
            'no payment link' => ['purchase', ['status' => 'ACCEPTED', 'payment_id' => '1'], self::PLAIN],
            'failed' => ['verify', ['status' => 'FAILED'], self::REFUSED],
            'another amount' => ['verify', ['status' => 'AMOUNT_NOT_MATCH'], self::PLAIN],
            'out of order' => ['verify', ['error_code' => 'SERVICE_NOT_AVAILABLE'], self::UNCLEAR],
        ];
    }
}
