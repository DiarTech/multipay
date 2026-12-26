<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class StripeServicesTest extends ServiceTestCase
{
    private const array PAID = [
        'id' => 'cs_1',
        'status' => 'complete',
        'payment_status' => 'paid',
        'payment_intent' => 'pi_1',
        'amount_total' => 1000,
        'currency' => 'usd',
    ];

    private function payment(array $answer, int $status = 200): Payment
    {
        return $this->paymentWith('stripe', [$this->answer($answer, $status)], [], ['session_id' => 'cs_other'])
            ->amount(1000)
            ->transactionId('cs_1');
    }

    public function testVerifyAsksAboutTheSessionOfTheInvoice(): void
    {
        $receipt = $this->payment(self::PAID)->verify();

        $this->assertSame('pi_1', $receipt->getReferenceId());
        $this->assertSame('cs_1', $receipt->getDetail('session_id'));
        $this->assertStringEndsWith('/v1/checkout/sessions/cs_1', $this->sentUrl());
    }

    #[DataProvider('otherAmounts')]
    public function testVerifyRefusesAnotherAmount(array $session): void
    {
        $payment = $this->payment($session + self::PAID);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public static function otherAmounts(): array
    {
        return ['amount' => [['amount_total' => 10]], 'currency' => [['currency' => 'jpy']]];
    }

    #[DataProvider('unpaid')]
    public function testVerifySortsASessionThatIsNotPaid(array $session, string $kind): void
    {
        $payment = $this->payment($session);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function unpaid(): array
    {
        return [
            'expired' => [['id' => 'cs_1', 'status' => 'expired', 'payment_status' => 'unpaid'], self::REFUSED],
            'processing' => [['id' => 'cs_1', 'status' => 'complete', 'payment_status' => 'unpaid'], self::UNCLEAR],
            'open' => [['id' => 'cs_1', 'status' => 'open', 'payment_status' => 'unpaid'], self::PLAIN],
            'unknown' => [['error' => ['code' => 'resource_missing', 'message' => 'No such session']], self::PLAIN],
        ];
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfTheSession(string $state, string $paid, PaymentStatus $status): void
    {
        $inquiry = $this->payment(['id' => 'cs_1', 'status' => $state, 'payment_status' => $paid])->inquiry();

        $this->assertSame($status, $inquiry->getStatus());
    }

    public static function states(): array
    {
        return [
            ['complete', 'paid', PaymentStatus::SETTLED],
            ['complete', 'unpaid', PaymentStatus::PENDING],
            ['open', 'unpaid', PaymentStatus::PENDING],
            ['expired', 'unpaid', PaymentStatus::FAILED],
            ['new', 'unpaid', PaymentStatus::UNKNOWN],
        ];
    }

    public function testItRefundsAPartWithAnOwnKey(): void
    {
        $receipt = $this->payment(['id' => 're_1', 'status' => 'pending'])
            ->referenceId('pi_1')
            ->detail('refundKey', 'refund-1')
            ->refund(400);

        $this->assertSame('pending', $receipt->getDetail('status'));
        $this->assertStringEndsWith('/v1/refunds', $this->sentUrl());
        $this->assertSame('payment_intent=pi_1&amount=400', (string) $this->sent[0]['request']->getBody());
        $this->assertSame('refund-1', $this->sent[0]['request']->getHeaderLine('Idempotency-Key'));
    }

    #[DataProvider('failedRefunds')]
    public function testItSortsARefundThatFailed(array $answer, string $kind, int $status = 400): void
    {
        $payment = $this->payment($answer, $status)->referenceId('pi_1');

        $this->assertFails($kind, static fn () => $payment->refund());
        $this->assertSame('payment_intent=pi_1', (string) $this->sent[0]['request']->getBody());
    }

    public static function failedRefunds(): array
    {
        $error = static fn (string $code): array => ['error' => ['code' => $code, 'message' => 'no']];

        return [
            'no balance' => [$error('balance_insufficient'), self::REFUSED],
            'failed' => [['id' => 're_1', 'status' => 'failed'], self::REFUSED, 200],
            // an earlier refund may be the one that was asked for again
            'refunded before' => [$error('charge_already_refunded'), self::PLAIN],
            'still running' => [$error('idempotency_key_in_use'), self::UNCLEAR, 409],
            'error of the server' => [$error('api_error'), self::UNCLEAR, 500],
        ];
    }
}
