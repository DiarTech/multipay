<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The exceptions of a verification keep the code of the gateway as it came.
 */
class GatewayCodeTest extends ServiceTestCase
{
    #[DataProvider('codes')]
    public function testAVerificationKeepsTheCodeOfTheGateway(
        string $driver,
        array $callback,
        array $answer,
        string|int $code
    ): void {
        $payment = $this->paymentWith($driver, [$this->answer($answer)], [
            'cachePath' => sys_get_temp_dir().'/multipay-codes',
            'apikey' => 'key',
        ], $callback)->amount(1000)->transactionId('id-1');

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertSame($code, $exception->getGatewayCode());
    }

    public static function codes(): array
    {
        $authority = ['PaymentStatus' => 'OK', 'Authority' => 'id-1'];
        $paid = ['Status' => 101, 'RefID' => '333', 'Amount' => 1000];

        return [
            'atipay' => [
                'atipay',
                ['state' => 'OK', 'referenceNumber' => 'reference-1', 'reservationNumber' => 'id-1'],
                ['status' => 0, 'errorCode' => -6, 'errorDescription' => 'too late'],
                '-6',
            ],
            'bitpay' => ['bitpay', ['trans_id' => '100', 'id_get' => 'id-1'], ['status' => 11, 'amount' => 1000], 11],
            'fanavacard' => [
                'fanavacard',
                ['token' => 'id-1', 'RefNum' => '100', 'ResNum' => '5', 'transactionAmount' => '10000'],
                ['Result' => 'erScm_OrgTransVerifiedBefore'],
                'erScm_OrgTransVerifiedBefore',
            ],
            'gooyapay' => ['gooyapay', $authority, $paid, 101],
            'gooyapay, without a receipt' => ['gooyapay', $authority, ['Status' => 101], 101],
            'novinopay, without a receipt' => ['novinopay', $authority, ['status' => '101'], 101],
            'panapal' => ['panapal', $authority, $paid, 101],
            'panapal, without a receipt' => ['panapal', $authority, ['Status' => 101], 101],
            'parspal' => [
                'parspal',
                ['status' => '100', 'receipt_number' => 'receipt-1'],
                ['status' => 'VERIFIED'],
                'VERIFIED',
            ],
            'paystar' => [
                'paystar',
                ['status' => '1', 'ref_num' => 'id-1', 'card_number' => '6037', 'tracking_code' => 'track-1'],
                ['status' => -6],
                -6,
            ],
            'zibal' => ['zibal', ['success' => '1'], ['result' => 201], 201],
        ];
    }

    #[DataProvider('callbacks')]
    public function testACallbackKeepsItsCodeToo(string $driver, array $callback, string|int $code): void
    {
        $payment = $this->paymentWith($driver, [], [], $callback)->amount(1000)->transactionId('1');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertSame($code, $exception->getGatewayCode());
        $this->assertSame([], $this->sent);
    }

    public static function callbacks(): array
    {
        return [
            'behpardakht' => ['behpardakht', ['ResCode' => '17'], '17'],
            'zibal' => ['zibal', ['success' => '0', 'status' => '3'], 3],
        ];
    }
}
