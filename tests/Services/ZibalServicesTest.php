<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\RefundRefusedException;
use Shetabit\Multipay\Exceptions\UnclearRefundException;
use Shetabit\Multipay\Invoice;

class ZibalServicesTest extends ServiceTestCase
{
    private const array REFUND = ['accessToken' => 'token-1', 'refundAccountId' => 'account-1'];

    private const array PAID = [
        'result' => 100,
        'status' => 1,
        'amount' => 10000,
        'refNumber' => 123456,
        'cardNumber' => '62198****2799',
        'wage' => 500,
        'paidAt' => '2026-12-26T18:30:00.000000',
    ];

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->paymentWith('zibal', [$this->answer(self::PAID)])
            ->amount(1000)->transactionId(15)->verify();

        $facts = $receipt->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('123456', $facts->referenceNumber);
        $this->assertSame('62198****2799', $facts->cardNumber);
        $this->assertSame(500, $facts->fee);
        $this->assertSame('2026-12-26 18:30', $facts->paidAt?->format('Y-m-d H:i'));
        $this->assertFalse($facts->cardFromCallback);
        $this->assertSame(15, $this->sentJson()['trackId']);
    }

    public function testVerifyRefusesAnotherAmountButKeepsTheReceipt(): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer(['amount' => 9000] + self::PAID)]);

        $exception = $this->assertFails(
            self::PLAIN,
            static fn () => $payment->amount(1000)->transactionId(15)->verify()
        );

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame(9000, $exception->getReceipt()->getFacts()->amount);
    }

    public function testVerifyWithoutAnAmountOfTheInvoiceComparesNothing(): void
    {
        $receipt = $this->paymentWith('zibal', [$this->answer(self::PAID)])->transactionId(15)->verify();

        $this->assertSame('123456', $receipt->getReferenceId());
    }

    #[DataProvider('verificationResults')]
    public function testVerifySortsTheResultsOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer($answer)]);

        $this->assertFails($kind, static fn () => $payment->amount(1000)->transactionId(15)->verify());
    }

    public static function verificationResults(): array
    {
        return [
            'not paid' => [['result' => 202, 'status' => 3], self::REFUSED],
            'not paid without a status' => [['result' => 202], self::UNCLEAR],
            'not paid yet' => [['result' => 202, 'status' => -1], self::UNCLEAR],
            'not paid with a paid status' => [['result' => 202, 'status' => 2], self::UNCLEAR],
            'an unknown track id' => [['result' => 203], self::REFUSED],
            'in process' => [['result' => -1], self::UNCLEAR],
            'a wrong merchant' => [['result' => 102], self::PLAIN],
            'an undocumented result' => [['result' => 999], self::PLAIN],
        ];
    }

    public function testARefusalInTheCallbackIsNotTheWordOfTheGateway(): void
    {
        $payment = $this->paymentWith('zibal', [], [], ['success' => '0', 'status' => '3', 'trackId' => '15']);

        $this->assertFails(self::PLAIN, static fn () => $payment->amount(1000)->transactionId(15)->verify());
        $this->assertSame([], $this->sent);
    }

    public function testAPurchaseThatIsNotAcceptedIsRefused(): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer(['result' => 105])]);

        $exception = $this->assertFails(
            self::REFUSED,
            static fn () => $payment->purchase(new Invoice()->amount(10))
        );

        $this->assertSame(105, $exception->getCode());
    }

    public function testAnInquiryTellsAPaymentThatWasVerifiedBefore(): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer(['result' => 201]), $this->answer(self::PAID)])
            ->amount(1000)->transactionId(15);

        try {
            $payment->verify();
            $this->fail('A payment is verified once.');
        } catch (PreviouslyVerifiedException) {
            $inquiry = $payment->inquiry();
        }

        $this->assertSame(PaymentStatus::SETTLED, $inquiry->getStatus());
        $this->assertSame('123456', $inquiry->getFacts()->referenceNumber);
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertStringEndsWith('/v1/inquiry', $this->sentUrl(1));
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(int $status, PaymentStatus $expected): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer(['result' => 100, 'status' => $status])]);

        $this->assertSame($expected, $payment->transactionId(15)->inquiry()->getStatus());
    }

    public static function states(): array
    {
        return [
            'waiting' => [-1, PaymentStatus::PENDING],
            'an internal error' => [-2, PaymentStatus::UNKNOWN],
            'paid and verified' => [1, PaymentStatus::SETTLED],
            'paid' => [2, PaymentStatus::PAID],
            'canceled by the payer' => [3, PaymentStatus::FAILED],
            'refunded' => [15, PaymentStatus::REFUNDED],
            'reversed' => [18, PaymentStatus::REFUNDED],
            'an unknown one' => [99, PaymentStatus::UNKNOWN],
        ];
    }

    public function testARefundOfAPartGoesToThePlatform(): void
    {
        $receipt = $this->paymentWith('zibal', [
            $this->answer(['result' => 1, 'data' => ['reversed' => false, 'split' => [['refundId' => 'refund-1']]]]),
        ], self::REFUND)->transactionId(15)->detail('refundDescription', 'returned goods')->refund(200);

        $this->assertSame('refund-1', $receipt->getReferenceId());
        $this->assertSame('https://api.zibal.ir/v1/account/refund', $this->sentUrl());
        $this->assertSame('Bearer token-1', $this->sent[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame([
            'trackId' => 15,
            'accountId' => 'account-1',
            'tryReverse' => false,
            'amount' => 2000,
            'description' => 'returned goods',
        ], $this->sentJson());
    }

    public function testARefundOfTheWholePaymentMayBeAReversal(): void
    {
        $receipt = $this->paymentWith('zibal', [
            $this->answer(['result' => 1, 'data' => ['reversed' => true]]),
        ], ['tryReverse' => true] + self::REFUND)->transactionId(15)->refund();

        $this->assertSame('15', $receipt->getReferenceId());
        $this->assertTrue($this->sentJson()['tryReverse']);
        $this->assertArrayNotHasKey('amount', $this->sentJson());
    }

    #[DataProvider('refundResults')]
    public function testARefundSortsTheResultsOfTheGateway(array $answer, string $exception): void
    {
        $payment = $this->paymentWith('zibal', [$this->answer($answer)], self::REFUND)->transactionId(15);

        try {
            $payment->refund();
            $this->fail('The refund did not fail.');
        } catch (InvalidRefundException $thrown) {
            $this->assertSame($exception, $thrown::class);
        }
    }

    public static function refundResults(): array
    {
        return [
            'not enough money' => [['result' => 6], RefundRefusedException::class],
            // or it was reversed before
            'not successful' => [['result' => 5], InvalidRefundException::class],
            'not found, or registered without a refund' => [['result' => 1], UnclearRefundException::class],
            'another refund is being done' => [['result' => 3], UnclearRefundException::class],
        ];
    }

    public function testARefundWithoutAnAnswerIsUnclear(): void
    {
        $payment = $this->paymentWith('zibal', [
            new ConnectException('Timed out', new HttpRequest('POST', 'https://api.zibal.ir')),
        ], self::REFUND)->transactionId(15);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->refund());
    }

    public function testARefundNeedsTheSettingsOfThePlatform(): void
    {
        $payment = $this->paymentWith('zibal', [])->transactionId(15);

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->refund());

        $this->assertStringContainsString('accessToken', $exception->getMessage());
        $this->assertSame([], $this->sent);
    }
}
