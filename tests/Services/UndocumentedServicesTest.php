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

/**
 * The gateways without a public document: nothing but a success that says so may count as one.
 */
class UndocumentedServicesTest extends ServiceTestCase
{
    private const array REFAH_CALLBACK = ['RRN' => '100', 'status' => '0', 'Token' => 'token-1'];

    /**
     * @param list<Response> $answers
     */
    private function azki(array $answers): Payment
    {
        return $this->paymentWith('azki', $answers, ['key' => str_repeat('ab', 32)])->amount(1000);
    }

    private function ticket(mixed $status): Response
    {
        return $this->answer(['rsCode' => 0, 'result' => ['status' => $status]]);
    }

    #[DataProvider('emptyAnswers')]
    public function testAzkiTakesOnlyAConfirmationForOne(string $body, string $kind): void
    {
        $payment = $this->azki([$this->ticket(8), $this->answer($body)])->transactionId('ticket-1');

        $this->assertFails($kind, static fn () => $payment->verify());
        $this->assertCount(2, $this->sent);
    }

    #[DataProvider('emptyAnswers')]
    public function testEtebarinoTakesOnlyAConfirmationForOne(string $body, string $kind): void
    {
        $payment = $this->paymentWith('etebarino', [$this->answer($body)])
            ->detail(['referenceCode' => 'reference-1', 'uuid' => 5]);

        // without a document, only what tells of an error is known to be none
        if ($body === '{"message":"not verified"}') {
            $this->assertSame('reference-1', $payment->verify()->getReferenceId());

            return;
        }

        $this->assertFails($kind, static fn () => $payment->verify());
    }

    public static function emptyAnswers(): array
    {
        return [
            'nothing' => ['', self::UNCLEAR],
            'a page' => ['<!DOCTYPE html><html><body>Maintenance</body></html>', self::UNCLEAR],
            'an empty object' => ['{}', self::UNCLEAR],
            'no' => ['false', self::PLAIN],
            'an error' => ['{"error":"not paid"}', self::PLAIN],
            'only a message' => ['{"message":"not verified"}', self::PLAIN],
        ];
    }

    public function testEtebarinoTakesNoErrorForAToken(): void
    {
        $payment = $this->paymentWith('etebarino', [$this->answer(['error' => 'refused'])])->amount(1000);

        $this->assertFails(self::PLAIN, static fn () => $payment->purchase());
    }

