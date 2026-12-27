<?php

namespace Shetabit\Multipay\Tests\Drivers;

use PHPUnit\Framework\Attributes\DataProvider;
use Shetabit\Multipay\Drivers\Daracard\Daracard;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Tests\Support\StubServer;

/**
 * The driver builds its http client inside the method that uses it, so it is
 * pointed at the stub http server by overwriting the gateway urls in its settings.
 */
class DaracardTest extends DriverTestCase
{
    private StubServer $server;

    protected function setUp() : void
    {
        parent::setUp();

        $this->server = $this->stubServer();
    }

    protected function driverName() : string
    {
        return 'daracard';
    }

    protected function driverClass() : string
    {
        return Daracard::class;
    }

    protected function settings(array $overrides = []) : array
    {
        return parent::settings(array_merge([
            'normalBaseUrl' => $this->server->url(''),
            // the merchant id is used as a base64 encoded triple DES key
            'merchantId' => base64_encode('123456789012345678901234'),
            'terminalId' => 'terminal-1',
            'orderId' => 'order-1',
        ], $overrides));
    }

    public function testPurchaseSendsTheInvoiceToTheGateway(): void
    {
        $this->server->queue([
            $this->stubResponse(['ResultData' => ['PurchaseToken' => 'token-1']]),
        ]);

        $driver = $this->driver();

        $driver->detail('description', 'a description')->amount(1000)->purchase();

        $request = $this->server->requests()[0];
        $body = json_decode($request['body'], true);

        $this->assertSame(Daracard::PURCHASE_URL, $request['uri']);
        $this->assertSame('terminal-1', $body['TerminalId']);
        $this->assertSame('order-1', $body['OrderId']);
        $this->assertSame(10000, $body['Amount']);
        $this->assertSame('a description', $body['description']);
        $this->assertSame($this->settings()['callbackUrl'], $body['ReturnUrl']);
        $this->assertNotEmpty($body['SignData']);
        $this->assertNotEmpty($body['LocalDateTime']);
    }

    public function testPurchaseSendsNoNoiseOfAFloat(): void
    {
        $this->server->queue([
            $this->stubResponse(['ResultData' => ['PurchaseToken' => 'token-1']]),
        ]);

        $this->driver()->amount(700000 * 1.1)->purchase();

        $this->assertStringContainsString('"Amount":7700000,', $this->server->requests()[0]['body']);
    }

    public function testPurchaseKeepsTheResponseOfTheGatewayAsTransactionId(): void
    {
        $response = ['ResultData' => ['PurchaseToken' => 'token-1']];

        $this->server->queue([$this->stubResponse($response)]);

        $driver = $this->driver();

        $this->assertSame(json_encode($response), $driver->amount(1000)->purchase());
    }

    public function testPurchaseKeepsTheUuidOfTheInvoice(): void
    {
        $this->server->queue([$this->stubResponse(['ResultData' => ['PurchaseToken' => 'token-1']])]);

        $driver = $this->driver([], (new Invoice)->uuid('order-1'));
        $driver->amount(1000)->purchase();

        $this->assertSame('order-1', $driver->getInvoice()->getUuid());
    }

    public function testPurchaseFailsWhenTheGatewayRefusesTheRequest(): void
    {
        $this->server->queue([$this->rawStubResponse('the terminal is not valid', 400)]);

        $driver = $this->driver();

        $this->expectException(PurchaseFailedException::class);
        $this->expectExceptionMessage('the terminal is not valid');

        $driver->amount(1000)->purchase();
    }

    #[DataProvider('refusedPurchases')]
    public function testPurchaseFailsWhenTheGatewayGivesNoToken(array $answer, string $message): void
    {
        $this->server->queue([$this->stubResponse($answer)]);
        $driver = $this->driver();

        $this->expectException(PurchaseFailedException::class);
        $this->expectExceptionMessage($message);

        $driver->amount(1000)->purchase();
    }

