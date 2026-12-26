<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;

class PnaServicesTest extends ServiceTestCase
{
    private const array CONFIRMED = [
        'Status' => 0,
        'CardNumberMasked' => '627412******2424',
        'RRN' => 713460789,
        'Token' => 41,
    ];

    #[DataProvider('purchaseCodes')]
    public function testAPurchaseSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('pna', [$this->answer(['Status' => $code, 'Message' => 'no'])])->amount(1000);

        $this->assertSame('no', $this->assertFails($kind, static fn () => $payment->purchase())->getMessage());
    }

    public static function purchaseCodes(): array
    {
        return [
            'another server' => [-127, self::REFUSED],
            'a wrong amount' => [13, self::REFUSED],
            'the gateway failed' => [96, self::UNCLEAR],
            'an unknown code' => [-9999, self::PLAIN],
        ];
    }

    public function testTheNamesOfTheFieldsMayBeTheOnesOfTheGuide(): void
    {
        $payment = $this->paymentWith('pna', [$this->answer(['Status' => '0', 'Token' => 41])]);

        $this->assertSame(41, $this->purchasedId($payment->amount(1000)));

        $receipt = $this->paymentWith('pna', [$this->answer(self::CONFIRMED)])->transactionId(41)->verify();

        $this->assertSame('713460789', $receipt->getReferenceId());
        $this->assertSame('713460789', $receipt->getFacts()->referenceNumber);
        $this->assertSame('627412******2424', $receipt->getFacts()->cardNumber);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('pna', [$this->answer($answer)])->transactionId(41);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'canceled by the payer' => [['Status' => -138], self::REFUSED],
            'not enough money' => [['Status' => 51], self::REFUSED],
            'reversed' => [['Status' => -1551], self::REFUSED],
            'in progress' => [['Status' => 9], self::UNCLEAR],
            'the bank is out of order' => [['Status' => 91], self::UNCLEAR],
            'a success without a reference' => [['Status' => 0, 'RRN' => 0], self::UNCLEAR],
            'an unknown code' => [['Status' => -9999], self::PLAIN],
        ];
    }

    public function testAPaymentThatWasConfirmedBeforeHasItsReceipt(): void
    {
        $payment = $this->paymentWith('pna', [$this->answer(['Status' => 2508] + self::CONFIRMED)])->transactionId(41);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('713460789', $exception->getReceipt()?->getReferenceId());
    }

    #[DataProvider('repeated')]
    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(int $status): void
    {
        $payment = $this->paymentWith('pna', [
            $this->answer(['Status' => $status] + self::CONFIRMED),
        ], [], ['Token' => '42']);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    public static function repeated(): array
    {
        return ['confirmed before' => [2508], 'confirmed' => [2]];
    }

    public function testAConfirmedPaymentOfTheInvoiceIsVerified(): void
    {
        $receipt = $this->paymentWith('pna', [$this->answer(['Status' => 2] + self::CONFIRMED)])
            ->transactionId(41)
            ->verify();

        $this->assertSame('713460789', $receipt->getReferenceId());
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(int $status, PaymentStatus $expected): void
    {
        $inquiry = $this->paymentWith('pna', [
            $this->answer(['status' => $status, 'amount' => 10000, 'rrn' => 333, 'cardNumber' => '627412******2424']),
        ], ['CorporationPin' => 'pin'])->transactionId(41)->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertSame('333', $inquiry->getFacts()->referenceNumber);
        $this->assertSame(['CorporationPin' => 'pin', 'Token' => '41'], $this->sentJson());
    }

    public static function states(): array
    {
        return [
            'paid' => [0, PaymentStatus::PAID],
            'confirmed' => [2, PaymentStatus::SETTLED],
            'reversed' => [-1551, PaymentStatus::REFUNDED],
            'in progress' => [9, PaymentStatus::PENDING],
            'canceled by the payer' => [-138, PaymentStatus::FAILED],
            'not found' => [-1, PaymentStatus::UNKNOWN],
        ];
    }

    public function testAnInquiryOfAGatewayOutOfOrderIsUnclear(): void
    {
        $payment = $this->paymentWith('pna', [$this->answer(['status' => 96])])->transactionId(41);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->inquiry());
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(int $status): void
    {
        $receipt = $this->paymentWith('pna', [$this->answer(['Status' => $status])], ['CorporationPin' => 'pin'])
            ->transactionId(41)
            ->referenceId(333)
            ->reverse();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame(['CorporationPin' => 'pin', 'Token' => '41'], $this->sentJson());
        $this->assertStringEndsWith('/Payment/Reverse', $this->sentUrl());
    }

    public static function reversals(): array
    {
        return ['reversed' => [0], 'reversed before' => [-1551]];
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheCodesOfTheGateway(int $status, string $kind): void
    {
        $payment = $this->paymentWith('pna', [$this->answer(['Status' => $status])])->transactionId(41);

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'not eligible' => [-1552, self::REFUSED],
            // or it was reversed before
            'another day' => [77, self::PLAIN],
            'on its way' => [-1507, self::UNCLEAR],
            'the gateway failed' => [96, self::UNCLEAR],
            'an unknown code' => [-9999, self::PLAIN],
        ];
    }
}
