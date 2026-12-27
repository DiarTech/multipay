<?php


namespace Shetabit\Multipay\Drivers\Digipay;

use DateTime;
use DateTimeInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Contracts\RefundInquirable;
use Shetabit\Multipay\Contracts\Settleable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RefundInquiry;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

/**
 * Digipay, with the services of its UPG page (no version or date), read on 2026-12-26.
 *
 * @see https://www.mydigipay.com/developers/docs/upg/
 */
class Digipay extends Driver implements Settleable, Refundable, RefundInquirable
{
    use HasIranCurrency;
    use SortsAnswers;

    /**
     * The results of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [1054, 1103, 9008, 9030, 9031];

    /**
     * The results of a payment that was not made, or that the gateway gave back since it was not verified within 3
     * minutes. A payment that was verified before gets its first answer again. Not that the payment is not known (1121
     * and 9000): its tracking code comes with the browser of the payer.
     */
    private const array PAYMENT_REFUSALS = [9003, 9007, 9009];

    /**
     * The results of a refund that is not done. 6024 is not one of them: there is another refund with the same id.
     */
    private const array REFUND_REFUSALS = [1054, 1121, 6312, 6313, 9035, 9036, 10205];

    /**
     * The causes of a failed refund that the document explains. After any other one the support of the gateway tells what
     * to do next.
     */
    private const array REFUND_FAILURES = [1054, 1121, 6312, 6313, 9022, 9035, 9036, 10205];

    /**
     * The results of a gateway that has no connection, or that does not know either.
     */
    private const array UNCLEAR_RESULTS = [9004, 9006, 9011];
    const VERSION = '2022-02-02';
    const OAUTH_URL = '/digipay/api/oauth/token';
    const PURCHASE_URL = '/digipay/api/tickets/business';
    const VERIFY_URL = '/digipay/api/purchases/verify';
    const REVERSE_URL = '/digipay/api/reverse';
    const DELIVER_URL = '/digipay/api/purchases/deliver';
    const REFUNDS_CONFIG = '/digipay/api/refunds/config';
    const REFUNDS_REQUEST = '/digipay/api/refunds';

    /**
     * Digipay Client.
     */
    protected Client $client;

    /**
     * Digipay Oauth Token
     */
    protected string|null $oauthToken = null;

    /**
     * Digipay payment url
     */
    protected string|null $paymentUrl = null;

