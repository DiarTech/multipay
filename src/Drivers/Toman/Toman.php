<?php

namespace Shetabit\Multipay\Drivers\Toman;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Cancelable;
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

/**
 * Toman, with the services of its Escrow document (no version or date), read on 2026-12-26.
 *
 * The document lists no error codes, so no answer is taken as a refusal. Its address is
 * `https://api.tomanpay.net/escrow/api/v2`: set it as `base_url`, since the default is the one of an older version.
 *
 * @see https://docs.tomanpay.net/Escrow/
 */
class Toman extends Driver implements Cancelable, Inquirable
{
    use AsksGateway;

    /**
     * The states of a deal, by their numbers in the document.
     */
    private const array STATES = [1 => 'created', 2 => 'funded', 3 => 'success', 4 => 'failed', 5 => 'jury'];

    protected Client $client;

    protected string $base_url;

    protected string $shop_slug;

    protected string $auth_code;

    protected string $code;

    protected string $auth_token;

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice); // Set the invoice.
        $this->settings = (object) $settings; // Set settings.
        $this->base_url = $this->settings->base_url;
        $this->shop_slug = $this->settings->shop_slug;
        $this->auth_code = $this->settings->auth_code;
        $this->code = $this->shop_slug . ':' . $this->auth_code;
        $this->auth_token  = base64_encode($this->code);
        $this->client = $this->newHttpClient();
    }

    // Purchase the invoice, save its transactionId and finaly return it.
    public function purchase(): string|int|null
    {
        $response = $this->send('POST', '', PurchaseFailedException::class, ['json' => $this->settings->data]);
        $result = $this->fields($response);

        if ($this->isDone($response) && isset($result['trace_number'])) {
            $this->invoice->transactionId($result['trace_number']);
            return $this->invoice->getTransactionId();
        }
        throw new PurchaseFailedException(
            'پرداخت با مشکل مواجه شد، لطفا با ما در ارتباط باشید',
            $this->failureCode($response)
        );
    }

    // Redirect into bank using transactionId, to complete the payment.
    public function pay(): RedirectionForm
    {
        $transactionId = $this->invoice->getTransactionId();
        $redirect_url = $this->base_url . '/deals/' . $transactionId . '/redirect';

        return $this->redirectWithForm($redirect_url, [], 'GET');
    }

    // Verify the payment (we must verify to ensure that user has paid the invoice).
    public function verify(): ReceiptInterface
    {
        if ($this->getRequest()->input('state') != 'funded') {
            throw new InvalidPaymentException('پرداخت انجام نشد');
        }

        $transactionId = $this->requireTransactionId();

        // a verified deal is answered without a body, so only an error page or a broken body tells of a failure
        $this->change(
            $transactionId,
            'verify',
            'پاسخ درگاه به درخواست تایید پرداخت روشن نیست',
            [PaymentStatus::VERIFIED, PaymentStatus::SETTLED]
        );

        return $this->createReceipt($transactionId);
    }

    /**
     * Ask the gateway for the state of the deal.
     *
     * The amount of a deal is the one of the `data` setting it was made with, and not the one of the invoice: compare
     * the `amount` of the facts with it.
     *
     * @see https://docs.tomanpay.net/Escrow/endpoints/
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $response = $this->send(
            'GET',
            '/' . rawurlencode($this->requireTransactionId()),
            InvalidPaymentException::class
        );
        $deal = $this->fields($response);

        if (!$this->isDone($response) || !isset($deal['state'])) {
            throw new InvalidPaymentException('استعلام پرداخت انجام نشد', $this->failureCode($response));
        }

        return (new Inquiry('toman', $this->statusOf($deal)))
            ->detail($deal)
            ->withFacts(PaymentFacts::read(
                amount: $deal['payable_amount'] ?? null,
                paidAt: $deal['funded_at'] ?? null,
            ));
    }

    /**
     * Reject a paid deal as the seller, before its goods are sent.
     *
     * The document does not tell when the payer gets the money back.
     *
     * @see https://docs.tomanpay.net/Escrow/actions_apis/
     *
     * @throws InvalidPaymentException
     */
    public function cancel(): ReceiptInterface
    {
        $transactionId = $this->requireTransactionId();

        $this->change($transactionId, 'reject', 'لغو پرداخت انجام نشد', [PaymentStatus::CANCELED]);

        return $this->createReceipt($transactionId);
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('toman', $referenceId);
    }

    /**
     * Change the state of the deal, which the gateway answers without a body.
     *
     * @param list<PaymentStatus> $expected what a deal in the answer has to be afterwards
     *
     * @throws InvalidPaymentException
     */
    private function change(string $transactionId, string $action, string $failureMessage, array $expected): void
    {
        $response = $this->send(
            'PATCH',
            '/' . rawurlencode($transactionId) . '/' . $action,
            InvalidPaymentException::class
        );
        $body = trim((string) $response->getBody());

        if (!$this->isDone($response)) {
            throw new InvalidPaymentException($failureMessage, $this->failureCode($response));
        }

        $answer = json_decode($body, true);
        $isEmpty = $body === '' || (json_validate($body) && ($answer === null || $answer === []));
        // the document of the older version, which the default settings have, is gone: it may answer with the deal
        $isTheDeal = is_array($answer) && $this->isId($answer['trace_number'] ?? null)
            && (string) $answer['trace_number'] === $transactionId;
        $isChanged = $isTheDeal && isset($answer['state'], $answer['sub_state'])
            && in_array($this->statusOf($answer), $expected, true);

        // anything else with the status of a success is the answer of something else, like a proxy
        if (!$isEmpty && !$isChanged) {
            throw $this->unclear(InvalidPaymentException::class, $failureMessage);
        }
    }

    /**
     * Send a request about the deals of the shop.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     * @param array<string, mixed>                                          $options
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $method, string $path, string $exception, array $options = []): ResponseInterface
    {
        return $this->ask($method, $this->base_url . '/users/me/shops/' . $this->shop_slug . '/deals' . $path, [
            'headers' => [
                'Authorization' => "Basic {$this->auth_token}",
                'Content-Type' => 'application/json',
            ],
            ...$options,
        ], $exception);
    }

    private function isDone(ResponseInterface $response): bool
    {
        return intdiv($response->getStatusCode(), 100) === 2;
    }

    /**
     * The http status of a failure, or 0 for a broken answer with the status of a success.
     */
    private function failureCode(ResponseInterface $response): int
    {
        return $this->isDone($response) ? 0 : $response->getStatusCode();
    }

    /**
     * @param array<array-key, mixed> $deal
     */
    private function statusOf(array $deal): PaymentStatus
    {
        [$state, $subState] = array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            [$deal['state'] ?? null, $deal['sub_state'] ?? null]
        );
        $state = self::STATES[$state] ?? $state;

        return match ($state) {
            'created' => PaymentStatus::PENDING,
            'funded' => match ($subState) {
                // the shop has not verified it yet
                'new', '0' => PaymentStatus::PAID,
                'init', 'sent', 'lead_time_exhausted', '1', '7', '8' => PaymentStatus::VERIFIED,
                default => PaymentStatus::UNKNOWN,
            },
            'success' => PaymentStatus::SETTLED,
            'failed' => in_array($subState, ['seller_rejected', 'operator_canceled', '5', '13'], true)
                ? PaymentStatus::CANCELED
                : PaymentStatus::FAILED,
            // a complaint of the payer holds the money
            'jury' => PaymentStatus::VERIFIED,
            default => PaymentStatus::UNKNOWN,
        };
    }
}
