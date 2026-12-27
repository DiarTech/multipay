<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Payment;

class AsanpardakhtServicesTest extends ServiceTestCase
{
    private const array TRANSACTION = [
        'cardNumber' => '603799******1234',
        'rrn' => '333',
        'refID' => 'token-1',
        'amount' => '10000',
        'payGateTranID' => 777,
        'salesOrderID' => '55',
    ];

    private function payment(array $answers, array $settings = []): Payment
    {
        return $this->paymentWith(
            'asanpardakht',
            $answers,
            ['merchantConfigID' => '12'] + $settings,
            ['invoice' => '55']
        )->amount(1000)->transactionId('token-1');
    }

    private function assertAsked(string $service, int $index = 0): void
    {
        $this->assertStringEndsWith('/v1/'.$service, $this->sentUrl($index));
        $this->assertSame(['merchantConfigurationId' => 12, 'payGateTranId' => 777], $this->sentJson($index));
    }

    public function testVerifySettlesThePaymentAndTellsItsFacts(): void
    {
        $receipt = $this->payment([$this->answer(self::TRANSACTION), $this->answer(''), $this->answer('')])->verify();

        $this->assertAsked('Verify', 1);
        $this->assertAsked('Settlement', 2);
        $this->assertTrue($receipt->getDetail('settled'));
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertSame('333', $receipt->getFacts()->referenceNumber);
        $this->assertSame('603799******1234', $receipt->getFacts()->cardNumber);
    }

    #[DataProvider('failedSettlements')]
    public function testAFailedSettlementDoesNotFailTheVerification(Response|\Throwable $settlement): void
    {
        $receipt = $this->payment([$this->answer(self::TRANSACTION), $this->answer(''), $settlement])->verify();

        $this->assertSame('777', $receipt->getReferenceId());
        $this->assertFalse($receipt->getDetail('settled'));
    }

    public static function failedSettlements(): array
    {
        return [
            'refused' => [new Response(478)],
            'the gateway failed' => [new Response(500)],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', 'https://gateway.test'))],
        ];
    }

    public function testTheSettlementCanBeLeftToTheApplication(): void
    {
        $receipt = $this->payment(
            [$this->answer(self::TRANSACTION), $this->answer('')],
            ['autoSettle' => false]
        )->verify();

        $this->assertCount(2, $this->sent);
        $this->assertFalse($receipt->getDetail('settled'));
    }

    public function testAPaymentOfAnotherAmountIsNotVerified(): void
    {
        $payment = $this->payment([$this->answer(['amount' => '9000'] + self::TRANSACTION)]);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertCount(1, $this->sent);
    }

    #[DataProvider('failedVerifications')]
    public function testVerifyTellsNoRefusalByTheStatus(int $status, string $kind): void
    {
        $payment = $this->payment([$this->answer(self::TRANSACTION), $this->answer('', $status)]);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function failedVerifications(): array
    {
        return ['a status without a word' => [473, self::UNCLEAR], 'the gateway failed' => [500, self::UNCLEAR]];
    }

    public function testItSettlesAndReversesAPayment(): void
    {
        $payment = $this->payment([$this->answer(''), $this->answer('')])->referenceId(777);

        $this->assertSame('777', $payment->settle()->getReferenceId());
        $this->assertAsked('Settlement');

        $payment = $this->payment([$this->answer('')])->referenceId(777);

        $this->assertSame('777', $payment->reverse()->getReferenceId());
        $this->assertAsked('Cancel');
    }

    #[DataProvider('failedVerifications')]
    public function testAReversalTellsNoRefusalByTheStatus(int $status, string $kind): void
    {
        $payment = $this->payment([$this->answer('', $status)])->referenceId(777);

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public function testAnInquiryAsksWithTheIdOfThePurchase(): void
    {
        $payment = $this->paymentWith('asanpardakht', [$this->answer(self::TRANSACTION)])
            ->transactionId('token-1')
            ->detail('localInvoiceId', '55');
        $inquiry = $payment->inquiry();

        $this->assertStringEndsWith('localInvoiceId=55', $this->sentUrl());
        $this->assertSame(PaymentStatus::PAID, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
    }

    public function testAnInquiryWithoutARecordTellsNothing(): void
    {
        $this->assertSame(
            PaymentStatus::UNKNOWN,
            $this->payment([$this->answer('', 472)])->inquiry()->getStatus()
        );
    }

    public function testAnInquiryWithoutAnAnswerIsUnclear(): void
    {
        $payment = $this->payment([$this->answer('', 500)]);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->inquiry());
    }

    #[DataProvider('foreignAnswers')]
    public function testAnOperationIsDoneOnlyWithoutABody(string $body): void
    {
        foreach (['settle', 'cancel', 'refund', 'reverse'] as $operation) {
            $payment = $this->payment([$this->answer($body)])->referenceId(777);

            $this->assertFails(self::UNCLEAR, static fn () => $payment->{$operation}());
        }

        $payment = $this->payment([$this->answer(self::TRANSACTION), $this->answer($body)]);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());

        $receipt = $this->payment([$this->answer(self::TRANSACTION), $this->answer(''), $this->answer($body)])->verify();

        $this->assertFalse($receipt->getDetail('settled'));
    }

    public static function foreignAnswers(): array
    {
        return [
            'a page' => ['<html><body>Sign in</body></html>'],
            'a page with a byte order mark' => ["\u{FEFF}<html></html>"],
            'an object' => ['{"message":"Blocked"}'],
            'a text' => ['Service unavailable'],
            'a word' => ['"done"'],
            'no' => ['false'],
        ];
    }

    public function testTheKeptInvoiceNumberWinsOverTheOneOfTheCallback(): void
    {
        $this->payment([$this->answer(self::TRANSACTION), $this->answer(''), $this->answer('')])
            ->detail('localInvoiceId', '66')
            ->verify();

        $this->assertStringEndsWith('localInvoiceId=66', $this->sentUrl());
    }

    public function testOnlyAStatusOfTheGuideIsACodeOfTheGateway(): void
    {
        foreach ([[471, 471], [403, null]] as [$status, $code]) {
            foreach (['verify', 'refund'] as $step) {
                $payment = $this->payment([$this->answer('', $status)])->referenceId(777);
                $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());

                $this->assertSame($status, $exception->getCode());
                $this->assertSame($code, $exception->getGatewayCode());
            }
        }
    }

    public function testVerifyNeedsTheAmountOfThePayment(): void
    {
        $payment = $this->payment([$this->answer(array_diff_key(self::TRANSACTION, ['amount' => 1]))]);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());
        $this->assertCount(1, $this->sent);
    }
}