    /**
     * Digipay constructor.
     * Construct the class with the relevant settings.
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * @throws PurchaseFailedException
     */
    public function purchase(): string
    {
        $phone = $this->invoice->getDetail('phone')
            ?? $this->invoice->getDetail('cellphone')
            ?? $this->invoice->getDetail('mobile');

        if (empty($phone)) {
            throw new PurchaseFailedException('شماره موبایل الزامی است.');
        }

        /**
         * @see https://docs.mydigipay.com/upg.html#_request_fields_2
         */
        $providerId = $this->invoice->getDetail('providerId') ?? $this->invoice->getUuid();
        $data = [
            'amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'cellNumber' => $phone,
            'providerId' => $providerId,
            'callbackUrl' => $this->settings->callbackUrl,
        ];

        if (!is_null($basketDetailsDto = $this->invoice->getDetail('basketDetailsDto'))) {
            $data['basketDetailsDto'] = $basketDetailsDto;
        }

        if (!is_null($preferredGateway = $this->invoice->getDetail('preferredGateway'))) {
            $data['preferredGateway'] = $preferredGateway;
        }

        if (!is_null($splitDetailsList = $this->invoice->getDetail('splitDetailsList'))) {
            $data['splitDetailsList'] = $splitDetailsList;
        }

        /**
         * @see https://docs.mydigipay.com/upg.html#_query_parameters_2
         */
        $digipayType = $this->invoice->getDetail('digipayType') ?? 11;

        try {
            $response = $this
                ->client
                ->request(
                    'POST',
                    $this->settings->apiPaymentUrl.self::PURCHASE_URL,
                    [
                        RequestOptions::BODY => json_encode($data),
                        RequestOptions::QUERY => ['type' => $digipayType],
                        RequestOptions::HEADERS => [
                            'Agent' => $this->invoice->getDetail('agent') ?? 'WEB',
                            'Content-Type' => 'application/json',
                            'Authorization' => 'Bearer '.$this->oauthToken(PurchaseFailedException::class),
                            'Digipay-Version' => self::VERSION,
                        ],
                        RequestOptions::HTTP_ERRORS => false,
                    ]
                );
        } catch (GuzzleException $exception) {
            throw new PurchaseFailedException('خطا در هنگام درخواست برای پرداخت رخ داده است.', 0, $exception);
        }

        $body = json_decode($response->getBody()->getContents(), true);

        if ($response->getStatusCode() !== 200) {
            // error has happened
            $message = $body['result']['message'] ?? 'خطا در هنگام درخواست برای پرداخت رخ داده است.';
            throw $this->failure(
                PurchaseFailedException::class,
                $message,
                $this->resultOf($body),
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_RESULTS
            );
        }

        if (empty($body['ticket']) || empty($body['redirectUrl'])) {
            throw new PurchaseFailedException('خطا در هنگام درخواست برای پرداخت رخ داده است.');
        }

        // verify() has to ask for the payment of this purchase, and not for the one the callback names
        $this->invoice->detail('purchaseProviderId', $providerId);
        $this->invoice->transactionId($body['ticket']);
        $this->setPaymentUrl($body['redirectUrl']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    public function pay(): RedirectionForm
    {
        return $this->redirectWithForm($this->paymentUrl, [], 'GET');
    }

    /**
     * Verify payment, which the gateway accepts within 3 minutes of it.
     *
     * The gateway gives a payment that was verified before its first answer again, so keep the `purchaseProviderId`
     * detail of the purchase with the invoice: without it, and without a `providerId` one, the id of the callback is
     * taken, which may be of another payment.
     *
     * @see https://www.mydigipay.com/developers/docs/upg/#verify
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        /**
         * @see https://docs.mydigipay.com/upg.html#ticket_type
         */
        $digipayTicketType = $this->getRequest()->input('type');
        $tracingId = $this->getRequest()->input('trackingCode');
        $providerId = $this->invoice->getDetail('purchaseProviderId')
            ?? $this->invoice->getDetail('providerId')
            ?? $this->getRequest()->input('providerId');
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $callbackAmount = $this->getRequest()->input('amount');

        // a payment of another amount stays unverified, and Digipay reverses it after 3 minutes
        if ($callbackAmount !== null && $callbackAmount !== '' && !$this->isAmount($callbackAmount, $amount)) {
            throw new InvalidPaymentException('مبلغ تراکنش با مبلغ فاکتور مطابقت ندارد');
        }

        try {
            $response = $this->client->request(
                'POST',
                $this->settings->apiPaymentUrl.self::VERIFY_URL,
                [
                    RequestOptions::QUERY => ['type' => $digipayTicketType],
                    RequestOptions::HEADERS => [
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json; charset=UTF-8',
                        'Authorization' => 'Bearer '.$this->oauthToken(InvalidPaymentException::class),
                    ],
                    RequestOptions::BODY => json_encode([
                        'trackingCode' => $tracingId,
                        'providerId' => $providerId,
                    ]),
                    RequestOptions::HTTP_ERRORS => false,
                ]
            );
        } catch (GuzzleException $exception) {
            throw new InvalidPaymentException('تراکنش تایید نشد', 0, $exception);
        }

        $body = json_decode($response->getBody()->getContents(), true);

        if (!$this->isSuccessful($response->getStatusCode(), $body)) {
            $message = $body['result']['message'] ?? 'تراکنش تایید نشد';

            if ($this->isSilent($response->getStatusCode(), $body)) {
                throw $this->unclear(InvalidPaymentException::class, $message, $response->getStatusCode());
            }

            throw $this->failure(
                InvalidPaymentException::class,
                $message,
                $this->resultOf($body),
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_RESULTS,
                $response->getStatusCode()
            );
        }

        $body = is_array($body) ? $body : [];
        $verifiedId = $body['providerId'] ?? null;

        if (is_scalar($verifiedId) && is_scalar($providerId) && (string) $verifiedId !== (string) $providerId) {
            throw new InvalidPaymentException('تراکنش تاییدشده، تراکنش این صورتحساب نیست');
        }

        $finalizedAt = $body['finalizeDate'] ?? null;
        $receipt = new Receipt('digipay', $body['trackingCode'] ?? $tracingId ?? '')
            ->detail($body)
            ->withFacts(PaymentFacts::read(
                amount: $body['amount'] ?? null,
                referenceNumber: $body['rrn'] ?? null,
                cardNumber: $body['maskedPan'] ?? null,
                cardHash: $body['hashedPan'] ?? null,
                // epoch milliseconds
                paidAt: is_numeric($finalizedAt) ? intdiv((int) $finalizedAt, 1000) : null,
            ));

        // the verified payment has to be of the amount of the invoice
        $this->requireExactAmount($receipt, 'مبلغ تراکنش تاییدشده با مبلغ فاکتور مطابقت ندارد');

        return $receipt;
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the login fails
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    protected function oauth(string $exception) : string
    {
        try {
            $response = $this
                ->client
                ->request(
                    'POST',
                    $this->settings->apiPaymentUrl.self::OAUTH_URL,
                    [
                        RequestOptions::HEADERS => [
                            'Authorization' => 'Basic '.base64_encode(
                                "{$this->settings->client_id}:{$this->settings->client_secret}"
                            ),
                        ],
                        RequestOptions::MULTIPART => [
                            [
                                'name' => 'username',
                                'contents' => $this->settings->username,
                            ],
                            [
                                'name' => 'password',
                                'contents' => $this->settings->password,
                            ],
                            [
                                'name' => 'grant_type',
                                'contents' => 'password',
                            ],
                        ],
                        RequestOptions::HTTP_ERRORS => false,
                    ]
                );
        } catch (GuzzleException $guzzleException) {
            throw new $exception('خطا در هنگام احراز هویت.', 0, $guzzleException);
        }

        if ($response->getStatusCode() !== 200) {
            if ($response->getStatusCode() === 401) {
                throw new $exception('خطا نام کاربری یا رمز عبور شما اشتباه می‌باشد.');
            }
            throw new $exception('خطا در هنگام احراز هویت.');
        }

        $body = json_decode($response->getBody()->getContents(), true);

        if (!is_string($body['access_token'] ?? null) || $body['access_token'] === '') {
            throw new $exception('خطا در هنگام احراز هویت.');
        }

        return $body['access_token'];
    }

    /**
     * The access token of the merchant, which logs in on the first request.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the login fails
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    protected function oauthToken(string $exception): string
    {
        return $this->oauthToken ??= $this->oauth($exception);
    }

    /**
     * Settle the payment, which Digipay calls the delivery of its goods.
     *
     * @see https://docs.mydigipay.com/upg.html#_purchase_delivery
     *
     * @throws InvalidPaymentException
     */
    public function settle(): ReceiptInterface
    {
        if (!in_array($this->ticketType(), [5, 13])) {
            throw new InvalidPaymentException('This method is not supported for this type.');
        }

        if (empty($invoiceNumber = $this->invoice->getDetail('invoiceNumber'))) {
            throw new InvalidPaymentException('"invoiceNumber" is required for this method.');
        }

        if (empty($deliveryDate = $this->invoice->getDetail('deliveryDate'))) {
            throw new InvalidPaymentException('"deliveryDate" is required for this method.');
        }

        if (is_string($deliveryDate)) {
            // a date without a time takes the time of the request
            $deliveryDate = DateTime::createFromFormat('Y-m-d', $deliveryDate);
        }

        if (!$deliveryDate instanceof DateTimeInterface) {
            throw new InvalidPaymentException('"deliveryDate" must be a DateTimeInterface or a Y-m-d date.');
        }

        if (empty($products = $this->invoice->getDetail('products'))) {
            throw new InvalidPaymentException('"products" is required for this method.');
        }

        if (!is_array($products)) {
            throw new InvalidPaymentException('"products" must be an array.');
        }

        $trackingCode = $this->requireReferenceId();

        $answer = $this->call(self::DELIVER_URL, [
            'invoiceNumber' => $invoiceNumber,
            // epoch milliseconds, as Digipay takes it
            'deliveryDate' => (int) $deliveryDate->format('Uv'),
            'trackingCode' => $trackingCode,
            'products' => $products,
        ], 'خطا در هنگام درخواست برای تحویل کالا رخ داده است.');

        return new Receipt('digipay', $trackingCode)->detail($answer);
    }

    /**
     * Give the whole payment back with a reverse of the purchase, or the given amount with a refund request.
     *
     * The page of the gateway does not have the reverse any more. With the `reverseWholeRefund` setting off a whole
     * refund is a refund request for the amount of the invoice too.
     *
     * A refund request needs its own id: the `refundKey` detail, or the `providerId` one without it, which must not be
     * the one of the purchase. That is only checked with the `purchaseProviderId` detail of the purchase. The gateway takes the same id with the same data only once, so asking again after an
     * unclear answer does not give the money back twice. For the same reason every further refund of a payment needs
     * another id: with the one of the refund before, the gateway answers with that refund and gives nothing back.
     *
     * An accepted request is not done yet. Its `type` is not always the one of the ticket: tell another one with the
     * `refundType` detail.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        if ($amount === null) {
            if ($this->settings->reverseWholeRefund ?? true) {
                return $this->reversePurchase();
            }

            $amount = $this->invoice->getAmount();
        }

        if ($amount <= 0) {
            throw new InvalidRefundException('The amount to refund must be greater than zero.');
        }

        $saleTrackingCode = $this->requireReferenceId(InvalidRefundException::class);
        $key = $this->invoice->getDetail('refundKey')
            ?? $this->invoice->getDetail('providerId')
            ?? throw new InvalidRefundException('"providerId" is required for this method.');

        $purchaseId = $this->invoice->getDetail('purchaseProviderId');

        // the gateway would take a second refund with it for the first one, and give nothing back
        if (!is_scalar($key) || (is_scalar($purchaseId) && (string) $key === (string) $purchaseId)) {
            throw new InvalidRefundException('The refund needs a "refundKey" of its own, not the id of the purchase.');
        }

        $answer = $this->call(self::REFUNDS_REQUEST, [
            'providerId' => $key,
            'amount' => (int) round((float) $this->convertAmountToRial($amount)),
            'saleTrackingCode' => $saleTrackingCode,
        ], 'خطا در هنگام درخواست مرجوعی تراکنش رخ داده است.', InvalidRefundException::class, $this->refundType());

        $refundId = $this->isId($answer['trackingCode'] ?? null) ? $answer['trackingCode'] : $key;

        // the answer only tells that the request was recorded
        return new Receipt('digipay', (string) $refundId)->detail($answer)->withRefundStatus(RefundStatus::PENDING);
    }

    /**
     * Ask the gateway for the state of a refund request, by its tracking code or by its own id, the `refundKey` detail.
     *
     * The type has to be the one of the refund request: the `refundType` detail, or the one of the ticket. When the
     * gateway does not find the refund request (1121), send the same one again: the same `refundKey`, amount and type can
     * not pay twice.
     *
     * A reversed purchase, which refund() makes without an amount, has no refund to look up: it gets 1121 too, and that
     * does not tell whether the purchase was reversed.
     *
     * @throws InvalidRefundException
     */
    public function inquireRefund(string|int|null $refundId = null): RefundInquiry
    {
        $refundId ??= $this->invoice->getDetail('refundKey');

        if (!$this->isId($refundId)) {
            throw new InvalidRefundException('The inquiry of a refund needs its id, or the "refundKey" detail.');
        }

        $refundId = (string) $refundId;

        if (in_array($refundId, [
            (string) $this->invoice->getReferenceId(),
            $this->textOf($this->invoice->getDetail('purchaseProviderId')),
        ], true)) {
            throw new InvalidRefundException('The inquiry of a refund needs the id of the refund, not of the purchase.');
        }

        $answer = $this->call(
            self::REFUNDS_REQUEST.'/'.rawurlencode($refundId),
            [],
            'خطا در هنگام استعلام مرجوعی تراکنش رخ داده است.',
            InvalidRefundException::class,
            $this->refundType(),
            'GET'
        );
        $ids = [$this->textOf($answer['providerId'] ?? null), $this->textOf($answer['trackingCode'] ?? null)];

        if (!in_array($refundId, $ids, true)) {
            throw $this->unclearRefund($refundId, 'The gateway answered with another refund.');
        }

        // 0 is no cause
        $cause = ltrim($this->textOf($answer['resultCode'] ?? null), '0');
        $status = match ($this->textOf($answer['status'] ?? null)) {
            // a finished refund has no cause of a failure
            '0' => $cause === '' ? RefundStatus::DONE : null,
            '1' => in_array($cause, array_map(strval(...), self::REFUND_FAILURES), true) ? RefundStatus::FAILED : null,
            '2' => RefundStatus::PENDING,
            default => null,
        };

        if ($status === null) {
            throw $this->unclearRefund($refundId)->withGatewayCode($cause === '' ? null : $cause);
        }

        return new RefundInquiry('digipay', $refundId, $status)->detail($answer);
    }

    /**
     * Digipay refunds any amount of a payment with a refund request.
     */
    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Give the whole payment back, with a reverse of the purchase.
     *
     * @see https://docs.mydigipay.com/upg.html#_purchase_reverse
     *
     * @throws InvalidRefundException
     */
    protected function reversePurchase(): ReceiptInterface
    {
        $trackingCode = $this->requireReferenceId(InvalidRefundException::class);

        $answer = $this->call(self::REVERSE_URL, [
            'trackingCode' => $trackingCode,
            'providerId' => $this->invoice->getDetail('purchaseProviderId')
                ?? $this->invoice->getDetail('providerId')
                ?? $this->invoice->getTransactionId()
                ?? throw new InvalidRefundException('"providerId" is required for this method.'),
        ], 'خطا در هنگام درخواست برای برگشت وجه رخ داده است.', InvalidRefundException::class);

        return new Receipt('digipay', $trackingCode)->detail($answer);
    }

    /**
     * Retrieve whether the gateway needs a certificate file for refunds.
     *
     * @throws InvalidRefundException
     */
    protected function getRefundConfig() : mixed
    {
        $response = $this->client->request(
            'POST',
            $this->settings->apiPaymentUrl.self::REFUNDS_CONFIG,
            [
                RequestOptions::HEADERS => [
                    'Accept' => 'application/json',
                    'Authorization' => 'Bearer '.$this->oauthToken(InvalidRefundException::class),
                ],
                RequestOptions::HTTP_ERRORS => false,
            ]
        );

        $body = json_decode($response->getBody()->getContents(), true);

        if (!$this->isSuccessful($response->getStatusCode(), $body)) {
            $message = $body['result']['message'] ?? 'خطا در هنگام درخواست برای دریافت تنظیمات مرجوعی رخ داده است.';
            throw new InvalidRefundException($message, $response->getStatusCode());
        }

        return $body['certFile'] ?? null;
    }

    /**
     * Send a request about the payment to the gateway, and retrieve its answer.
     *
     * @param class-string<InvalidPaymentException> $exception thrown when the request fails
     *
     * @throws InvalidPaymentException
     */
    private function call(
        string $path,
        array $data,
        string $failureMessage,
        string $exception = InvalidPaymentException::class,
        int|string|null $type = null,
        string $method = 'POST'
    ): array {
        $type ??= $this->ticketType($exception);

        try {
            $response = $this->client->request($method, $this->settings->apiPaymentUrl.$path, [
                ...($method === 'GET' ? [] : [RequestOptions::JSON => $data]),
                RequestOptions::QUERY => ['type' => $type],
                RequestOptions::HEADERS => [
                    'Content-Type' => 'application/json;charset=UTF-8',
                    'Authorization' => 'Bearer '.$this->oauthToken($exception),
                ],
                RequestOptions::HTTP_ERRORS => false,
            ]);
        } catch (GuzzleException $guzzleException) {
            throw new $exception($failureMessage, 0, $guzzleException);
        }

        $body = json_decode($response->getBody()->getContents(), true);

        if (!$this->isSuccessful($response->getStatusCode(), $body)) {
            $message = $body['result']['message'] ?? $failureMessage;

            if ($this->isSilent($response->getStatusCode(), $body)) {
                throw $this->unclear($exception, $message, $response->getStatusCode());
            }

            throw $this->failure(
                $exception,
                $message,
                $this->resultOf($body),
                // a failed inquiry tells nothing about the refund
                $exception === InvalidRefundException::class && $method !== 'GET' ? self::REFUND_REFUSALS : [],
                self::UNCLEAR_RESULTS,
                $response->getStatusCode()
            );
        }

        return is_array($body) ? $body : [];
    }

    /**
     * Whether the gateway answered with its result of a success. An answer without a result is none.
     */
    private function isSuccessful(int $httpStatus, mixed $body): bool
    {
        $result = $this->resultOf($body);

        return $httpStatus === 200 && is_numeric($result) && (int) $result === 0;
    }

    /**
     * Whether an answer that looks like a success does not tell the result, so nobody knows it.
     */
    private function isSilent(int $httpStatus, mixed $body): bool
    {
        return $httpStatus === 200 && $this->resultOf($body) === null;
    }

    /**
     * The result in the body of an answer, or null when it has none.
     */
    private function resultOf(mixed $body): int|string|null
    {
        $result = $body['result']['status'] ?? null;

        return is_int($result) || is_string($result) ? $result : null;
    }

    /**
     * An id or a number of an answer as a text, which is empty for anything else.
     */
    private function textOf(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : '';
    }

    /**
     * The type of a refund request, or null for the one of the ticket.
     */
    private function refundType(): int|string|null
    {
        $type = $this->invoice->getDetail('refundType');

        return is_int($type) || is_string($type) ? $type : null;
    }

    /**
     * The type of the ticket the payment was made with.
     *
     * @see https://docs.mydigipay.com/upg.html#ticket_type
     *
     * @param class-string<InvalidPaymentException> $exception thrown when the invoice has no ticket type
     *
     * @throws InvalidPaymentException
     */
    private function ticketType(string $exception = InvalidPaymentException::class): int|string
    {
        return $this->invoice->getDetail('type')
            ?? throw new $exception('"type" is required for this method.');
    }

    /**
     * Whether an amount the gateway reports, in rial, is the given amount.
     */
    private function isAmount(mixed $reported, int|float $amount): bool
    {
        return is_numeric($reported) && $reported == $amount;
    }

    private function setPaymentUrl(string $paymentUrl): void
    {
        $this->paymentUrl = $paymentUrl;
    }
}