    public function testEtebarinoAsksAboutNoPaymentWithoutItsReference(): void
    {
        $payment = $this->paymentWith('etebarino', []);

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    #[DataProvider('verifiedStatuses')]
    public function testAzkiRecognizesATicketThatWasVerifiedBefore(int|string $status): void
    {
        $payment = $this->azki([$this->ticket($status)])->transactionId('ticket-1');
        $exception = $this->assertFails(self::PLAIN, static fn () => $payment->verify());

        $this->assertInstanceOf(PreviouslyVerifiedException::class, $exception);
        $this->assertSame('ticket-1', $exception->getReceipt()?->getReferenceId());
        $this->assertCount(1, $this->sent);
    }

    public static function verifiedStatuses(): array
    {
        return ['verified' => [2], 'settled' => ['6'], 'waiting for its settlement' => [9]];
    }

    #[DataProvider('otherStatuses')]
    public function testAzkiVerifiesNoOtherTicket(mixed $status): void
    {
        $payment = $this->azki([$this->ticket($status)])->transactionId('ticket-1');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertCount(1, $this->sent);
    }

    public static function otherStatuses(): array
    {
        return ['canceled' => [5], 'none' => [null], 'a list' => [[8]], 'text' => ['8th']];
    }

    public function testAzkiConvertsTheItemsOfARepeatedPurchaseOnce(): void
    {
        $answer = ['rsCode' => 0, 'result' => ['ticket_id' => 'ticket-1', 'payment_uri' => 'https://azki.test']];
        $payment = $this->azki([$this->answer($answer), $this->answer($answer)])->detail([
            'mobile' => '09120000000',
            'items' => [['name' => 'a product', 'count' => 1, 'amount' => 1000]],
        ]);
        $payment->purchase();
        $payment->purchase();

        $this->assertSame(10000, $this->sentJson()['items'][0]['amount']);
        $this->assertSame(10000, $this->sentJson(1)['items'][0]['amount']);
    }

    public function testAzkiFailsWithoutATicket(): void
    {
        $payment = $this->azki([$this->answer(['rsCode' => 0, 'result' => []])])->detail([
            'mobile' => '09120000000',
            'items' => [['name' => 'a product', 'amount' => 1000]],
        ]);

        $this->assertFails(self::PLAIN, static fn () => $payment->purchase());
    }

    #[DataProvider('refahCallbacks')]
    public function testRefahAsksOnlyAboutThePaymentOfTheInvoice(array $callback): void
    {
        $payment = $this->paymentWith('refah', [], [], $callback + self::REFAH_CALLBACK)
            ->amount(1000)->transactionId('token-1');

        $this->assertFails(self::PLAIN, static fn () => $payment->verify());
        $this->assertSame([], $this->sent);
    }

    public static function refahCallbacks(): array
    {
        return [
            'another payment' => [['Token' => 'token-2']],
            'no token' => [['Token' => '']],
            'a list as the token' => [['Token' => ['token-1']]],
            'text as the status' => [['status' => 'abc']],
            'a list as the status' => [['status' => ['0']]],
            'a list as the reference' => [['RRN' => ['100']]],
        ];
    }

    public function testRefahVerifiesThePaymentOfTheInvoice(): void
    {
        $receipt = $this->paymentWith('refah', [
            $this->answer(['success' => true, 'data' => ['rrn' => '333']]),
        ], [], self::REFAH_CALLBACK)->amount(1000)->transactionId('token-1')->verify();

        $this->assertSame('333', $receipt->getReferenceId());
        $this->assertSame('token-1', $this->sentJson()['token']);
    }

    public function testRefahDoesNotTakeTheReferenceNumberOfTheCallback(): void
    {
        $receipt = $this->paymentWith('refah', [
            $this->answer(['success' => true]),
        ], [], self::REFAH_CALLBACK)->amount(1000)->transactionId('token-1')->verify();

        $this->assertSame('token-1', $receipt->getReferenceId());
    }

    public function testThePaymentIdOfPayfaStaysOnePartOfTheUrl(): void
    {
        $this->paymentWith('payfa', [$this->answer(['transactionId' => '333'])], [], ['paymentId' => '../x?y'])
            ->amount(1000)->verify();

        $this->assertStringEndsWith('/Verify/..%2Fx%3Fy', $this->sentUrl());
    }

    #[DataProvider('callbackFields')]
    public function testAnOddCallbackIsNotAskedAbout(string $driver, string $field): void
    {
        foreach ([null, '', ['100']] as $value) {
            $payment = $this->paymentWith($driver, [], [], [$field => $value])->amount(1000);

            $this->assertFails(self::PLAIN, static fn () => $payment->verify());
            $this->assertSame([], $this->sent);
        }
    }

    public static function callbackFields(): array
    {
        return [['payfa', 'paymentId'], ['minipay', 'Authority'], ['local', 'transactionId']];
    }

    #[DataProvider('silentAnswers')]
    public function testAnAnswerWithoutItsFieldsIsNoSuccess(string $driver, string $step, array $answers): void
    {
        $payment = $this->paymentWith($driver, array_map($this->answer(...), $answers))
            ->amount(20000)
            ->transactionId('100')
            ->detail(['mobile' => '989120000000', 'cartList' => []]);

        $this->assertFails(self::PLAIN, static fn () => $payment->{$step}());
        $this->assertCount(count($answers), $this->sent);
    }

    public static function silentAnswers(): array
    {
        $login = ['access_token' => 'token'];

        return [
            'payfa' => ['payfa', 'verify', [['message' => 'no']]],
            'payfa with an empty number' => ['payfa', 'verify', [['transactionId' => '']]],
            'minipay with no as the number' => ['minipay', 'verify', [['data' => ['id' => false]]]],
            'rayanpay with zero as the number' => ['rayanpay', 'verify', [['token' => '1'], ['paymentId' => 0]]],
            'minipay' => ['minipay', 'verify', [['message' => 'no']]],
            'rayanpay' => ['rayanpay', 'verify', [['token' => '1'], ['message' => 'no']]],
            'rayanpay without a form' => ['rayanpay', 'purchase', [['token' => '1'], ['token' => '1'], ['a' => 'no']]],
            'snapppay without a word' => ['snapppay', 'verify', [$login, ['response' => ['transactionId' => 'x']]]],
            'snapppay with text' => [
                'snapppay', 'verify', [$login, ['successful' => 'false', 'response' => ['transactionId' => 'x']]],
            ],
            'a purchase of snapppay' => [
                'snapppay', 'purchase', [$login, ['response' => ['paymentToken' => 'x', 'paymentPageUrl' => 'y']]],
            ],
            'a purchase of snapppay without a token' => [
                'snapppay', 'purchase', [$login, ['successful' => true, 'response' => []]],
            ],
        ];
    }

    public function testAPaymentOfSnappPayThatAnInquiryFoundKeepsItsToken(): void
    {
        $receipt = $this->paymentWith('snapppay', [
            $this->answer(['access_token' => 'token']),
            new ConnectException('Timed out', new HttpRequest('POST', '/')),
            $this->answer(['successful' => true, 'response' => ['status' => 'VERIFY']]),
        ])->amount(1000)->transactionId('payment-1')->verify();

        $this->assertSame('payment-1', $receipt->getReferenceId());
    }

    public function testAVerifiedPaymentOfSnappPayKeepsItsTokenWithoutATransactionId(): void
    {
        $receipt = $this->paymentWith('snapppay', [
            $this->answer(['access_token' => 'token']),
            $this->answer(['successful' => true]),
        ])->amount(1000)->transactionId('payment-1')->verify();

        $this->assertSame('payment-1', $receipt->getReferenceId());
    }

    public function testDigifyIsAskedWithTheOrderOfThePurchaseAndNotTheOneOfTheBrowser(): void
    {
        $payment = $this->paymentWith('digify', [
            $this->answer(['order_uuid' => 'uuid-1', 'order_start_url' => 'https://digify.test/pay']),
            $this->answer(['is_paid' => true, 'status' => 9, 'reference_code' => 'reference-1']),
        ], ['baseUrl' => 'https://digify.test'], ['order_uuid' => 'uuid-1', 'merchant_order_id' => 'another']);

        $payment->purchase(new Invoice()->uuid('order-1')->amount(1000));
        $payment->verify();

        $this->assertSame(['merchant_unique_id' => 'order-1'], $this->sentJson(1));
    }

    public function testALoginOfSnappPayWithoutATokenIsNoLogin(): void
    {
        foreach ([['error' => 'x'], ['access_token' => ''], ['access_token' => ['x']]] as $answer) {
            $payment = $this->paymentWith('snapppay', [$this->answer($answer)])
                ->amount(1000)
                ->transactionId('token-1');

            $this->assertFails(self::PLAIN, static fn () => $payment->verify());
            $this->assertCount(1, $this->sent);
        }
    }

    public function testTheAmountOfDaracardFollowsItsCurrency(): void
    {
        foreach ([[IranCurrency::TOMAN, 10000], [IranCurrency::RIAL, 1000]] as [$currency, $expected]) {
            $this->paymentWith('daracard', [$this->answer(['ResultData' => ['PurchaseToken' => 'token-1']])], [
                'currency' => $currency,
                'merchantId' => base64_encode('123456789012345678901234'),
            ])->purchase(new Invoice()->amount(1000));

            $this->assertSame($expected, $this->sentJson()['Amount']);
        }
    }

    public function testTheCallbackOfRayanpayKeepsItsOwnQuery(): void
    {
        $this->paymentWith('rayanpay', [
            $this->answer(['accessToken' => 'token-1']),
            $this->answer(['accessToken' => 'token-1']),
            $this->answer(['bankRedirectHtml' => '<input name="RefId" value="ref-1">']),
        ], ['callbackUrl' => 'https://shop.test/callback?order=5'])
            ->purchase(new Invoice()->amount(20000)->detail('mobile', '989120000000'));

        $callback = $this->sentJson(count($this->sent) - 1)['callbackUrl'];

        $this->assertStringStartsWith('https://shop.test/callback?order=5&referenceId=', $callback);
        $this->assertSame(1, substr_count($callback, '?'));
    }
}
