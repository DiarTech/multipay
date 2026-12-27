<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Sizpay\Sizpay;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class SizpayServicesTest extends ServiceTestCase
{
    private const array CONFIRMED = [
        'ResCod' => '00',
        'RefNo' => '333',
        'Amount' => '10000',
        'CardNo' => '603799******1234',
        'TransDate' => '2026/12/26 10:00:00',
        'Token' => 'token-1',
    ];

    private function payment(array $answer, string $method = 'Confirm2', string $token = 'token-1'): Payment
    {
        $body = Wsdl::answer($method, ["{$method}Result" => json_encode($answer)]);

        return $this->paymentWith('sizpay', [new Response(200, [], $body)], ['http' => ['wsdl' => [
            'https://rt.sizpay.ir'.Sizpay::PURCHASE_URL => Wsdl::wrapped('https://sizpay.test', [
                'GetToken2' => [['MerchantID', 'Amount'], ['GetToken2Result']],
                'Confirm2' => [['MerchantID', 'Token'], ['Confirm2Result']],
            ]),
        ]]], ['ResCod' => '00', 'Token' => $token])->amount(10000)->transactionId('token-1');
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->payment(self::CONFIRMED)->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertNull($receipt->getDetail('Token'));
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertSame('603799******1234', $receipt->getFacts()->cardNumber);
        $this->assertSame('2026-12-26 10:00', $receipt->getFacts()->paidAt?->format('Y-m-d H:i'));
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->payment(self::CONFIRMED, token: 'token-2');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment(['Amount' => '100'] + self::CONFIRMED);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    #[DataProvider('failures')]
    public function testItSortsAFailure(string $method, string $code, string $kind): void
    {
        $payment = $this->payment(['ResCod' => $code, 'Message' => 'no'], $method);

        $this->assertFails($kind, static fn () => $method === 'Confirm2' ? $payment->verify() : $payment->purchase());
    }

    public static function failures(): array
    {
        return [
            'an amount it does not take' => ['GetToken2', '1006', self::REFUSED],
            'a wrong merchant' => ['GetToken2', '1003', self::PLAIN],
            'canceled' => ['Confirm2', '1018', self::REFUSED],
            'reversed' => ['Confirm2', '1023', self::REFUSED],
            'an internal error' => ['Confirm2', '1000', self::UNCLEAR],
            'a success without a reference' => ['Confirm2', '00', self::UNCLEAR],
        ];
    }

    public function testAnEmptyAnswerIsUnclear(): void
    {
        foreach (['GetToken2' => 'purchase', 'Confirm2' => 'verify'] as $method => $step) {
            $payment = $this->payment([], $method);

            $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
        }
    }

    public function testVerifyKnowsAPaymentThatWasVerifiedBefore(): void
    {
        $payment = $this->payment(['ResCod' => '1024', 'Message' => 'confirmed before']);

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('1024', $exception->getGatewayCode());
    }

    public function testEveryPurchaseHasAnOrderIdOfItsOwn(): void
    {
        $ids = [];
        $fields = ['Amount', 'OrderID', 'InvoiceNo'];

        for ($i = 0; $i < 5; $i++) {
            $answer = json_encode(['ResCod' => '00', 'Token' => 'token-1']);

            $this->paymentWith('sizpay', [
                new Response(200, [], Wsdl::answer('GetToken2', ['GetToken2Result' => $answer])),
            ], ['http' => ['wsdl' => [
                'https://rt.sizpay.ir'.Sizpay::PURCHASE_URL => Wsdl::wrapped('https://sizpay.test', [
                    'GetToken2' => [$fields, ['GetToken2Result']],
                ]),
            ]]])->purchase(new Invoice()->uuid('1234')->amount(1000));

            $body = (string) $this->sent[0]['request']->getBody();

            $this->assertSame(1, preg_match('/OrderID[^>]*>(\d+)</', $body, $match), $body);
            $this->assertSame(1, preg_match('/InvoiceNo[^>]*>1234</', $body), $body);
            $ids[] = $match[1];
        }

        $this->assertCount(5, array_unique($ids));
    }
}
