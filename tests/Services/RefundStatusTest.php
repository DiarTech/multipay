<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Payment;

/**
 * The receipt of a refund tells whether the gateway finished it, or only took it.
 */
class RefundStatusTest extends ServiceTestCase
{
    /**
     * A payment that can be refunded, whose gateway answers the refund with the given state.
     */
    private function payment(string $driver, mixed $state): Payment
    {
        [$answers, $settings, $details] = match ($driver) {
            'vandar' => [
                [['status' => 1, 'data' => ['results' => [['id' => 'refund-1', 'status' => $state]]]]],
                ['accessToken' => 'token-1', 'business' => 'shop'],
                ['transId' => 155],
            ],
            'jibit' => [
                [['accessToken' => 'a', 'refreshToken' => 'b'], ['refundId' => 'refund-1', 'state' => $state]],
                ['tokenStoragePath' => sys_get_temp_dir().'/multipay-jibit-'.bin2hex(random_bytes(6)).'/'],
                [],
            ],
            'irandargahv2' => [
                [
                    ['success' => true, 'data' => ['refund' => ['refund_id' => 7, 'status' => 'created']]],
                    ['success' => true, 'data' => ['status' => $state]],
                ],
                [],
                ['refundKey' => 'refund-1'],
            ],
            'digipay' => [
                [['access_token' => 'token-1'], ['trackingCode' => 'refund-1', 'result' => ['status' => $state]]],
                ['reverseWholeRefund' => false],
                ['type' => 11, 'refundKey' => 'refund-1'],
            ],
            'zibal' => [
                [['result' => 1, 'data' => ['reversed' => $state, 'split' => [['refundId' => 'refund-1']]]]],
                ['accessToken' => 'token-1', 'refundAccountId' => 'account-1'],
                [],
            ],
            'stripe' => [[['id' => 're_1', 'status' => $state]], [], []],
            'paypal' => [
                [['access_token' => 'token-1'], ['id' => 'refund-1', 'status' => $state]],
                [],
                ['captureId' => 'capture-1'],
            ],
            'xendit' => [[['refund_id' => 'rfd-1', 'status' => $state]], [], ['payment_id' => 'py-1']],
            'cryptomus' => [[['state' => $state, 'result' => []]], [], ['refundAddress' => 'wallet-1']],
        };

        return $this->paymentWith($driver, array_map(fn (array $answer) => $this->answer($answer), $answers), $settings)
            ->amount(1000)->transactionId('15')->referenceId('333')->detail($details);
    }

    #[DataProvider('accepted')]
    public function testTheReceiptTellsHowFarTheRefundIs(string $driver, mixed $state, RefundStatus $expected): void
    {
        $this->assertSame($expected, $this->payment($driver, $state)->refund()->getRefundStatus());
    }

    public static function accepted(): array
    {
        $done = RefundStatus::DONE;
        $pending = RefundStatus::PENDING;
        $rows = [
            ['vandar', 'PENDING', $pending], ['vandar', 'INIT', $pending], ['vandar', null, $pending],
            ['jibit', null, $pending], ['jibit', 'IN_PROGRESS', $pending], ['jibit', 'TRANSFERRED', $done],
            ['irandargahv2', null, $pending], ['irandargahv2', 'completed', $done], ['irandargahv2', 'processed', $done],
            ['irandargahv2', 'processing', $pending], ['irandargahv2', 'what', $pending],
            ['irandargahv2', ['what'], $pending],
            ['digipay', 0, $pending], ['zibal', false, $pending], ['zibal', true, $done],
            ['stripe', 'succeeded', $done], ['stripe', 'pending', $pending], ['stripe', 'requires_action', $pending],
            ['paypal', 'COMPLETED', $done], ['paypal', 'PENDING', $pending],
            ['xendit', 'SUCCEEDED', $done], ['xendit', 'PENDING', $pending], ['cryptomus', 0, $pending],
        ];

        return array_combine(array_map(static fn (array $row): string => $row[0].' '.json_encode($row[1]), $rows), $rows);
    }

    #[DataProvider('failed')]
    public function testARefundTheGatewayMadeAndCallsFailedIsNoSuccess(string $driver, string $state): void
    {
        $payment = $this->payment($driver, $state);
        $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->refund());

        $this->assertSame(strtoupper($state), $exception->getGatewayCode());
        $this->assertSame($driver === 'irandargahv2' ? 7 : 'refund-1', $exception->getRefundId());
    }

    public static function failed(): array
    {
        return [
            ['vandar', 'FAILED'], ['vandar', 'REJECTED'], ['vandar', 'CANCELED'],
            ['jibit', 'FAILED'], ['jibit', 'MANUALLY_FAILED'], ['jibit', 'CANCELLED'],
            ['jibit', 'CANCELLING'],
            ['irandargahv2', 'failed'], ['irandargahv2', 'rejected'],
        ];
    }

    public function testIranDargahMayTellTheStateBesideTheRefund(): void
    {
        $payment = $this->paymentWith('irandargahv2', [
            $this->answer(['success' => true, 'data' => ['refund' => ['refund_id' => 7]]]),
            $this->answer(['success' => true, 'data' => ['refund' => ['refund_id' => 7], 'status' => 'failed']]),
        ])->amount(1000)->transactionId('15')->detail('refundKey', 'refund-1');

        $this->assertFails(self::UNCLEAR, static fn () => $payment->refund());
    }

    public function testARefundWithoutAKnownStateIsUnclearAndKeepsItsId(): void
    {
        foreach (['stripe' => 're_1', 'paypal' => 'refund-1', 'xendit' => 'rfd-1'] as $driver => $id) {
            foreach ([null, 'what'] as $state) {
                $payment = $this->payment($driver, $state);
                $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->refund());

                $this->assertSame($id, $exception->getRefundId());
            }
        }
    }

    public function testASkrillRefundTellsItToo(): void
    {
        foreach ([[2, RefundStatus::DONE], [0, RefundStatus::PENDING]] as [$status, $expected]) {
            $receipt = $this->paymentWith('skrill', [
                $this->answer('<?xml version="1.0"?><response><sid>session-1</sid></response>'),
                $this->answer("<?xml version=\"1.0\"?><response><status>$status</status></response>"),
            ], ['merchantEmail' => 'shop@example.com', 'mqiPassword' => 'secret'])->transactionId('order-1')->refund();

            $this->assertSame($expected, $receipt->getRefundStatus());
        }
    }

    public function testAReceiptOfSomethingElseTellsNothing(): void
    {
        $receipt = $this->paymentWith('zibal', [
            $this->answer(['result' => 100, 'amount' => 10000, 'refNumber' => 1]),
        ])->amount(1000)->transactionId(15)->verify();

        $this->assertNull($receipt->getRefundStatus());
    }
}
