<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;

class SepehrServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'respcode' => '0',
        'digitalreceipt' => 'receipt-1',
        'rrn' => '333',
        'tracenumber' => '444',
        'cardnumber' => '603799******1234',
    ];

    public function testAPurchaseTakesTheTokenByBothOfItsNames(): void
    {
        foreach (['Accesstoken', 'AccessToken'] as $name) {
            $payment = $this->paymentWith('sepehr', [$this->answer(['Status' => 0, $name => 'token-1'])]);

            $this->assertSame('token-1', $this->purchasedId($payment->amount(1000)));
        }
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->paymentWith('sepehr', [
            $this->answer(['Status' => 'Ok', 'ReturnId' => '10000']),
        ], [], self::CALLBACK)->amount(1000)->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('receipt-1', $receipt->getDetail('digitalreceipt'));
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertSame('333', $receipt->getFacts()->referenceNumber);
        $this->assertTrue($receipt->getFacts()->cardFromCallback);
    }

    public function testAReceiptWithoutAReferenceNumberHasTheDigitalReceipt(): void
    {
        foreach ([null, '', ['333']] as $number) {
            $receipt = $this->paymentWith('sepehr', [
                $this->answer(['Status' => 'Ok', 'ReturnId' => '10000']),
            ], [], ['rrn' => $number] + self::CALLBACK)->amount(1000)->verify();

            $this->assertSame('receipt-1', $receipt->getReferenceId());
            $this->assertNull($receipt->getFacts()->referenceNumber);
        }
    }

    #[DataProvider('oddCallbacks')]
    public function testAnOddCallbackIsNotAskedAbout(array $callback): void
    {
        $payment = $this->paymentWith('sepehr', [], [], $callback + self::CALLBACK)->amount(1000);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public static function oddCallbacks(): array
    {
        return [
            'a list as the code' => [['respcode' => ['0']]],
            'no digital receipt' => [['digitalreceipt' => null]],
            'a list as the digital receipt' => [['digitalreceipt' => ['receipt-1']]],
        ];
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        $payment = $this->paymentWith('sepehr', [
            $this->answer(['Status' => 'Duplicate', 'ReturnId' => '10000']),
        ], [], self::CALLBACK)->amount(1000)->transactionId('token-1');

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame(10000, $exception->getReceipt()?->getFacts()->amount);
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $payment = $this->paymentWith('sepehr', [
            $this->answer(['Status' => 'Duplicate', 'ReturnId' => '10000']),
        ], [], self::CALLBACK)->amount(1000);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    #[DataProvider('successes')]
    public function testAPaymentOfAnotherAmountIsNeverAccepted(string $status): void
    {
        $payment = $this->paymentWith('sepehr', [
            $this->answer(['Status' => $status, 'ReturnId' => '9000']),
        ], [], self::CALLBACK)->amount(1000);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public static function successes(): array
    {
        return ['verified' => ['Ok'], 'verified before' => ['Duplicate']];
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->paymentWith('sepehr', [
            $this->answer(['Status' => 'NOK', 'ReturnId' => $code]),
        ], [], self::CALLBACK)->amount(1000);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'not found' => ['-1', self::PLAIN],
            'reversed' => ['-3', self::REFUSED],
            'a general error' => ['-4', self::UNCLEAR],
            'another server' => ['-2', self::PLAIN],
            'not possible' => ['-5', self::PLAIN],
        ];
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(array $answer): void
    {
        $receipt = $this->paymentWith('sepehr', [$this->answer($answer)], ['terminalId' => '55'])
            ->referenceId('333')
            ->detail('digitalreceipt', 'receipt-1')
            ->reverse();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertStringEndsWith('/PeymentApi/Rollback', $this->sentUrl());
        $this->assertStringContainsString('receipt-1', (string) $this->sent[0]['request']->getBody());
    }

    public static function reversals(): array
    {
        return [
            'reversed' => [['Status' => 'Ok', 'ReturnId' => '10000']],
            'asked twice' => [['Status' => 'Duplicate', 'ReturnId' => '10000']],
            'reversed before' => [['Status' => 'NOK', 'ReturnId' => '-3']],
        ];
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->paymentWith('sepehr', [$this->answer(['Status' => 'NOK', 'ReturnId' => $code])])
            ->detail('digitalreceipt', 'receipt-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'not found' => ['-1', self::REFUSED],
            'not possible' => ['-5', self::PLAIN],
            'a general error' => ['-4', self::UNCLEAR],
            'another server' => ['-6', self::PLAIN],
        ];
    }

    public function testAReversalNeedsTheReceiptOfTheGateway(): void
    {
        $payment = $this->paymentWith('sepehr', [])->referenceId('333');

        $this->assertFails(self::PLAIN, static fn () => $payment->reverse());
        $this->assertSame([], $this->sent);
    }
}
