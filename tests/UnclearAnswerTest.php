<?php

namespace Shetabit\Multipay\Tests;

use ErrorException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Shetabit\Multipay\Constants\Feature;
use Shetabit\Multipay\Contracts\GatewayRefusal;
use Shetabit\Multipay\Contracts\UnclearAnswer;
use Shetabit\Multipay\Drivers\Behpardakht\Behpardakht;
use Shetabit\Multipay\Drivers\Parsian\Parsian;
use Shetabit\Multipay\Drivers\Saman\Saman;
use Shetabit\Multipay\Drivers\Sizpay\Sizpay;
use Shetabit\Multipay\Drivers\Yekpay\Yekpay;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Tests\Support\FakesGateway;
use Shetabit\Multipay\Tests\Support\Wsdl;

/**
 * No driver may take a timeout, an error page or an empty answer for a payment that succeeded, or for one that was
 * refused: neither when it buys, nor when it verifies.
 */
final class UnclearAnswerTest extends TestCase
{
    use FakesGateway;

    /**
     * What the payer comes back with from a successful payment, for the drivers that look at it before they ask.
     */
    private const array CALLBACKS = [
        'asanpardakht' => ['invoice' => '100'],
        'atipay' => [
            'state' => 'OK',
            'referenceNumber' => '100',
            'reservationNumber' => '100',
            'maskedPan' => '6037',
            'rrn' => '100',
        ],
        'behpardakht' => ['ResCode' => '0', 'RefId' => '100', 'SaleOrderId' => '5', 'SaleReferenceId' => '100'],
        'aqayepardakht' => ['tracking_number' => '100', 'transid' => '100'],
        'bitpay' => ['trans_id' => '100', 'id_get' => '100'],
        'daracard' => ['Token' => '100'],
        'digify' => ['merchant_order_id' => '5', 'order_uuid' => '100'],
        'digipay' => ['type' => '0', 'trackingCode' => '100', 'providerId' => '5'],
        'fanavacard' => ['token' => '100', 'RefNum' => '100', 'ResNum' => '5', 'transactionAmount' => '10000'],
        'gooyapay' => ['Authority' => '100', 'InvoiceID' => '5', 'PaymentStatus' => 'OK'],
        'irandargah' => ['authority' => '100', 'code' => '100', 'orderId' => '5'],
        'irankish' => [
            'responseCode' => '00',
            'retrievalReferenceNumber' => '100',
            'systemTraceAuditNumber' => '100',
            'token' => '100',
        ],
        'novinopay' => ['Authority' => '100', 'PaymentStatus' => 'OK'],
        'panapal' => ['Authority' => '100', 'InvoiceID' => '5', 'PaymentStatus' => 'OK'],
        'parsian' => ['status' => '0', 'Token' => '100'],
        'parspal' => ['status' => '100', 'receipt_number' => '100'],
        'pasargad' => ['invoiceId' => '100'],
        'paystar' => ['ref_num' => '100', 'tracking_code' => '100', 'card_number' => '6037'],
        'payping' => ['refid' => '100', 'data' => '{"paymentRefId":100}'],
        'refah' => ['status' => '0', 'Token' => '100', 'RRN' => '100'],
        'sadad' => ['ResCode' => '0', 'token' => '100', 'OrderId' => '5'],
        'saman' => ['ResNum' => '100', 'RefNum' => '100', 'SecurePan' => '6037'],
        'sep' => ['Status' => '2', 'RefNum' => '100', 'ResNum' => '100', 'Token' => '100'],
        'sepehr' => ['respcode' => '0', 'digitalreceipt' => '100', 'rrn' => '100'],
        'shepa' => ['status' => 'success', 'token' => '100'],
        'sizpay' => ['ResCod' => '00', 'Token' => '100'],
        'stripe' => ['session_id' => '100'],
        'toman' => ['state' => 'funded'],
        'torobpay' => ['state' => 'OK'],
        'vandar' => ['payment_status' => 'OK', 'token' => '100'],
        'vibe' => ['result' => 'success', 'ref_id' => '100'],
        'xendit' => ['external_id' => '100', 'id' => '100', 'invoice_id' => '100'],
        'zibal' => ['success' => '1', 'status' => '2', 'trackId' => '100'],
    ];

