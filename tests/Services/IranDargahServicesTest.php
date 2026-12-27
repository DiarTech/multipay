<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;

class IranDargahServicesTest extends ServiceTestCase
{
    private const array VERIFICATION = ['ref_id' => '333', 'authority' => 'authority-1', 'amount' => 100000];

    private function first(array $answer): Payment
    {
        return $this->paymentWith('irandargah', [$this->answer($answer)], [], ['code' => '100'])
            ->amount(100000)
            ->transactionId('authority-1');
    }

    /**
     * @param array<string, mixed> ...$answers
     */
    private function second(array $callback, array ...$answers): Payment
    {
        return $this->paymentWith(
            'irandargahv2',
            array_map(fn (array $answer) => $this->answer($answer, $answer['http'] ?? 200), $answers),
            ['token' => 'secret'],
            $callback
        )->amount(100000)->transactionId('authority-1');
    }

    private static function success(string $name, array $fields): array
    {
        return ['success' => true, 'data' => [$name => $fields], 'status_code' => 200];
    }

    private static function error(int $code): array
    {
        return ['success' => false, 'error' => ['message' => 'no', 'code' => $code], 'status_code' => $code];
    }

    public function testTheFirstVersionKeepsTheReceiptOfAPaymentThatWasVerifiedBefore(): void
    {
        $payment = $this->first(['status' => 101, 'refId' => '333']);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('333', $exception->getReceipt()?->getReferenceId());
    }

    #[DataProvider('firstCodes')]
    public function testTheFirstVersionSortsItsCodes(string $step, int $code, string $kind): void
    {
        $payment = $this->first(['status' => $code]);

        $this->assertSame($code, $this->assertFails($kind, static fn () => $payment->{$step}())->getCode());
    }

    public static function firstCodes(): array
    {
        return [
            'an amount it does not take' => ['purchase', -10, self::REFUSED],
            'a wrong merchant' => ['purchase', 403, self::PLAIN],
            'the money went back' => ['verify', -11, self::REFUSED],
            'not found' => ['verify', 404, self::REFUSED],
            'a repeated transaction' => ['verify', -13, self::PLAIN],
            'still at the bank' => ['verify', 201, self::UNCLEAR],
            'unknown' => ['verify', -31, self::UNCLEAR],
        ];
    }

