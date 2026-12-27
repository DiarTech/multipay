<?php

namespace Shetabit\Multipay\Tests\Services;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Payment;

class TomanServicesTest extends ServiceTestCase
{
    private const array SETTINGS = [
        'base_url' => 'https://toman.test/v2',
        'shop_slug' => 'shop',
        'auth_code' => 'code',
        'data' => ['res_number' => '1'],
    ];

    private function payment(Response|\Throwable $answer, array $callback = []): Payment
    {
        return $this->paymentWith('toman', [$answer], self::SETTINGS, $callback)->transactionId('trace-1');
    }

    #[DataProvider('states')]
    public function testAnInquiryTellsTheStateOfTheDeal(
        string|int $state,
        string|int $subState,
        PaymentStatus $expected
    ): void {
        $inquiry = $this->payment($this->answer([
            'state' => $state,
            'sub_state' => $subState,
            'payable_amount' => 10000,
            'funded_at' => '2026-12-26T10:00:00+03:30',
        ]))->inquiry();

        $this->assertSame($expected, $inquiry->getStatus());
        $this->assertSame(10000, $inquiry->getFacts()->amount);
        $this->assertSame('2026-12-26 10:00', $inquiry->getFacts()->paidAt?->format('Y-m-d H:i'));
        $this->assertSame('https://toman.test/v2/users/me/shops/shop/deals/trace-1', $this->sentUrl());
    }

    public static function states(): array
    {
        return [
            'made' => ['created', 'init', PaymentStatus::PENDING],
            'paid' => ['funded', 'new', PaymentStatus::PAID],
            'paid, by number' => [2, 0, PaymentStatus::PAID],
            'verified' => ['funded', 'init', PaymentStatus::VERIFIED],
            'verified, by number' => [2, 1, PaymentStatus::VERIFIED],
            'sent' => ['funded', 'sent', PaymentStatus::VERIFIED],
            'waiting for the payer' => [2, 8, PaymentStatus::VERIFIED],
            'paid, in another way' => ['funded', 'whatever', PaymentStatus::UNKNOWN],
            'done' => ['success', 'buyer_accepted', PaymentStatus::SETTLED],
            'rejected by the seller' => ['failed', 'seller_rejected', PaymentStatus::CANCELED],
            'expired' => ['failed', 'expired', PaymentStatus::FAILED],
            'a complaint' => ['jury', 'init', PaymentStatus::VERIFIED],
            'another state' => ['frozen', '', PaymentStatus::UNKNOWN],
        ];
    }

    public function testADealIsCanceled(): void
    {
        $receipt = $this->payment($this->answer('', 204))->cancel();

        $this->assertSame('trace-1', $receipt->getReferenceId());
        $this->assertSame('PATCH', $this->sent[0]['request']->getMethod());
        $this->assertStringEndsWith('/deals/trace-1/reject', $this->sentUrl());
    }

    public function testOnlyAnEmptyAnswerOrTheDealConfirmsAChange(): void
    {
        $deal = static fn (string $state, string $subState, string $trace = 'trace-1'): string => json_encode(
            ['trace_number' => $trace, 'state' => $state, 'sub_state' => $subState]
        );
        $changed = ['verify' => $deal('funded', 'init'), 'cancel' => $deal('failed', 'seller_rejected')];
        $answers = [
            '{"message":"x"}',
            '{"trace_number":"trace-1","error":"not allowed"}',
            '{"trace_number":"trace-1","state":"funded"}',
            $deal('failed', 'expired'),
            $deal('funded', 'new'),
            $deal('funded', 'whatever'),
            '{"trace_number":"trace-1","state":"funded","sub_state":[]}',
            $deal('funded', 'init', 'trace-2'),
            $deal('failed', 'seller_rejected', 'trace-2'),
            'true',
            '"done"',
            'Sign in',
            '<html></html>',
        ];

        foreach (['verify', 'cancel'] as $step) {
            foreach ([...$answers, $changed[$step === 'verify' ? 'cancel' : 'verify']] as $body) {
                $payment = $this->payment($this->answer($body), ['state' => 'funded']);

                $this->assertFails(self::UNCLEAR, static fn () => $payment->{$step}());
            }

            foreach (['', '{}', $changed[$step]] as $body) {
                $receipt = $this->payment($this->answer($body), ['state' => 'funded'])->{$step}();

                $this->assertSame('trace-1', $receipt->getReferenceId());
            }
        }
    }

    #[DataProvider('failures')]
    public function testEveryServiceSortsAFailure(Response|\Throwable $answer, string $kind): void
    {
        foreach (['purchase', 'verify', 'inquiry', 'cancel'] as $service) {
            $payment = $this->payment($answer, ['state' => 'funded']);

            $this->assertFails($kind, static fn () => $payment->{$service}());
        }
    }

    public static function failures(): array
    {
        return [
            'an undocumented error' => [new Response(400, [], '{"detail":"no"}'), self::PLAIN],
            'the gateway failed' => [new Response(502, [], '<html></html>'), self::UNCLEAR],
            'no answer' => [new ConnectException('Timed out', new HttpRequest('GET', 'https://t.test')), self::UNCLEAR],
        ];
    }
}
