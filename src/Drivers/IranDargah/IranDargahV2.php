<?php

namespace Shetabit\Multipay\Drivers\IranDargah;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * IranDargah, with the services of its current document, version 2.5.4, and the refund of its own SDK, version 1.1.0
 * (Mehr 1405), both read on 2026-12-26.
 *
 * It needs a token of the second version of the services. The driver with the merchant id is still `irandargah`.
 *
 * @see https://docs.irandargah.com/
 */
class IranDargahV2 extends Driver implements Inquirable, Refundable
{
    use AsksGateway;
    use HasIranCurrency;

    public const string PURCHASE_URL = '/v2/payments';
    public const string PAYMENT_URL = '/startpay/';
    public const string VERIFICATION_URL = '/v2/verifications';
    public const string REFUND_URL = '/v2/refunds';

    private const string SUCCESS = '200';

    /**
     * The codes of a purchase that was made: the test environment has its own one.
     */
    private const array PURCHASED_CODES = [self::SUCCESS, '100'];

    /**
     * The codes of a callback whose payer paid: before its verification, or after an automatic one.
     */
    private const array PAID_CODES = ['201', '100'];

    /**
     * The codes of a purchase the gateway does not take: its data, amount, card number, order or merchant limits.
     */
    private const array PURCHASE_REFUSALS = [-2, -10, -56, -57, -58, -102];

    /**
     * The codes of a payment that is not known, was canceled, failed, or went back to the payer.
     *
     * "Not found" (404) is none of them: a proxy, or an address that has moved, answers with it too.
     *
     * The gateway answers a repeated verification as it did the first one, so a verified payment gets none of them.
     */
    private const array PAYMENT_REFUSALS = [-1, -6, -11, -12, -30, -32];

    /**
     * The codes of a gateway, or of its bank, that is out of order or does not know.
     */
    private const array UNCLEAR_CODES = [-23, -31, -54, 452, 995, 996, 997, 998, 999];

    /**
     * The http status of a request that is not done yet.
     */
    private const int ACCEPTED = 202;

    /**
     * HTTP Client.
     */
    protected Client $client;

