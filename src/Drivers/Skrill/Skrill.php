<?php

namespace Shetabit\Multipay\Drivers\Skrill;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearRefundException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;

/**
 * Skrill, with its Quick Checkout guide (version 10.5, May 2024) and its Automated Payments guide (version 3.3,
 * 2023), read on 2026-12-26.
 */
class Skrill extends Driver implements Inquirable, Refundable
{
    use AsksGateway;

    /**
     * The statuses of a transaction that was cancelled, failed or charged back.
     */
    private const array LOST_STATUSES = ['-1', '-2', '-3'];

    private const string PENDING = '0';

    /**
     * The errors of a refund that gives no money back. `GENERIC_ERROR` is not here: a payment that was refunded before
     * gives it too.
     */
    private const array REFUND_REFUSALS = [
        'REFUND_DENIED',
        'BALANCE_NOT_ENOUGH',
        'CC_REFUND_FAILED',
        'RESERVE_EXCEEDED',
    ];
    /**
     * The status of a transaction that has been processed: the funds have been received.
     *
     * The other statuses are 0 (pending), -1 (cancelled), -2 (failed) and -3 (chargeback); the Quick Checkout
     * guide warns against handing out an order on a pending one.
     */
    protected const PROCESSED = '2';

    protected Client $client;

    /**
     * The payment session the gateway prepared on purchase.
     */
    protected string|null $sessionId = null;

    /**
     * Skrill constructor.
     * Construct the class with the relevant settings.
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object) $settings;
        $this->client = $this->newHttpClient();
    }

    /**
     * Prepare a payment session on the gateway.
     *
     * The details of the payment go to the gateway from the server, with prepare_only, and the payer only gets to
     * see the id of the session: the secure redirection method the Quick Checkout guide recommends.
     *
     * @see https://www.skrill.com/fileadmin/content/pdf/Skrill_Quick_Checkout_Guide.pdf
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $transactionId = (string) ($this->invoice->getDetail('orderId') ?? $this->invoice->getUuid());

        $form = [
            'pay_to_email' => $this->settings->merchantEmail,
            'transaction_id' => $transactionId,
            'amount' => $this->formatAmount($this->invoice->getAmount()),
            'currency' => $this->settings->currency,
            'language' => $this->settings->language,
            'return_url' => $this->settings->callbackUrl,
            'cancel_url' => $this->settings->callbackUrl,
            'prepare_only' => '1',
        ];

        if (!empty($this->settings->webhookUrl)) {
            $form['status_url'] = $this->settings->webhookUrl;
        }

        if (($email = $this->invoice->getDetail('email')) !== null) {
            $form['pay_from_email'] = $email;
        }

        $response = $this->ask('POST', $this->settings->apiPaymentUrl, [
            RequestOptions::FORM_PARAMS => $form,
        ], PurchaseFailedException::class);

        $sessionId = trim((string) $response->getBody());

        if ($response->getStatusCode() !== 200
            || $sessionId === 'null'
            || preg_match('/^[A-Za-z0-9]{1,32}$/', $sessionId) !== 1
        ) {
            throw new PurchaseFailedException(
                'The gateway did not prepare a payment session.',
                $response->getStatusCode()
            );
        }

        $this->sessionId = $sessionId;
        $this->invoice->transactionId($transactionId);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     *
     * The id of the session goes to the payment page in the body of a POST request, which the guide allows as well
     * as the query string.
     *
     * @throws InvalidPaymentException
     */
    public function pay(): RedirectionForm
    {
        if ($this->sessionId === null) {
            throw new InvalidPaymentException('The payment has no session yet, purchase it first.');
        }

        return $this->redirectWithForm($this->settings->apiPaymentUrl, ['sid' => $this->sessionId], 'POST');
    }

