<?php

namespace Shetabit\Multipay\Drivers\Zarinpal\Strategies;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Drivers\Zarinpal\InteractsWithZarinpal;
use Shetabit\Multipay\Drivers\Zarinpal\Zarinpal;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

class Normal extends Driver
{
    use HasIranCurrency;
    use InteractsWithZarinpal;
    use SortsAnswers;

    /**
     * The codes of a purchase that was not accepted, of https://www.zarinpal.com/docs/ as read on 2026-12-26.
     */
    private const array PURCHASE_REFUSALS = [
        -9, -10, -11, -13, -14, -15, -16, -17, -18, -19, -30, -31, -32, -33, -34, -35, -39, -40, -41,
    ];

    /**
     * The codes of a payment that failed, or that the gateway does not know.
     */
    private const array PAYMENT_REFUSALS = [-51, -54, -55];

    /**
     * The codes of a gateway that failed itself, or that does not listen for now after too many tries.
     */
    private const array UNCLEAR_CODES = [-12, self::UNEXPECTED_ERROR];

    private const int UNEXPECTED_ERROR = -52;
    /**
     * HTTP Client.
     */
    protected Client $client;

    /**
     * Construct the strategy with the relevant settings.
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
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $details = $this->invoice->getDetails();
        $description = !empty($details['description']) ? $details['description'] : $this->settings->description;

        $result = $this->post($this->getPurchaseUrl(), $this->purchasePayload($amount, $description));

        if (!empty($result['errors'])
            || ($result['data']['code'] ?? null) != 100
            || empty($result['data']['authority'])
        ) {
            $code = $result['errors']['code'] ?? $result['data']['code'] ?? 0;
            throw $this->failure(
                PurchaseFailedException::class,
                $this->translateStatus($code, self::UNKNOWN_PAYMENT_ERROR),
                $code,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $this->invoice->transactionId($result['data']['authority']);

        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice.
     */
    public function pay(): RedirectionForm
    {
        $payUrl = $this->getPaymentUrl() . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment.
     *
     * A payment that was verified before has its receipt again, with 101 as its `code` detail, when the invoice has the
     * transaction id of the purchase.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $authority = $this->invoice->getTransactionId() ?? $this->getRequest()->input('Authority');
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $result = $this->post($this->getVerificationUrl(), [
            'merchant_id' => $this->settings->merchantId,
            'authority' => $authority,
            'amount' => $amount,
        ]);

        $data = $result['data'] ?? [];
        $code = $data['code'] ?? null;

        if (empty($data) || !isset($data['ref_id']) || ($code != 100 && $code != 101)) {
            $errorCode = $result['errors']['code'] ?? $code ?? 0;
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($errorCode, self::UNKNOWN_PAYMENT_ERROR),
                $errorCode,
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        $refId = $data['ref_id'];

        $receipt = $this->createReceipt($refId)->detail([
            'code' => $code,
            'message' => $data['message'] ?? null,
            'card_hash' => $data['card_hash'] ?? null,
            'card_pan' => $data['card_pan'] ?? null,
            'ref_id' => $refId,
            'fee_type' => $data['fee_type'] ?? null,
            'fee' => $data['fee'] ?? null,
            'order_id' => $data['order_id'] ?? null,
        ]);

        // a payment that was verified before: without the id of the invoice it may be the one of another order
        if ($code == 101 && (string) $this->invoice->getTransactionId() === '') {
            throw $this->verifiedBefore($this->translateStatus($code, self::UNKNOWN_PAYMENT_ERROR), 101);
        }

        // the gateway refuses to verify another amount than the paid one, so what was sent is what was paid
        return $receipt->withFacts(PaymentFacts::read(
            amount: $amount,
            referenceNumber: $refId,
            cardNumber: $data['card_pan'] ?? null,
            cardHash: $data['card_hash'] ?? null,
            fee: $data['fee'] ?? null,
        ));
    }

    /**
     * Build the purchase request payload.
     */
    protected function purchasePayload(int|float $amount, string $description): array
    {
        $data = [
            'merchant_id' => $this->settings->merchantId,
            'amount' => $amount,
            'currency' => 'IRR',
            'callback_url' => $this->settings->callbackUrl,
            'description' => $description,
            'metadata' => $this->invoice->getDetails(),
        ];

        if (isset($this->settings->wages)) {
            $data['wages'] = $this->settings->wages;
        }

        return $data;
    }

    /**
     * Send a JSON POST request and decode the response body.
     */
    protected function post(string $url, array $data): array
    {
        $response = $this->client->request('POST', $url, [
            'json' => $data,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'http_errors' => false,
        ]);

        $answer = json_decode($response->getBody()->getContents(), true);

        return is_array($answer) ? $answer : [];
    }

    /**
     * Generate the payment's receipt.
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('zarinpal', $referenceId);
    }

    /**
     * Retrieve purchase url.
     */
    protected function getPurchaseUrl(): string
    {
        return $this->buildUrl($this->settings->normalBaseUrl, Zarinpal::PURCHASE_URL);
    }

    /**
     * Retrieve payment url.
     */
    protected function getPaymentUrl(): string
    {
        return $this->buildUrl($this->settings->normalBaseUrl, Zarinpal::PAYMENT_URL);
    }

    /**
     * Retrieve verification url.
     */
    protected function getVerificationUrl(): string
    {
        return $this->buildUrl($this->settings->normalBaseUrl, Zarinpal::VERIFICATION_URL);
    }
}
