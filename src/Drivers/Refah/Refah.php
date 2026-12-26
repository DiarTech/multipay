<?php

namespace Shetabit\Multipay\Drivers\Refah;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;

class Refah extends Driver
{
    use HasIranCurrency;

    public const string PURCHASE_URL = '/refipg/api/purchase';
    public const string PAYMENT_URL = '/refui';
    public const string VERIFICATION_URL = '/refipg/api/confirm-transaction';

    /**
     * Refah Client.
     */
    protected Client $client;

    /**
     * payment token
     */
    protected string|int|null $token = null;

    /**
     * Refah constructor.
     * Construct the class with the relevant settings.
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Purchase Invoice.
     *
     * @return string
     *
     * @throws PurchaseFailedException
     * @throws GuzzleException
     */
    public function purchase(): string|int|null
    {
        $details = $this->invoice->getDetails();
        $order_id = (string) $this->numericUuid();
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $callback = $this->settings->callbackUrl;

        $data = [
            'userName' => $this->settings->username,
            'password' => $this->settings->password,
            'amount' => $amount,
            'callBack' => $callback,
            'celNo' => $details['mobile'] ?? $details['phone'] ?? null,
            'additionalData' => $details['description'] ?? $this->settings->description,
            'terminalNumber' => $this->settings->terminalNumber,
            'orderId' => $order_id,
        ];

        $response = $this
            ->client
            ->request(
                'POST',
                $this->buildUrl(self::PURCHASE_URL),
                [
                    'http_errors' => false,
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                    ],
                    'body' => json_encode($data),
                ]
            );

        $body = json_decode($response->getBody()->getContents());

        $token = $body->data->token ?? null;

        if ($response->getStatusCode() !== 200 || empty($body->success) || !is_numeric($token) || $token <= 0) {
            throw new PurchaseFailedException($body->errors[0]->message ?? 'Error', $response->getStatusCode());
        }

        $this->token = $token;
        $this->invoice->transactionId($this->token);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        return $this->redirectWithForm($this->buildUrl(self::PAYMENT_URL), ['token' => $this->token], 'GET');
    }

    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     * @throws GuzzleException
     */
    public function verify(): ReceiptInterface
    {
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $refNum = $this->getRequest()->input('RRN');
        $status = $this->getRequest()->input('status') ?? 0;
        $code = is_numeric($status) ? (int) $status : -1;

        if (!is_numeric($refNum) || $refNum <= 0 || $code !== 0) {
            throw new InvalidPaymentException(
                'Verify failed with status code : '.(is_scalar($status) ? $status : 'unknown'),
                $code
            );
        }

        $token = $this->requireCallbackField('Token');
        $transactionId = (string) $this->invoice->getTransactionId();

        // it comes with the browser of the payer, and has to be about the payment of the invoice
        if ($transactionId !== '' && $token !== $transactionId) {
            throw new InvalidPaymentException('The token of the callback is not the one of the payment.');
        }

        $data = [
            'userName' => $this->settings->username,
            'password' => $this->settings->password,
            'amount' => $amount,
            'token' => $token,
        ];

        $response = $this->client->request(
            'POST',
            $this->buildUrl(self::VERIFICATION_URL),
            [
                'http_errors' => false,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'body' => json_encode($data),
            ]
        );

        $body = json_decode($response->getBody()->getContents());

        if ($response->getStatusCode() !== 200 || empty($body->success)) {
            throw new InvalidPaymentException($body->errors[0]->message ?? 'Error', $response->getStatusCode());
        }

        // the reference number of the callback comes with the browser of the payer, so it is no substitute
        return $this->createReceipt($this->isId($body->data->rrn ?? null) ? $body->data->rrn : $token);
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * Generate the payment's receipt
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('refah', $referenceId);
    }
}
