<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Parsian\Parsian;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class ParsianServicesTest extends ServiceTestCase
{
    private function payment(string $path, string $method, array $answer): Payment
    {
        $settings = (require __DIR__.'/../../config/payment.php')['drivers']['parsian'];

        return $this->paymentWith('parsian', [
            new Response(200, [], Wsdl::answer($method, $answer)),
        ], ['http' => ['wsdl' => [
            rtrim($settings['normalBaseUrl'], '/').$path => Wsdl::wrapped('https://parsian.test', [
                $method => [['requestData'], ['Nothing', $method.'Result']],
            ]),
        ]]])->amount(1000)->transactionId('token-1');
    }

    #[DataProvider('steps')]
    public function testAnEmptyAnswerIsUnclear(string $step, string $path, string $method): void
    {
        $payment = $this->payment($path, $method, ['Nothing' => '1']);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
        $this->assertCount(1, $this->sent);
    }

    #[DataProvider('steps')]
    public function testAFailureWithoutAMessageIsNoWarning(string $step, string $path, string $method): void
    {
        foreach ([['Status' => '-1'], ['Token' => '0']] as $result) {
            $payment = $this->payment($path, $method, [$method.'Result' => $result]);

            set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message));

            try {
                $exception = $this->assertFails(self::PLAIN, static fn () => $payment->{$step}());
                $code = $exception->getGatewayCode();

                $this->assertSame($result['Status'] ?? null, $code === null ? null : (string) $code);
            } finally {
                restore_error_handler();
            }
        }
    }

    public function testTheReceiptNamesTheTokenOfThePayment(): void
    {
        $receipt = $this->payment(Parsian::VERIFICATION_URL, 'ConfirmPayment', [
            'ConfirmPaymentResult' => ['Status' => '0', 'RRN' => '333', 'Token' => 'token-1'],
        ])->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('token-1', $receipt->getDetail('token'));
    }

    public static function steps(): array
    {
        return [
            'purchase' => ['purchase', Parsian::PURCHASE_URL, 'SalePaymentRequest'],
            'verify' => ['verify', Parsian::VERIFICATION_URL, 'ConfirmPayment'],
        ];
    }
}
