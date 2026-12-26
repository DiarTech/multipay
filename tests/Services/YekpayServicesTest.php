<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Yekpay\Yekpay;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class YekpayServicesTest extends ServiceTestCase
{
    private function payment(string $method, array $answer, array $settings = []): Payment
    {
        $body = '<?xml version="1.0"?><e:Envelope xmlns:e="http://schemas.xmlsoap.org/soap/envelope/"><e:Body>'
            ."<{$method}Response><result>".htmlspecialchars((string) json_encode($answer), ENT_XML1)
            ."</result></{$method}Response></e:Body></e:Envelope>";

        return $this->paymentWith('yekpay', [new Response(200, [], $body)], $settings + ['http' => ['wsdl' => [
            'https://gate.yekpay.com'.Yekpay::PURCHASE_URL => Wsdl::rpc('https://yekpay.test', [
                'request' => ['data'],
                'verify' => ['data'],
            ]),
        ]]])->amount(10)->transactionId('authority-1');
    }

    public function testVerifyKeepsTheAnswerOfTheGateway(): void
    {
        $receipt = $this->payment('verify', ['Code' => 100, 'Reference' => '333', 'Amount' => '10.00'])->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('10.00', $receipt->getDetail('Amount'));
    }

    #[DataProvider('amounts')]
    public function testVerifyComparesTheAmount(string $amount, array $settings, bool $isTaken): void
    {
        $payment = $this->payment('verify', ['Code' => 100, 'Reference' => '333', 'Amount' => $amount], $settings);

        if ($isTaken) {
            $this->assertSame('333', $payment->verify()->getReferenceId());

            return;
        }

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame('333', $exception->getReceipt()->getReferenceId());
    }

    public static function amounts(): array
    {
        $same = ['fromCurrencyCode' => 978, 'toCurrencyCode' => 978];

        return [
            'the same' => ['10.00', $same, true],
            'another one' => ['1.00', $same, false],
            'no number' => ['ten', $same, false],
            // the page does not tell in which of the two it is
            'two currencies' => ['700000', [], true],
            'two currencies, compared' => ['700000', ['checkAmount' => true], false],
            'not compared' => ['1.00', $same + ['checkAmount' => false], true],
        ];
    }

    public function testVerifyNeedsTheAuthorityOfAPayment(): void
    {
        $payment = $this->payment('verify', []);

        (fn () => $this->invoice(new Invoice()))->call($payment);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('failures')]
    public function testItSortsAFailure(string $method, int $code, string $kind): void
    {
        $payment = $this->payment($method, ['Code' => $code, 'Description' => 'the reason']);
        $exception = $this->assertFails($kind, static fn () => $method === 'verify'
            ? $payment->verify()
            : $payment->purchase());

        $this->assertSame('the reason', $exception->getMessage());
        $this->assertSame($code, $exception->getCode());
    }

    public static function failures(): array
    {
        return [
            'an amount it does not take' => ['request', -5, self::REFUSED],
            'an order it knows' => ['request', -7, self::PLAIN],
            'unknown error of a purchase' => ['request', -100, self::UNCLEAR],
            'a wrong merchant' => ['verify', -2, self::PLAIN],
            'unknown error of a verification' => ['verify', -100, self::UNCLEAR],
            'a success without a reference' => ['verify', 100, self::PLAIN],
        ];
    }

    public function testAnEmptyAnswerIsUnclear(): void
    {
        foreach (['request' => 'purchase', 'verify' => 'verify'] as $method => $step) {
            $payment = $this->payment($method, []);

            $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
        }
    }
}