    public function testThePurchaseOfTheSecondVersion(): void
    {
        $payment = $this->second([], self::success('transaction', ['authority' => 'authority-2']));
        $payment->detail('orderId', 'order-1');

        $this->assertSame('authority-2', $this->purchasedId($payment));
        $this->assertSame('https://ipg.irandargah.com/v2/payments', $this->sentUrl());
        $this->assertSame('Bearer secret', $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertMatchesRegularExpression('/^purchase-[0-9a-f]{48}$/', $this->sentKey());
        $this->assertSame(100000, $this->sentJson()['amount']);
        $this->assertArrayNotHasKey('mobile', $this->sentJson());
        $this->assertSame('https://ipg.irandargah.com/startpay/authority-2', $payment->pay()->getAction());
    }

    public function testEveryPurchaseHasItsOwnKeyUnlessItIsRepeated(): void
    {
        $keys = [];

        foreach ([null, null, 'attempt-1', 'attempt-1'] as $key) {
            $payment = $this->second([], self::success('transaction', ['authority' => 'authority-2']));
            $payment->detail(['orderId' => 'order-1'] + ($key === null ? [] : ['purchaseKey' => $key]))->purchase();
            $keys[] = $this->sentKey();
        }

        $this->assertNotSame($keys[0], $keys[1]);
        $this->assertSame($keys[2], $keys[3]);
    }

    public function testThePurchaseTakesTheCodeOfTheTestEnvironment(): void
    {
        $answer = ['status_code' => 100] + self::success('transaction', ['authority' => 'authority-2']);

        $this->assertSame('authority-2', $this->purchasedId($this->second([], $answer)));

        $payment = $this->second([], ['success' => false] + $answer);
        $this->assertFails(self::PLAIN, static fn () => $payment->purchase());
    }

    private function sentKey(int $index = 0): string
    {
        return $this->sent[$index]['request']->getHeaderLine('Idempotency-Key');
    }

    public function testTheVerificationOfTheSecondVersion(): void
    {
        $receipt = $this->second(
            ['authority' => 'authority-1', 'status_code' => '201', 'card_pan' => '603799******1234'],
            self::success('verification', self::VERIFICATION)
        )->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame(100000, $receipt->getFacts()->amount);
        $this->assertSame('603799******1234', $receipt->getFacts()->cardNumber);
        $this->assertTrue($receipt->getFacts()->cardFromCallback);
        $this->assertSame(['authority' => 'authority-1', 'amount' => 100000], $this->sentJson());
    }

    #[DataProvider('callbacks')]
    public function testTheSecondVersionDoesNotAskAboutAnotherOrAFailedPayment(array $callback): void
    {
        $payment = $this->second($callback);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public static function callbacks(): array
    {
        return [
            'another payment' => [['authority' => 'authority-2', 'status_code' => '201']],
            'odd' => [['authority' => ['authority-1'], 'status_code' => '201']],
            'failed' => [['authority' => 'authority-1', 'status_code' => '-1']],
        ];
    }

    public function testTheSecondVersionRefusesAnotherAmount(): void
    {
        $payment = $this->second([], self::success('verification', ['amount' => 1] + self::VERIFICATION));

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('secondCodes')]
    public function testTheSecondVersionSortsItsCodes(string $step, int $code, string $kind): void
    {
        $payment = $this->second([], self::error($code))->detail('refundKey', 'refund-1');

        $this->assertSame($code, $this->assertFails($kind, static fn () => $payment->{$step}())->getCode());
    }

    public static function secondCodes(): array
    {
        return [
            'invalid data' => ['purchase', -2, self::REFUSED],
            'a wrong token' => ['purchase', -51, self::PLAIN],
            'not found' => ['verify', 404, self::REFUSED],
            'a wrong amount or authority' => ['verify', -19, self::PLAIN],
            'the bank is out of order' => ['verify', -23, self::UNCLEAR],
            'an unknown payment' => ['inquiry', 404, self::REFUSED],
            'a refund it does not take' => ['refund', -2, self::PLAIN],
            'the refund service is out of order' => ['refund', 999, self::UNCLEAR],
        ];
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(string $state, PaymentStatus $status): void
    {
        $inquiry = $this->second([], [
            'success' => false,
            'data' => ['transaction' => ['status' => $state, 'amount' => 100000, 'ref_id' => null]],
        ])->inquiry();

        $this->assertSame($status, $inquiry->getStatus());
        $this->assertSame(100000, $inquiry->getFacts()->amount);
        $this->assertSame('GET', $this->sent[0]['request']->getMethod());
    }

    public static function states(): array
    {
        return [
            ['completed', PaymentStatus::SETTLED],
            ['pending', PaymentStatus::PENDING],
            ['failed', PaymentStatus::FAILED],
            ['timeout', PaymentStatus::FAILED],
            ['cancelled', PaymentStatus::CANCELED],
            ['unknown', PaymentStatus::UNKNOWN],
        ];
    }

    private function refund(string $key, int $http = 200): Payment
    {
        return $this->second(
            [],
            self::success('refund', ['refund_id' => 7, 'amount' => 40000]),
            ['http' => $http, 'success' => $http === 200, 'data' => ['refund_id' => 7, 'reference' => 'bank-1']]
        )->referenceId('333')->detail('refundKey', $key);
    }

    public function testARefundIsMadeAndSentToTheBank(): void
    {
        $receipt = $this->refund('refund-1')->refund(40000);

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('bank-1', $receipt->getDetail('reference'));
        $this->assertSame(40000, $this->sentJson()['amount']);
        $this->assertStringEndsWith('/v2/refunds/7/process', $this->sentUrl(1));
        $this->assertMatchesRegularExpression('/^refund-[0-9a-f]{48}$/', $this->sentKey());
        $this->assertMatchesRegularExpression('/^process-[0-9a-f]{48}$/', $this->sentKey(1));
    }

    public function testARepeatedRefundHasTheSameKeys(): void
    {
        $keys = [];

        // the gateway takes no other letters than latin ones, and at most 64 of them
        foreach (['استرداد ۱', 'استرداد ۱', str_repeat('refund', 20)] as $key) {
            $this->refund($key)->refund(40000);
            $keys[] = [$this->sentKey(), $this->sentKey(1)];
        }

        $this->assertSame($keys[0], $keys[1]);
        $this->assertNotSame($keys[0], $keys[2]);
        $this->assertLessThanOrEqual(64, strlen($keys[2][1]));
    }

    public function testARefundTheBankLeavesOpenIsUnclear(): void
    {
        $payment = $this->refund('refund-1', 202);

        $this->assertSame(202, $this->assertFails(self::UNCLEAR, static fn () => $payment->refund(40000))->getCode());
        $this->assertCount(2, $this->sent);
    }

    #[DataProvider('failuresToSendTheRefund')]
    public function testARefundThatWasMadeButNotSentHasItsId(Response|\Throwable $answer, string $kind): void
    {
        $payment = $this->paymentWith('irandargahv2', [
            $this->answer(['success' => true, 'data' => ['refund' => ['refund_id' => 7]]]),
            $answer,
        ])->amount(100000)->transactionId('authority-1')->detail('refundKey', 'refund-1');
        $exception = $this->assertFails($kind, static fn () => $payment->refund(40000));

        $this->assertInstanceOf(InvalidRefundException::class, $exception);
        $this->assertSame(7, $exception->getRefundId());
    }

    public static function failuresToSendTheRefund(): array
    {
        return [
            'the bank left it open' => [new Response(202, [], '{"success":false}'), self::UNCLEAR],
            'an error of the server' => [new Response(503), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
            'it failed' => [
                new Response(400, [], '{"success":false,"message":"Previous request failed."}'),
                self::PLAIN,
            ],
        ];
    }

    public function testARefundThatWasMadeCanBeSentAgain(): void
    {
        $payment = $this->paymentWith('irandargahv2', [
            $this->answer(['success' => true, 'data' => ['reference' => 'bank-1']]),
        ])->amount(100000)->transactionId('authority-1')->detail(['refundKey' => 'refund-2', 'refundId' => 7]);
        $this->assertFails(self::PLAIN, static fn () => $payment->refund(10000));
        $this->assertSame([], $this->sent, 'the amount of a refund that was made does not change');

        $receipt = $payment->refund();

        $this->assertCount(1, $this->sent, 'no second refund is made');
        $this->assertStringEndsWith('/v2/refunds/7/process', $this->sentUrl());
        $this->assertSame(7, $receipt->getDetail('refund_id'));
    }

    #[DataProvider('refundsThatCanNotBeSent')]
    public function testARefundNeedsItsOwnKey(array $details): void
    {
        $payment = $this->paymentWith('irandargahv2', [])
            ->amount(100000)->transactionId('authority-1')->detail($details);

        $this->assertFails(self::PLAIN, static fn () => $payment->refund());
        $this->assertSame([], $this->sent);
    }

    public static function refundsThatCanNotBeSent(): array
    {
        return [
            'no key' => [[]],
            'a list as the key' => [['refundKey' => ['refund-1']]],
            'no number as the id' => [['refundKey' => 'refund-1', 'refundId' => '7/../8']],
            'a number below one as the id' => [['refundKey' => 'refund-1', 'refundId' => 0]],
            'another number as the id' => [['refundKey' => 'refund-1', 'refundId' => '1e3']],
            'a list as the id' => [['refundKey' => 'refund-1', 'refundId' => [7]]],
        ];
    }

    public function testTheFirstVersionGivesNoReceiptOfARepeatedPaymentOfTheCallbackAlone(): void
    {
        $payment = $this->paymentWith('irandargah', [
            $this->answer(['status' => 101, 'refId' => '333']),
        ], [], ['code' => '100', 'authority' => 'authority-2'])->amount(100000);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    public function testVerifySendsTheOrderIdOfThePurchaseAndNotTheOneOfTheBrowser(): void
    {
        $payment = $this->paymentWith('irandargah', [
            $this->answer(['status' => 200, 'authority' => 'authority-1']),
            $this->answer(['status' => 100, 'refId' => 'ref-1']),
        ], [], ['code' => '100', 'orderId' => 'another']);

        $payment->purchase(new Invoice()->uuid('order-1')->amount(1000));
        $payment->verify();

        $this->assertSame('order-1', $this->sentJson(1)['orderId']);
    }

    public function testVerifySendsTheKeptOrderIdInAnotherRequest(): void
    {
        foreach ([['purchaseOrderId' => 'order-1'], []] as $details) {
            $payment = $this->paymentWith('irandargah', [
                $this->answer(['status' => 100, 'refId' => 'ref-1']),
            ], [], ['code' => '100', 'orderId' => 'another']);

            $payment->transactionId('authority-1')->detail($details)->amount(1000)->verify();

            $this->assertSame($details['purchaseOrderId'] ?? 'another', $this->sentJson()['orderId']);
        }
    }
}
