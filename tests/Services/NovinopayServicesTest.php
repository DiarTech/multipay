<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Receipt;

class NovinopayServicesTest extends ServiceTestCase
{
    private const array DATA = [
        'ref_id' => '333',
        'authority' => 'authority-1',
        'card_pan' => '504172******0613',
        'amount' => 10000,
        'payment_time' => 1798296066,
    ];

    #[DataProvider('purchaseCodes')]
    public function testAPurchaseSortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->paymentWith('novinopay', [$this->answer(['status' => $code])])->amount(1000);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseCodes(): array
    {
        return [
            'a wrong amount' => ['-104', self::REFUSED],
            'a system error' => ['-108', self::UNCLEAR],
            'an unknown code' => ['-999', self::PLAIN],
        ];
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->paymentWith('novinopay', [$this->answer(['status' => '100', 'data' => self::DATA])])
            ->amount(1000)
            ->transactionId('authority-1')
            ->verify()
            ->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('504172******0613', $facts->cardNumber);
        $this->assertSame(1798296066, $facts->paidAt?->getTimestamp());
    }

    public function testAPaymentOfAnotherAmountKeepsItsReceipt(): void
    {
        $payment = $this->paymentWith('novinopay', [
            $this->answer(['status' => '100', 'data' => ['amount' => 9000] + self::DATA]),
        ])->amount(1000)->transactionId('authority-1');

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('amounts')]
    public function testTheAmountIsComparedHoweverItIsRounded(string $status, int|float $amount, string $class): void
    {
        $payment = $this->paymentWith('novinopay', [
            $this->answer(['status' => $status, 'data' => self::DATA]),
        ])->amount($amount)->transactionId('authority-1');

        try {
            $this->assertInstanceOf($class, $payment->verify());
        } catch (InvalidPaymentException $exception) {
            $this->assertSame($class, $exception::class);
        }
    }

    public static function amounts(): array
    {
        return [
            'a part of a rial' => ['100', 1000.05, Receipt::class],
            'a rial more' => ['100', 1000.1, AmountMismatchException::class],
            'repeated' => ['101', 1000, PreviouslyVerifiedException::class],
            'repeated, of another amount' => ['101', 2000, AmountMismatchException::class],
        ];
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        $payment = $this->paymentWith('novinopay', [$this->answer(['status' => '101', 'data' => self::DATA])])
            ->transactionId('authority-1');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('333', $exception->getReceipt()?->getReferenceId());
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $payment = $this->paymentWith('novinopay', [
            $this->answer(['status' => '101', 'data' => self::DATA]),
        ], [], ['PaymentStatus' => 'OK', 'Authority' => 'authority-2'])->amount(1000);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('novinopay', [$this->answer($answer)])->transactionId('authority-1');

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'failed' => [['status' => '-112'], self::REFUSED],
            'given back' => [['status' => '-114'], self::REFUSED],
            'refused by the bank' => [['status' => '-116'], self::REFUSED],
            'a system error' => [['status' => '-108'], self::UNCLEAR],
            'waiting for the payer' => [['status' => '-111'], self::PLAIN],
            'another amount' => [['status' => '-110'], self::PLAIN],
            'a success without a reference' => [['status' => '100'], self::UNCLEAR],
        ];
    }
}
