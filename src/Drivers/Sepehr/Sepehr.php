<?php

namespace Shetabit\Multipay\Drivers\Sepehr;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

/**
 * Sepehr Electronic Payment, with the services of its guide, version 3.0.0 (99/10/15), read on 2026-12-26.
 *
 * @see https://sepehrpay.com/wp-content/uploads/2024/08/SepehrPay-Gateway-Manual-3.0.0-Token.pdf
 */
class Sepehr extends Driver implements Reversible
{
    use HasIranCurrency;
    use SortsAnswers;

    public const string ROLLBACK_URL = 'https://sepehr.shaparak.ir:8081/V1/PeymentApi/Rollback';

    /**
     * The code of a payment that was given back. Not that it is not found: the browser of the payer brings its reference.
     */
    private const array PAYMENT_REFUSALS = [-3];

    /**
     * The code of a payment that is not given back, since it does not exist. Not that it is not possible (-5): it may have
     * been reversed before.
     */
    private const array REVERSAL_REFUSALS = [-1];

    /**
     * The code of an error of the gateway itself.
     */
    private const array UNCLEAR_CODES = [-4];
    /**
     * HTTP Client.
     */
    protected Client $client;

    /**
     * Sepehr constructor.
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
        $fields = [
            'Amount' => $this->convertAmountToRial($this->invoice->getAmount()),
            'callbackURL' => trim((string) $this->settings->callbackUrl),
            'InvoiceID' => $this->invoice->getUuid(),
            'TerminalID' => trim((string) $this->settings->terminalId),
            'Payload' => '',
        ];

        //set CellNumber for get user cards
        if (!empty($this->invoice->getDetails()['mobile'])) {
            $fields['CellNumber'] = $this->invoice->getDetails()['mobile'];
        }

        $response = $this->post($this->settings->apiGetToken, $fields, PurchaseFailedException::class);
        // the guide writes its name another way than the gateway
        $access_token = $response->Accesstoken ?? $response->AccessToken ?? null;

        if (empty($access_token)) {
            $this->purchaseFailed($response->Status ?? null);
        }

        $this->invoice->transactionId($access_token);
        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        return $this->redirectWithForm($this->settings->apiPaymentUrl, [
            'token' => $this->invoice->getTransactionId(),
            'terminalID' => $this->settings->terminalId
        ], 'POST');
    }

    /**
     * Verify payment
     *
     * The gateway does not tell the order of a payment, not even of one that was verified before: a `digitalreceipt` must
     * not pay for two orders of the same amount, so refuse one that is in use, as the guide asks.
     *
     * @throws InvalidPaymentException
     *
     */
    public function verify(): ReceiptInterface
    {
        $responseCode = $this->getRequest()->input('respcode');

        if ($responseCode != 0) {
            $this->notVerified(is_scalar($responseCode) ? $responseCode : null);
        }

        $digitalReceipt = $this->requireCallbackField('digitalreceipt');
        $rrn = $this->getRequest()->input('rrn');

        $response = $this->post($this->settings->apiVerificationUrl, [
            'digitalreceipt' => $digitalReceipt,
            'Tid' => $this->settings->terminalId,
        ], InvalidPaymentException::class);

        $status = $response->Status ?? null;

        if ($status === 'Ok' || $status === 'Duplicate') {
            $receipt = $this->createReceipt(is_scalar($rrn) && (string) $rrn !== '' ? (string) $rrn : $digitalReceipt);
            $receipt->detail([
                'digitalreceipt' => $digitalReceipt,
                'tracenumber' => $this->getRequest()->input('tracenumber'),
                'cardnumber' => $this->getRequest()->input('cardnumber'),
            ]);
            $receipt->withFacts(PaymentFacts::read(
                amount: $response->ReturnId ?? null,
                referenceNumber: $rrn,
                cardNumber: $this->getRequest()->input('cardnumber'),
                cardFromCallback: true,
            ));

            // the gateway leaves comparing the amount to the merchant
            $this->requireExactAmount($receipt, 'مبلغ واریز با قیمت محصول برابر نیست');

            if ($status === 'Duplicate') {
                throw new PreviouslyVerifiedException('این تراکنش قبلا تایید شده است.')->withReceipt($receipt);
            }

            return $receipt;
        }

        throw $this->failure(
            InvalidPaymentException::class,
            'تراکنش نا موفق بود در صورت کسر مبلغ از حساب شما حداکثر پس از 72 ساعت مبلغ به حسابتان برمیگردد.',
            $this->errorCode($response),
            self::PAYMENT_REFUSALS,
            self::UNCLEAR_CODES
        );
    }

