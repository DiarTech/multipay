<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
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

    /**
     * The answer to an inquiry in the guide.
     */
    private const array PAID = [
        'Result' => 'erSucceed',
        'ResponseCode' => '0',
        'ReferenceNum' => '70825***272121717996',
        'Amount' => 1000,
        'Rrn' => '092000000445',
        'Trace' => 1234,
        'TransDate' => '20190428192721',
        'MaskPan' => '627488******1254',
        'Lang' => 'fa',
        'Token' => 'token-1',
    ];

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

    public function testAnInquiryTellsThePaymentOfTheToken(): void
    {
        $inquiry = $this->payment([$this->answer(self::PAID)], [], [])->inquiry();
        $facts = $inquiry->getFacts();

        // not whether it was verified
        $this->assertSame(PaymentStatus::PAID, $inquiry->getStatus());
        $this->assertSame('fanavacard', $inquiry->getDriver());
        $this->assertSame(1000, $facts->amount);
        $this->assertSame('092000000445', $facts->referenceNumber);
        $this->assertSame('627488******1254', $facts->cardNumber);
        $this->assertFalse($facts->cardFromCallback);
        // the summer time of that year in Tehran
        $this->assertSame('2019-04-28 14:57:21', $facts->paidAt?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('70825***272121717996', $inquiry->getDetail('ReferenceNum'));
        $this->assertStringEndsWith('/ref-payment/RestServices/mts/inquiryMerchantToken/', $this->sentUrl());
        $this->assertSame(['WSContext', 'Token'], array_keys($this->sentJson()));
        $this->assertSame('token-1', $this->sentJson()['Token']);
    }

    public function testTheSettingsOfAnOlderVersionHaveNoAddressForTheInquiry(): void
    {
        $this->payment([$this->answer(self::PAID)], ['apiInquiryUrl' => null], [])->inquiry();

        $this->assertStringEndsWith('/ref-payment/RestServices/mts/inquiryMerchantToken/', $this->sentUrl());
    }

    public function testTheResponseCodeMayBeANumber(): void
    {
        $inquiry = $this->payment([$this->answer(['ResponseCode' => 0] + self::PAID)], [], [])->inquiry();

        $this->assertSame(PaymentStatus::PAID, $inquiry->getStatus());
    }

    #[DataProvider('unknownPayments')]
    public function testAnInquiryDoesNotGuessAPayment(array $answer): void
    {
        $inquiry = $this->payment([$this->answer($answer + self::PAID)], [], [])->inquiry();

        $this->assertSame(PaymentStatus::UNKNOWN, $inquiry->getStatus());
        $this->assertNull($inquiry->getFacts()?->amount);
    }

    public static function unknownPayments(): array
    {
        return [
            'another response code' => [['ResponseCode' => '51']],
            'no response code' => [['ResponseCode' => null]],
            'an empty response code' => [['ResponseCode' => '']],
            'no reference number' => [['ReferenceNum' => null]],
            'an empty reference number' => [['ReferenceNum' => ' ']],
            'no amount' => [['Amount' => null]],
            'an amount of zero' => [['Amount' => 0]],
            'a part of a rial' => [['Amount' => 0.4]],
            'a reference number of zero' => [['ReferenceNum' => '0']],
            'a reference number of zeros' => [['ReferenceNum' => '000']],
        ];
    }

    #[DataProvider('failedInquiries')]
    public function testAFailedInquiryIsNoFailedPayment(array $answer, string $kind): void
    {
        $payment = $this->payment([$this->answer($answer)], [], []);

        $this->assertFails($kind, static fn () => $payment->inquiry());
    }

    public static function failedInquiries(): array
    {
        return [
            'no success' => [['Result' => 'erScm_InquryNotApprove'], self::PLAIN],
            'not paid' => [['Result' => 'erScm_OrgTransNotApproved'], self::PLAIN],
            'a wrong token' => [['Result' => 'erMts_InvalidToken'], self::PLAIN],
            'the switch does not answer' => [['Result' => 'erScm_TimeoutFromSwitch'], self::UNCLEAR],
            'another token' => [['Token' => 'token-2'] + self::PAID, self::UNCLEAR],
            'no token' => [['Token' => null] + self::PAID, self::UNCLEAR],
        ];
    }

    public function testAnInquiryNeedsTheToken(): void
    {
        $payment = $this->paymentWith('fanavacard', [], [], [])->amount(1000);

        $this->assertFails(self::PLAIN, static fn () => $payment->inquiry());
        $this->assertSame([], $this->sent);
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