    public static function refusedPurchases(): array
    {
        return [
            'with a message' => [['resultCode' => 5, 'resultMessage' => 'no terminal'], 'no terminal'],
            'silent' => [['ResultData' => null], 'The gateway gave no token for the payment.'],
        ];
    }

    public function testPayRedirectsToTheGatewayWithThePurchaseToken(): void
    {
        $invoice = (new Invoice)->transactionId(json_encode(['ResultData' => ['PurchaseToken' => 'token-1']]));

        $form = $this->driver([], $invoice)->pay();

        $this->assertSame(rtrim($this->settings()['normalBaseUrl'], '/').Daracard::PAYMENT_URL, $form->getAction());
        $this->assertSame('GET', $form->getMethod());
        $this->assertSame(['token' => 'token-1'], $form->getInputs());
    }

    public function testPayFallsBackToTheTransactionIdWhenItIsNoPurchaseResponse(): void
    {
        $form = $this->driver([], (new Invoice)->transactionId('token-1'))->pay();

        $this->assertSame(['token' => 'token-1'], $form->getInputs());
    }

    public function testVerifyReturnsAReceipt(): void
    {
        $this->fakeRequest(['Token' => 'token-1']);

        $this->server->queue([
            $this->stubResponse([
                'resultCode' => 0,
                'resultMessage' => 'the payment was successful',
                'IssuerRRN' => 'issuer-1',
                'AcquirerRRN' => 'acquirer-1',
            ]),
        ]);

        $driver = $this->driver();

        $receipt = $driver->detail('referenceCode', 'reference-1')->verify();

        $this->assertSame('daracard', $receipt->getDriver());
        $this->assertSame('reference-1', $receipt->getReferenceId());
        $this->assertSame(
            'IssuerRRN: issuer-1, AcquirerRRN: acquirer-1',
            $receipt->getDetail('referenceNo')
        );

        $request = $this->server->requests()[0];

        $this->assertSame(Daracard::VERIFICATION_URL, $request['uri']);
        $this->assertSame(['Token' => 'token-1'], json_decode($request['body'], true));
    }

    #[DataProvider('transactionIds')]
    public function testVerifyRefusesTheTokenOfAnotherPurchase(string $transactionId, string $token, bool $isOwn): void
    {
        $this->fakeRequest(['Token' => $token]);
        $this->server->queue([$this->stubResponse(['resultCode' => 0, 'AcquirerRRN' => 'acquirer-1'])]);

        $driver = $this->driver([], (new Invoice)->transactionId($transactionId));

        if (!$isOwn) {
            $this->expectException(InvalidPaymentException::class);
        }

        $this->assertSame('acquirer-1', $driver->verify()->getReferenceId());
    }

    public static function transactionIds(): array
    {
        $purchase = json_encode(['ResultData' => ['PurchaseToken' => 'token-1']]);

        return [
            'the purchase' => [$purchase, 'token-1', true],
            'the purchase, and another token' => [$purchase, 'token-2', false],
            'a purchase without a token' => ['{"ResultData":{}}', 'token-1', false],
            'the token' => ['token-1', 'token-1', true],
            'another token' => ['token-1', 'token-2', false],
        ];
    }

    #[DataProvider('refusedVerifications')]
    public function testVerifyFailsWithTheMessageOfTheGateway(array $answer, string $message, int $code): void
    {
        $this->fakeRequest(['Token' => 'token-1']);

        $this->server->queue([$this->stubResponse($answer)]);

        $driver = $this->driver();

        $this->expectException(InvalidPaymentException::class);
        $this->expectExceptionMessage($message);
        $this->expectExceptionCode($code);

        $driver->verify();
    }

    public static function refusedVerifications(): array
    {
        return [
            'message of the gateway' => [
                ['resultCode' => -1, 'resultMessage' => 'the token is not valid'],
                'the token is not valid',
                -1,
            ],
            'silent gateway' => [['resultCode' => 5], 'خطای ناشناخته ای رخ داده است.', 5],
        ];
    }
}