    /**
     * Take the whole verified payment back, within 30 minutes of it. The company has to open this service for the
     * terminal first.
     *
     * The invoice needs the `digitalreceipt` detail of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $digitalReceipt = $this->invoice->getDetail('digitalreceipt');

        if (!is_scalar($digitalReceipt) || (string) $digitalReceipt === '') {
            throw new InvalidRefundException('The "digitalreceipt" of the payment is missing.');
        }

        $answer = $this->post($this->settings->apiRollbackUrl ?? self::ROLLBACK_URL, [
            'digitalreceipt' => $digitalReceipt,
            'Tid' => $this->settings->terminalId,
        ], InvalidRefundException::class);
        $code = $this->errorCode($answer);

        // a payment that was reversed before is what was asked for
        if (!in_array($answer->Status ?? null, ['Ok', 'Duplicate'], true) && $code !== '-3') {
            throw $this->failure(
                InvalidRefundException::class,
                $this->translateError($code),
                $code,
                self::REVERSAL_REFUSALS,
                self::UNCLEAR_CODES
            );
        }

        return $this->createReceipt($this->invoice->getReferenceId() ?? (string) $digitalReceipt)
            ->detail('digitalreceipt', (string) $digitalReceipt);
    }

    /**
     * The gateway takes a verified payment back within 30 minutes.
     */
    public static function reversalMinutes(): int|null
    {
        return 30;
    }

    /**
     * The code of an answer without success, which the gateway sends instead of the amount.
     */
    private function errorCode(mixed $answer): string|null
    {
        $code = $answer->ReturnId ?? null;

        return is_scalar($code) ? (string) $code : null;
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('sepehr', $referenceId);
    }

    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws PurchaseFailedException
     */
    protected function purchaseFailed(int|string|null $status) : never
    {
        throw $this->failure(
            PurchaseFailedException::class,
            $this->translateError($status),
            $status,
            [-2, -5, -6],
            self::UNCLEAR_CODES
        );
    }

    /**
     * The message of an error code of the services of the gateway.
     */
    private function translateError(int|string|null $code): string
    {
        $translations = [
            -1 => 'تراکنش پیدا نشد.',
            -2 => 'عدم تطابق ip و یا بسته بودن port 8081',
            -3 => 'این تراکنش قبلا برگشت خورده است.',
            -4 => 'خطای عمومی در درگاه رخ داده است.',
            -5 => 'امکان انجام درخواست برای این تراکنش وجود ندارد.',
            -6 => 'آدرس ip نامعتبر می‌باشد.',
        ];

        return $translations[(string) $code] ?? 'خطای ناشناخته ای رخ داده است.';
    }

    /**
     * Trigger an exception
     *
     * @param $status
     *
     * @throws InvalidPaymentException
     */
    private function notVerified(int|string|null $status): void
    {
        $translations = [
            -1 => ' تراکنش توسط خریدار کنسل شده است.',
            -2 => 'زمان انجام تراکنش برای کاربر به پایان رسیده است.',
        ];

        if (isset($translations[(string) $status])) {
            throw new InvalidPaymentException($translations[$status], (int)$status);
        }
        throw new InvalidPaymentException('خطای ناشناخته ای رخ داده است.', (int)$status);
    }

    /**
     * Send the fields to the gateway, and retrieve its answer.
     *
     * @param array<string, mixed>                                          $fields
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function post(string $url, array $fields, string $exception): mixed
    {
        try {
            $response = $this->client->request('POST', $url, [
                'form_params' => array_map(strval(...), $fields),
                'http_errors' => false,
            ]);
        } catch (GuzzleException $guzzleException) {
            throw new $exception('درگاه مورد نظر پاسخگو نمی‌باشد، لطفا لحظاتی بعد امتحان کنید.', 0, $guzzleException);
        }

        return json_decode((string) $response->getBody());
    }
}
