<?php

namespace Shetabit\Multipay\Drivers\Sepordeh;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Sepordeh, with the services of its web service page (no version or date), read on 2026-12-26.
 *
 * The page has them at `https://api.sepordeh.com`: set it as `normalBaseUrl` when the default does not answer.
 *
 * @see https://sepordeh.com/webservice/
 */
class Sepordeh extends Driver implements Inquirable
{
    use AsksGateway;
    use HasIranCurrency;

    public const string PURCHASE_URL = '/merchant/invoices/add';
    public const string PAYMENT_URL = '/merchant/invoices/pay/id:';
    public const string DIRECT_PAYMENT_URL = '/merchant/invoices/pay/automatic:true/id:';
    public const string VERIFICATION_URL = '/merchant/invoices/verify';
    public const string INQUIRY_URL = '/merchant/invoices/get';

    /**
     * The statuses of a gateway that is out of order.
     */
    private const array SERVER_ERRORS = [500, 503];

    /**
     * Sepordeh Client.
     */
    protected Client $client;

    /**
     * Sepordeh constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Purchase Invoice.
     *
     * @return string
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $orderId = $this->extractDetails('orderId');
        $phone = $this->extractDetails('phone');
        $description = $this->extractDetails('description') ?: $this->settings->description;

        $data = [
            'merchant' => $this->settings->merchantId,
            'amount' => $this->convertAmountToToman($this->invoice->getAmount()),
            'phone' => $phone,
            'orderId' => $orderId,
            'callback' => $this->settings->callbackUrl,
            'description' => $description,
        ];

        $body = $this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class);
        $statusCode = $this->statusOf($body);

        if ($statusCode !== 200 || empty($body['information']['invoice_id'])) {
            // some error has happened
            throw $this->failed(PurchaseFailedException::class, $body);
        }

        $this->invoice->transactionId($body['information']['invoice_id']);

        return $this->invoice->getTransactionId();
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

    /**
     * Retrieve related message to given status code
     *
     * @param $statusCode
     */
    private function convertStatusCodeToMessage(int $statusCode): string
    {
        $messages = [
            400 => 'مشکلی در ارسال درخواست وجود دارد',
            401 => 'عدم دسترسی',
            403 => 'دسترسی غیر مجاز',
            404 => 'آیتم درخواستی مورد نظر موجود نمی باشد',
            500 => 'مشکلی در سرور درگاه پرداخت رخ داده است',
            503 => 'سرور درگاه پرداخت در حال حاضر قادر به پاسخگویی نمی باشد',
        ];

        $unknown = 'خطای ناشناخته ای در درگاه پرداخت رخ داده است';

        return $messages[$statusCode] ?? $unknown;
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $path = $this->settings->mode == 'normal' ? self::PAYMENT_URL : self::DIRECT_PAYMENT_URL;
        $payUrl = $this->buildUrl($path) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $authority = $this->invoice->getTransactionId() ?? $this->getRequest()->input('authority');
        $data = [
            'merchant' => $this->settings->merchantId,
            'authority' => $authority,
        ];

        $body = $this->send(self::VERIFICATION_URL, $data, InvalidPaymentException::class);

        if ($this->statusOf($body) !== 200) {
            throw $this->failed(InvalidPaymentException::class, $body);
        }

        $information = $this->informationOf($body);
        $card = $information['card'] ?? null;

        return $this->createReceipt($information['invoice_id'] ?? $authority ?? '', [
            'card' => $card,
            'orderId' => $this->getRequest()->input('orderId')
        ])->withFacts(PaymentFacts::read(cardNumber: $card));
    }

    /**
     * Ask the gateway about the invoice.
     *
     * The page of the gateway only tells one state, `1` for a paid invoice, and not whether it was verified: every
     * other one is unknown.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $id = $this->requireTransactionId();
        // the table of the page calls the field `id`, and its samples `invoice_id`
        $body = $this->send(self::INQUIRY_URL, [
            'merchant' => $this->settings->merchantId,
            'id' => $id,
            'invoice_id' => $id,
        ], InvalidPaymentException::class);
        $information = $this->informationOf($body);

        if ($this->statusOf($body) !== 200 || $information === []) {
            throw $this->failed(InvalidPaymentException::class, $body);
        }

        $amount = $information['amount'] ?? null;
        $status = (string) ($information['status_id'] ?? '') === '1' ? PaymentStatus::PAID : PaymentStatus::UNKNOWN;

        return (new Inquiry('sepordeh', $status))
            ->detail($information)
            ->withFacts(PaymentFacts::read(
                // the gateway counts in toman
                amount: is_numeric($amount) ? $amount * 10 : null,
                referenceNumber: $information['ref'] ?? null,
                cardNumber: $information['card'] ?? null,
            ));
    }

    /**
     * Send the given fields to the gateway, and retrieve the ones of its answer, with their names in lower case.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $path, array $data, string $exception): array
    {
        $response = $this->ask('POST', $this->buildUrl($path), ['form_params' => $data], $exception);
        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) ? $this->withLowerNames($body) : [];
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array<array-key, mixed>
     */
    private function withLowerNames(array $fields): array
    {
        return array_map(
            fn (mixed $value): mixed => is_array($value) ? $this->withLowerNames($value) : $value,
            array_change_key_case($fields)
        );
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function statusOf(array $body): int
    {
        return is_numeric($body['status'] ?? null) ? (int) $body['status'] : 0;
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function informationOf(array $body): array
    {
        return is_array($body['information'] ?? null) ? $body['information'] : [];
    }

    /**
     * The exception for an answer that is no success. The page of the gateway has no list of errors, so none of them is
     * taken as a refusal.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param array<array-key, mixed>                                       $body
     */
    private function failed(string $exception, array $body): PurchaseFailedException|InvalidPaymentException
    {
        $status = $this->statusOf($body);
        $message = $body['message'] ?? null;

        return $this->failure(
            $exception,
            is_string($message) && $message !== '' ? $message : $this->convertStatusCodeToMessage($status),
            $status,
            [],
            self::SERVER_ERRORS
        );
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
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId, array|string $detail = []): Receipt
    {
        $receipt = new Receipt('sepordeh', $referenceId);
        $receipt->detail($detail);

        return $receipt;
    }
}