    /**
     * IranDargahV2 constructor.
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
     * Every purchase has its own idempotency key, since the gateway takes the one of a failed purchase no more. Set a
     * `purchaseKey` detail to get the first answer again instead, when a purchase without an answer is repeated.
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $orderId = (string) ($this->invoice->getDetail('orderId') ?? $this->invoice->getUuid());

        $response = $this->send('POST', self::PURCHASE_URL, PurchaseFailedException::class, [
            'amount' => (int) round((float) $this->convertAmountToRial($this->invoice->getAmount())),
            'order_id' => $orderId,
            'callback_url' => $this->settings->callbackUrl,
            'mobile' => $this->invoice->getDetail('mobile'),
            'card_number' => $this->invoice->getDetail('cardNumber'),
            'description' => $this->invoice->getDetail('description') ?? $this->settings->description ?? null,
        ], $this->keyOf('purchase', $this->invoice->getDetail('purchaseKey')));

        $body = $this->fields($response);
        $authority = $this->dataOf($body, 'transaction')['authority'] ?? null;

        if (($body['success'] ?? null) !== true
            || !in_array($this->codeOf($body), self::PURCHASED_CODES, true)
            || empty($authority)
        ) {
            throw $this->failed(PurchaseFailedException::class, $body, self::PURCHASE_REFUSALS);
        }

        $this->invoice->transactionId($authority);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $url = $this->buildUrl(self::PAYMENT_URL).rawurlencode((string) $this->invoice->getTransactionId());

        return $this->redirectWithForm($url, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The callback is not signed, so it only counts when it is about the payment of the invoice.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $request = $this->getRequest();
        $returned = $request->input('authority');
        $code = $request->input('status_code');
        $authority = $this->invoice->getTransactionId() ?? $returned;

        if (!is_scalar($authority) || (string) $authority === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        if ($returned !== null && (!is_scalar($returned) || (string) $returned !== (string) $authority)) {
            throw new InvalidPaymentException('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
        }

        if ($code !== null && (!is_scalar($code) || !in_array((string) $code, self::PAID_CODES, true))) {
            $message = $request->input('message');

            throw new InvalidPaymentException(
                is_string($message) && $message !== '' ? $message : 'پرداخت انجام نشد.',
                is_numeric($code) ? (int) $code : 0
            );
        }

        $body = $this->fields($this->send('POST', self::VERIFICATION_URL, InvalidPaymentException::class, [
            'authority' => (string) $authority,
            'amount' => (int) round((float) $this->convertAmountToRial($this->invoice->getAmount())),
        ]));
        $verification = $this->dataOf($body, 'verification');

        if ($this->codeOf($body) !== self::SUCCESS || empty($verification['ref_id'])) {
            throw $this->failed(InvalidPaymentException::class, $body, self::PAYMENT_REFUSALS);
        }

        $card = $request->input('card_pan');
        $receipt = $this->createReceipt($verification['ref_id'])
            ->detail(['card_pan' => $card, ...$verification])
            ->withFacts(PaymentFacts::read(
                amount: $verification['amount'] ?? null,
                referenceNumber: $verification['ref_id'],
                cardNumber: $card,
                cardFromCallback: true,
            ));

        $this->requireExactAmount($receipt, 'مبلغ تأییدشده با مبلغ سفارش یکسان نیست.');

        return $receipt;
    }

    /**
     * Ask the gateway about the payment.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $path = self::PURCHASE_URL.'/'.rawurlencode($this->requireTransactionId());
        $body = $this->fields($this->send('GET', $path, InvalidPaymentException::class));
        $transaction = $this->dataOf($body, 'transaction');

        if ($transaction === []) {
            throw $this->failed(InvalidPaymentException::class, $body, self::PAYMENT_REFUSALS);
        }

        $status = match ($transaction['status'] ?? null) {
            'completed' => PaymentStatus::SETTLED,
            'pending' => PaymentStatus::PENDING,
            'failed', 'timeout' => PaymentStatus::FAILED,
            'cancelled' => PaymentStatus::CANCELED,
            default => PaymentStatus::UNKNOWN,
        };

        return (new Inquiry('irandargahv2', $status))
            ->detail($transaction)
            ->withFacts(PaymentFacts::read(
                amount: $transaction['amount'] ?? null,
                referenceNumber: $transaction['ref_id'] ?? null,
            ));
    }

    /**
     * Give the payment, or a part of it, back.
     *
     * It needs a `refundKey` detail, an own id for each refund: repeat one without a clear answer with the same key, which
     * the gateway takes only once within 24 hours. The `refundDescription` detail is the reason it asks for.
     *
     * The gateway makes the refund first, and sends it to the bank with a second request. When only that one fails, the
     * exception has the id of the refund: give it as the `refundId` detail, with another `refundKey` and without an amount,
     * to send the same refund again instead of making a second one.
     *
     * The bank can leave the refund open: that is no clear answer, so it fails with an UnclearRefundException.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $authority = $this->requireTransactionId(InvalidRefundException::class);
        $key = $this->invoice->getDetail('refundKey');

        if (!is_scalar($key) || (string) $key === '') {
            throw new InvalidRefundException('The "refundKey" detail, an own id for the refund, is missing.');
        }

        // the same key for the refunds of two payments has to stay two refunds
        $key = $authority.'|'.$key;
        $refundId = $this->invoice->getDetail('refundId');

        // the refund that was made has its amount already
        if ($refundId !== null && $amount !== null) {
            throw new InvalidRefundException('A refund with a "refundId" detail is sent again as it is, without an amount.');
        }

        if ($refundId !== null && (!is_scalar($refundId) || preg_match('/^[1-9]\d*$/D', (string) $refundId) !== 1)) {
            throw new InvalidRefundException('The "refundId" of the refund is no number.');
        }

        $refund = $refundId === null ? $this->makeRefund($authority, $key, $amount) : ['refund_id' => $refundId];
        $refundId = $refund['refund_id'];

        // the first request only makes the refund, and this one sends it to the bank
        try {
            $body = $this->fields($this->send(
                'POST',
                self::REFUND_URL.'/'.(int) $refundId.'/process',
                InvalidRefundException::class,
                key: $this->keyOf('process', $key)
            ));

            if (($body['success'] ?? null) !== true) {
                throw $this->failed(InvalidRefundException::class, $body, []);
            }
        } catch (InvalidRefundException $exception) {
            throw $exception->withRefundId((int) $refundId);
        }

        $sent = $this->dataOf($body, 'refund');
        // the SDK of the company takes a success for a finished refund
        $status = $this->refundStatusOf(
            $sent['status'] ?? 'PROCESSED',
            (int) $refundId,
            ['PROCESSED', 'COMPLETED'],
            ['FAILED', 'REJECTED', 'CANCELED', 'CANCELLED']
        );

        return $this->createReceipt($this->invoice->getReferenceId() ?? $authority)
            ->detail([...$refund, ...$sent])
            ->withRefundStatus($status);
    }

    /**
     * Make the refund at the gateway, which does not send it to the bank yet.
     *
     * @return array<array-key, mixed> the refund, with its `refund_id`
     *
     * @throws InvalidRefundException
     */
    private function makeRefund(string $authority, string $key, int|float|null $amount): array
    {
        $data = [
            'authority' => $authority,
            'reason' => $this->invoice->getDetail('refundDescription') ?? 'بازگشت وجه به درخواست پذیرنده',
        ];

        if ($amount !== null) {
            $data['amount'] = (int) round((float) $this->convertAmountToRial($amount));
        }

        $body = $this->fields($this->send(
            'POST',
            self::REFUND_URL,
            InvalidRefundException::class,
            $data,
            $this->keyOf('refund', $key)
        ));
        $refund = $this->dataOf($body, 'refund');

        if (!is_numeric($refund['refund_id'] ?? null)) {
            throw $this->failed(InvalidRefundException::class, $body, []);
        }

        return $refund;
    }

    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Generate the payment's receipt
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('irandargahv2', $referenceId);
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     * @param array<string, mixed>                                          $data
     * @param string|null                                                   $key       the id of a request the gateway
     *                                                                                 has to do only once
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(
        string $method,
        string $path,
        string $exception,
        array $data = [],
        string|null $key = null
    ): ResponseInterface {
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->settings->token];
        $data = array_filter($data, static fn (mixed $value): bool => $value !== null && $value !== '');

