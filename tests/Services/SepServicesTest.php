<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;

class SepServicesTest extends ServiceTestCase
{
    private const array CALLBACK = ['Status' => '2', 'RefNum' => 'ref-1', 'Token' => 'token-1', 'ResNum' => '55'];

    private const array DETAIL = [
        'RRN' => '14226761817',
        'RefNum' => 'ref-1',
        'MaskedPan' => '621986****8080',
        'HashedPan' => 'ABC',
        'TerminalNumber' => 2001,
        'OrginalAmount' => 10000,
        'AffectiveAmount' => 10000,
        'StraceDate' => '2026-12-26 18:11:06',
        'StraceNo' => '100428',
    ];

    #[DataProvider('purchaseCodes')]
    public function testAPurchaseSortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('sep', [$this->answer($answer)])->amount(1000);

        $this->assertFails($kind, static fn () => $payment->purchase());
    }

    public static function purchaseCodes(): array
    {
        return [
            'wrong parameters' => [['status' => -1, 'errorCode' => '5'], self::REFUSED],
            'an unregistered server' => [['status' => -1, 'errorCode' => '8'], self::REFUSED],
            'an unknown code' => [['status' => -1, 'errorCode' => '77'], self::PLAIN],
            'no code' => [['status' => -1], self::PLAIN],
        ];
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->paymentWith('sep', [
            $this->answer(['ResultCode' => 0, 'TransactionDetail' => self::DETAIL]),
        ], [], self::CALLBACK)->amount(1000)->transactionId('token-1')->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('14226761817', $facts->referenceNumber);
        $this->assertSame('621986****8080', $facts->cardNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertFalse($facts->cardFromCallback);
        $this->assertSame('2026-12-26T18:11:06+03:30', $facts->paidAt?->toIso8601String());
    }

    public function testAPaymentOfAnotherAmountKeepsItsReceipt(): void
    {
        $payment = $this->paymentWith('sep', [
            $this->answer(['ResultCode' => 0, 'TransactionDetail' => ['AffectiveAmount' => 9000] + self::DETAIL]),
        ], [], self::CALLBACK)->amount(1000)->transactionId('token-1');

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame(-107, $exception->getCode());
        $this->assertSame('ref-1', $exception->getReceipt()->getReferenceId());
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('sep', [$this->answer($answer)], [], self::CALLBACK)
            ->amount(1000)
            ->transactionId('token-1');

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'not found' => [['ResultCode' => -2], self::REFUSED],
            'reversed' => [['ResultCode' => 5], self::REFUSED],
            'a repeated request' => [['ResultCode' => 2], self::UNCLEAR],
            'older than half an hour' => [['ResultCode' => -6], self::PLAIN],
            'an inactive terminal' => [['ResultCode' => -105], self::PLAIN],
            'no code' => [['Success' => true], self::UNCLEAR],
            'a success without an amount' => [['ResultCode' => 0], self::UNCLEAR],
        ];
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(int $code): void
    {
        $receipt = $this->paymentWith('sep', [
            $this->answer(['ResultCode' => $code, 'TransactionDetail' => self::DETAIL]),
        ], ['terminalId' => '2001'])->referenceId('ref-1')->reverse();

        $this->assertSame('ref-1', $receipt->getReferenceId());
        $this->assertSame(['RefNum' => 'ref-1', 'TerminalNumber' => '2001'], $this->sentJson());
        $this->assertStringEndsWith('/verifyTxnRandomSessionkey/ipg/ReverseTransaction', $this->sentUrl());
    }

    public static function reversals(): array
    {
        return ['reversed' => [0], 'reversed before' => [5]];
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('sep', [$this->answer(['ResultCode' => $code])])->referenceId('ref-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'not found' => [-2, self::REFUSED],
            'too late' => [-6, self::REFUSED],
            'a repeated request' => [2, self::UNCLEAR],
            'another server' => [-106, self::PLAIN],
        ];
    }
}
