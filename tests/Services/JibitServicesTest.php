<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;

class JibitServicesTest extends ServiceTestCase
{
    /**
     * @param list<Response|\Throwable> $answers the answers after the one with the tokens
     */
    private function payment(array $answers): Payment
    {
        return $this->paymentWith('jibit', [
            $this->answer(['accessToken' => 'access', 'refreshToken' => 'refresh']),
            ...$answers,
        ], ['tokenStoragePath' => sys_get_temp_dir().'/multipay-jibit-'.bin2hex(random_bytes(6))])
            ->transactionId('155');
    }

    private function purchases(array $purchase = []): Response
    {
        return $this->answer(['elements' => [$purchase + [
            'purchaseId' => 155,
            'state' => 'SUCCESS',
            'amount' => 10000,
            'fee' => 500,
            'pspRrn' => 'rrn-1',
            'pspMaskedCardNumber' => '603799******1234',
            'pspHashedCardNumber' => 'ABC',
        ]]]);
    }

    public function testVerifyTellsTheFactsOfThePayment(): void
    {
        $facts = $this->payment([$this->answer(['status' => 'SUCCESSFUL']), $this->purchases()])
            ->amount(1000)->verify()->getFacts();

        $this->assertSame(10000, $facts->amount);
        $this->assertSame('rrn-1', $facts->referenceNumber);
        $this->assertSame('ABC', $facts->cardHash);
        $this->assertSame(500, $facts->fee);
    }

    public function testVerifyRefusesAnotherAmount(): void
    {
        $payment = $this->payment([$this->answer(['status' => 'SUCCESSFUL']), $this->purchases(['amount' => 9000])]);

        $this->assertInstanceOf(
            AmountMismatchException::class,
            $this->assertFails(self::PLAIN, static fn () => $payment->amount(1000)->verify())
        );
    }

    public function testAFailedLookupDoesNotFailAVerifiedPayment(): void
    {
        $receipt = $this->payment([
            $this->answer(['status' => 'SUCCESSFUL']),
            new ConnectException('Timed out', new HttpRequest('GET', 'https://napi.jibit.ir')),
        ])->amount(1000)->verify();

        $this->assertSame('155', $receipt->getReferenceId());
        $this->assertNull($receipt->getFacts()->amount);
    }

    #[DataProvider('verificationAnswers')]
    public function testVerifySortsTheAnswersOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->payment([$this->answer($answer)]);

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function verificationAnswers(): array
    {
        return [
            'failed' => [['status' => 'FAILED'], self::REFUSED],
            'unknown' => [['status' => 'UNKNOWN'], self::UNCLEAR],
            'not ready' => [['status' => 'NOT_VERIFIABLE'], self::PLAIN],
            'not found' => [['errors' => [['code' => 'purchase.not_found']]], self::REFUSED],
            'a server error' => [['errors' => [['code' => 'server.error']]], self::UNCLEAR],
        ];
    }

    public function testTheIdOfThePaymentStaysOnePartOfTheUrl(): void
    {
        $payment = $this->payment([$this->answer(['status' => 'FAILED'])])->transactionId('1/../2?x=1');

        $this->assertFails(self::REFUSED, static fn () => $payment->verify());
        $this->assertStringEndsWith('/purchases/1%2F..%2F2%3Fx%3D1/verify', $this->sentUrl(1));
    }

    public function testATokenWithoutItsRefreshTokenIsNotTaken(): void
    {
        $payment = $this->paymentWith('jibit', [$this->answer(['accessToken' => 'access'])], [
            'tokenStoragePath' => sys_get_temp_dir().'/multipay-jibit-'.bin2hex(random_bytes(6)),
        ])->transactionId('155');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertCount(1, $this->sent);
    }

