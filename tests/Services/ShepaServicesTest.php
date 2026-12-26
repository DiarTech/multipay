<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Payment;

class ShepaServicesTest extends ServiceTestCase
{
    private const array VERIFIED = [
        'refid' => '333',
        'transaction_id' => 777,
        'amount' => 10000,
        'card_pan' => '603799******1234',
        'date' => '2026-12-26 10:00:00',
    ];

    private function payment(array|Response|\Throwable $answer): Payment
    {
        return $this->paymentWith(
            'shepa',
            [is_array($answer) ? $this->answer($answer) : $answer],
            ['merchantId' => 'key'],
            ['status' => 'success', 'token' => 'token-1']
        )->amount(10000)->transactionId('token-1');
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment(['success' => true, 'result' => self::VERIFIED])->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('333', $facts->referenceNumber);
        $this->assertSame('603799******1234', $facts->cardNumber);
        $this->assertSame('2026-12-26 10:00', $facts->paidAt?->format('Y-m-d H:i'));
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment(['success' => true, 'result' => ['amount' => 9000] + self::VERIFIED]);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->verify())
        );
    }

    public function testItRefundsAPayment(): void
    {
        $receipt = $this->payment(['success' => true, 'result' => 'refund-1'])
            ->referenceId('333')
            ->detail('transaction_id', 777)
            ->refund();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('refund-1', $receipt->getDetail('result'));
        $this->assertSame(['api' => 'key', 'amount' => 10000, 'transaction_id' => 777], $this->sentJson());
        $this->assertStringEndsWith('/api/v1/refund-transaction', $this->sentUrl());
    }

    public function testARefundNeedsTheWholeAmountAndTheTransaction(): void
    {
        $payment = $this->payment([]);
        $this->assertInstanceOf(
            InvalidRefundException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->refund())
        );

        $payment = $this->payment([])->detail('transaction_id', 777);
        $this->assertFails(self::PLAIN, static fn () => $payment->refund(100));
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('failures')]
    public function testEveryServiceSortsAFailure(array|Response|\Throwable $answer, string $kind): void
    {
        foreach (['purchase', 'verify', 'refund'] as $service) {
            $payment = $this->payment($answer)->detail('transaction_id', 777);

            $this->assertFails($kind, static fn () => $payment->{$service}());
        }
    }

    public static function failures(): array
    {
        return [
            'an error in words' => [['success' => false, 'errors' => ['token' => ['wrong']]], self::PLAIN],
            'an error page' => [new Response(502, [], '<html></html>'), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('POST', '/')), self::UNCLEAR],
        ];
    }
}
