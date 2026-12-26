<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;

class PaystarServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'ref_num' => 'ref-1',
        'card_number' => '603799******1234',
        'hashed_card_number' => 'ABC',
        'tracking_code' => 'track-1',
    ];

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->paymentWith('paystar', [
            $this->answer(['status' => 1, 'data' => ['price' => 10000, 'card_number' => '603799******1234']]),
        ], [], self::CALLBACK)->amount(1000)->transactionId('ref-1')->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('track-1', $facts->referenceNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertTrue($facts->cardFromCallback);
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->paymentWith('paystar', [], [], self::CALLBACK)->transactionId('ref-2');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(int|string $code, string $kind): void
    {
        $payment = $this->paymentWith('paystar', [$this->answer(['status' => $code])], [], self::CALLBACK)
            ->transactionId('ref-1');

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'failed' => [-98, self::REFUSED],
            'not found' => [-5, self::REFUSED],
            'a system error' => [-99, self::UNCLEAR],
            'not verified' => [-9, self::PLAIN],
            'a wrong gateway id' => ['unauthenticated', self::PLAIN],
        ];
    }

    public function testAPaymentIsVerifiedOnce(): void
    {
        $payment = $this->paymentWith('paystar', [$this->answer(['status' => -6])], [], self::CALLBACK)
            ->transactionId('ref-1');

        $this->assertInstanceOf(
            PreviouslyVerifiedException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(string $state, PaymentStatus $expected): void
    {
        $inquiry = $this->paymentWith('paystar', [
            $this->answer(['status' => 1, 'data' => ['status' => $state, 'payment_amount' => 10000]]),
        ])->transactionId('ref-1')->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertSame(['ref_num' => 'ref-1'], $this->sentJson());
    }

    public static function states(): array
    {
        return [
            'waiting for the payer' => ['INIT', PaymentStatus::PENDING],
            'waiting for the verification' => ['VERIFY_PENDING', PaymentStatus::PAID],
            'paid' => ['SUCCEED', PaymentStatus::SETTLED],
            'reversed' => ['REVERSED', PaymentStatus::REFUNDED],
            'canceled by the payer' => ['CANCELED', PaymentStatus::FAILED],
            'not verified' => ['UNVERIFIED', PaymentStatus::UNKNOWN],
        ];
    }
}
