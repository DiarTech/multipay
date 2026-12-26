<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class PaypalServicesTest extends ServiceTestCase
{
    private function payment(array $answer, int $status = 200): Payment
    {
        return $this->paymentWith(
            'paypal',
            [$this->answer(['access_token' => 'token']), $this->answer($answer, $status)],
            [],
            ['token' => 'order-other']
        )->amount(10)->transactionId('order-1');
    }

    private static function order(string|null $capture, string $value = '10.00', string $currency = 'USD'): array
    {
        return ['id' => 'order-1', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [[
            'id' => 'capture-1',
            'status' => $capture,
            'amount' => ['value' => $value, 'currency_code' => $currency],
        ]]]]]];
    }

    public function testVerifyCapturesTheOrderOfTheInvoiceOnce(): void
    {
        $receipt = $this->payment(self::order('COMPLETED'), 201)->verify();

        $this->assertSame('capture-1', $receipt->getDetail('captureId'));
        $this->assertStringEndsWith('/v2/checkout/orders/order-1/capture', $this->sentUrl(1));
        $this->assertSame('capture-order-1', $this->sent[1]['request']->getHeaderLine('PayPal-Request-Id'));
    }

    #[DataProvider('untaken')]
    public function testAnOrderWithoutItsPaymentIsNotVerified(string|null $capture, string $kind): void
    {
        $payment = $this->payment(self::order($capture), 201);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function untaken(): array
    {
        return [
            'declined' => ['DECLINED', self::REFUSED],
            'under review' => ['PENDING', self::UNCLEAR],
            'refunded' => ['REFUNDED', self::PLAIN],
            'not told' => [null, self::UNCLEAR],
        ];
    }

    #[DataProvider('otherAmounts')]
    public function testVerifyRefusesAnotherAmount(string $value, string $currency): void
    {
        $payment = $this->payment(self::order('COMPLETED', $value, $currency), 201);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public static function otherAmounts(): array
    {
        return ['amount' => ['1.00', 'USD'], 'currency' => ['10.00', 'HUF']];
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfTheOrder(array $order, PaymentStatus $status): void
    {
        $this->assertSame($status, $this->payment($order)->inquiry()->getStatus());
        $this->assertStringEndsWith('/v2/checkout/orders/order-1', $this->sentUrl(1));
    }

    public static function states(): array
    {
        return [
            [['status' => 'CREATED'], PaymentStatus::PENDING],
            [['status' => 'APPROVED'], PaymentStatus::PAID],
            [['status' => 'VOIDED'], PaymentStatus::CANCELED],
            [self::order('COMPLETED'), PaymentStatus::SETTLED],
            [self::order('DECLINED'), PaymentStatus::FAILED],
            [self::order('PARTIALLY_REFUNDED'), PaymentStatus::REFUNDED],
            [['status' => 'NEW'], PaymentStatus::UNKNOWN],
            [['status' => 'COMPLETED'], PaymentStatus::UNKNOWN],
        ];
    }

    public function testItRefundsAPartWithAnOwnKey(): void
    {
        $receipt = $this->payment(['id' => 'refund-1', 'status' => 'COMPLETED'], 201)
            ->detail(['captureId' => 'capture-1', 'refundKey' => 'key-1'])
            ->refund(4.5);

        $this->assertSame('COMPLETED', $receipt->getDetail('status'));
        $this->assertSame(
            'https://api-m.paypal.com/v2/payments/captures/capture-1/refund',
            $this->sentUrl(1)
        );
        $this->assertSame(['amount' => ['currency_code' => 'USD', 'value' => '4.5']], $this->sentJson(1));
        $this->assertSame('key-1', $this->sent[1]['request']->getHeaderLine('PayPal-Request-Id'));
    }

    #[DataProvider('failedRefunds')]
    public function testItSortsARefundThatFailed(array $answer, int $status, string $kind): void
    {
        $payment = $this->payment($answer, $status)->detail('captureId', 'capture-1');

        $this->assertFails($kind, static fn () => $payment->refund());
        $this->assertSame('{}', (string) $this->sent[1]['request']->getBody());
    }

    public static function failedRefunds(): array
    {
        $error = static fn (string $issue): array => [
            'name' => 'UNPROCESSABLE_ENTITY',
            'message' => 'no',
            'details' => [['issue' => $issue]],
        ];

        return [
            'too late' => [$error('REFUND_NOT_ALLOWED_AFTER_180_DAYS'), 422, self::REFUSED],
            'failed' => [['id' => 'refund-1', 'status' => 'FAILED'], 201, self::REFUSED],
            'refunded before' => [$error('CAPTURE_FULLY_REFUNDED'), 422, self::PLAIN],
            'error of the server' => [['name' => 'INTERNAL_SERVER_ERROR', 'message' => 'no'], 500, self::UNCLEAR],
        ];
    }
}
