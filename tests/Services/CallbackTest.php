<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The callback comes with the browser of the payer, who can send anything: no gateway is asked about nonsense.
 */
class CallbackTest extends ServiceTestCase
{
    #[DataProvider('callbacks')]
    public function testNothingIsAskedAboutAnOddCallback(string $driver, string $transactionId, array $callback): void
    {
        $payment = $this->paymentWith($driver, [], [], $callback)->amount(1000)->transactionId($transactionId);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public static function callbacks(): array
    {
        return [
            'sadad: a list as the code' => ['sadad', 'token-1', ['ResCode' => ['1'], 'token' => 'token-1']],
            'sep: a list as the reference' => ['sep', 'token-1', [
                'State' => 'OK', 'Status' => '2', 'Token' => 'token-1', 'RefNum' => ['ref-1'],
            ]],
            'bitpay: no payment' => ['bitpay', '55', ['id_get' => '55']],
            'bitpay: a list as the payment' => ['bitpay', '55', ['id_get' => '55', 'trans_id' => ['777']]],
            'aqayepardakht: a list as the number' => ['aqayepardakht', 'trans-1', [
                'transid' => 'trans-1', 'tracking_number' => ['333'],
            ]],
            'digify: another order' => ['digify', 'order-1', ['order_uuid' => 'order-2', 'merchant_order_id' => '5']],
            'digify: a list as the order' => ['digify', 'order-1', ['order_uuid' => ['order-1']]],
        ];
    }

    #[DataProvider('refunds')]
    public function testNothingIsNotRefunded(string $driver, array $settings, int|null $amount, int $paid): void
    {
        $payment = $this->paymentWith($driver, [], $settings)
            ->amount($paid)
            ->transactionId('55')
            ->detail('transaction_id', '66');

        $this->assertFails(self::PLAIN, static fn () => $payment->refund($amount));
        $this->assertSame([], $this->sent);
    }

    public static function refunds(): array
    {
        return [
            'shepa' => ['shepa', [], null, 0],
            'zibal' => ['zibal', ['accessToken' => 'access', 'refundAccountId' => '1'], 0, 1000],
        ];
    }
}
