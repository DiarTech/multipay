<?php

namespace Shetabit\Multipay\Drivers\Pna;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Pardakht Novin Arian, with the services of its guide I.P.IT.012.00 (1404/07/23), read on 2026-12-26.
 *
 * @see https://pna.co.ir/Home/StaticPage/24
 */
class Pna extends Driver implements Inquirable, Reversible
{
    use AsksGateway;
    use HasIranCurrency;
    public const string PURCHASE_URL = '/mhipg/api/Payment/NormalSale';
    public const string PAYMENT_URL = '/mhui/home/index/';
    public const string CONFIRMATION_URL = '/mhipg/api/Payment/confirm';
    public const string INQUIRY_URL = '/Mhipg/api/Inquiry/TransactionInfoByToken';
    public const string REVERSE_URL = '/mhipg/api/Payment/Reverse';

    private const string REVERSED = '-1551';

    /**
     * The codes of a payment that was confirmed before; 2 is the one the driver has always taken as a success.
     */
    private const array ALREADY_CONFIRMED = ['2508', '-1533', '-1532'];

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-111, -112, -126, -127, 3, 12, 13, 30, 31, 58, 61];

    /**
     * The codes of a payment the payer or the bank did not make, or that was given back.
     */
    private const array PAYMENT_REFUSALS = [
        -138, 1, 4, 5, 7, 12, 14, 15, 17, 25, 33, 34, 36, 38, 39, 41, 42, 43, 44, 51, 52, 53, 54, 55, 56, 57, 59, 61,
        62, 65, 75, 78, 79, 80, self::REVERSED,
    ];

    /**
     * The codes of a payment that is not given back: not eligible, not paid or not found. Not 77, about its day: it may
     * have been reversed before.
     */
    private const array REVERSAL_REFUSALS = [-1552, 25, 40];

    /**
     * The codes of a gateway or a bank that is out of order, or that is still busy with the payment.
     */
    private const array UNCLEAR_CODES = [
        6, 9, 19, 20, 22, 68, 82, 84, 90, 91, 92, 93, 95, 96, 97, 99, 200, -1000, -1003,
        // the reversal is on its way to the bank
        -1507,
    ];

    private const string UNKNOWN_ERROR =
        'خطای ناشناخته رخ داده است. در صورت کسر مبلغ از حساب حداکثر پس از 72 ساعت به حسابتان برمیگردد';

    /**
     * Pna Client.
     */
    protected Client $client;

    /**
     * payment token
     */
    protected string|int|null $token = null;

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->client = $this->newHttpClient();
    }

    /**
     *
     * @return string
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        if (!empty($this->invoice->getDetails()['description'])) {
            $description = $this->invoice->getDetails()['description'];
        } else {
            $description = $this->settings->description;
        }
        $data = [
            'CorporationPin' => $this->settings->CorporationPin,
            'Amount' => $amount,
            'OrderId' => (string) $this->numericUuid(),
            'CallBackUrl' => $this->settings->callbackUrl,
            'AdditionalData' => $description,
        ];
        if (!empty($this->invoice->getDetails()['mobile'])) {
            $data['Originator'] = $this->invoice->getDetails()['mobile'];
        }
        $result = $this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class);
        if (isset($result['errors'])) {
            throw new PurchaseFailedException(
                $this->messageOf($result, 'title', 'اطلاعات وارد شده اشتباه می باشد.'),
                (int) ($this->status($result) ?? 400)
            );
        }
        if ($this->status($result) !== '0' || empty($result['token'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                $this->messageOf($result, 'message', self::UNKNOWN_ERROR),
                $this->status($result) ?? 400,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_CODES
            );
        }
        $this->invoice->transactionId($result['token']);

        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $transactionId = $this->invoice->getTransactionId();
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $transactionId;

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $transactionId = $this->invoice->getTransactionId()
            ?? $this->getRequest()->input('Token')
            ?? $this->getRequest()->input('token');
        $data = [
            'CorporationPin' => $this->settings->CorporationPin,
            'Token' => $transactionId
        ];
        $result = $this->send(self::CONFIRMATION_URL, $data, InvalidPaymentException::class);
        $status = $this->status($result);
        $refId = $result['rrn'] ?? null;
        $hasReference = is_scalar($refId) && !in_array((string) $refId, ['', '0'], true);

        // 2 is a payment that was confirmed before too: without the id of the invoice it may be the one of another order
        if (in_array($status, self::ALREADY_CONFIRMED, true)
            || ($status === '2' && (string) $this->invoice->getTransactionId() === '')
        ) {
            throw $this->verifiedBefore(
                'این تراکنش قبلا تایید شده است.',
                (int) $status,
                $hasReference ? $this->receiptOf($result) : null
            );
        }

        if ($status !== '0' && $status !== '2') {
            throw $this->failure(
                InvalidPaymentException::class,
                self::UNKNOWN_ERROR,
                $status ?? 400,
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        // the gateway says yes without telling to which payment
        if (!$hasReference) {
            throw new UnclearPaymentException(self::UNKNOWN_ERROR, (int) $status);
        }

        return $this->receiptOf($result);
    }

    /**
     * Ask the gateway for the state of the payment.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $result = $this->send(self::INQUIRY_URL, [
            'CorporationPin' => $this->settings->CorporationPin,
            'Token' => $this->requireTransactionId(),
        ], InvalidPaymentException::class);
        $code = $this->status($result);

        if ($code === null || in_array($code, array_map(strval(...), self::UNCLEAR_CODES), true) && $code !== '9') {
            throw new UnclearPaymentException(self::UNKNOWN_ERROR, (int) $code);
        }

        $status = match (true) {
            $code === '0' => PaymentStatus::PAID,
            $code === '2', in_array($code, self::ALREADY_CONFIRMED, true) => PaymentStatus::SETTLED,
            $code === self::REVERSED => PaymentStatus::REFUNDED,
            in_array($code, ['9', '-1500', '-1560'], true) => PaymentStatus::PENDING,
            in_array($code, array_map(strval(...), self::PAYMENT_REFUSALS), true) => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('pna', $status)->detail($result)->withFacts(PaymentFacts::read(
            amount: $result['amount'] ?? null,
            // a payment that was not made has 0 for one
            referenceNumber: ($result['rrn'] ?? null) ?: null,
            cardNumber: $result['cardnumber'] ?? null,
            paidAt: $result['requestdatetime'] ?? null,
        ));
    }

    /**
     * Take the whole confirmed payment back, within 15 minutes of it.
     *
     * The invoice needs the transaction id of the purchase.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $token = $this->requireTransactionId(InvalidRefundException::class);
        $result = $this->send(self::REVERSE_URL, [
            'CorporationPin' => $this->settings->CorporationPin,
            'Token' => $token,
        ], InvalidRefundException::class);
        $status = $this->status($result);

        // a payment that was reversed before is what was asked for
        if ($status !== '0' && $status !== self::REVERSED) {
            throw $this->failure(
                InvalidRefundException::class,
                $this->messageOf($result, 'message', self::UNKNOWN_ERROR),
                $status,
                self::REVERSAL_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        return new Receipt('pna', $this->invoice->getReferenceId() ?? $token)->detail(['token' => $token]);
    }

    /**
     * The gateway takes a payment back within 15 minutes; another page of its guide says 35.
     */
    public static function reversalMinutes(): int|null
    {
        return 15;
    }

    /**
     * The receipt of a confirmed payment.
     */
    private function receiptOf(array $result): Receipt
    {
        $cardNumber = $result['cardnumbermasked'] ?? null;

        return new Receipt('pna', $result['rrn'])
            ->detail(['cardNumberMasked' => $cardNumber, 'token' => $result['token'] ?? null])
            ->withFacts(PaymentFacts::read(referenceNumber: $result['rrn'], cardNumber: $cardNumber));
    }

    /**
     * Send the given data to the gateway, and retrieve the fields of its answer by their names in lower case: the guide
     * writes them another way than the gateway.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $path, array $data, string $exception): array
    {
        return array_change_key_case($this->fields($this->ask('POST', $this->buildUrl($path), [
            'json' => $data,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ], $exception)));
    }

    /**
     * The status of an answer, or null when it has none.
     */
    private function status(array $result): string|null
    {
        $status = $result['status'] ?? null;

        return is_int($status) || is_string($status) ? (string) $status : null;
    }

    /**
     * The text of the given field of an answer, or the default one.
     */
    private function messageOf(array $result, string $field, string $default): string
    {
        return is_string($result[$field] ?? null) && $result[$field] !== '' ? $result[$field] : $default;
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }
}
