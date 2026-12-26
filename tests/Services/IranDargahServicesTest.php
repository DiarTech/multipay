<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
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
        $this->assertSame('purchase-order-1', $this->sent[0]['request']->getHeaderLine('Idempotency-Key'));
        $this->assertSame(100000, $this->sentJson()['amount']);
        $this->assertArrayNotHasKey('mobile', $this->sentJson());
        $this->assertSame('https://ipg.irandargah.com/startpay/authority-2', $payment->pay()->getAction());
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
        $payment = $this->second([], self::error($code));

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

    #[DataProvider('processed')]
    public function testARefundIsMadeAndSentToTheBank(int $http, bool $isPending): void
    {
        $receipt = $this->second(
            [],
            self::success('refund', ['refund_id' => 7, 'amount' => 40000]),
            ['http' => $http, 'success' => !$isPending, 'data' => ['refund_id' => 7, 'reference' => 'bank-1']]
        )->referenceId('333')->detail('refundKey', 'refund-1')->refund(40000);

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame($isPending, $receipt->getDetail('pending'));
        $this->assertSame('bank-1', $receipt->getDetail('reference'));
        $this->assertSame(40000, $this->sentJson()['amount']);
        $this->assertSame('refund-1', $this->sent[0]['request']->getHeaderLine('Idempotency-Key'));
        $this->assertStringEndsWith('/v2/refunds/7/process', $this->sentUrl(1));
    }

    public static function processed(): array
    {
        return ['done' => [200, false], 'left open by the bank' => [202, true]];
    }
}
