<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Shetabit\Multipay\Drivers\Zarinpal\Zarinpal;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Tests\Support\Wsdl;

class ZarinpalServicesTest extends ServiceTestCase
{
    private const array CALLBACK = ['Authority' => 'authority-1', 'Status' => 'OK'];

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->paymentWith('zarinpal', [$this->answer(['data' => [
            'code' => 100,
            'ref_id' => 201,
            'card_pan' => '502229******5995',
            'card_hash' => '1EBE',
            'fee' => 500,
        ], 'errors' => []])], [], self::CALLBACK)->amount(1000)->transactionId('authority-1')->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('201', $facts->referenceNumber);
        $this->assertSame('502229******5995', $facts->cardNumber);
        $this->assertSame('1EBE', $facts->cardHash);
        $this->assertSame(500, $facts->fee);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('zarinpal', [
            $this->answer(['data' => [], 'errors' => ['code' => $code, 'message' => 'x']]),
        ], [], self::CALLBACK);

        $this->assertFails($kind, static fn () => $payment->amount(1000)->transactionId('authority-1')->verify());
    }

    public static function verificationCodes(): array
    {
        return [
            'an unsuccessful payment' => [-51, self::REFUSED],
            'an unknown authority' => [-54, self::REFUSED],
            'an unexpected error' => [-52, self::UNCLEAR],
            'too many attempts' => [-12, self::UNCLEAR],
            'another amount' => [-50, self::PLAIN],
            'a wrong merchant' => [-10, self::PLAIN],
        ];
    }

    public function testARepeatedPaymentOfTheCallbackAloneHasNoReceipt(): void
    {
        $answer = ['data' => ['code' => 101, 'ref_id' => 201], 'errors' => []];

        $receipt = $this->paymentWith('zarinpal', [$this->answer($answer)], [], self::CALLBACK)
            ->amount(1000)
            ->transactionId('authority-1')
            ->verify();

        $this->assertSame(101, $receipt->getDetail('code'));

        $payment = $this->paymentWith('zarinpal', [$this->answer($answer)], [], self::CALLBACK)->amount(1000);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertNull($exception->getReceipt());
    }

    #[DataProvider('steps')]
    #[RequiresPhpExtension('soap')]
    public function testAnEmptyAnswerOfZaringateIsUnclear(string $step, string $method): void
    {
        $payment = $this->paymentWith('zarinpal', [
            new Response(200, [], Wsdl::answer($method, ['Nothing' => '1'])),
        ], ['mode' => 'zaringate', 'http' => ['wsdl' => [
            $this->zaringate() => Wsdl::wrapped('https://zaringate.test', [
                'PaymentRequest' => [['MerchantID', 'Amount'], ['Nothing', 'Status', 'Authority']],
                'PaymentVerification' => [['MerchantID', 'Authority'], ['Nothing', 'Status', 'RefID']],
            ]),
        ]]], self::CALLBACK)->amount(1000)->transactionId('authority-1');

        $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
    }

    public static function steps(): array
    {
        return ['purchase' => ['purchase', 'PaymentRequest'], 'verify' => ['verify', 'PaymentVerification']];
    }

    private function zaringate(): string
    {
        $config = require __DIR__.'/../../config/payment.php';

        return $config['drivers']['zarinpal']['zaringateBaseUrl'].Zarinpal::ZARINGATE_WSDL_URL;
    }

    public function testAPurchaseThatIsStoppedForTooManyTriesIsUnclear(): void
    {
        $payment = $this->paymentWith('zarinpal', [
            $this->answer(['data' => [], 'errors' => ['code' => -12, 'message' => 'x']]),
        ]);

        $this->assertFails(self::UNCLEAR, static fn () => $payment->purchase(new Invoice()->amount(1000)));
    }

    public function testAPurchaseThatIsNotAcceptedIsRefused(): void
    {
        $payment = $this->paymentWith('zarinpal', [
            $this->answer(['data' => [], 'errors' => ['code' => -11, 'message' => 'x']]),
        ]);

        $this->assertFails(self::REFUSED, static fn () => $payment->purchase(new Invoice()->amount(1000)));
    }

    public function testItReversesAPaymentWithinThirtyMinutes(): void
    {
        $payment = $this->paymentWith('zarinpal', [
            $this->answer(['data' => ['code' => 100, 'message' => 'Reversed'], 'errors' => []]),
        ])->transactionId('authority-1');

        $payment->reverse();

        $this->assertStringEndsWith('/pg/v4/payment/reverse.json', $this->sentUrl());
        $this->assertSame('authority-1', $this->sentJson()['authority']);
        $this->assertSame(30, $payment->reversalMinutes());
    }

    #[DataProvider('reversalCodes')]
    public function testAReversalSortsTheCodesOfTheGateway(int $code, string $kind): void
    {
        $payment = $this->paymentWith('zarinpal', [
            $this->answer(['data' => [], 'errors' => ['code' => $code, 'message' => 'x']]),
        ])->transactionId('authority-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalCodes(): array
    {
        return [
            'too late' => [-63, self::PLAIN],
            'an unknown server' => [-62, self::REFUSED],
            'unsuccessful, or reversed before' => [-61, self::UNCLEAR],
            'an unexpected error' => [-52, self::UNCLEAR],
        ];
    }
}
