<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;

class IrankishServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'responseCode' => '00',
        'token' => 'token-1',
        'retrievalReferenceNumber' => '123456789012',
        'systemTraceAuditNumber' => '000123',
        'maskedPan' => '603799******1234',
        'sha256OfPan' => 'ABC',
    ];

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->paymentWith('irankish', [$this->answer([
            'responseCode' => '00',
            'status' => true,
            'result' => ['responseCode' => '00', 'amount' => '10000'],
        ])], [], self::CALLBACK)->amount(1000)->transactionId('token-1')->verify();

        $facts = $receipt->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('123456789012', $facts->referenceNumber);
        $this->assertSame('603799******1234', $facts->cardNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertTrue($facts->cardFromCallback);
        $this->assertSame('000123', $receipt->getDetail('systemTraceAuditNumber'));
    }

    public function testVerifyRefusesTheTokenOfAnotherPurchase(): void
    {
        $payment = $this->paymentWith('irankish', [], [], self::CALLBACK);

        $this->assertFails(self::PLAIN, static fn () => $payment->transactionId('token-2')->verify());
        $this->assertSame([], $this->sent);
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->paymentWith('irankish', [$this->answer([
            'responseCode' => '00',
            'result' => ['responseCode' => '00', 'amount' => '9000'],
        ])], [], self::CALLBACK);

        $this->assertInstanceOf(AmountMismatchException::class, $this->assertFails(
            self::PLAIN,
            static fn () => $payment->amount(1000)->transactionId('token-1')->verify()
        ));
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('irankish', [$this->answer($answer)], [], self::CALLBACK);

        $this->assertFails($kind, static fn () => $payment->transactionId('token-1')->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'not found' => [['responseCode' => '25'], self::REFUSED],
            'reversed' => [['responseCode' => '02'], self::REFUSED],
            'not paid by the bank' => [['responseCode' => '00', 'result' => ['responseCode' => '51']], self::REFUSED],
            'a busy bank' => [['responseCode' => '91'], self::UNCLEAR],
            'an unknown code' => [['responseCode' => '777'], self::PLAIN],
            'a contradiction' => [['responseCode' => '00', 'status' => false], self::PLAIN],
        ];
    }

    #[DataProvider('transactions')]
    public function testAnInquiryTellsTheStateOfThePayment(array $transaction, PaymentStatus $expected): void
    {
        $inquiry = $this->paymentWith('irankish', [$this->answer([
            'responseCode' => '00',
            'result' => $transaction,
        ])])->transactionId('token-1')->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame('token-1', $this->sentJson()['tokenIdentity']);
        $this->assertSame(2, $this->sentJson()['findOption']);
    }

    public static function transactions(): array
    {
        return [
            'paid' => [['responseCode' => '00', 'isVerified' => false, 'isReversed' => false], PaymentStatus::PAID],
            'verified' => [['responseCode' => '00', 'isVerified' => true], PaymentStatus::SETTLED],
            'reversed' => [
                ['responseCode' => '00', 'isVerified' => true, 'isReversed' => true],
                PaymentStatus::REFUNDED,
            ],
            'refused' => [['responseCode' => '51'], PaymentStatus::FAILED],
            'a busy bank' => [['responseCode' => '91'], PaymentStatus::UNKNOWN],
            'the paid one of two attempts' => [
                [['responseCode' => '51'], ['responseCode' => '00', 'isVerified' => true]],
                PaymentStatus::SETTLED,
            ],
        ];
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(array $answer): void
    {
        $receipt = $this->paymentWith('irankish', [$this->answer($answer)])
            ->transactionId('token-1')
            ->referenceId('123456789012')
            ->detail('systemTraceAuditNumber', '000123')
            ->reverse();

        $this->assertSame('123456789012', $receipt->getReferenceId());
        $this->assertStringEndsWith('/api/v3/confirmation/reversePurchase', $this->sentUrl());
        $this->assertSame('000123', $this->sentJson()['systemTraceAuditNumber']);
    }

    public static function reversals(): array
    {
        return [
            'reversed' => [['responseCode' => '00', 'result' => ['responseCode' => '00']]],
            'reversed before' => [['responseCode' => '02']],
        ];
    }

    #[DataProvider('failedReversals')]
    public function testAReversalSortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->paymentWith('irankish', [$this->answer(['responseCode' => $code])])
            ->transactionId('token-1')
            ->referenceId('123456789012')
            ->detail('systemTraceAuditNumber', '000123');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function failedReversals(): array
    {
        return [
            'not allowed' => ['57', self::REFUSED],
            'out of order' => ['96', self::UNCLEAR],
            'an unknown code' => ['777', self::PLAIN],
        ];
    }

    public function testAReversalWithAContradictionIsNotDone(): void
    {
        $payment = $this->paymentWith('irankish', [
            $this->answer(['responseCode' => '00', 'status' => false]),
        ])->transactionId('token-1')->referenceId('333')->detail('systemTraceAuditNumber', '444');

        $this->assertFails(self::PLAIN, static fn () => $payment->reverse());
    }

    public function testAReversalNeedsTheTraceNumber(): void
    {
        $payment = $this->paymentWith('irankish', [])->transactionId('token-1')->referenceId('1');

        $this->assertFails(self::PLAIN, static fn () => $payment->reverse());
        $this->assertNull($payment->reversalMinutes());
    }
}
