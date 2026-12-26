<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class XenditServicesTest extends ServiceTestCase
{
    private function payment(array $answer, int $status = 200): Payment
    {
        return $this->paymentWith('xendit', [$this->answer($answer, $status)], ['secretKey' => 'key'])
            ->amount(1000)
            ->transactionId('invoice-1');
    }

    public function testTheCurrencyMayBeInSmallLetters(): void
    {
        $payment = $this->payment(
            ['id' => 'invoice-1', 'status' => 'PAID', 'amount' => 1000, 'currency' => 'IDR']
        )->config('currency', 'idr');

        $this->assertSame('invoice-1', $payment->verify()->getReferenceId());
    }

    #[DataProvider('unpaid')]
    public function testVerifySortsAnInvoiceThatIsNotPaid(string $status, string $kind): void
    {
        $payment = $this->payment(['id' => 'invoice-1', 'status' => $status, 'amount' => 1000]);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function unpaid(): array
    {
        return ['expired' => ['EXPIRED', self::REFUSED], 'pending' => ['PENDING', self::PLAIN]];
    }

    #[DataProvider('otherAmounts')]
    public function testVerifyKeepsTheReceiptOfAnotherAmount(array $invoice): void
    {
        $payment = $this->payment($invoice + ['id' => 'invoice-1', 'status' => 'PAID']);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame('invoice-1', $exception->getReceipt()->getReferenceId());
    }

    public static function otherAmounts(): array
    {
        return [
            'amount' => [['amount' => 10, 'currency' => 'IDR']],
            'currency' => [['amount' => 1000, 'currency' => 'PHP']],
        ];
    }

    #[DataProvider('steps')]
    public function testAMessageDoesNotHaveTheAnswerOfTheGateway(string $step): void
    {
        $payment = $this->payment(['message' => 'the secret of the answer'], 400);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->{$step}());

        $this->assertStringNotContainsString('secret', $exception->getMessage());
        $this->assertStringNotContainsString('http', $exception->getMessage());
    }

    public static function steps(): array
    {
        return ['purchase' => ['purchase'], 'verify' => ['verify'], 'inquiry' => ['inquiry']];
    }

    public function testItRefundsAPartOfThePayment(): void
    {
        $receipt = $this->payment(['refund_id' => 'rfd-1', 'status' => 'PENDING'])
            ->detail(['payment_id' => 'py-1', 'refundKey' => 'refund-1'])
            ->refund(400);

        $this->assertSame('rfd-1', $receipt->getDetail('refund_id'));
        $this->assertStringEndsWith('/v3/refunds', $this->sentUrl());
        $this->assertSame('2024-11-11', $this->sent[0]['request']->getHeaderLine('api-version'));
        $this->assertSame([
            'reference_id' => 'refund-1',
            'payment_id' => 'py-1',
            'reason' => 'REQUESTED_BY_CUSTOMER',
            'amount' => 400,
        ], $this->sentJson());
    }

    #[DataProvider('failedRefunds')]
    public function testItSortsARefundThatFailed(array $answer, string $kind): void
    {
        $payment = $this->payment($answer, 400)->detail('payment_id', 'py-1');

        $this->assertFails($kind, static fn () => $payment->refund());
        $this->assertArrayNotHasKey('amount', $this->sentJson());
    }

    public static function failedRefunds(): array
    {
        return [
            'no balance' => [['error_code' => 'INSUFFICIENT_BALANCE', 'message' => 'no'], self::REFUSED],
            'failed' => [['status' => 'FAILED', 'failure_code' => 'X'], self::REFUSED],
            'more than is left' => [['error_code' => 'REFUND_AMOUNT_EXCEEDED'], self::PLAIN],
            'in progress' => [['error_code' => 'REFUND_IN_PROGRESS'], self::UNCLEAR],
            // or it was refunded before
            'too many parts' => [['error_code' => 'PARTIAL_REFUND_COUNTS_EXCEEDED'], self::PLAIN],
            'a wrong state' => [['error_code' => 'INELIGIBLE_TRANSACTION'], self::PLAIN],
        ];
    }

    public function testARefundNeedsThePaymentId(): void
    {
        $payment = $this->payment([]);

        $this->assertFails(self::PLAIN, static fn () => $payment->refund());
        $this->assertSame([], $this->sent);
    }
}
