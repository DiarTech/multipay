<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Payment;

class CryptomusServicesTest extends ServiceTestCase
{
    private function payment(array $answer, int $status = 200): Payment
    {
        return $this->paymentWith('cryptomus', [$this->answer($answer, $status)], ['apiKey' => 'key'])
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
            'not paid' => ['Refunds are made only for completed payments', self::REFUSED],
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
