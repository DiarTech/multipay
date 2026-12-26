<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class CryptomusServicesTest extends ServiceTestCase
{
    private function payment(array $answer, int $status = 200): Payment
    {
        return $this->paymentWith('cryptomus', [$this->answer($answer, $status)], ['apiKey' => 'key', 'currency' => 'USD'])
            ->amount(10)
            ->transactionId('uuid-1');
    }

    #[DataProvider('states')]
    public function testItSortsTheStatesOfAnInvoice(string $state, string|null $kind, PaymentStatus $status): void
    {
        $answer = ['state' => 0, 'result' => ['uuid' => 'uuid-1', 'payment_status' => $state]];

        $this->assertSame($status, $this->payment($answer)->inquiry()->getStatus());

        $payment = $this->payment($answer);

        if ($kind === null) {
            $this->assertSame('uuid-1', $payment->verify()->getReferenceId());

            return;
        }

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function states(): array
    {
        return [
            ['paid', null, PaymentStatus::SETTLED],
            ['paid_over', null, PaymentStatus::SETTLED],
            // the payer paid less, so there is money
            ['wrong_amount', self::PLAIN, PaymentStatus::UNKNOWN],
            ['process', self::UNCLEAR, PaymentStatus::PENDING],
            ['confirm_check', self::UNCLEAR, PaymentStatus::PENDING],
            ['locked', self::UNCLEAR, PaymentStatus::UNKNOWN],
            ['cancel', self::REFUSED, PaymentStatus::FAILED],
            ['fail', self::REFUSED, PaymentStatus::FAILED],
            ['refund_paid', self::REFUSED, PaymentStatus::REFUNDED],
        ];
    }

    /**
     * @param array<string, string> $invoice
     */
    #[DataProvider('invoices')]
    public function testOnlyAnInvoiceOfTheSameAmountIsTaken(array $invoice, bool $isTaken): void
    {
        $answer = ['state' => 0, 'result' => $invoice + [
            'uuid' => 'uuid-1',
            'url' => 'https://pay.test/uuid-1',
            'payment_status' => 'paid',
        ]];

        if ($isTaken) {
            $this->assertSame('uuid-1', $this->purchasedId($this->payment($answer)));
            $this->assertSame('uuid-1', $this->payment($answer)->verify()->getReferenceId());

            return;
        }

        $purchase = $this->payment($answer);
        $this->assertFails(self::PLAIN, static fn () => $purchase->purchase());

        $verification = $this->payment($answer);
        $exception = $this->assertFails(self::PLAIN, static fn () => $verification->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame('uuid-1', $exception->getReceipt()->getReferenceId());
    }

    public static function invoices(): array
    {
        return [
            'the same' => [['amount' => '10.00000000', 'currency' => 'usd'], true],
            'another amount' => [['amount' => '1.00000000', 'currency' => 'USD'], false],
            'another currency' => [['amount' => '10.00000000', 'currency' => 'IRR'], false],
            'no number' => [['amount' => 'ten', 'currency' => 'USD'], false],
        ];
    }

    public function testItRefundsToTheWalletOfThePayer(): void
    {
        $receipt = $this->payment(['state' => 0, 'result' => []])->detail('refundAddress', 'wallet-1')->refund();

        $this->assertSame('uuid-1', $receipt->getReferenceId());
        $this->assertStringEndsWith('/v1/payment/refund', $this->sentUrl());
        $this->assertSame(['uuid' => 'uuid-1', 'address' => 'wallet-1', 'is_subtract' => true], $this->sentJson());
    }

    #[DataProvider('failedRefunds')]
    public function testItSortsARefundThatFailed(string $message, string $kind, int $status = 422): void
    {
        $payment = $this->payment(['state' => 1, 'message' => $message], $status)->detail('refundAddress', 'wallet-1');

        $this->assertSame($status, $this->assertFails($kind, static fn () => $payment->refund())->getCode());
    }

    public static function failedRefunds(): array
    {
        return [
            'not known' => ['Payment was not found', self::REFUSED],
            // or it was refunded before
            'not complete' => ['Refunds are made only for completed payments', self::PLAIN],
            'more than was paid' => ['The refund amount should not be more than the amount paid', self::PLAIN],
            'error of the server' => ['Server error', self::UNCLEAR, 500],
        ];
    }

    public function testARefundNeedsAWalletAndTheWholeAmount(): void
    {
        $payment = $this->payment([]);

        $this->assertFails(self::PLAIN, static fn () => $payment->refund());
        $payment->detail('refundAddress', 'wallet-1');
        $this->assertFails(self::PLAIN, static fn () => $payment->refund(4));
        $this->assertSame([], $this->sent);
    }
}
