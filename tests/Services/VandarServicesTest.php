<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Invoice;

class VandarServicesTest extends ServiceTestCase
{
    private const array REFUND = ['accessToken' => 'token-1', 'business' => 'shop'];

    private const array CALLBACK = ['token' => 'purchase-1', 'payment_status' => 'OK'];

    private const array PAID = [
        'status' => 1,
        'amount' => '10000.00',
        'realAmount' => 9500,
        'wage' => '500',
        'transId' => 155058785697,
        'refnumber' => 'GmshtyjwKSu',
        'cardNumber' => '603799******6299',
        'cid' => 'ECC1F6931DDC1B8A0892293774836F3FFAC4A3C9D34997405F340FBC1BDDED82',
        'paymentDate' => '2026-12-26 18:30:39',
    ];

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $receipt = $this->paymentWith('vandar', [$this->answer(self::PAID)], [], self::CALLBACK)
            ->amount(1000)->transactionId('purchase-1')->verify();

        $facts = $receipt->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('GmshtyjwKSu', $facts->referenceNumber);
        $this->assertSame(500, $facts->fee);
        $this->assertSame(self::PAID['cid'], $facts->cardHash);
        $this->assertSame('2026-12-26 18:30:39', $facts->paidAt?->format('Y-m-d H:i:s'));
        $this->assertSame(155058785697, $receipt->getDetail('transId'));
    }

    public function testVerifyNeedsTheAmountOfThePayment(): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer(['status' => 1])], [], self::CALLBACK)
            ->amount(1000)->transactionId('purchase-1');

        $this->assertFails(self::UNCLEAR, static fn () => $payment->verify());
    }

    public function testVerifyRefusesTheTokenOfAnotherPurchase(): void
    {
        $payment = $this->paymentWith('vandar', [], [], ['token' => 'purchase-2'] + self::CALLBACK);

        $this->assertFails(self::PLAIN, static fn () => $payment->transactionId('purchase-1')->verify());
        $this->assertSame([], $this->sent);
    }

    public function testVerifyRefusesASmallerAmount(): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer(['amount' => 9999] + self::PAID)], [], self::CALLBACK);

        $this->assertInstanceOf(AmountMismatchException::class, $this->assertFails(
            self::PLAIN,
            static fn () => $payment->amount(1000)->transactionId('purchase-1')->verify()
        ));
    }

    public function testVerifyAcceptsTheFeeThePayerBears(): void
    {
        $receipt = $this->paymentWith('vandar', [$this->answer(['amount' => 10500] + self::PAID)], [], self::CALLBACK)
            ->amount(1000)->transactionId('purchase-1')->verify();

        $this->assertSame(10500, $receipt->getFacts()->amount);
    }

    public function testTheVersionOfTheGatewayIsASetting(): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer(['status' => 1, 'token' => 'purchase-1'])], [
            'version' => 'v4',
        ]);

        $form = $payment->purchase(new Invoice()->amount(1000))->pay();

        $this->assertStringEndsWith('/api/v4/send', $this->sentUrl());
        $this->assertStringEndsWith('/v4/purchase-1', $form->getAction());
    }

    public function testAPurchaseOverTheLimitIsRefused(): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer([
            'status' => 0,
            'code' => 'IPG_TRANSACTION_AMOUNT_LIMIT_EXCEEDED',
            'errors' => ['The amount is over the limit.'],
        ], 422)]);

        $exception = $this->assertFails(
            self::REFUSED,
            static fn () => $payment->purchase(new Invoice()->amount(1000))
        );

        $this->assertSame('The amount is over the limit.', $exception->getMessage());
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(int $code, PaymentStatus $expected): void
    {
        $inquiry = $this->paymentWith('vandar', [$this->answer(['code' => $code] + self::PAID)])
            ->transactionId('purchase-1')->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertStringEndsWith('/api/v3/transaction', $this->sentUrl());
    }

    public static function states(): array
    {
        return [
            'paid' => [1, PaymentStatus::PAID],
            'verified' => [2, PaymentStatus::SETTLED],
            'failed' => [3, PaymentStatus::FAILED],
            'an unknown one' => [9, PaymentStatus::UNKNOWN],
        ];
    }

    public function testAnInquiryWithoutAPaymentFails(): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer(['status' => 0, 'errors' => ['token is wrong']], 422)]);

        $exception = $this->assertFails(
            self::PLAIN,
            static fn () => $payment->transactionId('purchase-1')->inquiry()
        );

        $this->assertSame('token is wrong', $exception->getMessage());
    }

    public function testARefundOfAPartGoesToTheBusiness(): void
    {
        $receipt = $this->paymentWith('vandar', [
            $this->answer(['status' => 1, 'data' => ['results' => [['id' => 'refund-1', 'status' => 'INIT']]]]),
        ], self::REFUND)->detail(['transId' => 155, 'refundKey' => 'key-1'])->refund(1000);

        $this->assertSame('refund-1', $receipt->getReferenceId());
        $this->assertSame('https://api.vandar.io/v3/business/shop/transaction/155/refund', $this->sentUrl());
        $this->assertSame(['amount' => '10000', 'payment_number' => 'key-1'], $this->sentJson());
    }

    public function testARefundOfTheWholePaymentSendsAnObject(): void
    {
        $this->paymentWith('vandar', [
            $this->answer(['status' => 1, 'data' => ['results' => [['id' => 'refund-1']]]]),
        ], self::REFUND)->detail('transId', 155)->refund();

        $this->assertSame('{}', (string) $this->sent[0]['request']->getBody());
    }

    #[DataProvider('refundAnswers')]
    public function testARefundSortsTheAnswersOfTheGateway(array $answer, int $status, string $kind): void
    {
        $payment = $this->paymentWith('vandar', [$this->answer($answer, $status)], self::REFUND)
            ->detail('transId', 155);

        $this->assertFails($kind, static fn () => $payment->refund());
    }

    public static function refundAnswers(): array
    {
        return [
            'too little' => [['status' => 0, 'code' => 'refund_amount_below_minimum'], 422, self::REFUSED],
            // a repeated refund may get these after the first one gave the money back
            'not enough money' => [['status' => 0, 'code' => 'refund_insufficient_balance'], 422, self::PLAIN],
            'nothing left' => [['status' => 0, 'code' => 'refund_amount_exceeds_remaining'], 422, self::PLAIN],
            'another state' => [['status' => 0, 'code' => 'refund_invalid_transaction_status'], 422, self::PLAIN],
            'a used number' => [['status' => 0, 'code' => 'refund_validation_failed'], 422, self::PLAIN],
            'an expired token' => [['error' => 'Unauthenticated.'], 401, self::PLAIN],
            'a proxy' => [['message' => 'Forbidden'], 403, self::PLAIN],
            'a broken service' => [['status' => 0, 'code' => 'refund_service_error'], 422, self::UNCLEAR],
            'an unknown error' => [['status' => 0, 'error' => 'What?'], 422, self::PLAIN],
            'accepted without an id' => [['status' => 1], 200, self::UNCLEAR],
        ];
    }

    #[DataProvider('incompleteRefunds')]
    public function testARefundNeedsItsSettingsAndTheTransaction(array $settings, array $details, string $missing): void
    {
        $payment = $this->paymentWith('vandar', [], $settings)->detail($details);

        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->refund());

        $this->assertStringContainsString($missing, $exception->getMessage());
    }

    public static function incompleteRefunds(): array
    {
        return [
            'no token' => [['business' => 'shop'], ['transId' => 1], 'accessToken'],
            'no business' => [['accessToken' => 'token-1'], ['transId' => 1], 'business'],
            'no transaction' => [self::REFUND, [], 'transId'],
        ];
    }
}
