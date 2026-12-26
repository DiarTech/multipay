<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;

class NextpayServicesTest extends ServiceTestCase
{
    public function testVerifyTellsTheFactsOfThePaymentInRials(): void
    {
        $facts = $this->paymentWith('nextpay', [$this->answer([
            'code' => 0,
            'amount' => 1000,
            'card_holder' => '5022-29**-****-5020',
            'Shaparak_Ref_Id' => '141',
        ])])->amount(1000)->transactionId('trans-1')->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('141', $facts->referenceNumber);
        $this->assertSame('5022-29**-****-5020', $facts->cardNumber);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('nextpay', [$this->answer(['code' => $code])])->transactionId('trans-1');

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'refused by the payer or the bank' => [-2, self::REFUSED],
            'not found' => [-37, self::REFUSED],
            'waiting for the bank' => [-3, self::UNCLEAR],
            'a silent bank' => [-72, self::UNCLEAR],
            'done before' => [-49, self::PLAIN],
        ];
    }

    public function testAPaymentWithoutAReferenceNumberHasTheTransactionId(): void
    {
        $receipt = $this->paymentWith('nextpay', [$this->answer(['code' => 0, 'amount' => 1000])])
            ->amount(1000)
            ->transactionId('trans-1')
            ->verify();

        $this->assertSame('trans-1', $receipt->getReferenceId());
    }

    public function testItReversesAPaymentWithinTwentyMinutes(): void
    {
        $payment = $this->paymentWith('nextpay', [$this->answer(['code' => -90])])
            ->amount(1000)->transactionId('trans-1');

        $this->assertSame('trans-1', $payment->reverse()->getReferenceId());
        $this->assertSame(20, $payment->reversalMinutes());

        parse_str((string) $this->sent[0]['request']->getBody(), $fields);

        $this->assertSame('yes_money_back', $fields['refund_request']);
        $this->assertSame('trans-1', $fields['trans_id']);
        $this->assertSame('1000', $fields['amount']);
    }

    #[DataProvider('reversalCodes')]
    public function testAReversalSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('nextpay', [$this->answer(['code' => $code])])->transactionId('trans-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalCodes(): array
    {
        return [
            'it failed' => [-91, self::REFUSED],
            'canceled, or reversed before' => [-4, self::PLAIN],
            'not enough money' => [-93, self::REFUSED],
            'an error on the way' => [-92, self::UNCLEAR],
            // the code of a verification says nothing about a reversal
            'the code of a success' => [0, self::PLAIN],
        ];
    }
}
