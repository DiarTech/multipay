<?php

namespace Shetabit\Multipay\Drivers\Daracard;

use Carbon\Carbon;
use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\IranCurrency;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Http\Answer;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;

class Daracard extends Driver
{
    public const string PURCHASE_URL = '/api/v0/Request/PaymentRequest/';
    public const string PAYMENT_URL = '/#/purchase/';
    public const string VERIFICATION_URL = '/api/v0/Advice/Verify/';

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
    }

    public function purchase(): string|int|null
    {
        $result = $this->token();

        if (!isset($result['status_code']) || $result['status_code'] != 200) {
            $this->purchaseFailed($result['content']);
        }

        if (!Answer::isToken($result['content']) && !Answer::hasMeaning($result['content'])) {
            throw new PurchaseFailedException('The gateway gave no token for the payment.');
        }

        $answer = json_decode($result['content'], true);

        // the gateway tells a refusal with a successful http status too
        if (is_array($answer) && empty($answer['ResultData']['PurchaseToken'])) {
            $message = $answer['resultMessage'] ?? null;

            $this->purchaseFailed(is_string($message) ? $message : 'The gateway gave no token for the payment.');
        }

        $this->invoice->transactionId($result['content']);

        return $this->invoice->getTransactionId();
    }

    public function pay(): RedirectionForm
    {
        $result = json_decode($this->invoice->getTransactionId(), true);

        return $this->redirectWithForm($this->buildUrl(self::PAYMENT_URL), [
            'token' => $result['ResultData']['PurchaseToken']?? $this->invoice->getTransactionId()
        ], 'GET');
    }

    public function verify(): ReceiptInterface
    {
        $this->requireOwnCallback();

        $result = $this->verifyTransaction();
        $resultArray = json_decode($result['content'], true);

        if (!isset($resultArray['resultCode']) || $resultArray['resultCode'] != 0) {
            throw new InvalidPaymentException(
                $resultArray['resultMessage'] ?? 'خطای ناشناخته ای رخ داده است.',
                (int) ($resultArray['resultCode'] ?? 0)
            );
        }
       
        $issuerNumber = $resultArray['IssuerRRN'] ?? '';
        $acquirerNumber = $resultArray['AcquirerRRN'] ?? '';

        $receipt = $this->createReceipt($this->invoice->getDetail('referenceCode') ?? (string) $acquirerNumber);
        $receipt->detail([
            'referenceNo' => "IssuerRRN: {$issuerNumber}, AcquirerRRN: {$acquirerNumber}",
        ]);

        return $receipt;
    }

    /**
     * The token comes with the browser of the payer, and has to be the one of the purchase of the invoice.
     *
     * @throws InvalidPaymentException
     */
    private function requireOwnCallback(): void
    {
        $token = $this->requireCallbackField('Token');
        $transactionId = (string) $this->invoice->getTransactionId();
        // purchase() keeps the whole answer of the gateway as the transaction id
        $purchase = json_decode($transactionId, true);
        $expected = is_array($purchase) ? $purchase['ResultData']['PurchaseToken'] ?? null : $transactionId;

        if ($transactionId !== '' && (!is_scalar($expected) || (string) $expected !== $token)) {
            throw new InvalidPaymentException('توکن بازگشتی از درگاه با توکن پرداخت مطابقت ندارد.');
        }
    }

    protected function callApi(string $method, string $url, array $data = []): array
    {
        $client = $this->newHttpClient();

        $response = $client->request($method, $url, [
            'json' => $data,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'http_errors' => false,
        ]);

        return [
            'status_code' => $response->getStatusCode(),
            'content' => $response->getBody()->getContents()
        ];
    }

    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('daracard', $referenceId);
    }

    protected function token(): array
    {
        // the settings of an older version have no currency: their amounts are in toman
        $amount = $this->invoice->getAmount() * ($this->settings->currency ?? IranCurrency::TOMAN)->ratio();
        // a price like 700000 * 1.1 is a hair above its whole number
        $amount = is_float($amount) ? round($amount, 4) : $amount;
        $orderId = $this->settings->orderId;

        $signData = $this->generateSignData($orderId, $amount);
        return $this->callApi('POST', $this->buildUrl(self::PURCHASE_URL), [
            'TerminalId'      => $this->settings->terminalId,
            'MerchantId'      => $this->settings->merchantId,
            'description'     => $this->invoice->getDetail('description'),
            'Amount'          => $amount,
            'OrderId'         => $orderId,
            'LocalDateTime'   => Carbon::now()->toDateTimeString(),
            'SignData'        => $signData,
            'ReturnUrl'       => $this->settings->callbackUrl,
        ]);
    }

    private function generateSignData(string|int $orderId, int|float $amount): string
    {
        $data = "{$this->settings->terminalId};{$orderId};{$amount}";
        return $this->encryptPkcs7($data, $this->settings->merchantId);
    }

    private function encryptPkcs7(string $str, string $key): string
    {
        $key = base64_decode($key);
        $cipherText = openSSL_encrypt($str, 'DES-EDE3', $key, 0);
        return base64_encode($cipherText);
    }

    protected function verifyTransaction(): array
    {
        return $this->callApi('POST', $this->buildUrl(self::VERIFICATION_URL), [
            'Token' => $this->getRequest()->input('Token')
        ]);
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    protected function purchaseFailed(string|null $message): never
    {
        throw new PurchaseFailedException($message);
    }
}