    /**
     * What the drivers ask for besides the amount.
     */
    private const array DETAILS = [
        'mobile' => '989120000000',
        'phone' => '989120000000',
        'email' => 'payer@example.com',
        'description' => 'An order',
        'name' => 'Payer',
        'order_id' => '5',
        'referenceCode' => '100',
        'items' => [['name' => 'A product', 'count' => 1, 'amount' => 2000, 'url' => 'https://shop.test']],
        'cartList' => [['shippingAmount' => 0, 'totalAmount' => 2000, 'cartItems' => []]],
        'data' => [
            'goods_amount' => 2000,
            'tax' => 0,
            'items' => [[
                'id' => '1',
                'name' => 'A product',
                'price' => 2000,
                'quantity' => 1,
                'discount' => 0,
                'category' => 12,
            ]],
        ],
    ];

    /**
     * What the features ask for besides that.
     */
    private const array FEATURE_DETAILS = [
        'type' => 5,
        'invoiceNumber' => '5',
        'deliveryDate' => '2026-12-26',
        'products' => ['A product'],
        'purchaseProviderId' => '5',
        'providerId' => '6',
        'refundKey' => 'refund-1',
        'refundReason' => 'REQUESTED_BY_CUSTOMER',
        'refundAddress' => 'address',
        'transId' => '100',
        'transaction_id' => '100',
        'captureId' => '100',
        'payment_id' => '100',
        'token' => '100',
        'RefNum' => '100',
        'SaleOrderId' => '5',
        'localInvoiceId' => '100',
        'digitalreceipt' => '100',
        'systemTraceAuditNumber' => '100',
        'traceNo' => '100',
        'uuid' => '100',
        'urlId' => '100',
    ];

    /**
     * What lets a feature get as far as its gateway.
     */
    private const array FEATURE_SETTINGS = [
        'zibal' => ['accessToken' => 'token', 'refundAccountId' => '1'],
        'vandar' => ['accessToken' => 'token', 'business' => 'shop'],
    ];

    /**
     * The answer to a login, by the names of every gateway that has one.
     */
    private const array LOGIN = [
        'access_token' => 'token-1',
        'accessToken' => 'token-1',
        'refreshToken' => 'token-2',
        'token' => 'token-1',
        'expires_in' => 3600,
        'resultCode' => 0,
        'resultMsg' => 'Successful',
        'success' => true,
        'result' => ['token' => 'token-1'],
    ];

    /**
     * The end of the url of the login, for the drivers that have one.
     */
    private const array LOGIN_URLS = [
        'bajet' => '/jetpay/token',
        'digipay' => '/oauth/token',
        'jibit' => '/tokens',
        'pasargad' => '/token/getToken',
        'paypal' => '/oauth2/token',
        'rayanpay' => '/token',
        'snapppay' => '/oauth/token',
        'torobpay' => '/oauth/token',
    ];

    /**
     * Bodies that say nothing.
     */
    private const array NOTHING = ['', '{}', 'null'];

