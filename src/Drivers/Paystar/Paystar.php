<?php

namespace Shetabit\Multipay\Drivers\Paystar;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Paystar, with the services of its web page, which has no version and no date, read on 2026-12-26.
 *
 * @see https://docs.paystar.ir/docs/gateway/
 */
class Paystar extends Driver implements Inquirable
{
    use AsksGateway;
    use HasIranCurrency;

    private const int ALREADY_VERIFIED = -6;

    private const int SYSTEM_ERROR = -99;

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-1, -2, -3, -4, -7, -16];

    /**
     * The codes of a payment that failed, or that does not exist.
     */
    private const array PAYMENT_REFUSALS = [-5, -98];
    public const string PURCHASE_URL = '/api/pardakht/create/';
    public const string PAYMENT_URL = '/api/pardakht/payment/';
    public const string VERIFICATION_URL = '/api/pardakht/verify/';
    public const string INQUIRY_URL = '/api/pardakht/inquiry';

    /**
     * Paystar Client.
     */
    protected Client $client;

    /**
     * payment token
     */
    protected string|int|null $token = null;

    /**
     * Paystar constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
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
     */
    public function purchase(): string|int|null
    {
        $details = $this->invoice->getDetails();
        $order_id = $this->invoice->getUuid();
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $callback = $this->settings->callbackUrl;

        $data = [
            'amount' => $amount,
            'order_id' => $order_id,
            'mail' => $details['email'] ?? null,
            'phone' => $details['mobile'] ?? $details['phone'] ?? null,
            'description' => $details['description'] ?? $this->settings->description,
            'callback' => $callback,
            'sign' =>
                hash_hmac(
                    'SHA512',
                    $amount . '#' . $order_id . '#' . $callback,
                    $this->settings->signKey
                ),
        ];

        $body = $this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class);
        $status = $body['status'] ?? null;

        if ($status !== 1 || empty($body['data']['ref_num']) || empty($body['data']['token'])) {
            // some error has happened
            throw $this->failure(
                PurchaseFailedException::class,
                $this->translateStatus($status),
                is_scalar($status) ? $status : null,
                self::PURCHASE_REFUSALS,
                [self::SYSTEM_ERROR]
            );
        }

        $this->invoice->transactionId($body['data']['ref_num']);
        $this->token = $body['data']['token'];

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        return $this->redirectWithForm(
            $this->buildUrl(self::PAYMENT_URL),
            [
                'token' => $this->token,
            ],
            'POST'
        );
    }

    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $amount = $this->convertAmountToRial($this->invoice->getAmount());
        $refNum = $this->getRequest()->input('ref_num');
        $cardNumber = $this->getRequest()->input('card_number');
        $trackingCode = $this->getRequest()->input('tracking_code');

        if (!$trackingCode) {
            throw new InvalidPaymentException($this->translateStatus(-1), -1);
        }

        $transactionId = (string) $this->invoice->getTransactionId();

        // the callback has to be about the payment of the invoice
        if ($transactionId !== '' && (!is_scalar($refNum) || (string) $refNum !== $transactionId)) {
            throw new InvalidPaymentException($this->translateStatus(-5), -5);
        }

        $data = [
            'amount' => $amount,
            'ref_num' => $refNum,
            'tracking_code' => $trackingCode,
            'sign' =>
                hash_hmac(
                    'SHA512',
                    $amount . '#' . $refNum . '#' . $cardNumber . '#' . $trackingCode,
                    $this->settings->signKey
                ),
        ];

        $body = $this->send(self::VERIFICATION_URL, $data, InvalidPaymentException::class);
        $status = $body['status'] ?? null;

        if ($status === self::ALREADY_VERIFIED) {
            throw new PreviouslyVerifiedException($this->translateStatus($status), $status)->withGatewayCode($status);
        }

        if ($status !== 1) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($status),
                is_scalar($status) ? $status : null,
                self::PAYMENT_REFUSALS,
                [self::SYSTEM_ERROR]
            );
        }

        $payment = is_array($body['data'] ?? null) ? $body['data'] : [];

        return $this->createReceipt($refNum)
            ->detail($payment)
            ->withFacts(PaymentFacts::read(
                amount: $payment['price'] ?? null,
                referenceNumber: $trackingCode,
                cardNumber: $payment['card_number'] ?? $cardNumber,
                cardHash: $this->getRequest()->input('hashed_card_number'),
                cardFromCallback: true,
            ));
    }

    /**
     * Ask the gateway for the state of the payment, which it answers at any stage and as often as it is asked.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry() : Inquiry
    {
        $body = $this->send(
            self::INQUIRY_URL,
            ['ref_num' => $this->requireTransactionId()],
            InvalidPaymentException::class
        );
        $code = $body['status'] ?? null;
        $payment = $body['data'] ?? null;

        if ($code !== 1 || !is_array($payment)) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($code),
                is_scalar($code) ? $code : null,
                [],
                [self::SYSTEM_ERROR]
            );
        }

        $status = match ($payment['status'] ?? null) {
            'INIT' => PaymentStatus::PENDING,
            'VERIFY_PENDING' => PaymentStatus::PAID,
            'SUCCEED' => PaymentStatus::SETTLED,
            'REVERSED' => PaymentStatus::REFUNDED,
            'FAILED', 'CANCELED' => PaymentStatus::FAILED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('paystar', $status)
            ->detail($payment)
            ->withFacts(PaymentFacts::read(
                amount: $payment['payment_amount'] ?? null,
                referenceNumber: $payment['tracking_code'] ?? null,
                cardNumber: $payment['card_number'] ?? null,
                cardHash: $payment['hashed_card_number'] ?? null,
                paidAt: $payment['payment_date'] ?? null,
            ));
    }

    /**
     * Send the given data to the gateway, and retrieve the fields of its answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $path, array $data, string $exception) : array
    {
        return $this->fields($this->ask('POST', $this->buildUrl($path), [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->settings->gatewayId,
            ],
            'body' => json_encode($data),
        ], $exception));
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
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('paystar', $referenceId);
    }

    /**
     * Trigger an exception
     *
     * @param $status
     */
    private function translateStatus(mixed $status): string
    {
        $status = is_scalar($status) ? (string) $status : '';

        $translations = [
            '1' => 'موفق',
            '-1' => 'درخواست نامعتبر (خطا در پارامترهای ورودی)',
            '-2' => 'درگاه فعال نیست',
            '-3' => 'توکن تکراری است',
            '-4' => 'مبلغ بیشتر از سقف مجاز درگاه است',
            '-5' => 'شناسه ref_num معتبر نیست',
            '-6' => 'تراکنش قبلا وریفای شده است',
            '-7' => 'پارامترهای ارسال شده نامعتبر است',
            '-8' => 'تراکنش را نمیتوان وریفای کرد',
            '-9' => 'تراکنش وریفای نشد',
            '-16' => 'موجودی کیف پول کارمزد درگاه کافی نیست',
            '-98' => 'تراکنش ناموفق',
            '-99' => 'خطای سامانه'
        ];

        $unknownError = 'خطای ناشناخته رخ داده است.';

        return array_key_exists($status, $translations) ? $translations[$status] : $unknownError;
    }
}
