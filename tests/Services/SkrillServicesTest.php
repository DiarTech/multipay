<?php

namespace Shetabit\Multipay\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Payment;

class SkrillServicesTest extends ServiceTestCase
{
    private const string PREPARED = '<?xml version="1.0"?><response><sid>session-1</sid></response>';

    /**
     * @param list<string> $answers
     */
    private function payment(array $answers): Payment
    {
        return $this->paymentWith(
            'skrill',
            array_map(fn (string $answer) => $this->answer($answer), $answers),
            ['merchantEmail' => 'shop@example.com', 'mqiPassword' => 'secret', 'currency' => 'EUR']
        )->amount(10)->transactionId('order-1');
    }

    private static function transaction(string $status): string
    {
        return "200\t\tOK\nstatus=$status&mb_transaction_id=333&amount=10&currency=EUR";
    }

    #[DataProvider('states')]
    public function testItSortsTheStatesOfATransaction(string $state, string|null $kind, PaymentStatus $status): void
    {
        $this->assertSame($status, $this->payment([self::transaction($state)])->inquiry()->getStatus());

        $payment = $this->payment([self::transaction($state)]);

        if ($kind === null) {
            $this->assertSame('333', $payment->verify()->getReferenceId());

            return;
        }

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function states(): array
    {
        return [
            ['2', null, PaymentStatus::SETTLED],
            ['0', self::UNCLEAR, PaymentStatus::PENDING],
            ['-1', self::REFUSED, PaymentStatus::CANCELED],
            ['-2', self::REFUSED, PaymentStatus::FAILED],
            ['-3', self::REFUSED, PaymentStatus::REFUNDED],
            ['7', self::UNCLEAR, PaymentStatus::UNKNOWN],
        ];
    }

    public function testItPreparesARefundAndDoesIt(): void
    {
        $receipt = $this->payment([
            self::PREPARED,
            '<?xml version="1.0"?><response><mb_amount>4</mb_amount><status>2</status></response>',
        ])->referenceId('333')->detail(['currency' => 'EUR', 'mb_currency' => 'EUR'])->refund(4);

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('2', $receipt->getDetail('status'));
        $this->assertSame('https://www.skrill.com/app/refund.pl', $this->sentUrl());

        parse_str((string) $this->sent[0]['request']->getBody(), $prepare);
        parse_str((string) $this->sent[1]['request']->getBody(), $refund);

        $this->assertSame([
            'action' => 'prepare',
            'email' => 'shop@example.com',
            'password' => md5('secret'),
            'transaction_id' => 'order-1',
            'amount' => '4',
        ], $prepare);
        $this->assertSame(['action' => 'refund', 'sid' => 'session-1'], $refund);
    }

    #[DataProvider('currencies')]
    public function testAPartIsOnlyRefundedInTheCurrencyOfTheAccount(string $answer, bool $isRefunded): void
    {
        $payment = $this->payment([
            $answer,
            self::PREPARED,
            '<?xml version="1.0"?><response><status>2</status></response>',
        ]);

        if ($isRefunded) {
            $this->assertSame('2', $payment->refund(4)->getDetail('status'));
            $this->assertCount(3, $this->sent);

            return;
        }

        // the plain text of the lookup is no clear answer for a refund
        $this->assertFails(self::UNCLEAR, static fn () => $payment->refund(4));
        $this->assertCount(1, $this->sent, 'nothing is refunded');
        $this->assertStringNotContainsString('refund', $this->sentUrl());
    }

    public static function currencies(): array
    {
        return [
            'the same' => [self::transaction('2').'&mb_currency=EUR', true],
            'another one' => [self::transaction('2').'&mb_currency=USD', false],
            'not told' => [self::transaction('2'), false],
            'not known' => ["403\t\tNot found", false],
        ];
    }

    /**
     * @param list<string> $answers
     */
    #[DataProvider('failedRefunds')]
    public function testItSortsARefundThatFailed(array $answers, string $kind): void
    {
        $payment = $this->payment($answers);

        $this->assertFails($kind, static fn () => $payment->refund());
        $this->assertCount(count($answers), $this->sent);
    }

    public static function failedRefunds(): array
    {
        $failed = static fn (string $error): string => "<response><status>-2</status><error>$error</error></response>";

        return [
            'denied' => [['<response><error><error_msg>REFUND_DENIED</error_msg></error></response>'], self::REFUSED],
            'no balance' => [[self::PREPARED, $failed('BALANCE_NOT_ENOUGH')], self::REFUSED],
            // the gateway gives it for a payment that was refunded before, too
            'generic' => [[self::PREPARED, '<?xml version="1.0"?>'.$failed('GENERIC_ERROR')], self::PLAIN],
            'broken' => [[self::PREPARED, '<response><status>'], self::UNCLEAR],
            'a page' => [[self::PREPARED, '<!DOCTYPE html><p>sorry<br>'], self::UNCLEAR],
        ];
    }
}
