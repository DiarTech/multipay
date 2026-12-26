<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

class PasargadServicesTest extends ServiceTestCase
{
    private const array TOKEN = ['resultCode' => 0, 'token' => 'token'];

    private const array DETAILS = [
        'status' => 0,
        'amount' => 10000,
        'url' => 'url-1',
        'transactionId' => 'transaction-1',
        'trackId' => '444',
        'referenceNumber' => '333',
        'cardNumber' => '502229******1234',
        'requestDate' => '2026-12-26 18:11:06',
    ];

    /**
     * @param list<array<string, mixed>> $answers without the ones of the logins
     */
    private function payment(array $answers, array $settings = []): Payment
    {
        $queue = [];

        foreach ($answers as $answer) {
            array_push($queue, $this->answer(self::TOKEN), $this->answer($answer));
        }

        return $this->paymentWith('pasargad', $queue, $settings, ['invoiceId' => '55'])
            ->amount(1000)
            ->transactionId('55');
    }

    private static function inquired(array $details = []): array
    {
        return ['resultCode' => 0, 'data' => $details + self::DETAILS];
    }

    private function assertAsked(string $service, int $index): void
    {
        $this->assertStringEndsWith('/api/payment/'.$service, $this->sentUrl($index));
    }

    public function testVerifyConfirmsThePaymentAndTellsItsFacts(): void
    {
        $receipt = $this->payment([
            self::inquired(),
            ['resultCode' => 0, 'data' => ['maskedCardNumber' => '502229******1234', 'hashedCardNumber' => 'ABC']],
        ])->verify();

        $this->assertAsked('confirm-transactions', 3);
        $this->assertSame(['invoice' => '55', 'urlId' => 'url-1'], $this->sentJson(3));
        $this->assertSame('url-1', $receipt->getDetail('urlId'));
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertSame('333', $receipt->getFacts()->referenceNumber);
        $this->assertSame('502229******1234', $receipt->getFacts()->cardNumber);
        $this->assertSame('ABC', $receipt->getFacts()->cardHash);
    }

    public function testAConfirmationWithoutDataKeepsThePayment(): void
    {
        $receipt = $this->payment([self::inquired(), ['resultCode' => 0]])->verify();

        $this->assertSame('transaction-1', $receipt->getReferenceId());
        $this->assertSame(10000, $receipt->getFacts()->amount);
    }

    public function testTheConfirmationCanBeLeftToTheApplication(): void
    {
        $this->payment([self::inquired(), ['resultCode' => 0]], ['autoSettle' => false])->verify();

        $this->assertAsked('verify-payment', 3);
    }

    public function testAPaymentThatIsVerifiedAlreadyIsStillConfirmed(): void
    {
        $this->payment([self::inquired(['status' => 13034]), ['resultCode' => 0]])->verify();

        $this->assertAsked('confirm-transactions', 3);
    }

    #[DataProvider('repeatedVerifications')]
    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(array $answers): void
    {
        $payment = $this->payment($answers);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame(10000, $exception->getReceipt()?->getFacts()->amount);
    }

    public static function repeatedVerifications(): array
    {
        return [
            'told by the inquiry' => [[self::inquired(['status' => 13029])]],
            'told by the confirmation' => [[self::inquired(), ['resultCode' => 13029]]],
            'settled, told by the confirmation' => [[self::inquired(), ['resultCode' => 13046]]],
        ];
    }

    public function testAVerifiedPaymentWaitsForTheConfirmationOfTheApplication(): void
    {
        $payment = $this->payment([self::inquired(['status' => 13034])], ['autoSettle' => false]);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame(13034, $exception->getCode());
        $this->assertNotNull($exception->getReceipt());
        $this->assertCount(2, $this->sent);
    }