        $response = $this->ask($method, $this->buildUrl($path), [
            'headers' => $key === null ? $headers : $headers + ['Idempotency-Key' => $key],
            ...($data === [] ? [] : ['json' => $data]),
        ], $exception);

        // the gateway is still at it, or its bank left the result open
        if ($response->getStatusCode() === self::ACCEPTED) {
            $message = $this->fields($response)['message'] ?? null;

            throw $this->failure(
                $exception,
                is_string($message) && $message !== '' ? $message : 'نتیجه‌ی درخواست هنوز مشخص نیست.',
                self::ACCEPTED,
                [],
                [self::ACCEPTED]
            );
        }

        return $response;
    }

    /**
     * The idempotency key of a request: 16 to 64 letters, digits, underscores and hyphens, whatever the given id is.
     */
    private function keyOf(string $request, mixed $id): string
    {
        $id = is_scalar($id) && (string) $id !== '' ? (string) $id : bin2hex(random_bytes(16));

        return $request.'-'.substr(hash('sha256', $id), 0, 48);
    }

    /**
     * The object of an answer, which is in its data by its name or is the data itself.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function dataOf(array $body, string $name): array
    {
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];

        return is_array($data[$name] ?? null) ? $data[$name] : $data;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function codeOf(array $body): string|null
    {
        $code = $body['status_code'] ?? $body['error']['code'] ?? null;

        return is_scalar($code) ? (string) $code : null;
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     * @param array<array-key, mixed>                                       $body
     * @param list<int>                                                     $refusals
     */
    private function failed(
        string $exception,
        array $body,
        array $refusals
    ): PurchaseFailedException|InvalidPaymentException {
        $message = $body['error']['message'] ?? $body['message'] ?? null;

        return $this->failure(
            $exception,
            is_string($message) && $message !== '' ? $message : 'خطای ناشناخته رخ داده است.',
            $this->codeOf($body),
            $refusals,
            self::UNCLEAR_CODES
        );
    }

    /**
     * Combine the active base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        $baseUrl = $this->settings->sandbox ?? false
            ? $this->settings->sandboxBaseUrl
            : $this->settings->normalBaseUrl;

        return rtrim($baseUrl, '/').$path;
    }
}
