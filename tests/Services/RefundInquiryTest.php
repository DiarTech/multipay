<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Payment;

class RefundInquiryTest extends ServiceTestCase
{
    /**
     * The answer to an inquiry in the document of Digipay.
     */
    private const array REFUND = [
        'result' => ['title' => 'SUCCESS', 'status' => 0, 'message' => 'done', 'level' => 'INFO'],
        'providerId' => 'refund-1592502763000',
        'trackingCode' => '571000000098',
        'status' => 0,
        'resultCode' => 0,
        'transferDate' => 1592502763000,
        'destinationType' => 3,
    ];

    private function digipay(Response|\Throwable $answer): Payment
    {
        return $this->paymentWith('digipay', [$this->answer(['access_token' => 'token']), $answer])
            ->referenceId('track-1')
            ->detail(['type' => 11, 'refundType' => 5, 'purchaseProviderId' => 'order-1']);
    }

    private function jibit(Response|\Throwable $answer): Payment
    {
        return $this->paymentWith('jibit', [
            $this->answer(['accessToken' => 'access', 'refreshToken' => 'refresh']),
            $answer,
        ], ['tokenStoragePath' => sys_get_temp_dir().'/multipay-jibit-'.bin2hex(random_bytes(6))])
            ->transactionId('155');
    }

    private function transfers(array ...$transfers): Response
    {
        return $this->answer(['batchID' => 'batch-1', 'refundedAmount' => 5000, 'transfers' => $transfers]);
    }

    public function testDigipayLooksARefundUpByItsTrackingCode(): void
    {
        $inquiry = $this->digipay($this->answer(self::REFUND))->inquireRefund('571000000098');

        $this->assertSame(RefundStatus::DONE, $inquiry->getStatus());
        $this->assertSame('digipay', $inquiry->getDriver());
        $this->assertSame('571000000098', $inquiry->getRefundId());
        $this->assertSame(1592502763000, $inquiry->getDetail('transferDate'));
        $this->assertSame('GET', $this->sent[1]['request']->getMethod());
        $this->assertSame('', (string) $this->sent[1]['request']->getBody());
        $this->assertStringEndsWith('/digipay/api/refunds/571000000098?type=5', $this->sentUrl(1));
    }

    public function testDigipayLooksARefundUpByItsKey(): void
    {
        $inquiry = $this->digipay($this->answer(self::REFUND))
            ->detail('refundKey', 'refund-1592502763000')
            ->inquireRefund();

        $this->assertSame('refund-1592502763000', $inquiry->getRefundId());
        $this->assertStringEndsWith('/refunds/refund-1592502763000?type=5', $this->sentUrl(1));
    }

    public function testTheReceiptOfADigipayRefundHasTheIdForItsInquiry(): void
    {
        foreach (['571000000098' => ['trackingCode' => '571000000098'], 'key-1' => []] as $id => $answer) {
            $receipt = $this->digipay($this->answer($answer + ['result' => ['status' => 0]]))
                ->detail('refundKey', 'key-1')
                ->refund(400);

            $this->assertSame((string) $id, $receipt->getReferenceId());
        }
    }

    #[DataProvider('statesOfDigipay')]
    public function testDigipayTellsTheStateOfARefund(array $answer, RefundStatus $status): void
    {
        $payment = $this->digipay($this->answer($answer + self::REFUND));

        $this->assertSame($status, $payment->inquireRefund('571000000098')->getStatus());
    }

    public static function statesOfDigipay(): iterable
    {
        yield 'done' => [['status' => 0], RefundStatus::DONE];
        yield 'done as a text' => [['status' => '0'], RefundStatus::DONE];
        yield 'pending' => [['status' => 2], RefundStatus::PENDING];

        foreach ([1054, 1121, 6312, 6313, 9022, 9035, 9036, 10205] as $cause) {
            yield "failed with $cause" => [['status' => 1, 'resultCode' => $cause], RefundStatus::FAILED];
        }
    }

