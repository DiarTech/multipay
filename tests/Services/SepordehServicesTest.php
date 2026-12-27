<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Payment;

class SepordehServicesTest extends ServiceTestCase
{
    private function payment(array|Response|\Throwable $answer): Payment
    {
        return $this->paymentWith('sepordeh', [is_array($answer) ? $this->answer($answer) : $answer])
            ->amount(1000)
            ->transactionId('55');
    }

    public function testVerifyTellsTheCardOfThePayer(): void
    {
        $facts = $this->payment([
            'status' => 200,
            'information' => ['invoice_id' => '55', 'card' => '603799******1234'],
        ])->verify()->getFacts();

        $this->assertSame('603799******1234', $facts->cardNumber);
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(int $state, PaymentStatus $expected): void
    {
        $inquiry = $this->payment(['status' => 200, 'information' => [
            'id' => 55,
            'amount' => 1000,
            'status_id' => $state,
            'card' => '603799******1234',
            'ref' => '333',
        ]])->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertSame('333', $inquiry->getFacts()->referenceNumber);
        $this->assertStringEndsWith('/merchant/invoices/get', $this->sentUrl());
        $this->assertStringContainsString('id=55', (string) $this->sent[0]['request']->getBody());
    }

    public static function states(): array
    {
        return ['paid' => [1, PaymentStatus::PAID], 'another state' => [0, PaymentStatus::UNKNOWN]];
    }

    #[DataProvider('failures')]
    public function testEveryServiceSortsAFailure(array|Response|\Throwable $answer, string $kind): void
    {
        foreach (['purchase', 'verify', 'inquiry'] as $service) {
            $payment = $this->payment($answer);

            $this->assertFails($kind, static fn () => $payment->{$service}());
        }
    }

    public static function failures(): array
    {
        return [
            'an undocumented error' => [['status' => 404, 'message' => 'not found'], self::PLAIN],
            'out of order' => [['status' => 503], self::UNCLEAR],
            'an error page' => [new Response(502, [], '<html></html>'), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }

    public function testOnlyTheNamesOfTheFieldsAreMadeLowerCase(): void
    {
        $payment = $this->payment(['Status' => 200, 'Information' => ['Invoice_Id' => 'AbC-1']]);

        $kept = null;
        $payment->purchase(null, static function (object $driver, mixed $transactionId) use (&$kept): void {
            $kept = $transactionId;
        });

        $this->assertSame('AbC-1', $kept);
    }
}
