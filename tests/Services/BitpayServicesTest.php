<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\IranCurrency;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

class BitpayServicesTest extends ServiceTestCase
{
    private const array VERIFIED = ['status' => 1, 'amount' => '10000', 'cardNum' => '603799******1234'];

    private function payment(array|string|\Throwable $answer, string $idGet = '55'): Payment
    {
        return $this->paymentWith(
            'bitpay',
            [$answer instanceof \Throwable ? $answer : $this->answer($answer)],
            ['currency' => IranCurrency::TOMAN],
            ['trans_id' => '777', 'id_get' => $idGet]
        )->amount(1000)->transactionId('55');
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment(self::VERIFIED)->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('603799******1234', $facts->cardNumber);
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        $payment = $this->payment(['status' => 11] + self::VERIFIED);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('777', $exception->getReceipt()?->getReferenceId());
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $payment = $this->paymentWith('bitpay', [
            $this->answer(['status' => 11] + self::VERIFIED),
        ], ['currency' => IranCurrency::TOMAN], ['trans_id' => '777', 'id_get' => '55'])->amount(1000);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment(['amount' => '9000'] + self::VERIFIED);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->payment(self::VERIFIED, '56');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('verificationAnswers')]
    public function testVerifySortsTheAnswersOfTheGateway(array|string|\Throwable $answer, string $kind): void
    {
        $payment = $this->payment($answer);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationAnswers(): array
    {
        return [
            'not successful' => [['status' => -4], self::REFUSED],
            'a wrong key' => [['status' => -1], self::PLAIN],
            'an empty answer' => ['', self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }

    #[DataProvider('purchaseAnswers')]
    public function testAPurchaseSortsTheAnswersOfTheGateway(string $answer, string $kind): void
    {
        $payment = $this->payment($answer);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseAnswers(): array
    {
        return [
            'too little' => ['-2', self::REFUSED],
            'no connection' => ['-5', self::UNCLEAR],
            'an unknown code' => ['-77', self::PLAIN],
            'an error page' => ['<html></html>', self::UNCLEAR],
        ];
    }
}
