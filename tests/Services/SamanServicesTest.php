<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\RequestInterface;
use Shetabit\Multipay\Drivers\Saman\Saman;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\Wsdl;

#[RequiresPhpExtension('soap')]
class SamanServicesTest extends ServiceTestCase
{
    private const array CALLBACK = [
        'ResNum' => 'order-1',
        'RefNum' => 'ref-1',
        'RRN' => '333',
        'SecurePan' => '621986****8080',
    ];

    /**
     * @param list<string|\Throwable> $results what the gateway answers its methods with
     */
    private function payment(array $results, array $settings = []): Payment
    {
        $wsdl = Wsdl::rpc('https://sep.test', [
            'RequestToken' => ['TermID', 'ResNUM', 'TotalAmount', 'CellNumber'],
            'verifyTransaction' => ['refNum', 'merchantId'],
            'reverseTransaction1' => ['refNum', 'merchantId', 'password', 'amount'],
            'reverseTransaction' => ['refNum', 'merchantId', 'userName', 'password'],
        ]);

        return $this->paymentWith(
            'saman',
            array_map(static fn (string|\Throwable $result): \Closure|\Throwable => is_string($result)
                ? static fn (RequestInterface $request): Response => new Response(200, [], Wsdl::answer(
                    trim($request->getHeaderLine('SOAPAction'), '"'),
                    ['result' => $result]
                ))
                : $result, $results),
            [
                'merchantId' => 'merchant-1',
                'password' => 'password-1',
                'http' => ['wsdl' => [
                    'https://sep.shaparak.ir'.Saman::PURCHASE_URL => $wsdl,
                    'https://sep.shaparak.ir'.Saman::VERIFICATION_URL => $wsdl,
                ]],
            ] + $settings,
            self::CALLBACK
        )->amount(1000)->transactionId('order-1');
    }

    private function sentBody(int $index): string
    {
        return (string) $this->sent[$index]['request']->getBody();
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment(['10000'])->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('621986****8080', $facts->cardNumber);
        $this->assertTrue($facts->cardFromCallback);
    }

    #[DataProvider('verificationCodes')]
    public function testVerifySortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->payment([$code]);

        $this->assertFails($kind, static fn () => $payment->verify());
        $this->assertCount(1, $this->sent, 'nothing is given back without an amount');
    }

    public static function verificationCodes(): array
    {
        return [
            'not found' => ['-14', self::REFUSED],
            'reversed, or too late' => ['-6', self::PLAIN],
            'another server' => ['-18', self::PLAIN],
            'an error of the gateway' => ['-16', self::UNCLEAR],
            'zero' => ['0', self::UNCLEAR],
            'no number' => ['error', self::UNCLEAR],
        ];
    }

    #[DataProvider('reversalResults')]
    public function testAPaymentOfAnotherAmountIsGivenBackWhenItIsSetTo(string|\Throwable $reversal): void
    {
        $payment = $this->payment(['9000', $reversal], ['reverseMismatch' => true]);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertSame(-100, $exception->getCode());
        $this->assertSame(9000, $exception->getReceipt()->getFacts()->amount);
        $this->assertStringContainsString('reverseTransaction1', $this->sentBody(1));
        $this->assertStringContainsString('9000', $this->sentBody(1));
    }

    public function testAPaymentOfAnotherAmountIsNotGivenBackByItself(): void
    {
        $payment = $this->payment(['9000']);
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        // the reference id may be the one of another order, whose payment has to stay
        $this->assertInstanceOf(AmountMismatchException::class, $exception);
        $this->assertCount(1, $this->sent);
    }

    public static function reversalResults(): array
    {
        return ['given back' => ['1'], 'no answer' => [new \SoapFault('HTTP', 'Could not connect to host')]];
    }

    public function testItReversesAPayment(): void
    {
        $receipt = $this->payment(['1'])->referenceId('ref-1')->reverse();

        $this->assertSame('ref-1', $receipt->getReferenceId());

        foreach (['ref-1', 'merchant-1', 'password-1'] as $value) {
            $this->assertStringContainsString($value, $this->sentBody(0));
        }
    }

    public function testAReversalTakesAnotherUsername(): void
    {
        $this->payment(['1'], ['username' => 'user-1'])->referenceId('ref-1')->reverse();

        $this->assertStringContainsString('user-1', $this->sentBody(0));
    }

    #[DataProvider('reversalFailures')]
    public function testAReversalSortsTheCodesOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->payment([$code])->referenceId('ref-1');

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function reversalFailures(): array
    {
        return [
            'not reversed' => ['-1', self::REFUSED],
            'not found' => ['-14', self::REFUSED],
            'reversed, or too late' => ['-6', self::PLAIN],
            'an error of the gateway' => ['-16', self::UNCLEAR],
            'no code' => ['', self::UNCLEAR],
        ];
    }
}
