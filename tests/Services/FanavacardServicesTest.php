<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

class FanavacardServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'token' => 'token-1',
        'ResNum' => '55',
        'RefNum' => 'ref-1',
        'CustomerRefNum' => '333',
        'CardMaskPan' => '627488******1234',
        'transactionAmount' => '10000',
    ];

    private function payment(array $answers, array $settings = [], array $callback = self::CALLBACK): Payment
    {
        return $this->paymentWith('fanavacard', $answers, $settings, $callback)
            ->amount(1000)
            ->transactionId('token-1');
    }

    #[DataProvider('purchaseResults')]
    public function testAPurchaseSortsTheResultsOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->payment([$this->answer($answer)]);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseResults(): array
    {
        return [
            'a wrong password' => [['Result' => 'erAAS_InvalidUseridOrPass'], self::REFUSED],
            'an error of the gateway' => [['Result' => 'erMts_UnknownError'], self::UNCLEAR],
            'to be asked again' => [['Result' => 'erScm_Repeat'], self::UNCLEAR],
            'an unknown result' => [['Result' => 'erScm_Something'], self::PLAIN],
            'an unknown result' => [['Result' => 'what'], self::PLAIN],
            'a success without a token' => [['Result' => 'erSucceed'], self::UNCLEAR],
        ];
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment([$this->answer(['Result' => 'erSucceed', 'Amount' => 10000])])->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('627488******1234', $facts->cardNumber);
        $this->assertTrue($facts->cardFromCallback);
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->payment([], [], ['token' => 'token-2'] + self::CALLBACK);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public function testTheAmountOfTheCallbackCanBeLeftOut(): void
    {
        $callback = array_diff_key(self::CALLBACK, ['transactionAmount' => true]);
        $payment = $this->payment([], [], $callback);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $receipt = $this->payment(
            [$this->answer(['Result' => 'erSucceed', 'Amount' => 10000])],
            ['requireCallbackAmount' => false],
            $callback
        )->verify();

        $this->assertSame('55', $receipt->getReferenceId());
    }

    #[DataProvider('verificationResults')]
    public function testVerifySortsTheResultsOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->payment([$this->answer($answer)]);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationResults(): array
    {
        return [
            'not paid' => [['Result' => 'erScm_OrgTransNotApproved'], self::REFUSED],
            'not found' => [['Result' => 'erScm_DecideTransNotFound'], self::PLAIN],
            'reversed' => [['Result' => 'erScm_OrgTransReversedBefore'], self::REFUSED],
            'the switch does not answer' => [['Result' => 'erScm_TimeoutFromSwitch'], self::UNCLEAR],
            'another server' => [['Result' => 'erAAS_InvalidSourceIp'], self::PLAIN],
            'a success without an amount' => [['Result' => 'erSucceed'], self::UNCLEAR],
        ];
    }

    public function testAPaymentIsVerifiedOnce(): void
    {
        $payment = $this->payment([$this->answer(['Result' => 'erScm_OrgTransVerifiedBefore'])]);

        $this->assertInstanceOf(
            PreviouslyVerifiedException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('mismatches')]
    public function testAPaymentOfAnotherAmountIsGivenBack(Response|\Throwable $reversal, bool $isReversed): void
    {
        $payment = $this->payment([$this->answer(['Result' => 'erSucceed', 'Amount' => 9000]), $reversal]);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame($isReversed, $exception->getMessage() === 'مبلغ تراکنش برگشت داده شد');
        $this->assertStringEndsWith('/reverseMerchantTrans/', $this->sentUrl(1));
    }

    public static function mismatches(): array
    {
        return [
            'given back' => [new Response(200, [], '{"Result":"erSucceed"}'), true],
            'not given back' => [new Response(200, [], '{"Result":"erScm_ReverseNotAllowed"}'), false],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', 'https://gateway.test')), false],
        ];
    }

    public function testAPaymentOfAnotherAmountIsNotGivenBackBySetting(): void
    {
        $payment = $this->payment(
            [$this->answer(['Result' => 'erSucceed', 'Amount' => 9000])],
            ['reverseMismatch' => false]
        );
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame(9000, $exception->getReceipt()->getFacts()->amount);
        $this->assertCount(1, $this->sent);
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(string $result): void
    {
        $this->payment([$this->answer(['Result' => $result])], [], [])->detail('RefNum', 'ref-1')->reverse();

        $sent = $this->sentJson();

        $this->assertSame('token-1', $sent['Token']);
        $this->assertSame('ref-1', $sent['RefNum']);
        $this->assertArrayHasKey('WSContext', $sent);
    }

    public static function reversals(): array
    {
        return ['reversed' => ['erSucceed'], 'reversed before' => ['erScm_OrgTransReversedBefore']];
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheResultsOfTheGateway(string $result, string $kind): void
    {
        $payment = $this->payment([$this->answer(['Result' => $result])], [], [])->detail('RefNum', 'ref-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'not paid' => ['erScm_OrgTransNotApproved', self::REFUSED],
            'not allowed' => ['erScm_ReverseNotAllowed', self::PLAIN],
            'not found' => ['erScm_DecideTransNotFound', self::PLAIN],
            'the switch does not answer' => ['erScm_NotConnectSwitch', self::UNCLEAR],
            'another server' => ['erAAS_InvalidSourceIp', self::PLAIN],
        ];
    }
}
