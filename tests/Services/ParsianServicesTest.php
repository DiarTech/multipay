<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Parsian\Parsian;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class ParsianServicesTest extends ServiceTestCase
{
    #[DataProvider('steps')]
    public function testAnEmptyAnswerIsUnclear(string $step, string $path, string $method): void
    {
        $settings = (require __DIR__.'/../../config/payment.php')['drivers']['parsian'];

        $payment = $this->paymentWith('parsian', [
            new Response(200, [], Wsdl::answer($method, ['Nothing' => '1'])),
        ], ['http' => ['wsdl' => [
            rtrim($settings['normalBaseUrl'], '/').$path => Wsdl::wrapped('https://parsian.test', [
                $method => [['requestData'], ['Nothing', $method.'Result']],
            ]),
        ]]])->amount(1000)->transactionId('token-1');

        $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
        $this->assertCount(1, $this->sent);
    }

    public static function steps(): array
    {
        return [
            'purchase' => ['purchase', Parsian::PURCHASE_URL, 'SalePaymentRequest'],
            'verify' => ['verify', Parsian::VERIFICATION_URL, 'ConfirmPayment'],
        ];
    }
}