    public function testVerifyNeedsTheTransactionIdOfThePayment(): void
    {
        $payment = $this->payment([])->transactionId('');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public function testAPaymentIsVerifiedOnce(): void
    {
        $answers = [['status' => 'ALREADY_VERIFIED'], ['errors' => [['code' => 'payment.already_verified']]]];

        foreach ($answers as $answer) {
            $payment = $this->payment([$this->answer($answer)]);

            $this->assertInstanceOf(
                PreviouslyVerifiedException::class,
                $this->assertFails(self::PLAIN, static fn () => $payment->verify())
            );
        }
    }

    public function testAPurchaseThatIsNotAcceptedIsRefused(): void
    {
        $payment = $this->payment([$this->answer(['errors' => [['code' => 'amount.not_enough']]], 400)]);

        $this->assertFails(self::REFUSED, static fn () => $payment->purchase(new Invoice()->amount(10)));
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfThePayment(array $purchase, PaymentStatus $expected): void
    {
        $this->assertSame($expected, $this->payment([$this->purchases($purchase)])->inquiry()->getStatus());
    }

    public static function states(): array
    {
        return [
            'in progress' => [['state' => 'IN_PROGRESS'], PaymentStatus::PENDING],
            'paid' => [['state' => 'READY_TO_VERIFY'], PaymentStatus::PAID],
            'complete' => [[], PaymentStatus::SETTLED],
            'refunded' => [['refunded' => true], PaymentStatus::REFUNDED],
            'reversed' => [['state' => 'REVERSED'], PaymentStatus::REFUNDED],
            'expired' => [['state' => 'EXPIRED'], PaymentStatus::FAILED],
            'unknown' => [['state' => 'UNKNOWN'], PaymentStatus::UNKNOWN],
        ];
    }

    public function testAnInquiryOfAnotherPurchaseFails(): void
    {
        $payment = $this->payment([$this->purchases(['purchaseId' => 156])]);

        $this->assertFails(self::PLAIN, static fn () => $payment->inquiry());
    }

    public function testItGivesAPartOfAPaymentBack(): void
    {
        $receipt = $this->payment([$this->answer(['refundId' => 155, 'batchId' => 'batch-1'])])->refund(200);

        $this->assertSame('155', $receipt->getReferenceId());
        $this->assertSame(['purchaseId' => '155', 'amount' => 2000], $this->sentJson(1));
        $this->assertStringEndsWith('/purchases/refund', $this->sentUrl(1));
    }

    #[DataProvider('refundErrors')]
    public function testARefundSortsTheErrorsOfTheGateway(string $code, string $kind): void
    {
        $payment = $this->payment([$this->answer(['errors' => [['code' => $code]]], 400)]);

        $this->assertFails($kind, static fn () => $payment->refund());
    }

    public static function refundErrors(): array
    {
        return [
            'not enough money' => ['balances.not_enough', self::REFUSED],
            'it exists' => ['transfer.already_exists', self::UNCLEAR],
            // or it was given back before
            'a wrong state' => ['purchase.invalid_state', self::PLAIN],
            'another error' => ['ip.not_trusted', self::PLAIN],
        ];
    }

    #[DataProvider('reversals')]
    public function testItReversesAPayment(array $answer): void
    {
        $payment = $this->payment([$this->answer($answer)]);

        $this->assertSame('155', $payment->reverse()->getReferenceId());
        $this->assertStringEndsWith('/purchases/reverse', $this->sentUrl(1));
        $this->assertNull($payment->reversalMinutes());
    }

    public static function reversals(): array
    {
        return [
            'reversed' => [['status' => 'SUCCESSFUL']],
            'reversed before' => [['status' => 'ALREADY_REVERSED']],
            'reversed before, as an error' => [['errors' => [['code' => 'purchase.already_reversed']]]],
        ];
    }

    #[DataProvider('failedReversals')]
    public function testAReversalSortsTheAnswersOfTheGateway(array $answer, string $kind): void
    {
        $payment = $this->payment([$this->answer($answer)]);

        $this->assertFails($kind, static fn () => $payment->reverse());
    }

    public static function failedReversals(): array
    {
        return [
            'not reversible' => [['status' => 'NOT_REVERSIBLE'], self::REFUSED],
            'not opened for the merchant' => [['errors' => [['code' => 'reverse.is_not_enabled']]], self::REFUSED],
            'unknown' => [['status' => 'UNKNOWN'], self::UNCLEAR],
        ];
    }
}