    #[DataProvider('otherAmounts')]
    public function testAnotherAmountHasItsReceiptOnceItsMoneyIsTaken(int $state, bool $isTaken): void
    {
        $payment = $this->payment([self::inquired(['status' => $state, 'amount' => 9000])]);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertSame($isTaken, $exception instanceof AmountMismatchException);
        $this->assertCount(2, $this->sent, 'nothing is confirmed');

        if ($exception instanceof AmountMismatchException) {
            $this->assertSame(9000, $exception->getReceipt()->getFacts()->amount);
        }
    }

    public static function otherAmounts(): array
    {
        return ['paid' => [0, false], 'verified' => [13034, true], 'confirmed' => [13029, true]];
    }

    #[DataProvider('states')]
    public function testVerifySortsTheStateOfThePayment(int $state, string $kind): void
    {
        $payment = $this->payment([self::inquired(['status' => $state])]);

        $this->assertFails($kind, static fn () => $payment->verify());
        $this->assertCount(2, $this->sent, 'nothing is confirmed');
    }

    public static function states(): array
    {
        return [
            'failed' => [13025, self::REFUSED],
            'reversed' => [13033, self::REFUSED],
            'unknown' => [2, self::UNCLEAR],
            'an unknown state' => [99999, self::PLAIN],
        ];
    }

    #[DataProvider('confirmationCodes')]
    public function testVerifySortsTheCodesOfTheConfirmation(int $code, string $kind): void
    {
        $payment = $this->payment([self::inquired(), ['resultCode' => $code]]);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function confirmationCodes(): array
    {
        return [
            'not paid' => [13030, self::REFUSED],
            'the gateway failed' => [500, self::UNCLEAR],
            'too late' => [13075, self::PLAIN],
        ];
    }

    #[DataProvider('settlements')]
    public function testItConfirmsAVerifiedPayment(int $code): void
    {
        $receipt = $this->payment([['resultCode' => $code]])
            ->referenceId('transaction-1')
            ->detail('urlId', 'url-1')
            ->settle();

        $this->assertAsked('confirm-transactions', 1);
        $this->assertSame(['invoice' => '55', 'urlId' => 'url-1'], $this->sentJson(1));
        $this->assertSame('transaction-1', $receipt->getReferenceId());
    }

    public static function settlements(): array
    {
        return ['confirmed' => [0], 'confirmed before' => [13029], 'settled before' => [13046]];
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(int $code): void
    {
        $this->payment([['resultCode' => $code]])->detail('urlId', 'url-1')->reverse();

        $this->assertAsked('reverse-transactions', 1);
        $this->assertSame(['invoice' => '55', 'urlId' => 'url-1'], $this->sentJson(1));
    }

    public static function reversals(): array
    {
        return ['reversed' => [0], 'reversed before' => [13033]];
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->payment([['resultCode' => $code]])->detail('urlId', 'url-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'confirmed' => [13029, self::REFUSED],
            // or it was reversed before
            'canceled before' => [13021, self::PLAIN],
            'too late' => [13076, self::PLAIN],
            'the gateway failed' => [500, self::UNCLEAR],
            'an unknown code' => [99999, self::PLAIN],
        ];
    }

    public function testAnOperationNeedsTheUrlIdOfThePayment(): void
    {
        $payment = $this->payment([]);

        $this->assertFails(self::PLAIN, static fn () => $payment->reverse());
        $this->assertFails(self::PLAIN, static fn () => $payment->settle());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('inquiries')]
    public function testAnInquiryTellsTheStateOfThePayment(int $state, PaymentStatus $expected): void
    {
        $inquiry = $this->payment([self::inquired(['status' => $state])])->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertSame(['invoiceId' => '55'], $this->sentJson(1));
    }

    public static function inquiries(): array
    {
        return [
            'paid' => [0, PaymentStatus::PAID],
            'verified' => [13034, PaymentStatus::VERIFIED],
            'confirmed' => [13029, PaymentStatus::SETTLED],
            'reversed' => [13033, PaymentStatus::REFUNDED],
            'failed' => [13025, PaymentStatus::FAILED],
            'unknown' => [2, PaymentStatus::UNKNOWN],
        ];
    }
}
