<?php

namespace Shetabit\Multipay\Drivers\Aqayepardakht;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Aqayepardakht, with version 2 of its api (page of 1405/06/05), read on 2026-12-26.
 *
 * @see https://aqayepardakht.ir/api/
 */
class Aqayepardakht extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The codes of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-1, -2, -3, -4, -5, -6, -11, -12, -13, -14, -15, -16, -17];

    /**
     * The codes of a payment that was not made, or is not known.
     */
    private const array PAYMENT_REFUSALS = [0, -8];

    private const int ALREADY_VERIFIED = 2;

    /**
     * Aqayepardakht Client.
     */
    protected Client $client;

    public const string PURCHASE_URL = '/api/v2/create';
    public const string PAYMENT_URL = '/startpay/';
    public const string SANDBOX_PAYMENT_URL = '/startpay/sandbox/';
    public const string VERIFICATION_URL = '/api/v2/verify';

    const PAYMENT_STATUS_FAILED = 'error';
    const PAYMENT_STATUS_OK = 'success';

    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * @return string
     * @throws \Shetabit\Multipay\Exceptions\PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $data = [
            'pin' => $this->pin(),
            'amount' => $this->convertAmountToToman($this->invoice->getAmount()),
            'callback' => $this->settings->callbackUrl,
            'invoice_id' => $this->settings->invoice_id,
            'mobile' => $this->settings->mobile,
            'email' => $this->settings->email,
        ];

        $responseBody = $this->send(self::PURCHASE_URL, $data, PurchaseFailedException::class);

        if (($responseBody['status'] ?? null) !== self::PAYMENT_STATUS_OK || empty($responseBody['transid'])) {
            $code = $this->codeOf($responseBody);

            throw $this->failure(
                PurchaseFailedException::class,
                $code === null ? 'خطای نامشخص.' : $this->getErrorMessage($code),
                $code,
                self::PURCHASE_REFUSALS
            );
        }

        $this->invoice->transactionId($responseBody['transid']);

        return $this->invoice->getTransactionId();
    }

    public function pay(): RedirectionForm
    {
        $path = $this->settings->mode === 'normal' ? self::PAYMENT_URL : self::SANDBOX_PAYMENT_URL;
        $url = $this->buildUrl($path) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($url, [], 'GET');
    }

    /**
     * Verify payment
     *
     * The gateway compares the amount itself. Its answer tells nothing about the payment: the tracking number and the
     * card of the receipt came with the browser of the payer.
     *
     * @throws \Shetabit\Multipay\Exceptions\InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $tracking_number = $this->getRequest()->post('tracking_number');
        $transid = $this->getRequest()->post('transid');
        if (!is_scalar($tracking_number) || $tracking_number === '' || $transid === '' || $transid === null) {
            $this->notVerified('پرداخت ناموفق.');
        }

        $transactionId = (string) $this->invoice->getTransactionId();

        // the callback has to be about the payment of the invoice
        if ($transactionId !== '' && (!is_scalar($transid) || (string) $transid !== $transactionId)) {
            $this->notVerified('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
        }

        $amount = $this->convertAmountToToman($this->invoice->getAmount());
        $data = [
            'pin' => $this->pin(),
            'amount' => $amount,
            'transid' => $transid
        ];
        $responseBody = $this->send(self::VERIFICATION_URL, $data, InvalidPaymentException::class);
        $code = $this->codeOf($responseBody);
        $isVerified = ($responseBody['status'] ?? null) === self::PAYMENT_STATUS_OK;

        if (!$isVerified && $code !== self::ALREADY_VERIFIED) {
            throw $this->failure(
                InvalidPaymentException::class,
                $code === null ? 'خطای ناشناخته ای رخ داده است.' : $this->getErrorMessage($code),
                $code,
                self::PAYMENT_REFUSALS
            );
        }

        $receipt = $this->createReceipt($tracking_number)->withFacts(PaymentFacts::read(
            // the gateway counts in toman
            amount: $amount * 10,
            referenceNumber: $tracking_number,
            cardNumber: $this->getRequest()->post('cardnumber'),
            cardFromCallback: true,
        ));

        if (!$isVerified) {
            throw (new PreviouslyVerifiedException($this->getErrorMessage($code), $code))->withReceipt($receipt);
        }

        return $receipt;
    }

    /**
     * The pin of the merchant, or the one of the tests.
     */
    private function pin(): string
    {
        return $this->settings->mode === 'normal' ? $this->settings->pin : 'sandbox';
    }

    /**
     * Send the given data to the gateway, and retrieve the fields of its answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $path, array $data, string $exception): array
    {
        return $this->fields($this->ask('POST', $this->buildUrl($path), [
            'json' => $data,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ], $exception));
    }

    /**
     * The code in an answer, or null for an answer without one.
     *
     * @param array<array-key, mixed> $body
     */
    private function codeOf(array $body): int|null
    {
        return is_numeric($body['code'] ?? null) ? (int) $body['code'] : null;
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
        return new Receipt('aqayepardakht', $referenceId);
    }

    /**
     * @param $message
     * @throws \Shetabit\Multipay\Exceptions\InvalidPaymentException
     */
    protected function notVerified(string|null $message, int|string $status = 0) : never
    {
        if (empty($message)) {
            throw new InvalidPaymentException('خطای ناشناخته ای رخ داده است.', (int)$status);
        }
        throw new InvalidPaymentException($message, (int)$status);
    }

    /**
     * @param $code
     */
    protected function getErrorMessage(int|string|null $code): string
    {
        $code = (int)$code;
        return match ($code) {
            -1 => 'مبلغ نباید خالی باشد.',
            -2 => 'کد پین درگاه نمیتواند خالی باشد.',
            -3 => 'آدرس بازگشت نمیتواند خالی باشد.',
            -4 => 'مبلغ وارد شده اشتباه است.',
            -5 => 'مبلغ باید بین 1,000 تومان تا 400 میلیون تومان باشد.',
            -6 => 'کد پین وارد شده اشتباه است.',
            -7 => 'کد تراکنش نمیتواند خالی باشد.',
            -8 => 'تراکنش مورد نظر وجود ندارد.',
            -9 => 'کد پین درگاه با درگاه تراکنش مطابقت ندارد.',
            -10 => 'مبلغ با مبلغ تراکنش مطابقت ندارد.',
            -11 => 'درگاه در انتظار تایید و یا غیرفعال است.',
            -12 => 'امکان ارسال درخواست برای این پذیرنده وجود ندارد.',
            -13 => 'شماره کارت باید 16 رقم چسبیده بهم باشد.',
            -14 => 'درگاه در سایت دیگری در حال استفاده است.',
            -15 => 'آدرس بازگشت با دامنه تایید شده درگاه مطابقت ندارد.',
            -16 => 'آدرس ارجاع دهنده (Referer) معتبر نیست یا ارسال نشده است.',
            -17 => 'روش بازگشت باید POST یا GET باشد.',
            0 => 'پرداخت انجام نشد.',
            1 => 'پرداخت با موفقیت انجام شد.',
            2 => 'تراکنش قبلا وریفای شده است.',
            default => 'خطای نامشخص.',
        };
    }
}
