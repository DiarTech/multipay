<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Yekpay\Yekpay;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class YekpayServicesTest extends ServiceTestCase
{
    private function payment(string $method, array $answer): Payment
    {
        $body = '<?xml version="1.0"?><e:Envelope xmlns:e="http://schemas.xmlsoap.org/soap/envelope/"><e:Body>'
            ."<{$method}Response><result>".htmlspecialchars((string) json_encode($answer), ENT_XML1)
            ."</result></{$method}Response></e:Body></e:Envelope>";

        return $this->paymentWith('yekpay', [new Response(200, [], $body)], ['http' => ['wsdl' => [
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
}
