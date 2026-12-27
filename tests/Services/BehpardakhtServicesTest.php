<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\RequestInterface;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Drivers\Behpardakht\Behpardakht;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\SettlementFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class BehpardakhtServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'ResCode' => '0',
        'RefId' => 'ref-1',
        'SaleOrderId' => '55',
        'SaleReferenceId' => '5142510',
        'CardHolderPan' => '610433****1234',
        'CardHolderInfo' => 'ABC',
    ];

    private const array SALE = ['terminalId', 'userName', 'userPassword', 'orderId', 'saleOrderId', 'saleReferenceId'];

    /**
     * @param list<string|\Throwable> $codes what the gateway answers its methods with
     */
    private function payment(array $codes, array $settings = [], array $callback = self::CALLBACK): Payment
    {
        $operations = ['bpPayRequest' => [['terminalId', 'amount', 'orderId'], ['return']]];

        foreach (['Verify', 'Settle', 'Inquiry', 'Reversal'] as $name) {
            $operations["bp{$name}Request"] = [self::SALE, ['return']];
        }

        $operations['bpRefundRequest'] = [[...self::SALE, 'refundAmount'], ['return']];

        // both urls are the ones of the same service
        $wsdl = 'https://bpm.shaparak.ir'.Behpardakht::PURCHASE_URL;

        return $this->paymentWith(
            'behpardakht',
            array_map(static fn (string|\Throwable $code): \Closure|\Throwable => is_string($code)
                ? static fn (RequestInterface $request): Response => new Response(200, [], Wsdl::answer(
                    trim($request->getHeaderLine('SOAPAction'), '"'),
                    ['return' => $code]
                ))
                : $code, $codes),
            ['http' => ['wsdl' => [$wsdl => Wsdl::wrapped('https://bpm.test', $operations)]]] + $settings,
            $callback
        );
    }

    private function paid(Payment $payment): Payment
    {
        return $payment->referenceId('5142510')->detail('SaleOrderId', '55');
    }

    /**
     * @return list<string> the methods the driver called
     */
    private function calls(): array
    {
        return array_map(static function (array $sent): string {
            preg_match('/bp(\w+)Request/', $sent['request']->getHeaderLine('SOAPAction'), $match);

            return $match[1] ?? '';
        }, $this->sent);
    }

    private function noAnswer(): ConnectException
    {
        return new ConnectException('Timed out', new HttpRequest('POST', 'https://bpm.test'));
    }

    public function testAPurchaseKeepsItsOrderId(): void
    {
        $invoice = new Invoice()->uuid(55)->amount(1000);

        $this->payment(['0,ref-1'])->purchase($invoice);

        $this->assertSame('ref-1', $invoice->getTransactionId());
        $this->assertSame(55, $invoice->getDetail('SaleOrderId'));
    }

    public function testAPurchaseThatIsNotAcceptedIsRefused(): void
    {
        $payment = $this->payment(['25']);

        $this->assertFails(self::REFUSED, static fn () => $payment->purchase(new Invoice()->amount(1000)));
    }

    public function testVerifySettlesThePayment(): void
    {
        $receipt = $this->payment(['0', '0'])->amount(1000)->transactionId('ref-1')->verify();

        $this->assertSame(['Verify', 'Settle'], $this->calls());
        $this->assertSame('5142510', $receipt->getReferenceId());
        $this->assertSame('55', $receipt->getDetail('SaleOrderId'));
        $this->assertSame('610433****1234', $receipt->getFacts()->cardNumber);
        $this->assertTrue($receipt->getFacts()->cardFromCallback);
    }

    public function testTheSettlementCanBeLeftToTheApplication(): void
    {
        $payment = $this->payment(['0', '0'], ['autoSettle' => false])->transactionId('ref-1');

        $payment->verify();
        $this->assertSame(['Verify'], $this->calls());

        $this->paid($payment)->settle();
        $this->assertSame(['Verify', 'Settle'], $this->calls());
    }

    #[DataProvider('foreignCallbacks')]
    public function testVerifyRefusesTheCallbackOfAnotherPurchase(array $callback): void
    {
        $payment = $this->payment([], [], $callback + self::CALLBACK)
            ->transactionId('ref-1')
            ->detail('SaleOrderId', '55');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public static function foreignCallbacks(): array
    {
        return [
            'another reference' => [['RefId' => 'ref-2']],
            'another order' => [['SaleOrderId' => '56']],
        ];
    }

    public function testAPaymentThatWasVerifiedBeforeIsStillSettled(): void
    {
        $payment = $this->payment(['43', '45'])->transactionId('ref-1');

        $this->assertInstanceOf(
            PreviouslyVerifiedException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
        $this->assertSame(['Verify', 'Settle'], $this->calls());
    }

    #[DataProvider('repeatedVerifications')]
    public function testAPaymentThatWasAcceptedBeforeIsNeverGivenBack(array $codes, string $class, array $calls): void
    {
        $payment = $this->payment($codes)->transactionId('ref-1')->detail('SaleOrderId', '55');

        try {
            $payment->verify();
            $this->fail('The verification did not fail.');
        } catch (PreviouslyVerifiedException|SettlementFailedException $exception) {
            $this->assertInstanceOf($class, $exception);
            $this->assertSame('5142510', $exception->getReceipt()?->getReferenceId());
            $this->assertSame($exception->getCode(), (int) $exception->getGatewayCode());
        }

        $this->assertSame($calls, $this->calls());
    }

    public static function repeatedVerifications(): array
    {
        $both = ['Verify', 'Settle'];

        return [
            'settled before' => [['45'], PreviouslyVerifiedException::class, ['Verify']],
            'settled now' => [['43', '0'], PreviouslyVerifiedException::class, $both],
            'not settled' => [['43', '61'], SettlementFailedException::class, $both],
            'another server' => [['43', '421'], SettlementFailedException::class, $both],
        ];
    }

    public function testAReceiptTellsWhetherItIsOfTheOrder(): void
    {
        $payment = $this->payment(['0', '0'])->transactionId('ref-1');
        $this->assertFalse($payment->verify()->getDetail('orderChecked'));

        $payment = $this->payment(['0', '0'])->transactionId('ref-1')->detail('SaleOrderId', '55');
        $this->assertTrue($payment->verify()->getDetail('orderChecked'));

        // it may be the payment of another order, so there is no receipt to take for this one
        $payment = $this->payment(['43', '45'])->transactionId('ref-1');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    public function testVerifyNeedsTheReferenceOfThePayment(): void
    {
        $payment = $this->payment([], [], array_diff_key(self::CALLBACK, ['SaleReferenceId' => '']));

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('failedVerifications')]
    public function testVerifySortsTheCodesOfTheGateway(array $codes, string $kind, array $calls): void
    {
        $payment = $this->payment($codes)->transactionId('ref-1');

        $this->assertFails($kind, static fn () => $payment->verify());
        $this->assertSame($calls, $this->calls());
    }

    public static function failedVerifications(): array
    {
        return [
            'refused and given back' => [['17', '0'], self::REFUSED, ['Verify', 'Reversal']],
            'reversed before' => [['48'], self::REFUSED, ['Verify']],
            'an unknown code that is given back' => [['777', '0'], self::REFUSED, ['Verify', 'Reversal']],
            'an unknown code that is not given back' => [['777', '34'], self::PLAIN, ['Verify', 'Reversal']],
            'a system error is not given back' => [['34'], self::UNCLEAR, ['Verify']],
            'an empty code is no success' => [[''], self::UNCLEAR, ['Verify']],
        ];
    }

    #[DataProvider('unverifiedPayments')]
    public function testAnUnverifiedPaymentIsNotGivenBackBySetting(string $code, string $kind): void
    {
        $payment = $this->payment([$code], ['reverseUnverified' => false])->transactionId('ref-1');

        $this->assertFails($kind, static fn () => $payment->verify());
        $this->assertSame(['Verify'], $this->calls());
    }

    public static function unverifiedPayments(): array
    {
        return ['not paid' => ['17', self::REFUSED], 'an unknown code' => ['777', self::PLAIN]];
    }

    public function testAVerificationWithoutAnAnswerIsUnclear(): void
    {
        $payment = $this->payment([$this->noAnswer()])->transactionId('ref-1');

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());
        $this->assertSame(['Verify'], $this->calls());
    }

    #[DataProvider('failedSettlements')]
    public function testAFailedSettlementIsNoRefusal(array $codes, array $settings, array $calls): void
    {
        $payment = $this->payment($codes, $settings)->transactionId('ref-1');

        $exception = $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());

        $this->assertInstanceOf(SettlementFailedException::class, $exception);
        $this->assertSame('5142510', $exception->getReceipt()->getReferenceId());
        $this->assertSame($calls, $this->calls());
    }

    public static function failedSettlements(): array
    {
        return [
            'a system error' => [['0', '34'], [], ['Verify', 'Settle']],
            'not settled and not given back' => [['0', '61', '34'], [], ['Verify', 'Settle', 'Reversal']],
            'not given back by setting' => [['0', '61'], ['reverseUnsettled' => false], ['Verify', 'Settle']],
        ];
    }

    public function testASettlementWithoutAnAnswerIsNotGivenBack(): void
    {
        $payment = $this->payment(['0', $this->noAnswer()])->transactionId('ref-1');

        $this->assertInstanceOf(
            SettlementFailedException::class,
            $this->assertFails(self::UNCLEAR, static fn () => $payment->verify())
        );
        $this->assertSame(['Verify', 'Settle'], $this->calls());
    }

    public function testAPaymentThatIsNotSettledIsGivenBack(): void
    {
        $payment = $this->payment(['0', '61', '0'])->transactionId('ref-1');

        $this->assertFails(self::REFUSED, static fn () => $payment->verify());
        $this->assertSame(['Verify', 'Settle', 'Reversal'], $this->calls());
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(string $code, PaymentStatus $expected): void
    {
        $this->assertSame($expected, $this->paid($this->payment([$code]))->inquiry()->getStatus());
    }

    public static function states(): array
    {
        return [
            'paid' => ['0', PaymentStatus::PAID],
            'verified' => ['43', PaymentStatus::VERIFIED],
            'settled' => ['45', PaymentStatus::SETTLED],
            'reversed' => ['48', PaymentStatus::REFUNDED],
            'canceled by the payer' => ['17', PaymentStatus::FAILED],
        ];
    }

    public function testAnInquiryOfABrokenGatewayIsUnclear(): void
    {
        $payment = $this->paid($this->payment(['34']));

        $this->assertFails(self::UNCLEAR, static fn () => $payment->inquiry());
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(string $code): void
    {
        $payment = $this->paid($this->payment([$code]));

        $this->assertSame('5142510', $payment->reverse()->getReferenceId());
        $this->assertSame(['Reversal'], $this->calls());
        $this->assertSame(180, $payment->reversalMinutes());
    }

    public static function reversals(): array
    {
        return ['reversed' => ['0'], 'reversed before' => ['48']];
    }

    public function testASettledPaymentIsNotReversed(): void
    {
        $payment = $this->paid($this->payment(['45']));

        $this->assertFails(self::REFUSED, static fn () => $payment->reverse());
    }

    public function testARefundSendsItsOwnOrderIdForEveryKey(): void
    {
        $ids = [];

        foreach (['key-1', 'key-1', 'key-2'] as $key) {
            $receipt = $this->paid($this->payment(['0,refund-1']))->detail('refundKey', $key)->refund(200);
            $ids[] = $receipt->getDetail('orderId');

            $this->assertSame('refund-1', $receipt->getReferenceId());
            $this->assertSame(2000, $receipt->getDetail('refundAmount'));
            $this->assertStringContainsString('2000', (string) $this->sent[0]['request']->getBody());
        }

        $this->assertSame($ids[0], $ids[1]);
        $this->assertNotSame($ids[0], $ids[2]);
    }

    #[DataProvider('failedRefunds')]
    public function testARefundSortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->paid($this->payment([$code]))->detail('refundKey', 'key-1');

        $this->assertFails($kind, static fn () => $payment->refund(200));
    }

    public static function failedRefunds(): array
    {
        return [
            // the guide asks to look the refund up after every code, and an earlier request may be the reason of these
            'over the paid amount' => ['19', self::UNCLEAR],
            'no credit' => ['11', self::UNCLEAR],
            'settled' => ['45', self::UNCLEAR],
            'the settlement failed' => ['61', self::UNCLEAR],
            'a wrong merchant' => ['21', self::PLAIN],
            'the key was used before' => ['41', self::UNCLEAR],
            'out of order' => ['34', self::UNCLEAR],
            'an unknown code' => ['777', self::PLAIN],
        ];
    }

    public function testARefundNeedsAKeyAndAnAmount(): void
    {
        $payment = $this->paid($this->payment([]));

        $this->assertStringContainsString(
            'refundKey',
            $this->assertFails(self::PLAIN, static fn () => $payment->refund(200))->getMessage()
        );

        $payment->detail('refundKey', 'key-1');

        $this->assertFails(self::PLAIN, static fn () => $payment->refund());
        $this->assertSame([], $this->sent);
    }

    public function testAReversalAfterAFailedSettlementIsUnclear(): void
    {
        $payment = $this->paid($this->payment(['61']));

        $this->assertFails(self::UNCLEAR, static fn () => $payment->reverse());
    }

    public function testAServiceNeedsTheOrderIdOfThePurchase(): void
    {
        $payment = $this->payment([])->referenceId('5142510');

        $this->assertFails(self::PLAIN, static fn () => $payment->settle());
        $this->assertSame([], $this->sent);
    }
}
