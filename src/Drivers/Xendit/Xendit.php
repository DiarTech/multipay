<?php

namespace Shetabit\Multipay\Drivers\Xendit;

use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;

/**
 * Xendit, with the invoices of its archived API reference and the refunds of its Payments API 3.0.0, read on
 * 2026-12-26.
 *
 * @see https://archive.developers.xendit.co/api-reference/
 * @see https://docs.xendit.co/apidocs/create-a-refund.md
 */
class Xendit extends Driver implements Inquirable, Refundable
{
    use AsksGateway;

    /**
     * The errors of a refund that gives no money back. The ones about the amount, the number of refunds and the state of
     * the payment are not here: a refund that was made before gives them too.
     */
    private const array REFUND_REFUSALS = [
        'FAILED',
        'REFUND_NOT_SUPPORTED',
        'PARTIAL_REFUND_NOT_SUPPORTED',
        'INSUFFICIENT_BALANCE',
    ];

    /**
     * The errors of a refund that is still going on, or of a gateway that is out of order.
     */
    private const array REFUND_UNCLEAR = [
        'REFUND_IN_PROGRESS',
        'REFUND_TEMPORARILY_UNAVAILABLE',
        'CHANNEL_UNAVAILABLE',
        'SERVER_ERROR',
    ];
    protected Client $client;
    protected string $invoiceId;
    protected string $invoiceUrl;

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;

