<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\IranCurrency;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;

class AqayepardakhtServicesTest extends ServiceTestCase
{
    private function payment(Response|\Throwable $answer, string $transid = 'trans-1', string $mode = 'normal'): Payment
    {
        return $this->paymentWith('aqayepardakht', [$answer], ['pin' => 'the-pin', 'mode' => $mode], [
            'transid' => $transid,
            'tracking_number' => '333',
            'cardnumber' => '603799******1234',
        ])->amount(1000)->transactionId('trans-1');
    }

    private function code(int $code): Response
    {
        return $this->answer(['status' => 'error', 'code' => $code], 422);
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment($this->answer(['status' => 'success', 'code' => '1']))->verify()->getFacts();

        // the gateway does not tell it
        $this->assertNull($facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('603799******1234', $facts->cardNumber);
        $this->assertTrue($facts->cardFromCallback);
    }

    public function testAPaymentOfTheTestsIsVerifiedWithTheirPin(): void
    {
        $this->payment($this->answer(['status' => 'success']), 'trans-1', 'sandbox')->verify();

        $this->assertSame('sandbox', $this->sentJson()['pin']);
    }

    public function testAPaymentThatWasVerifiedBeforeHasItsReceipt(): void
    {
        $payment = $this->payment($this->code(2));
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('333', $exception->getReceipt()?->getReferenceId());
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $payment = $this->payment($this->code(2))->transactionId('');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->payment($this->answer(['status' => 'success']), 'trans-2');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->payment($this->code($code));

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'not paid' => [0, self::REFUSED],
            'not found' => [-8, self::REFUSED],
            'another amount' => [-10, self::PLAIN],
            'an unknown code' => [-99, self::PLAIN],
        ];
    }

    #[DataProvider('brokenAnswers')]
    public function testABrokenAnswerIsUnclear(Response|\Throwable $answer): void
    {
        $payment = $this->payment($answer);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());
        $payment = $this->payment($answer);
        $this->assertFails(self::UNCLEAR, static fn () => $payment->purchase());
    }

    public static function brokenAnswers(): array
    {
        return [
            'an error page' => [new Response(502, [], '<html></html>')],
            'nothing' => [new Response(200)],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/'))],
        ];
    }

    public function testAPurchaseThatIsNotAcceptedIsRefused(): void
    {
        $payment = $this->payment($this->code(-15));

        $this->assertFails(self::REFUSED, static fn () => $payment->purchase());
    }

    public function testAPriceIsSentWithoutTheNoiseOfAFloat(): void
    {
        $payment = $this->paymentWith('aqayepardakht', [
            $this->answer(['status' => 'success', 'transid' => 'trans-1']),
        ], ['currency' => IranCurrency::RIAL]);
        $payment->purchase(new Invoice()->amount(700000 * 1.1));

        $this->assertEquals(77000, $this->sentJson()['amount']);
        $this->assertStringNotContainsString('0000001', (string) $this->sent[0]['request']->getBody());
    }
}
