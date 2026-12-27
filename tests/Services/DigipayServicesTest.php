<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\IranCurrency;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class DigipayServicesTest extends ServiceTestCase
{
    private const array VERIFIED = [
        'trackingCode' => 'track-1',
        'providerId' => 'order-1',
        'amount' => 10000,
        'rrn' => '333',
        'maskedPan' => '603799******1234',
        'hashedPan' => 'ABC',
        'finalizeDate' => 1766730600000,
        'result' => ['status' => 0],
    ];

    /**
     * @param list<Response|\Throwable> $answers the answers after the one with the token
     */
    private function payment(array $answers, array $settings = []): Payment
    {
        return $this->paymentWith(
            'digipay',
            [$this->answer(['access_token' => 'token']), ...$answers],
            $settings + ['currency' => IranCurrency::TOMAN],
            ['type' => '11', 'trackingCode' => 'track-1', 'providerId' => 'order-1']
        )->amount(1000)->detail(['providerId' => 'order-1', 'mobile' => '09120000000', 'type' => 11]);
    }

    private function resultOf(int $status, int $http = 422): Response
    {
        return $this->answer(['result' => ['status' => $status, 'message' => 'the message']], $http);
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment([$this->answer(self::VERIFIED)])->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('603799******1234', $facts->cardNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertSame(1766730600, $facts->paidAt?->getTimestamp());
    }

    public function testAVerifiedPaymentOfAnotherAmountHasItsReceipt(): void
    {
        $payment = $this->payment([$this->answer(['amount' => 9000] + self::VERIFIED)]);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame('track-1', $exception->getReceipt()->getReferenceId());
    }

    public function testAPurchaseKeepsTheIdItWasMadeWith(): void
    {
        $payment = $this->paymentWith('digipay', [
            $this->answer(['access_token' => 'token']),
            $this->answer(['ticket' => 'ticket-1', 'redirectUrl' => 'https://pay.test', 'result' => ['status' => 0]]),
            $this->answer(array_diff_key(self::VERIFIED, ['providerId' => ''])),
        ], ['currency' => IranCurrency::TOMAN], [
            'type' => '11',
            'trackingCode' => 'track-1',
            'providerId' => 'the one of another payment',
        ]);

        $payment->amount(1000)->detail('mobile', '09120000000')->purchase()->verify();

        $this->assertNotSame('the one of another payment', $this->sentJson(2)['providerId']);
        $this->assertSame($this->sentJson(1)['providerId'], $this->sentJson(2)['providerId']);
    }

    #[DataProvider('purchaseResults')]
    public function testAPurchaseSortsTheResultsOfTheGateway(int $result, string $kind): void
    {
        $payment = $this->payment([$this->resultOf($result)]);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseResults(): array
    {
        return [
            'no ticket for the user' => [9031, self::REFUSED],
            'no connection' => [9006, self::UNCLEAR],
            'an unknown result' => [77777, self::PLAIN],
        ];
    }

    #[DataProvider('verificationResults')]
    public function testVerifySortsTheResultsOfTheGateway(int $result, string $kind): void
    {
        $payment = $this->payment([$this->resultOf($result)]);
        $exception = $this->assertFails($kind, static fn () => $payment->verify());

        $this->assertSame('the message', $exception->getMessage());
        $this->assertSame(422, $exception->getCode());
    }

    #[DataProvider('silentAnswers')]
    public function testAnAnswerWithoutAResultIsNoSuccess(array $answer): void
    {
        foreach (['verify', 'settle', 'refund'] as $step) {
            $payment = $this->payment(array_fill(0, 3, $this->answer($answer)))->detail([
                'type' => 5,
                'invoiceNumber' => '5',
                'deliveryDate' => '2026-12-26',
                'products' => ['A product'],
                'purchaseProviderId' => 'order-1',
            ])->referenceId('track-1');

            $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
        }
    }

    public static function silentAnswers(): array
    {
        return [
            'only the payment' => [['trackingCode' => 'tracking-1']],
            'a result that is no number' => [['result' => ['status' => null], 'trackingCode' => 'tracking-1']],
        ];
    }

    public static function verificationResults(): array
    {
        return [
            'not successful' => [9007, self::REFUSED],
            'too late' => [9009, self::REFUSED],
            'not known' => [9011, self::UNCLEAR],
            'not found' => [9000, self::PLAIN],
            'an unknown result' => [77777, self::PLAIN],
        ];
    }

    public function testARefundHasItsOwnIdAndType(): void
    {
        $this->payment([$this->answer(['trackingCode' => 'refund-1', 'result' => ['status' => 0]])])
            ->referenceId('track-1')
            ->detail(['type' => 24, 'refundType' => 5, 'refundKey' => 'refund-key-1'])
            ->refund(400);

        $this->assertSame(
            ['providerId' => 'refund-key-1', 'amount' => 4000, 'saleTrackingCode' => 'track-1'],
            $this->sentJson(1)
        );
        $this->assertStringEndsWith('/digipay/api/refunds?type=5', $this->sentUrl(1));
    }

    public function testTheAmountOfARefundIsAWholeNumberOfRials(): void
    {
        $this->payment([$this->resultOf(0, 200)])->referenceId('track-1')->detail('refundKey', 'key-1')->refund(70000 * 1.1);

        $this->assertSame(770000, $this->sentJson(1)['amount']);
    }

    #[DataProvider('keysOfThePurchase')]
    public function testARefundDoesNotTakeTheIdOfThePurchase(array $details): void
    {
        $payment = $this->payment([])->referenceId('track-1')->detail($details + ['purchaseProviderId' => 'order-1']);

        $this->assertFails(self::PLAIN, static fn () => $payment->refund(400));
        $this->assertSame([], $this->sent);
    }

    public static function keysOfThePurchase(): array
    {
        return [
            'none' => [[]],
            'the one of the purchase' => [['providerId' => 'order-1']],
            'the same key' => [['refundKey' => 'order-1']],
            'no text' => [['refundKey' => ['order-1']]],
        ];
    }

    public function testTheIdOfThePurchaseIsKnownAsANumberToo(): void
    {
        $payment = $this->payment([])->referenceId('track-1')->detail([
            'purchaseProviderId' => 1001,
            'refundKey' => '1001',
        ]);

        $this->assertFails(self::PLAIN, static fn () => $payment->refund(400));
        $this->assertSame([], $this->sent);
    }

    public function testAPaymentOfAnotherPurchaseIsNotAccepted(): void
    {
        $payment = $this->payment([$this->answer(['providerId' => 'order-2'] + self::VERIFIED)])
            ->detail('purchaseProviderId', 'order-1');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
    }

    public function testAWholeRefundCanBeARefundRequest(): void
    {
        $this->payment([$this->resultOf(0, 200)], ['reverseWholeRefund' => false])->referenceId('track-1')->refund();

        $this->assertSame(10000, $this->sentJson(1)['amount']);
        $this->assertStringEndsWith('/digipay/api/refunds?type=11', $this->sentUrl(1));
    }

    #[DataProvider('refundAnswers')]
    public function testARefundSortsTheAnswersOfTheGateway(Response|\Throwable $answer, string $kind): void
    {
        $payment = $this->payment([$answer])->referenceId('track-1');

        $this->assertFails($kind, static fn () => $payment->refund(400));
    }

    public static function refundAnswers(): array
    {
        $result = static fn (int $status): Response => new Response(422, [], '{"result":{"status":'.$status.'}}');

        return [
            // or the money was given back before
            'more than the payment' => [$result(9022), self::PLAIN],
            'another refund with the same id' => [$result(6024), self::PLAIN],
            'the gateway failed' => [new Response(500), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }
}