        $this->client = $this->newHttpClient([
            'base_uri' => $this->settings->apiUrl ?? 'https://api.xendit.co/',
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($this->settings->secretKey . ':'),
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    public function purchase(): string
    {
        $data = [
            'external_id' => $this->invoice->getUuid(),
            'amount' => $this->invoice->getAmount(),
            'currency' => $this->settings->currency ?? 'IDR',
            'description' => $this->settings->description ?? 'Payment via Xendit',
            'invoice_duration' => $this->settings->invoiceDuration ?? 86400, // 24 hours default
        ];

        // Add optional parameters
        if (!empty($this->settings->payerEmail)) {
            $data['payer_email'] = $this->settings->payerEmail;
        }

        if (!empty($this->settings->customerName)) {
            $data['customer'] = [
                'given_names' => $this->settings->customerName,
            ];
        }

        if (!empty($this->settings->notificationEmail)) {
            $data['customer_notification_preference'] = [
                'invoice_created' => [$this->settings->notificationEmail],
                'invoice_reminder' => [$this->settings->notificationEmail],
                'invoice_paid' => [$this->settings->notificationEmail],
                'invoice_expired' => [$this->settings->notificationEmail],
            ];
        }

        // Add success and failure redirect URLs
        if (!empty($this->settings->successReturnUrl)) {
            $data['success_redirect_url'] = $this->settings->successReturnUrl;
        }
        
        if (!empty($this->settings->failureReturnUrl)) {
            $data['failure_redirect_url'] = $this->settings->failureReturnUrl;
        }

        // Add available payment methods
        if (!empty($this->settings->paymentMethods)) {
            $data['payment_methods'] = $this->settings->paymentMethods;
        }

        // Add invoice metadata
        if ($this->invoice->getDetails()) {
            $data['metadata'] = $this->invoice->getDetails();
        }

        try {
            $response = $this->client->post('v2/invoices', [
                'json' => $data,
            ]);

            $result = json_decode((string) $response->getBody(), true);

            if (!isset($result['id']) || !isset($result['invoice_url'])) {
                $errorMessage = 'Failed to create invoice: ' . ($result['error_code'] ?? 'Unknown error');
                throw new PurchaseFailedException($errorMessage);
            }

            $this->invoiceId = $result['id'];
            $this->invoiceUrl = $result['invoice_url'];
            $this->invoice->transactionId($result['id']);

            return $result['id'];
        } catch (Exception $e) {
            if ($e instanceof PurchaseFailedException) {
                throw $e;
            }
            throw new PurchaseFailedException('Xendit invoice creation failed.', $e->getCode(), $e);
        }
    }

    public function pay(): RedirectionForm
    {
        if (empty($this->invoiceUrl)) {
            throw new InvalidPaymentException('Invoice URL not found. Call purchase() first.');
        }

        return new RedirectionForm($this->invoiceUrl, [], 'GET');
    }

    public function verify(): ReceiptInterface
    {
        $invoiceId = $this->invoice->getTransactionId();
        
        if (empty($invoiceId)) {
            // Try to get from request parameters
            $invoiceId = $this->getRequest()->input('invoice_id')
                       ?? $this->getRequest()->input('id')
                       ?? $this->getRequest()->input('external_id');
        }

        if (empty($invoiceId)) {
            throw new InvalidPaymentException('Invoice ID not found for verification.');
        }

        try {
            $response = $this->client->get('v2/invoices/' . rawurlencode((string) $invoiceId));
            $result = json_decode((string) $response->getBody(), true);

            if (!isset($result['id'])) {
                throw new InvalidPaymentException('Invalid invoice response.');
            }

            // a paid invoice becomes settled once its money reaches the balance of the merchant
            if (!in_array(strtoupper((string) ($result['status'] ?? '')), ['PAID', 'SETTLED'], true)) {
                throw $this->failure(
                    InvalidPaymentException::class,
                    'Invoice not paid. Status: ' . ($result['status'] ?? 'Unknown'),
                    strtoupper((string) ($result['status'] ?? '')),
                    ['EXPIRED']
                );
            }

            // Verify amount matches
            if (($result['amount'] ?? null) != $this->invoice->getAmount()) {
                throw new AmountMismatchException($this->createReceipt($result), 'Invoice amount mismatch.');
            }

            $currency = $result['currency'] ?? null;

            if ($currency !== null
                && (!is_string($currency) || strcasecmp($currency, (string) ($this->settings->currency ?? 'IDR')) !== 0)
            ) {
                throw new AmountMismatchException($this->createReceipt($result), 'Invoice currency mismatch.');
            }

            return $this->createReceipt($result);
        } catch (Exception $e) {
            if ($e instanceof InvalidPaymentException) {
                throw $e;
            }
            throw new InvalidPaymentException('Xendit invoice verification failed.', $e->getCode(), $e);
        }
    }

    protected function createReceipt(array $invoiceData): Receipt
    {
        $receipt = new Receipt('xendit', $invoiceData['id']);
        
        // Add additional invoice details if available
        if (isset($invoiceData['external_id'])) {
            $receipt->detail('external_id', $invoiceData['external_id']);
        }

        if (isset($invoiceData['payment_method'])) {
            $receipt->detail('payment_method', $invoiceData['payment_method']);
        }

        if (isset($invoiceData['payment_channel'])) {
            $receipt->detail('payment_channel', $invoiceData['payment_channel']);
        }

        if (isset($invoiceData['payment_destination'])) {
            $receipt->detail('payment_destination', $invoiceData['payment_destination']);
        }

        if (isset($invoiceData['paid_at'])) {
            $receipt->detail('paid_at', $invoiceData['paid_at']);
        }

        if (isset($invoiceData['payment_id'])) {
            $receipt->detail('payment_id', $invoiceData['payment_id']);
        }

        return $receipt;
    }

    /**
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $invoiceId = $this->invoice->getTransactionId();

        if ($invoiceId === null || $invoiceId === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        try {
            $response = $this->client->get('v2/invoices/' . rawurlencode((string) $invoiceId));
            $result = json_decode((string) $response->getBody(), true);
        } catch (GuzzleException $e) {
            throw new InvalidPaymentException('Failed to get the invoice.', $e->getCode(), $e);
        }

        if (!is_array($result) || !isset($result['status'])) {
            throw new InvalidPaymentException('Invalid invoice response.');
        }

        $status = match (strtoupper((string) $result['status'])) {
            'PENDING' => PaymentStatus::PENDING,
            'PAID' => PaymentStatus::PAID,
            'SETTLED' => PaymentStatus::SETTLED,
            'EXPIRED' => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('xendit', $status)->detail($result);
    }

    /**
     * Give the payment, or a part of it, back.
     *
     * The invoice needs the `payment_id` detail of the receipt: the gateway does not take the id of its invoice here.
     * Set a `refundKey` detail, an own id for each refund, to find a refund without a clear answer again at the gateway:
     * its document does not tell that it takes the same id only once. The `refundReason` detail is one of the reasons of
     * the gateway.
     *
     * A refund can stay pending: see `status` in the details of the receipt. Not every channel takes a partial one.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $paymentId = $this->invoice->getDetail('payment_id');

        if (!is_scalar($paymentId) || (string) $paymentId === '') {
            throw new InvalidRefundException('The "payment_id" of the receipt is missing.');
        }

        $data = [
            'reference_id' => (string) ($this->invoice->getDetail('refundKey') ?? bin2hex(random_bytes(16))),
            'payment_id' => (string) $paymentId,
            'reason' => $this->invoice->getDetail('refundReason') ?? 'REQUESTED_BY_CUSTOMER',
        ];

        if ($amount !== null) {
            $data['amount'] = $amount;
        }

        $refund = $this->fields($this->ask('POST', 'v3/refunds', [
            'headers' => ['api-version' => '2024-11-11'],
            'json' => $data,
        ], InvalidRefundException::class));

        if (!isset($refund['error_code'])
            && $this->isId($refund['refund_id'] ?? null)
            && !in_array($refund['status'] ?? null, ['SUCCEEDED', 'PENDING', 'FAILED'], true)
        ) {
            throw $this->unclearRefund($refund['refund_id']);
        }

        if (!in_array($refund['status'] ?? null, ['SUCCEEDED', 'PENDING'], true)) {
            throw $this->failure(
                InvalidRefundException::class,
                $refund['message'] ?? $refund['failure_code'] ?? 'The refund failed.',
                $refund['error_code'] ?? $refund['status'] ?? null,
                self::REFUND_REFUSALS,
                self::REFUND_UNCLEAR
            );
        }

        return (new Receipt('xendit', $this->invoice->getReferenceId() ?? $paymentId))
            ->detail($refund)
            ->withRefundStatus($refund['status'] === 'SUCCEEDED' ? RefundStatus::DONE : RefundStatus::PENDING);
    }

    public static function supportsPartialRefunds(): bool
    {
        return true;
    }
}
