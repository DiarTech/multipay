<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

/**
 * Gooyapay and Panapal, whose web services have the same document.
 */
class GooyapayServicesTest extends ServiceTestCase
{
    private const array DRIVERS = ['gooyapay', 'panapal'];

    private const array VERIFIED = [
        'Status' => 100,
        'RefID' => '333',
        'Amount' => 1000,
        'PaymentTime' => 1766730600,
        'MaskCardNumber' => '603799******1234',
    ];

    private function payment(string $driver, array|Response|\Throwable $answer): Payment
    {
        return $this->paymentWith(
            $driver,
            [is_array($answer) ? $this->answer($answer) : $answer],
            [],
            ['PaymentStatus' => 'OK', 'Authority' => 'authority-1']
        )->amount(1000)->transactionId('authority-1');
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        foreach (self::DRIVERS as $driver) {
            $facts = $this->payment($driver, self::VERIFIED)->verify()->getFacts();

            $this->assertSame(10000, $facts->amount);
            $this->assertSame('333', $facts->referenceNumber);
            $this->assertSame('603799******1234', $facts->cardNumber);
            $this->assertSame(1766730600, $facts->paidAt?->getTimestamp());
        }
    }

    public function testAPartOfATomanIsRoundedUpOnBothSides(): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, ['Amount' => 101] + self::VERIFIED)->amount(100.5);

            $this->assertSame('333', $payment->verify()->getReferenceId());
            $this->assertSame(101, $this->sentJson()['Amount']);
        }
    }

    public function testARepeatedPaymentOfAnotherAmountIsNoPaymentOfTheInvoice(): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, ['Status' => 101, 'Amount' => 1] + self::VERIFIED);

            $this->assertInstanceOf(
                AmountMismatchException::class,
                $this->assertFails(self::PLAIN, static fn () => $payment->verify())
            );
        }
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, ['Status' => 101] + self::VERIFIED);
            $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

            $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
            $this->assertSame('333', $exception->getReceipt()?->getReferenceId());

            $payment = $this->payment($driver, ['Status' => 101]);
            $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

            $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
            $this->assertNull($exception->getReceipt());
        }
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, ['Amount' => 900] + self::VERIFIED);

            $this->assertInstanceOf(
                AmountMismatchException::class,
                $this->assertFails(self::PLAIN, static fn () => $payment->verify())
            );
        }
    }

    #[DataProvider('verificationAnswers')]
    public function testVerifySortsTheAnswersOfTheGateway(array|Response|\Throwable $answer, string $kind): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, $answer);

            $this->assertFails($kind, static fn () => $payment->verify());
        }
    }

    public static function verificationAnswers(): array
    {
        return [
            'not paid' => [['Status' => -15], self::REFUSED],
            'not found' => [['Status' => '-12'], self::REFUSED],
            'paid, but the wallet failed' => [['Status' => -18], self::UNCLEAR],
            'the state is not known' => [['Status' => -19], self::UNCLEAR],
            'another amount' => [['Status' => -16], self::PLAIN],
            'a success without a reference' => [['Status' => 100], self::UNCLEAR],
            'an error page' => [new Response(502, [], '<html></html>'), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }

    #[DataProvider('purchaseAnswers')]
    public function testAPurchaseSortsTheAnswersOfTheGateway(array $answer, string $kind): void
    {
        foreach (self::DRIVERS as $driver) {
            $payment = $this->payment($driver, $answer);

            $this->assertFails($kind, static fn () => $payment->purchase());
        }
    }

    public static function purchaseAnswers(): array
    {
        return [
            'an unknown merchant' => [['Status' => -6], self::REFUSED],
            'no connection' => [['Status' => 102], self::UNCLEAR],
            'the transaction was not made' => [['Status' => -11], self::PLAIN],
            'a success without an authority' => [['Status' => 100], self::PLAIN],
        ];
    }
}
