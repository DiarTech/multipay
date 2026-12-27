<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\IranCurrency;
use Shetabit\Multipay\Invoice;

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
            'not found' => [-37, self::PLAIN],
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
            'not enough money' => [-93, self::PLAIN],
            'an error on the way' => [-92, self::UNCLEAR],
            // the code of a verification says nothing about a reversal
            'the code of a success' => [0, self::PLAIN],
        ];
    }

    public function testVerifySendsTheOrderIdOfThePurchaseAndNotTheOneOfTheBrowser(): void
    {
        $answers = [
            $this->answer(['code' => -1, 'trans_id' => 'trans-1']),
            $this->answer(['code' => 0, 'amount' => 1000, 'order_id' => '1234']),
        ];
        $payment = $this->paymentWith('nextpay', $answers, [], ['order_id' => 'another', 'trans_id' => 'trans-1']);

        $payment->purchase(new Invoice()->uuid('1234')->amount(1000));
        $payment->verify();

        parse_str((string) $this->sent[1]['request']->getBody(), $form);

        $this->assertSame('1234', $form['order_id']);
    }

    public function testAReversalComparesTheAnswerWithTheOrder(): void
    {
        $answers = [
            [['code' => true, 'order_id' => '1234'], self::PLAIN],
            [['code' => -90, 'order_id' => '99'], self::PLAIN],
            [['code' => -90], self::UNCLEAR],
        ];

        foreach ($answers as [$answer, $kind]) {
            $payment = $this->paymentWith('nextpay', [$this->answer($answer)])
                ->detail('purchaseOrderId', '1234')
                ->amount(1000)
                ->transactionId('trans-1');

            $this->assertFails($kind, static fn () => $payment->reverse());
        }
    }

    public function testTheGatewayGetsAndTellsWholeTomans(): void
    {
        $payment = $this->paymentWith('nextpay', [
            $this->answer(['code' => -1, 'trans_id' => 'trans-1']),
            $this->answer(['code' => 0, 'amount' => 1001, 'order_id' => '1234']),
        ], ['currency' => IranCurrency::RIAL]);

        $payment->purchase(new Invoice()->uuid('1234')->amount(10005));

        $this->assertSame(10010, $payment->verify()->getFacts()->amount);

        foreach ([0, 1] as $index) {
            parse_str((string) $this->sent[$index]['request']->getBody(), $form);

            $this->assertSame('1001', $form['amount']);
        }
    }

    public function testANumberThatIsWholeButForItsNoiseIsNotRoundedUp(): void
    {
        $answer = ['code' => -1, 'trans_id' => 'trans-1', 'paymentCode' => 'code-1'];
        $answer += ['Status' => 100, 'Authority' => 'authority-1'];

        foreach (['nextpay', 'payping', 'gooyapay', 'panapal'] as $driver) {
            foreach ([[700000 * 1.1, 77000], [700001 * 1.1, 77001]] as [$amount, $sent]) {
                $payment = $this->paymentWith($driver, [$this->answer($answer)], ['currency' => IranCurrency::RIAL]);
                $payment->purchase(new Invoice()->uuid('1234')->amount($amount));

                parse_str((string) $this->sent[0]['request']->getBody(), $form);
                $fields = array_change_key_case($driver === 'nextpay' ? $form : $this->sentJson());

                $this->assertSame($sent, (int) $fields['amount'], $driver);
                $this->assertStringNotContainsString('.', (string) $fields['amount'], $driver);
            }
        }
    }

    #[DataProvider('answersToCompare')]
    public function testVerifyComparesTheAnswerWithTheOrder(array $answer, string $kind): void
    {
        $payment = $this->paymentWith('nextpay', [$this->answer($answer)], [], ['trans_id' => 'trans-1'])
            ->detail('purchaseOrderId', '1234')
            ->amount(1000);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function answersToCompare(): array
    {
        return [
            'another order' => [['code' => 0, 'amount' => 1000, 'order_id' => '99'], self::PLAIN],
            'another amount' => [['code' => 0, 'amount' => 10, 'order_id' => '1234'], self::PLAIN],
            'no amount' => [['code' => 0, 'order_id' => '1234'], self::UNCLEAR],
            'no order' => [['code' => 0, 'amount' => 1000], self::UNCLEAR],
            'less than nothing' => [['code' => 0, 'amount' => -1000, 'order_id' => '1234'], self::UNCLEAR],
            'no code' => [['code' => false, 'amount' => 1000, 'order_id' => '1234'], self::PLAIN],
        ];
    }
}