    protected function setUp(): void
    {
        parent::setUp();

        // the frameworks turn the warnings of PHP into exceptions, which must not hide what became of a payment
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ((error_reporting() & $level) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    #[DataProvider('drivers')]
    public function testAPurchaseWithoutAClearAnswerIsUnclear(string $driver, Response|ConnectException $answer): void
    {
        $payment = $this->paymentWith($driver, array_fill(0, 9, $answer), $this->settingsOf($driver));

        try {
            $payment->purchase($this->invoiceOf());

            // it only sends the purchase when the payer goes to pay
            if ($driver === 'pasargad') {
                $payment->pay();
            }
        } catch (PurchaseFailedException $exception) {
            $this->assertInstanceOf(UnclearAnswer::class, $exception, (string) $exception);
            $this->assertNotEmpty($this->sent, 'The driver sent no request with the handler of the application.');

            return;
        }

        $this->fail('The driver took the answer for a purchase.');
    }

    #[DataProvider('drivers')]
    public function testAVerificationWithoutAClearAnswerIsUnclear(
        string $driver,
        Response|ConnectException $answer
    ): void {
        if ($driver === 'toman'
            && $answer instanceof Response
            && in_array((string) $answer->getBody(), self::NOTHING, true)
        ) {
            $this->markTestSkipped('Toman answers a verified deal without a body.');
        }

        $payment = $this->paymentWith(
            $driver,
            array_fill(0, 9, $answer),
            $this->settingsOf($driver),
            self::CALLBACKS[$driver] ?? []
        );

        try {
            $payment->amount(1000)->detail(self::DETAILS)->transactionId('100')->verify();
        } catch (InvalidPaymentException $exception) {
            $this->assertInstanceOf(UnclearAnswer::class, $exception, (string) $exception);
            $this->assertNotEmpty($this->sent, 'The driver sent no request with the handler of the application.');

            return;
        }

        $this->fail('The driver took the answer for a payment.');
    }

    /**
     * A proxy, or a service that changed, may answer with a document of its own. That is neither a success nor a refusal.
     */
    #[DataProvider('steps')]
    public function testAMessageAloneIsNoSuccessAndNoRefusal(string $driver, Feature|string $step, int $status): void
    {
        if ($driver === 'etebarino' && $status === 200) {
            $this->markTestSkipped('Etebarino has no document that tells how it answers.');
        }

        $isLogin = static fn (RequestInterface $request): bool => isset(self::LOGIN_URLS[$driver])
            && str_ends_with($request->getUri()->getPath(), self::LOGIN_URLS[$driver]);
        $payment = $this->paymentWith(
            $driver,
            array_fill(0, 9, static fn (RequestInterface $request): Response => $isLogin($request)
                ? new Response(200, [], json_encode(self::LOGIN, JSON_THROW_ON_ERROR))
                : new Response($status, [], '{"message":"Something happened"}')),
            array_merge($this->settingsOf($driver), self::FEATURE_SETTINGS[$driver] ?? []),
            self::CALLBACKS[$driver] ?? []
        );

        if ($step !== 'purchase') {
            $payment->amount(1000)
                ->detail([...self::DETAILS, ...self::FEATURE_DETAILS])
                ->transactionId('100')
                ->referenceId('100');
        }

        try {
            $this->take($payment, $driver, $step);
        } catch (PurchaseFailedException|InvalidPaymentException $exception) {
            $this->assertNotInstanceOf(GatewayRefusal::class, $exception, (string) $exception);
            $this->assertNotEmpty($this->sent, 'The driver sent no request: '.$exception->getMessage());
            $this->assertFalse(
                $isLogin(end($this->sent)['request']),
                'The driver only logged in: '.end($this->sent)['request']->getUri().' '.$exception->getMessage()
            );

            return;
        }

        $this->fail('The driver took the answer for a success.');
    }

    private function take(Payment $payment, string $driver, Feature|string $step): void
    {
        if ($step === 'purchase') {
            $payment->purchase($this->invoiceOf());

            // it only sends the purchase when the payer goes to pay
            if ($driver === 'pasargad') {
                $payment->pay();
            }

            return;
        }

        match ($step) {
            'verify' => $payment->verify(),
            Feature::INQUIRY => $payment->inquiry(),
            Feature::CHECK_ELIGIBILITY => $payment->checkEligibility(),
            Feature::SETTLE => $payment->settle(),
            Feature::CANCEL => $payment->cancel(),
            Feature::REFUND => $payment->refund(),
            Feature::REVERSE => $payment->reverse(),
            Feature::UPDATE => $payment->update(),
            Feature::INQUIRE_REFUND => $payment->inquireRefund('refund-1'),
        };
    }

    /**
     * @return iterable<string, array{string, Feature|string, int}>
     */
    public static function steps(): iterable
    {
        foreach (array_keys(self::packageConfig()['map']) as $driver) {
            if (in_array($driver, ['local', 'nano'], true)) {
                continue;
            }

            foreach (['purchase', 'verify', ...(new Payment())->via($driver)->features()] as $step) {
                foreach ([200, 403] as $status) {
                    $name = $step instanceof Feature ? $step->name : $step;

                    yield "$name of $driver with $status" => [$driver, $step, $status];
                }
            }
        }
    }

    /**
     * @return iterable<string, array{string, Response|ConnectException}>
     */
    public static function drivers(): iterable
    {
        $answers = [
            'a timeout' => new ConnectException(
                'Connection timed out',
                new HttpRequest('POST', 'https://gateway.test')
            ),
            'an error of the server' => new Response(500, [], '{"error":"Internal server error"}'),
            'too many requests' => new Response(429, [], '{"message":"Too many requests"}'),
            'an error page' => new Response(200, [], '<!DOCTYPE html><html><body>Service unavailable</body></html>'),
            'an empty body' => new Response(200, [], ''),
            'an empty object' => new Response(200, [], '{}'),
            'null' => new Response(200, [], 'null'),
            'a broken body' => new Response(200, [], '{"status":100,"data":{"ref'),
        ];

        // Nano has no purchase to send, and Local no gateway
        foreach (array_keys(self::packageConfig()['map']) as $driver) {
            foreach (in_array($driver, ['local', 'nano'], true) ? [] : $answers as $name => $answer) {
                yield $driver.' with '.$name => [$driver, $answer];
            }
        }
    }

    private static function packageConfig(): array
    {
        return require __DIR__.'/../config/payment.php';
    }

    private function invoiceOf(): Invoice
    {
        return (new Invoice())->uuid('5')->amount(2000)->detail(self::DETAILS);
    }

    /**
     * Settings that let the driver get as far as its gateway.
     *
     * @return array<string, mixed>
     */
    private function settingsOf(string $driver): array
    {
        $cache = sys_get_temp_dir().'/multipay-unclear-'.bin2hex(random_bytes(6));
        $key = static fn (): string => openssl_pkey_get_details(openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]))['key'];
        $six = ['terminalId', 'userName', 'userPassword', 'orderId', 'saleOrderId', 'saleReferenceId'];

        return match ($driver) {
            'behpardakht' => ['http' => ['wsdl' => [
                'https://bpm.shaparak.ir'.Behpardakht::PURCHASE_URL => Wsdl::wrapped('https://bpm.test', [
                    'bpPayRequest' => [['terminalId', 'amount', 'orderId'], ['return']],
                    'bpVerifyRequest' => [$six, ['return']],
                    'bpSettleRequest' => [$six, ['return']],
                    'bpInquiryRequest' => [$six, ['return']],
                    'bpRefundRequest' => [[...$six, 'refundAmount'], ['return']],
                    'bpReversalRequest' => [$six, ['return']],
                ]),
            ]]],
            'parsian' => ['http' => ['wsdl' => [
                'https://pec.shaparak.ir'.Parsian::PURCHASE_URL => Wsdl::wrapped('https://pec.test/sale', [
                    'SalePaymentRequest' => [['requestData'], ['SalePaymentRequestResult']],
                ]),
                'https://pec.shaparak.ir'.Parsian::VERIFICATION_URL => Wsdl::wrapped('https://pec.test/confirm', [
                    'ConfirmPayment' => [['requestData'], ['ConfirmPaymentResult']],
                ]),
            ]]],
            'saman' => ['http' => ['wsdl' => [
                'https://sep.shaparak.ir'.Saman::PURCHASE_URL => Wsdl::rpc('https://sep.test/token', [
                    'RequestToken' => ['MID', 'ResNum', 'Amount', 'CellNumber'],
                ]),
                'https://sep.shaparak.ir'.Saman::VERIFICATION_URL => Wsdl::rpc('https://sep.test/verify', [
                    'VerifyTransaction' => ['RefNum', 'MID'],
                    'reverseTransaction1' => ['RefNum', 'MID', 'Password', 'Amount'],
                    'reverseTransaction' => ['RefNum', 'MID', 'UserName', 'Password'],
                ]),
            ]]],
            'sizpay' => ['http' => ['wsdl' => [
                'https://rt.sizpay.ir'.Sizpay::PURCHASE_URL => Wsdl::wrapped('https://sizpay.test', [
                    'GetToken2' => [['MerchantID', 'Amount'], ['GetToken2Result']],
                    'Confirm2' => [['MerchantID', 'Token'], ['Confirm2Result']],
                ]),
            ]]],
            'yekpay' => ['http' => ['wsdl' => [
                'https://gate.yekpay.com'.Yekpay::PURCHASE_URL => Wsdl::rpc('https://yekpay.test', [
                    'request' => ['data'],
                    'verify' => ['data'],
                ]),
            ]]],
            'irankish' => [
                'pubKey' => $key(),
                'terminalId' => '08000000',
                'password' => '0123456789ABCDEF',
                'acceptorId' => '1',
            ],
            'vibe' => ['apiKey' => 'key', 'callbackUrl' => 'https://shop.test/callback'],
            'azki' => ['key' => str_repeat('ab', 32)],
            'bajet' => [
                'apiUrl' => 'https://bajet.test',
                'username' => 'merchant',
                'password' => 'secret',
                'terminalId' => '1',
            ],
            'jibit' => ['tokenStoragePath' => $cache],
            'parspal', 'digify' => ['cachePath' => $cache],
            default => [],
        };
    }
}
