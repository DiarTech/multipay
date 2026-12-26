<?php

namespace Shetabit\Multipay\Drivers\Payfa;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;

class Payfa extends Driver
{
    use HasIranCurrency;

    /**
     * Payfa Client.
     */
    protected Client $client;

    /**
     * Payfa constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice); // Set the invoice.
        $this->settings = (object)$settings; // Set settings.
        $this->client = $this->newHttpClient();
    }

    /**
     * Retrieve data from details using its name.
     *
     * @return string
     */
    private function extractDetails(string $name) : mixed
    {
        return empty($this->invoice->getDetails()[$name]) ? null : $this->invoice->getDetails()[$name];
    }

    public function purchase(): string|int|null
    {
        $mobile = $this->extractDetails('mobile');
        $cardNumber = $this->extractDetails('cardNumber');

        $data = [
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'callbackUrl' => $this->settings->callbackUrl,
            'mobileNumber' => $mobile,
            'invoiceId' => $this->invoice->getUuid(),
            'cardNumber' => $cardNumber
        ];

        $response = $this->client->request(
            'POST',
            $this->settings->apiPurchaseUrl,
            [
                'json' => $data,
                'http_errors' => false,
                'headers' => [
                    'X-API-Key' => $this->settings->apiKey,
                    'Content-Type' => 'application/json',
                ]
            ]
        );
        $body = json_decode($response->getBody()->getContents(), true);


        if ($response->getStatusCode() !== 200) {
            throw new PurchaseFailedException($body['title'] ?? 'خطا در درخواست پرداخت', $response->getStatusCode());
        }

        if (empty($body['paymentId'])) {
            throw new PurchaseFailedException('درگاه شناسه‌ای برای پرداخت برنگرداند.');
        }

        $this->invoice->transactionId($body['paymentId']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->settings->apiPaymentUrl . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }


    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function verify(): ReceiptInterface
    {
        $paymentId = (string) ($this->invoice->getTransactionId() ?? $this->requireCallbackField('paymentId'));

        $response = $this->client->request(
            'POST',
            $this->settings->apiVerificationUrl . rawurlencode($paymentId),
            [
                'http_errors' => false,
                'headers' => [
                    'X-API-Key' => $this->settings->apiKey,
                    'Content-Type' => 'application/json',
                ]
            ]
        );
        $body = json_decode($response->getBody()->getContents(), true);

        if ($response->getStatusCode() !== 200) {
            $this->notVerified($body['message'] ?? 'تراکنش تایید نشد.', $response->getStatusCode());
        }

        if (!$this->isId($body['transactionId'] ?? null)) {
            throw new InvalidPaymentException('درگاه شماره‌ی تراکنش را برنگرداند.');
        }

        return $this->createReceipt($body['transactionId']);
    }

    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('payfa', $referenceId);
    }

    /**
     * Trigger an exception
     *
     * @param $message
     * @throws InvalidPaymentException
     */
    private function notVerified(string|null $message, int $status): void
    {
        if (empty($message)) {
            throw new InvalidPaymentException('خطای ناشناخته ای رخ داده است.', $status);
        }
        throw new InvalidPaymentException($message, $status);
    }
}