    #[DataProvider('unclearAnswersOfDigipay')]
    public function testDigipayDoesNotGuessTheStateOfARefund(array $answer, string|null $code): void
    {
        $payment = $this->digipay($this->answer($answer + self::REFUND));
        $exception = $this->assertFails(
            self::UNCLEAR,
            static fn () => $payment->inquireRefund('571000000098')
        );

        $this->assertSame('571000000098', $exception->getRefundId());
        $this->assertSame($code, $exception->getGatewayCode());
    }

    public static function unclearAnswersOfDigipay(): array
    {
        return [
            // the support of the gateway tells what to do next
            'failed for another cause' => [['status' => 1, 'resultCode' => 77777], '77777'],
            'failed without a cause' => [['status' => 1, 'resultCode' => null], null],
            'done with the cause of a failure' => [['status' => 0, 'resultCode' => 6313], '6313'],
            'another state' => [['status' => 3], null],
            'no state' => [['status' => null], null],
            'false is not zero' => [['status' => false], null],
            'another refund' => [['providerId' => 'refund-2', 'trackingCode' => '9'], null],
            'no ids' => [['providerId' => null, 'trackingCode' => null], null],
        ];
    }

    #[DataProvider('failedInquiriesOfDigipay')]
    public function testAFailedInquiryOfDigipayIsNoFailedRefund(int $result, string $kind): void
    {
        $payment = $this->digipay($this->answer(['result' => ['status' => $result, 'message' => 'no']], 422));
        $exception = $this->assertFails($kind, static fn () => $payment->inquireRefund('571000000098'));

        $this->assertSame((string) $result, (string) $exception->getGatewayCode());
    }

    public static function failedInquiriesOfDigipay(): array
    {
        return [
            'not found' => [1121, self::PLAIN],
            'a wrong input' => [1054, self::PLAIN],
            'not allowed' => [9035, self::PLAIN],
            'unknown' => [77777, self::PLAIN],
            'no connection' => [9006, self::UNCLEAR],
        ];
    }

    #[DataProvider('wrongIdsOfDigipay')]
    public function testDigipayTakesNoIdOfThePurchase(string|null $id): void
    {
        $payment = $this->digipay($this->answer(self::REFUND));

        $this->assertFails(self::PLAIN, static fn () => $payment->inquireRefund($id));
        $this->assertSame([], $this->sent);
    }

    public static function wrongIdsOfDigipay(): array
    {
        return [
            'no id' => [null],
            'an empty one' => [''],
            'the tracking code of the purchase' => ['track-1'],
            'the id of the purchase' => ['order-1'],
        ];
    }

    #[DataProvider('statesOfJibit')]
    public function testJibitTellsTheStateOfARefund(string $state, RefundStatus $status): void
    {
        $inquiry = $this->jibit($this->transfers(
            ['transferID' => 'REFUND-155-1', 'refundId' => 155, 'state' => 'FAILED'],
            ['transferID' => 'REFUND-155-2', 'refundId' => 155, 'state' => $state, 'bankTransferID' => 'bank-2']
        ))->inquireRefund('REFUND-155-2');

        $this->assertSame($status, $inquiry->getStatus());
        $this->assertSame('jibit', $inquiry->getDriver());
        $this->assertSame('REFUND-155-2', $inquiry->getRefundId());
        $this->assertSame('bank-2', $inquiry->getDetail('bankTransferID'));
        $this->assertSame('GET', $this->sent[1]['request']->getMethod());
        $this->assertStringEndsWith('/purchases/refunds/155', $this->sentUrl(1));
    }

    public static function statesOfJibit(): iterable
    {
        yield 'TRANSFERRED' => ['TRANSFERRED', RefundStatus::DONE];

        foreach ([
            'INITIALIZED',
            'IN_PROGRESS',
            'CORE_SUBMITTED',
            'DESTINATION_IDENTIFIED',
            'FEE_COMPUTED',
            'ON_HOLD',
            'ON_HOLD_BALANCES_NOT_ENOUGH',
            'ON_HOLD_WAIT_FOR_MANUAL_SUBMISSION',
            'ON_HOLD_WAIT_FOR_VERIFY',
            'RETRYING',
        ] as $state) {
            yield $state => [$state, RefundStatus::PENDING];
        }
    }

