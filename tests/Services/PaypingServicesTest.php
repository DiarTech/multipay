<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;

class PaypingServicesTest extends ServiceTestCase
{
    private function paid(array $answer, int $status = 200, array $callback = []): Payment
    {
        return $this->paymentWith('payping', [$this->answer($answer, $status)], [], ['data' => json_encode(
            $callback + ['paymentRefId' => 111, 'paymentCode' => 'code-1']
        )])->amount(1000)->transactionId('code-1')->referenceId(111);
    }

    private static function error(int $code): array
    {
        return ['status' => 400, 'metaData' => ['code' => $code, 'errors' => [['message' => 'x']]]];
    }

    public function testVerifyTellsTheFactsOfThePaymentInRials(): void
    {
        $facts = $this->paid([
            'paymentRefId' => 111,
            'code' => 'code-1',
            'amount' => 1000,
            'cardNumber' => '603799******1234',
            'cardHashPan' => 'ABC',
            'businessWage' => 50,
            'payedDate' => '2026-12-26T15:00:00',
        ])->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('111', $facts->referenceNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertSame(500, $facts->fee);
        $this->assertSame('2026-12-26 15:00', $facts->paidAt?->utc()->format('Y-m-d H:i'));
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->paid([], 200, ['paymentCode' => 'code-2']);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('answersThatNameNoPayment')]
    public function testAnAnswerThatDoesNotNameThePaymentIsNoSuccess(array $answer, string $kind): void
    {
        foreach (['verify', 'reverse'] as $step) {
            $payment = $this->paid($answer);

            $this->assertFails($kind, static fn () => $payment->{$step}());
        }
    }

    public static function answersThatNameNoPayment(): array
    {
        return [
            'only a message' => [['message' => 'x'], self::UNCLEAR],
            'only an amount' => [['amount' => 1000], self::UNCLEAR],
            'only the id of the browser' => [['paymentRefId' => 111, 'amount' => 1000], self::UNCLEAR],
            'the code of something else' => [['code' => 200, 'message' => 'x'], self::UNCLEAR],
            'another reference id' => [['paymentRefId' => 112, 'code' => 'code-1', 'amount' => 1000], self::PLAIN],
            'another code' => [['paymentRefId' => 111, 'code' => 'code-2', 'amount' => 1000], self::PLAIN],
        ];
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->paid(['PaymentRefId' => 111, 'Code' => 'code-1', 'Amount' => 900]);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public function testTheReceiptNamesThePayment(): void
    {
        $receipt = $this->paid([
            'paymentRefId' => 111,
            'code' => 'code-1',
            'amount' => 1000,
            'clientRefId' => 'order-1',
        ])->verify();

        $this->assertSame('code-1', $receipt->getDetail('code'));
        $this->assertSame('order-1', $receipt->getDetail('clientRefId'));
    }

    #[DataProvider('verificationErrors')]
    public function testVerifySortsTheCodesOfTheGateway(int $code, int $status, string $kind): void
    {
        $payment = $this->paid(self::error($code), $status);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationErrors(): array
    {
        return [
            'not paid' => [121, 400, self::REFUSED],
            'not found' => [122, 404, self::REFUSED],
            'too late' => [170, 400, self::REFUSED],
            'being verified' => [155, 409, self::UNCLEAR],
            'another amount' => [137, 400, self::PLAIN],
        ];
    }

    public function testVerifyNeedsTheAmountOfThePayment(): void
    {
        $payment = $this->paid(['paymentRefId' => 111, 'code' => 'code-1']);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());
    }

    public function testAPaymentIsVerifiedOnce(): void
    {
        $paid = ['Amount' => 1000, 'PaymentRefId' => 111, 'Code' => 'code-1'];

        $answers = [
            [[], null],
            [$paid, 10000],
            [['PaymentRefId' => 112] + $paid, null],
            [['Amount' => null] + $paid, null],
        ];

        foreach ($answers as [$message, $amount]) {
            $payment = $this->paid(['metaData' => ['code' => 110, 'message' => $message]], 409);
            $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

            $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
            $this->assertSame(110, $exception->getGatewayCode());
            $this->assertSame($amount, $exception->getReceipt()?->getFacts()->amount);
        }
    }

    public function testAPaymentOfAnotherAmountStaysOneWhenItIsVerifiedAgain(): void
    {
        $paid = ['Amount' => 5, 'PaymentRefId' => 111, 'Code' => 'code-1'];
        $payment = $this->paid(['metaData' => ['code' => 110, 'message' => $paid]], 409);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public function testAPartOfATomanIsRoundedUpOnBothSides(): void
    {
        $payment = $this->paid(['paymentRefId' => 111, 'code' => 'code-1', 'amount' => 101])->amount(100.5);

        $this->assertSame(1010, $payment->verify()->getFacts()->amount);
        $this->assertSame(101, $this->sentJson()['amount']);

        $paid = ['Amount' => 101, 'PaymentRefId' => 111, 'Code' => 'code-1'];
        $payment = $this->paid(['metaData' => ['code' => 110, 'message' => $paid]], 409)->amount(100.5);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
    }

    public function testARequestToAskAgainIsUnclearWithAnyCode(): void
    {
        foreach ([202, 502] as $status) {
            $payment = $this->paid(self::error(999), $status);
            $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->reverse());

            $this->assertSame(999, $exception->getCode());
        }
    }

    public function testTheHttpStatusIsNoCodeOfTheGateway(): void
    {
        $payment = $this->paid(['message' => 'Forbidden'], 403);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertSame(403, $exception->getCode());
        $this->assertNull($exception->getGatewayCode());
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(int $state, PaymentStatus $expected): void
    {
        $inquiry = $this->paid(['paymentStatus' => $state, 'ipgRefId' => 'rrn-1'])->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame('rrn-1', $inquiry->getFacts()->referenceNumber);
        $this->assertSame('https://api.payping.ir/v3/report/code-1', $this->sentUrl());
        $this->assertSame('GET', $this->sent[0]['request']->getMethod());
    }

    public static function states(): array
    {
        return [
            'ready to pay' => [0, PaymentStatus::PENDING],
            'waiting for the verification' => [5, PaymentStatus::PAID],
            'unsuccessful' => [10, PaymentStatus::FAILED],
            'waiting for the settlement' => [15, PaymentStatus::VERIFIED],
            'complete' => [25, PaymentStatus::SETTLED],
            'reversed' => [30, PaymentStatus::REFUNDED],
        ];
    }

    public function testOnlyAReversiblePurchaseAsksForIt(): void
    {
        foreach ([[false, false], [true, true]] as [$setting, $expected]) {
            $this->paymentWith('payping', [$this->answer(['paymentCode' => 'code-1'])], ['isReversible' => $setting])
                ->purchase(new Invoice()->amount(1000));

            $this->assertSame($expected, $this->sentJson()['isReversible'] ?? false);
        }
    }

    public function testItReversesAPayment(): void
    {
        $payment = $this->paid([
            'amount' => 1000,
            'paymentRefId' => 111,
            'code' => 'code-1',
            'reversedDate' => '2026-12-26T15:00:00',
        ]);

        $this->assertSame('111', $payment->reverse()->getReferenceId());
        $this->assertSame(['paymentRefId' => 111, 'paymentCode' => 'code-1'], $this->sentJson());
        $this->assertSame(30, $payment->reversalMinutes());
    }

    #[DataProvider('reversalErrors')]
    public function testAReversalSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paid(self::error($code), 400);

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalErrors(): array
    {
        return [
            // or it was reversed before
            'not reversible' => [134, self::PLAIN],
            'too late' => [135, self::PLAIN],
            'not paid' => [121, self::REFUSED],
            'being reversed' => [156, self::UNCLEAR],
            'an unknown code' => [999, self::PLAIN],
        ];
    }
}
