<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Payment;

class SadadServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'ResCode' => '0',
        'token' => 'token-1',
        'PrimaryAccNo' => '603799******1234',
        'HashedCardNo' => 'ABC',
    ];

    private const array VERIFIED = [
        'ResCode' => 0,
        'Amount' => 10000,
        'Description' => 'ok',
        'RetrivalRefNo' => '333',
        'SystemTraceNo' => '444',
        'OrderId' => 55,
    ];

    private function payment(array $answer, array $settings = [], array $callback = self::CALLBACK): Payment
    {
        return $this->paymentWith(
            'sadad',
            [$this->answer($answer)],
            ['key' => 'MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0'] + $settings,
            $callback
        )->amount(1000);
    }

    #[DataProvider('purchaseCodes')]
    public function testAPurchaseSortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->payment($answer);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseCodes(): array
    {
        return [
            'an unknown merchant' => [['ResCode' => 3, 'Description' => 'no'], self::REFUSED],
            'a repeated order' => [['ResCode' => '1011'], self::REFUSED],
            'a system error' => [['ResCode' => 1006], self::UNCLEAR],
            'an unknown code' => [['ResCode' => 9999], self::PLAIN],
            'a success without a token' => [['ResCode' => 0], self::PLAIN],
        ];
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment(self::VERIFIED)->transactionId('token-1')->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('603799******1234', $facts->cardNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertTrue($facts->cardFromCallback);
    }

    public function testThePathOfTheVerificationIsASetting(): void
    {
        $this->payment(self::VERIFIED, ['verificationPath' => '/api/v0/Advice/Verify'])
            ->transactionId('token-1')
            ->verify();

        $this->assertSame('https://sadad.shaparak.ir/api/v0/Advice/Verify', $this->sentUrl());
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        $payment = $this->payment(['ResCode' => 100] + self::VERIFIED)->transactionId('token-1');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('444', $exception->getReceipt()?->getReferenceId());
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $payment = $this->payment(['ResCode' => 100] + self::VERIFIED);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    #[DataProvider('successCodes')]
    public function testAPaymentOfAnotherAmountIsNeverAccepted(int $code): void
    {
        $payment = $this->payment(['ResCode' => $code, 'Amount' => 9000] + self::VERIFIED)->transactionId('token-1');

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public static function successCodes(): array
    {
        return ['verified' => [0], 'verified before' => [100]];
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->payment(['ResCode' => $code])->transactionId('token-1');

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'given back' => [1105, self::REFUSED],
            'wrong parameters or no such payment' => [-1, self::PLAIN],
            'too late' => [101, self::PLAIN],
            'a system error' => [1068, self::UNCLEAR],
        ];
    }
}