    #[DataProvider('failedStatesOfJibit')]
    public function testAFailedRefundOfJibitMayBeSentAgain(string $state): void
    {
        $payment = $this->jibit($this->transfers(['transferID' => 'transfer-1', 'state' => $state]));
        $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->inquireRefund('transfer-1'));

        $this->assertSame($state, $exception->getGatewayCode());
        $this->assertSame('transfer-1', $exception->getRefundId());
    }

    public static function failedStatesOfJibit(): array
    {
        return [['FAILED'], ['MANUALLY_FAILED'], ['CANCELLING'], ['CANCELLED']];
    }

    public function testTheReceiptOfAJibitRefundHasTheIdForItsInquiry(): void
    {
        $receipt = $this->jibit($this->answer(['refundId' => 155, 'transferId' => 'REFUND-155-1']))->refund(200);

        $this->assertSame('REFUND-155-1', $receipt->getReferenceId());
    }

    public function testTheIdOfThePurchaseTellsNoRefundOfJibit(): void
    {
        // the refund in the list may be another one than the one that was meant
        $payment = $this->jibit($this->transfers(['transferID' => 'transfer-1', 'state' => 'TRANSFERRED']));

        $this->assertFails(self::PLAIN, static fn () => $payment->inquireRefund(155));
        $this->assertSame([], $this->sent);
    }

    public function testJibitWritesTheIdInTwoWays(): void
    {
        $payment = $this->jibit($this->transfers(['transferId' => 'transfer-1', 'state' => 'TRANSFERRED']));

        $this->assertSame(RefundStatus::DONE, $payment->inquireRefund('transfer-1')->getStatus());
    }

    #[DataProvider('unclearTransfersOfJibit')]
    public function testJibitDoesNotGuessTheStateOfARefund(array ...$transfers): void
    {
        $payment = $this->jibit($this->transfers(...$transfers));
        $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->inquireRefund('transfer-1'));

        $this->assertSame('transfer-1', $exception->getRefundId());
    }

    public static function unclearTransfersOfJibit(): array
    {
        $done = ['transferID' => 'transfer-1', 'state' => 'TRANSFERRED'];

        return [
            'no refunds' => [],
            'another refund' => [['transferID' => 'transfer-2'] + $done],
            'of another purchase' => [['refundId' => 156] + $done],
            'twice' => [$done, $done],
            'without a state' => [['transferID' => 'transfer-1']],
        ];
    }

    public function testAnUnknownStateOfJibitIsTheGatewayCode(): void
    {
        $payment = $this->jibit($this->transfers(['transferID' => 'transfer-1', 'state' => 'SOMETHING']));
        $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->inquireRefund('transfer-1'));

        $this->assertSame('SOMETHING', $exception->getGatewayCode());
    }

    #[DataProvider('errorsOfJibit')]
    public function testAFailedInquiryOfJibitIsNoFailedRefund(string $code, string $kind): void
    {
        $payment = $this->jibit($this->answer(['errors' => [['code' => $code]]], 400));
        $exception = $this->assertFails($kind, static fn () => $payment->inquireRefund('transfer-1'));

        $this->assertSame($code, $exception->getGatewayCode());
    }

    public static function errorsOfJibit(): array
    {
        return [
            'not found' => ['transfer.not_found', self::PLAIN],
            'another error' => ['ip.not_trusted', self::PLAIN],
            'an error of the server' => ['server.error', self::UNCLEAR],
        ];
    }

    public function testJibitNeedsTheIdOfTheRefund(): void
    {
        $payment = $this->jibit($this->transfers());

        $this->assertFails(self::PLAIN, static fn () => $payment->inquireRefund());
        $this->assertSame([], $this->sent);
    }

    public function testAnInquiryWithoutAnAnswerIsUnclear(): void
    {
        foreach (['digipay', 'jibit'] as $driver) {
            foreach ([
                new ConnectException('Timeout', new HttpRequest('GET', 'https://gateway.test')),
                new Response(502, [], '<html><body>Bad gateway</body></html>'),
                new Response(200, [], ''),
                new Response(200, [], '{}'),
            ] as $answer) {
                $payment = $this->$driver($answer);

                $this->assertFails(self::UNCLEAR, static fn () => $payment->inquireRefund('refund-1'));
            }
        }
    }
}