    /**
     * Verify payment
     *
     * The status of the transaction is looked up with the Merchant Query Interface, which has to be enabled for the
     * merchant account, with its password and the IP address of the server, in Settings > Developer Settings.
     *
     * When the invoice has an amount, the transaction also has to be for that amount and in the configured currency:
     * the transaction id may come from the return url, which the payer can change, and a cheap payment must not pass
     * for a more expensive invoice.
     *
     * @see https://www.skrill.com/fileadmin/content/pdf/Skrill_Automated_Payments_Interface_Guide.pdf
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $transactionId = $this->invoice->getTransactionId() ?? $this->getRequest()->input('transaction_id');

        if (!is_scalar($transactionId) || empty($transactionId)) {
            throw new InvalidPaymentException('The payment has no transaction id to verify.');
        }

        $transaction = $this->transaction((string) $transactionId);
        $paymentStatus = is_string($transaction['status'] ?? null) ? $transaction['status'] : null;

        if ($paymentStatus !== self::PROCESSED) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatus($paymentStatus),
                $paymentStatus,
                self::LOST_STATUSES,
                [self::PENDING]
            );
        }

        $referenceId = $transaction['mb_transaction_id'] ?? (string) $transactionId;
        $receipt = new Receipt('skrill', $referenceId)->detail($transaction);

        if ((float) $this->invoice->getAmount() > 0) {
            $this->ensureTheTransactionPaysTheInvoice($transaction, $receipt);
        }

        return $receipt;
    }

    /**
     * Ask the gateway about the transaction of the invoice, with the same service as verify().
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $transaction = $this->transaction($this->requireTransactionId());

        $status = match ($transaction['status'] ?? null) {
            self::PROCESSED => PaymentStatus::SETTLED,
            self::PENDING => PaymentStatus::PENDING,
            '-1' => PaymentStatus::CANCELED,
            '-2' => PaymentStatus::FAILED,
            // charged back
            '-3' => PaymentStatus::REFUNDED,
            default => PaymentStatus::UNKNOWN,
        };

        return new Inquiry('skrill', $status)->detail($transaction);
    }

    /**
     * Give the payment, or a part of it, back.
     *
     * The gateway takes the amount of a part in the currency of the account of the merchant, whatever the currency of
     * the payment was, so a part is only given back when both are the same. They are the `mb_currency` and the `currency`
     * detail of the receipt; the gateway is asked for them when the invoice does not have both. The refunds have to be
     * turned on for the account, with the password and the IP address of the merchant query interface.
     *
     * A refund can stay pending: see `status` in the details of the receipt, `2` once it is processed.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $transactionId = $this->requireTransactionId(InvalidRefundException::class);
        $form = ['transaction_id' => $transactionId];

        if ($amount !== null) {
            $this->requireCurrencyOfTheAccount($transactionId);
            $form['amount'] = $this->formatAmount($amount);
        }

        // the first request only prepares the refund, and the second one, with the id of its session, does it
        $prepared = $this->askForRefund([
            'action' => 'prepare',
            'email' => $this->settings->merchantEmail,
            'password' => md5($this->settings->mqiPassword),
            ...$form,
        ]);

        if (empty($prepared['sid'])) {
            throw $this->refundFailure($prepared);
        }

        $refund = $this->askForRefund(['action' => 'refund', 'sid' => $prepared['sid']]);

        if (!in_array($refund['status'] ?? null, [self::PROCESSED, self::PENDING], true)) {
            throw $this->refundFailure($refund);
        }

        return new Receipt('skrill', $this->invoice->getReferenceId() ?? $transactionId)
            ->detail($refund)
            ->withRefundStatus($refund['status'] === self::PROCESSED ? RefundStatus::DONE : RefundStatus::PENDING);
    }

    public static function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * Refuse to refund a part of a payment whose currency is not the one of the account of the merchant.
     *
     * @throws InvalidRefundException
     */
    private function requireCurrencyOfTheAccount(string $transactionId): void
    {
        $payment = $this->invoice->getDetails();

        if (!isset($payment['mb_currency'], $payment['currency'])) {
            try {
                $payment = $this->transaction($transactionId);
            } catch (InvalidPaymentException $exception) {
                throw new InvalidRefundException(
                    'The currency of the payment is not known, so nothing was refunded.',
                    $exception->getCode(),
                    $exception
                );
            }
        }

        if (!isset($payment['mb_currency'], $payment['currency'])
            || $payment['mb_currency'] !== $payment['currency']
        ) {
            throw new InvalidRefundException(
                'The gateway takes the amount in the currency of the account, which is not the one of the payment.'
            );
        }
    }

