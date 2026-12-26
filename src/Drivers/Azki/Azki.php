<?php

namespace Shetabit\Multipay\Drivers\Azki;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;

class Azki extends Driver
{
    use HasIranCurrency;
    const STATUS_DONE = 8;

    /**
     * The statuses of a ticket that was verified before: verified, settled, and waiting for its settlement.
     */
    private const array VERIFIED_STATUSES = [2, 6, 9];

    const SUCCESSFUL = 0;

    const subUrls = [
        'purchase'      => '/payment/purchase',
        'paymentStatus' => '/payment/status',
        'verify'        => '/payment/verify',
    ];
    /**
     * Azki Client.
     */
    protected Client $client;

    protected string|null $paymentUrl = null;

    private function getPaymentUrl(): string
    {
        return $this->paymentUrl;
    }

    private function setPaymentUrl(string $paymentUrl): void
    {
        $this->paymentUrl = $paymentUrl;
    }


    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->client   = $this->newHttpClient();
    }

    public function purchase(): string|int|null
    {
        $details  = $this->invoice->getDetails();
        $order_id = $this->invoice->getUuid();

        if (empty($details['phone']) && empty($details['mobile'])) {
            throw new PurchaseFailedException('Phone number is required');
        }
        if (!isset($details['items']) ||  count($details['items']) === 0) {
            throw new PurchaseFailedException('Items is required for this driver');
        }

        $merchant_id = $this->settings->merchantId;
        $callback    = $this->settings->callbackUrl;
        $fallback    =
            $this->settings->fallbackUrl != 'http://yoursite.com/path/to' && $this->settings->fallbackUrl == ''
                ? $this->settings->fallbackUrl
                : $callback;
        $sub_url     = self::subUrls['purchase'];
        $url         = $this->settings->apiPaymentUrl . $sub_url;

        $signature = $this->makeSignature(
            $sub_url,
            'POST'
        );

        $data = [
            'amount'        => $this->convertAmountToRial($this->invoice->getAmount()),
            'redirect_uri'  => $callback,
            'fallback_uri'  => $fallback,
            'provider_id'   => $order_id,
            'mobile_number' => $details['mobile'] ?? $details['phone'] ?? null,
            'merchant_id'   => $merchant_id,
            'description'   => $details['description'] ?? $this->settings->description,
            'items'         => $this->convertAmountItems($details['items']),
        ];

        $response = $this->apiCall($data, $signature, $url, PurchaseFailedException::class);

        if (!$this->isId($response['ticket_id'] ?? null) || !is_string($response['payment_uri'] ?? null)) {
            throw new PurchaseFailedException('درگاه شناسه‌ای برای پرداخت برنگرداند.');
        }

        // set transaction's id
        $this->invoice->transactionId($response['ticket_id']);
        $this->setPaymentUrl($response['payment_uri']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    public function pay(): RedirectionForm
    {
        $url = $this->getPaymentUrl();
        return $this->redirectWithForm(
            $url,
            [
                'ticketId' => $this->invoice->getTransactionId(),
            ],
            'GET'
        );
    }

    public function verify(): ReceiptInterface
    {
        $transactionId = $this->requireTransactionId();
        $paymentStatus = $this->getPaymentStatus();

        if (in_array($paymentStatus, self::VERIFIED_STATUSES, true)) {
            throw $this->verifiedBefore(
                'تراکنش قبلا تایید شده است.',
                $paymentStatus,
                $this->createReceipt($transactionId)
            );
        }

        if ($paymentStatus !== self::STATUS_DONE) {
            $this->verifyFailed($paymentStatus);
        }

        $this->verifyTransaction();

        return $this->createReceipt($transactionId);
    }


    private function makeSignature(string $sub_url, string $request_method = 'POST'): string
    {
        $time = time();
        $key  = $this->settings->key;

        $plain_signature = "{$sub_url}#{$time}#{$request_method}#{$key}";
        $encrypt_method  = 'AES-256-CBC';
        $secret_key      = hex2bin($key);

        $digest = @openssl_encrypt($plain_signature, $encrypt_method, $secret_key, OPENSSL_RAW_DATA);

        return bin2hex($digest);
    }

    /**
     * The items of the invoice with their amounts in rials.
     *
     * @param mixed[] $items
     *
     * @return mixed[]
     */
    private function convertAmountItems(array $items): array
    {
        /**
         * example data
         *
         *  $items = [
         *      [
         *          "name"   => "Item 1",
         *          "count"  => "string",
         *          "amount" => 0,
         *          "url"    => "http://shop.com/items/1",
         *      ],
         *      [
         *          "name"   => "Item 2",
         *          "count"  => 5,
         *          "amount" => 20000,
         *          "url"    => "http://google.com/items/2",
         *      ],
         *  ];
         *
         */

        return array_map(
            function (array $item): array {
                if (isset($item['amount'])) {
                    $item['amount'] = $this->convertAmountToRial($item['amount']);
                }

                return $item;
            },
            $items
        );
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the gateway refuses
     *
     * @return array<array-key, mixed> the result of the answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function apiCall(
        array $data,
        string $signature,
        string $url,
        string $exception,
        string $request_method = 'POST'
    ) : array {
        $response = $this
            ->client
            ->request(
                $request_method,
                $url,
                [
                    'json'        => $data,
                    'headers'     => [
                        'Content-Type' => 'application/json',
                        'Signature'    => $signature,
                        'MerchantId'   => $this->settings->merchantId,
                    ],
                    'http_errors' => false,
                ]
            );

        $response_array = json_decode($response->getBody()->getContents(), true);
        $status = $response_array['rsCode'] ?? null;
        $status = is_numeric($status) ? (int) $status : null;

        // an answer without a code tells nothing, and is no success
        if ($response->getStatusCode() !== 200 || $status !== self::SUCCESSFUL) {
            throw new $exception($this->translateStatus($status), (int) $status);
        }

        return is_array($response_array['result'] ?? null) ? $response_array['result'] : [];
    }

    /**
     * The message of the result code the gateway answered a request with.
     */
    protected function translateStatus(int|string|null $status) : string
    {
        $translations = [
            '1'  => 'Internal Server Error',
            '2'  => 'Resource Not Found',
            '4'  => 'Malformed Data',
            '5'  => 'Data Not Found',
            '15' => 'Access Denied',
            '16' => 'Transaction already reversed',
            '17' => 'Ticket Expired',
            '18' => 'Signature Invalid',
            '19' => 'Ticket unpayable',
            '20' => 'Ticket customer mismatch',
            '21' => 'Insufficient Credit',
            '28' => 'Unverifiable ticket due to status',
            '32' => 'Invalid Invoice Data',
            '33' => 'Contract is not started',
            '34' => 'Contract is expired',
            '44' => 'Validation exception',
            '51' => 'Request data is not valid',
            '59' => 'Transaction not reversible',
            '60' => 'Transaction must be in verified state',
        ];

        return $translations[(int) $status] ?? 'خطای ناشناخته ای رخ داده است.';
    }

    private function getPaymentStatus() : int|null
    {
        $sub_url = self::subUrls['paymentStatus'];
        $url     = $this->settings->apiPaymentUrl . $sub_url;

        $signature = $this->makeSignature(
            $sub_url,
            'POST'
        );

        $data = [
            'ticket_id' => $this->invoice->getTransactionId(),
        ];

        $status = $this->apiCall($data, $signature, $url, InvalidPaymentException::class)['status'] ?? null;

        return is_numeric($status) ? (int) $status : null;
    }


    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws InvalidPaymentException
     */
    protected function verifyFailed(int|string|null $status) : never
    {
        $translations = [
            '1' => 'Created',
            '2' => 'Verified',
            '3' => 'Reversed',
            '4' => 'Failed',
            '5' => 'Canceled',
            '6' => 'Settled',
            '7' => 'Expired',
            '8' => 'Done',
            '9' => 'Settle Queue',
        ];

        if (array_key_exists((string) $status, $translations)) {
            throw new InvalidPaymentException('تراکنش در وضعیت ' . $translations[$status] . ' است.', (int) $status);
        }
        throw new InvalidPaymentException('خطای ناشناخته ای رخ داده است.', (int) $status);
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    private function createReceipt(string|int|null $referenceId): Receipt
    {
        return new Receipt('azki', $referenceId);
    }

    private function verifyTransaction() : void
    {
        $sub_url = self::subUrls['verify'];
        $url     = $this->settings->apiPaymentUrl . $sub_url;

        $signature = $this->makeSignature(
            $sub_url,
            'POST'
        );

        $data = [
            'ticket_id' => $this->invoice->getTransactionId(),
        ];

        $this->apiCall($data, $signature, $url, InvalidPaymentException::class);
    }
}
