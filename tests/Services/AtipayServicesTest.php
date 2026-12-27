<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Payment;

class AtipayServicesTest extends ServiceTestCase
{
    private function payment(array|Response|\Throwable $answer, string $reservation = 'order-1'): Payment
    {
        return $this->paymentWith(
            'atipay',
            [is_array($answer) ? $this->answer($answer) : $answer],
            ['apikey' => 'key'],
            [
                'state' => 'OK',
                'referenceNumber' => 'reference-1',
                'reservationNumber' => $reservation,
                'maskedPan' => '603799******1234',
                'rrn' => '333',
            ]
        )->amount(10000)->transactionId('order-1');
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->payment(['amount' => 10000])->verify();

        $this->assertSame('reference-1', $receipt->getReferenceId());
        $this->assertSame('order-1', $receipt->getDetail('reservationNumber'));
        $this->assertSame(10000, $receipt->getFacts()->amount);
        $this->assertSame('333', $receipt->getFacts()->referenceNumber);
        $this->assertTrue($receipt->getFacts()->cardFromCallback);
        $this->assertSame(['apiKey' => 'key', 'referenceNumber' => 'reference-1'], $this->sentJson());
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment(['amount' => 9000]);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public function testVerifyRefusesTheCallbackOfAnotherPayment(): void
    {
        $payment = $this->payment(['amount' => 10000], 'order-2');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('failures')]
    public function testEveryServiceSortsAFailure(array|Response|\Throwable $answer, string $kind): void
    {
        foreach (['purchase', 'verify'] as $service) {
            $payment = $this->payment($answer);

            $this->assertFails($kind, static fn () => $payment->{$service}());
        }
    }

    public static function failures(): array
    {
        return [
            'too late' => [['status' => 0, 'errorCode' => -6, 'errorDescription' => 'too late'], self::PLAIN],
            'an error page' => [new Response(502, [], '<html></html>'), self::UNCLEAR],
            'nothing' => [new Response(200), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }

    public function testAPurchaseWithoutATokenFails(): void
    {
        foreach ([['status' => 1], ['status' => 2]] as $answer) {
            $payment = $this->payment($answer);

            set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message));

            try {
                $this->assertFails(self::PLAIN, static fn () => $payment->purchase());
            } finally {
                restore_error_handler();
            }
        }
    }
}