    /**
     * Send a step of the refund, and retrieve the elements of its XML answer.
     *
     * @param array<string, string> $form
     *
     * @return array<string, string>
     *
     * @throws InvalidRefundException
     */
    private function askForRefund(array $form): array
    {
        $response = $this->ask(
            'POST',
            $this->settings->apiRefundUrl ?? 'https://www.skrill.com/app/refund.pl',
            [RequestOptions::FORM_PARAMS => $form],
            InvalidRefundException::class
        );

        $before = libxml_use_internal_errors(true);
        $xml = simplexml_load_string((string) $response->getBody(), options: LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        $elements = [];

        foreach ($xml === false ? [] : ($xml->xpath('//*[not(*)]') ?: []) as $element) {
            $elements[$element->getName()] = trim((string) $element);
        }

        // without an answer in XML nobody knows what became of the refund
        if ($elements === []) {
            throw new UnclearRefundException('The gateway gave no clear answer.', $response->getStatusCode());
        }

        return $elements;
    }

    /**
     * @param array<string, string> $answer
     */
    private function refundFailure(array $answer): PurchaseFailedException|InvalidPaymentException
    {
        $error = $answer['error_msg'] ?? $answer['error'] ?? null;

        return $this->failure(
            InvalidRefundException::class,
            $error ?? 'The gateway refused the refund.',
            $error,
            self::REFUND_REFUSALS
        );
    }

    /**
     * Look a transaction up with the Merchant Query Interface.
     *
     * @return array<int|string, mixed>
     *
     * @throws InvalidPaymentException
     */
    private function transaction(string $transactionId): array
    {
        $response = $this->ask('POST', $this->settings->apiQueryUrl, [
            RequestOptions::FORM_PARAMS => [
                'action' => 'status_trn',
                'email' => $this->settings->merchantEmail,
                'password' => md5($this->settings->mqiPassword),
                'trn_id' => $transactionId,
            ],
            RequestOptions::HEADERS => [
                'Accept' => 'text/html',
            ],
        ], InvalidPaymentException::class);

        // The answer is a status line, such as "200\t\tOK", followed by the url encoded details of the transaction.
        $lines = explode("\n", trim((string) $response->getBody()), 2);
        $status = array_values(array_filter(explode("\t", $lines[0]), fn ($part): bool => $part !== ''));

        if (($status[0] ?? null) !== '200') {
            throw new InvalidPaymentException(
                implode(' ', $status) ?: 'The gateway did not answer the query.',
                (int) ($status[0] ?? $response->getStatusCode())
            );
        }

        parse_str(trim($lines[1] ?? ''), $transaction);

        return $transaction;
    }

    /**
     * Make sure the transaction was for the amount of the invoice, in the configured currency.
     *
     * @param array<int|string, mixed> $transaction the details the Merchant Query Interface answered with
     *
     * @throws AmountMismatchException
     */
    protected function ensureTheTransactionPaysTheInvoice(array $transaction, Receipt $receipt): void
    {
        $amount = is_string($transaction['amount'] ?? null) ? $this->formatAmount($transaction['amount']) : null;
        $currency = is_string($transaction['currency'] ?? null) ? strtoupper($transaction['currency']) : null;

        $expectedAmount = $this->formatAmount($this->invoice->getAmount());
        $expectedCurrency = strtoupper($this->settings->currency);

        if ($amount !== $expectedAmount || $currency !== $expectedCurrency) {
            throw new AmountMismatchException($receipt, sprintf(
                'The payment of [%s %s] does not match the invoice of [%s %s].',
                $amount ?? '?',
                $currency ?? '?',
                $expectedAmount,
                $expectedCurrency
            ));
        }
    }

    /**
     * The amount as the gateway expects it: with at most 2 decimals and without trailing zeros, "23" rather than
     * "23.00", which also keeps the noise of float arithmetic (0.1 + 0.2) away from the gateway.
     */
    protected function formatAmount(int|float|string $amount): string
    {
        return rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.');
    }

    private function translateStatus(string|null $status): string
    {
        $translations = [
            '0' => 'The payment is pending.',
            '-1' => 'The payment was cancelled.',
            '-2' => 'The payment failed.',
            '-3' => 'The payment was charged back.',
        ];

        return $translations[$status ?? ''] ?? 'The status of the payment is unknown.';
    }
}
