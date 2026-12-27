<?php

namespace Shetabit\Multipay\Drivers\Asanpardakht;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Cancelable;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Contracts\Settleable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\HasIranCurrency;
use Shetabit\Multipay\Traits\SortsAnswers;

/**
 * Asan Pardakht Persian, with the services of its REST guide, version 1.2 (Ordibehesht 1398), read on 2026-12-26.
 *
 * The guide does not tell what the status codes mean, so none of them is taken as a refusal.
 *
 * @see http://mincdn.ir/userfiles/files/asanpardakht/RESTGate12.pdf
 */
class Asanpardakht extends Driver implements Cancelable, Inquirable, Refundable, Reversible, Settleable
{
    use HasIranCurrency;
    use SortsAnswers;
    const TokenURL = 'Token';
    const TimeURL = 'Time';
    const TranResultURL = 'TranResult';
    const CardHashURL = 'CardHash';
    const SettlementURL = 'Settlement';
    const VerifyURL = 'Verify';
    const CancelURL = 'Cancel';
    const ReverseURL = 'Reverse';

    /**
     * The status of a payment the gateway has no record of: not made, given up by the payer, or older than 45 minutes.
     */
    private const int NOT_FOUND = 472;

    /**
     * The http statuses the guide explains. Another one may be the one of a proxy.
     */
    private const array STATUSES = [
        400 => 'bad request',
        401 => 'unauthorized. probably wrong or unsent header(s)',
        471 => 'identity not trusted to proceed',
        472 => 'no records found',
        473 => 'invalid merchant username or password',
        474 => 'invalid incoming request machine ip. check response body to see your actual public IP address',
        475 => 'invoice identifier is not a number',
        476 => 'request amount is not a number',
        477 => 'request local date length is invalid',
        478 => 'request local date is not in valid format',
        479 => 'invalid service type id',
        480 => 'invalid payer id',
        481 => 'incorrect settlement description format',
        482 => 'settlement slices does not match total amount',
        483 => 'unregistered iban',
        484 => 'internal error for other reasons',
        485 => 'invalid local date',
        486 => 'amount not in range',
        487 => 'service not found or not available for merchant',
        488 => 'invalid default callback',
        489 => 'duplicate local invoice id',
        490 => 'merchant disabled or misconfigured',
        491 => 'too many settlement destinations',
        492 => 'unprocessable request',
        493 => 'error processing special request for other reasons like business restrictions',
        494 => 'invalid payment_id for governmental payment',
        495 => 'invalid referenceId in additionalData',
        496 => 'invalid json in additionalData',
        497 => 'invalid payment_id location',
        571 => 'misconfiguration OR not yet processed',
        572 => 'misconfiguration OR transaction status undetermined',
        573 => 'misconfiguraed valid ips for configuration OR unable to request for verification due to an internal error',
        574 => 'internal error in uthorization',
        575 => 'no valid ibans found for merchant',
        576 => 'internal error',
        577 => 'internal error',
        578 => 'no default sharing is defined for merchant',
        579 => 'cant submit ibans with default sharing endpoint',
        580 => 'error processing special request'
    ];

    /**
     * Asanpardakht constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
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
        $result = $this->token();

        if (!isset($result['status_code']) || $result['status_code'] != 200) {
            $this->purchaseFailed($result['status_code'] ?? null);
        }

        if (!is_string($result['content']) || $result['content'] === '') {
            throw new PurchaseFailedException('The gateway gave no token for the payment.');
        }

        $this->invoice->transactionId($result['content']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $data = [
            'RefID' => $this->invoice->getTransactionId()
        ];

        //set mobileap for get user cards
        if (!empty($this->invoice->getDetails()['mobile'])) {
            $data['mobileap'] = $this->invoice->getDetails()['mobile'];
        }

        return $this->redirectWithForm($this->settings->apiPaymentUrl, $data, 'POST');
    }

    /**
     * Verify payment, which the gateway accepts within 30 minutes of it.
     *
     * It settles the payment too. With the `autoSettle` setting off that is left to settle(), so the payment can still
     * be taken back with reverse(). The gateway settles a verified payment by itself 12 hours after it, so a failed
     * settlement does not fail the verification: the `settled` detail of the receipt tells about it.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $result = $this->transactionResult();

        if (!isset($result['status_code']) || $result['status_code'] != 200) {
            $this->verifyFailed($result['status_code'] ?? null);
        }

        // the invoice number of the callback must belong to the transaction that is being verified
        if ((string) $this->localInvoiceId() !== (string) $this->invoice->getTransactionId()
            && (string) ($result['content']['refID'] ?? '') !== (string) $this->invoice->getTransactionId()
        ) {
            throw new InvalidPaymentException('the transaction of the callback does not belong to this payment');
        }

        if (empty($result['content']['payGateTranID'])) {
            throw new UnclearPaymentException('The gateway gave no id for the payment.');
        }

        $facts = $this->factsOf($result['content']);
        $amount = (int) round((float) $this->convertAmountToRial($this->invoice->getAmount()));

        if ($facts->amount === null) {
            throw $this->unclear(InvalidPaymentException::class, 'The gateway did not tell the amount of the payment.');
        }

        // the payment is not verified yet, so the gateway gives a payment of another amount back by itself
        if ($amount > 0 && $facts->amount !== $amount) {
            throw new InvalidPaymentException('The paid amount is not the amount of the invoice.');
        }

        // the requests about the verified payment read its pay gate transaction id from the invoice
        $this->invoice->referenceId($result['content']['payGateTranID']);

        //step1: verify
        $verify_result = $this->verifyTransaction();

        if (!isset($verify_result['status_code']) || $verify_result['status_code'] != 200) {
            $this->verifyFailed($verify_result['status_code'] ?? null);
        }

        if (!$this->isDone($verify_result)) {
            throw $this->unclear(InvalidPaymentException::class, 'The gateway gave no clear answer.', 200);
        }

        //step2: settlement
        $isSettled = ($this->settings->autoSettle ?? true) && $this->isSettlementAccepted();

        $receipt = $this->createReceipt($result['content']['payGateTranID']);
        $receipt->detail([
            'traceNo' => $result['content']['payGateTranID'],
            'referenceNo' => $result['content']['rrn'] ?? null,
            'transactionId' => $result['content']['refID'] ?? null,
            'cardNo' => $result['content']['cardNumber'] ?? null,
            'settled' => $isSettled,
        ]);

        return $receipt->withFacts($facts);
    }

    /**
     * Ask the gateway for the settlement of the verified payment.
     *
     * The invoice needs the reference id of the receipt.
     *
     * @throws InvalidPaymentException
     */
    public function settle(): ReceiptInterface
    {
        return $this->operate(self::SettlementURL);
    }

    /**
     * Ask the gateway for the payment, which it tells about for 45 minutes.
     *
     * The invoice needs the `localInvoiceId` detail it got at the purchase. The gateway only knows a payment that was
     * made, and does not tell whether it is verified; without one it does not tell why.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        try {
            $result = $this->transactionResult();
        } catch (GuzzleException $guzzleException) {
            throw new InvalidPaymentException('ارتباط با درگاه پرداخت برقرار نشد.', 0, $guzzleException);
        }

        $payment = is_array($result['content'] ?? null) ? $result['content'] : [];

        if ($result['status_code'] == self::NOT_FOUND) {
            return new Inquiry('asanpardakht', PaymentStatus::UNKNOWN);
        }

        if ($result['status_code'] != 200 || empty($payment['payGateTranID'])) {
            $this->verifyFailed($result['status_code']);
        }

        return new Inquiry('asanpardakht', PaymentStatus::PAID)
            ->detail($payment)
            ->withFacts($this->factsOf($payment));
    }

    /**
     * Take the whole verified payment back, within 3 hours of it and before its settlement: verify() has to leave that
     * out, with the `autoSettle` setting.
     *
     * The invoice needs the reference id of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        return $this->operate(self::CancelURL, InvalidRefundException::class);
    }

    /**
     * The gateway takes a verified payment back within 3 hours of it.
     */
    public static function reversalMinutes(): int|null
    {
        return 180;
    }

    /**
     * Whether the gateway accepted the settlement; it settles the payment later by itself when it did not.
     */
    private function isSettlementAccepted(): bool
    {
        try {
            return $this->isDone($this->settlement());
        } catch (GuzzleException) {
            return false;
        }
    }

    /**
     * The facts of a transaction, by the names of the gateway.
     */
    private function factsOf(array $transaction): PaymentFacts
    {
        return PaymentFacts::read(
            amount: $transaction['amount'] ?? null,
            referenceNumber: $transaction['rrn'] ?? null,
            cardNumber: $transaction['cardNumber'] ?? null,
        );
    }

    /**
     * send request to Asanpardakht
     *
     * @param $method
     * @param $url
     */
    protected function callApi(string $method, string $url, array $data = []): array
    {
        $client = $this->newHttpClient(['base_uri' => $this->settings->apiRestPaymentUrl]);

        $response = $client->request($method, $url, [
            'json' => $data,
            'headers' => [
                'Content-Type' => 'application/json',
                'usr' => $this->settings->username,
                'pwd' => $this->settings->password
            ],
            'http_errors' => false,
        ]);

        $body = $response->getBody()->getContents();

        return [
            'status_code' => $response->getStatusCode(),
            'content' => json_decode($body, true),
            'body' => $body,
        ];
    }

    /**
     * Whether the gateway did what it was asked for.
     *
     * The guide tells that it answers an operation with the http status alone, and without a body: anything else with
     * the status of a success is the answer of something else, like a proxy.
     */
    private function isDone(array $result): bool
    {
        $body = trim((string) ($result['body'] ?? ''));

        return ($result['status_code'] ?? null) == 200
            && ($body === '' || (json_validate($body) && in_array(json_decode($body, true), [null, [], ''], true)));
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('asanpardakht', $referenceId);
    }

    /**
     * call create token request
     */
    protected function token(): array
    {
        $localInvoiceId = $this->numericUuid();
        // inquiry() asks for the payment with it
        $this->invoice->detail('localInvoiceId', (string) $localInvoiceId);
        $query = (str_contains($this->settings->callbackUrl, '?') ? '&' : '?')
            . http_build_query(['invoice' => $localInvoiceId]);

        return $this->callApi('POST', self::TokenURL, [
            'serviceTypeId' => 1,
            'merchantConfigurationId' => $this->settings->merchantConfigID,
            'localInvoiceId' => $localInvoiceId,
            'amountInRials' => $this->convertAmountToRial($this->invoice->getAmount()),
            'localDate' => $this->getTime()['content'],
            'callbackURL' => $this->settings->callbackUrl . $query,
            'paymentId' => '0',
            'additionalData' => '',
        ]);
    }

    /**
     * Give the whole payment back, with a reverse of the gateway.
     *
     * The guide only takes it for a payment that is not verified yet: use reverse() for a verified one.
     *
     * @throws InvalidRefundException
     */
    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        $this->requireWholeRefund($amount);

        return $this->operate(self::ReverseURL, InvalidRefundException::class);
    }

    /**
     * Asanpardakht only reverses a payment as a whole.
     */
    public static function supportsPartialRefunds(): bool
    {
        return false;
    }

    /**
     * @throws InvalidPaymentException
     */
    public function cancel(): ReceiptInterface
    {
        return $this->operate(self::CancelURL);
    }

    /**
     * Ask the gateway for an operation on the verified payment.
     *
     * @param class-string<InvalidPaymentException> $exception thrown when the operation fails
     *
     * @throws InvalidPaymentException
     */
    protected function operate(string $url, string $exception = InvalidPaymentException::class): Receipt
    {
        $payGateTransactionId = $this->requireReferenceId($exception);

        try {
            $result = $this->callApi('POST', $url, [
                'merchantConfigurationId' => (int)$this->settings->merchantConfigID,
                'payGateTranId' => (int)$payGateTransactionId,
            ]);
        } catch (GuzzleException $guzzleException) {
            throw new $exception('ارتباط با درگاه پرداخت برقرار نشد.', 0, $guzzleException);
        }

        if ($result['status_code'] != 200) {
            // the guide has its codes in the http status
            throw new $exception($this->translateStatus($result['status_code']), $result['status_code'])
                ->withGatewayCode($this->gatewayCode($result['status_code']));
        }

        if (!$this->isDone($result)) {
            throw $this->unclear($exception, 'The gateway gave no clear answer.', 200);
        }

        return $this->createReceipt($payGateTransactionId);
    }

    /**
     * send verify request
     */
    protected function verifyTransaction(): array
    {
        return $this->callApi('POST', self::VerifyURL, [
            'merchantConfigurationId' => (int)$this->settings->merchantConfigID,
            'payGateTranId' => (int)$this->requireReferenceId()
        ]);
    }

    /**
     * send settlement request
     */
    protected function settlement(): array
    {
        return $this->callApi('POST', self::SettlementURL, [
            'merchantConfigurationId' => (int)$this->settings->merchantConfigID,
            'payGateTranId' => (int)$this->requireReferenceId()
        ]);
    }

    /**
     * get card hash request
     */
    protected function cardHash(): array
    {
        return $this->callApi('GET', self::CardHashURL . '?merchantConfigurationId=' . $this->settings->merchantConfigID . '&localInvoiceId=' . $this->localInvoiceId(), []);
    }

    /**
     * get transaction result
     */
    protected function transactionResult(): array
    {
        return $this->callApi('GET', self::TranResultURL . '?merchantConfigurationId=' . $this->settings->merchantConfigID . '&localInvoiceId=' . $this->localInvoiceId(), []);
    }

    /**
     * The local invoice id of the payment, which identifies it in the TranResult and CardHash requests.
     *
     * The purchase sends a number as `localInvoiceId` and appends it to the callback url as `invoice`,
     * but returns the RefID of the gateway as the transaction id. Looking the transaction up with that
     * RefID fails with "400 bad request", so the number the invoice kept is used, and the one of the
     * callback, which the payer brings, only without it.
     */
    protected function localInvoiceId(): string|int|null
    {
        $kept = $this->invoice->getDetail('localInvoiceId');

        if ($this->isId($kept)) {
            return $kept;
        }

        $invoice = $this->getRequest()->input('invoice');

        return is_scalar($invoice) && ctype_digit((string) $invoice)
            ? (string) $invoice
            : $this->invoice->getTransactionId();
    }

    /**
     * get Asanpardakht server time
     */
    protected function getTime(): array
    {
        return $this->callApi('GET', self::TimeURL);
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
        throw new PurchaseFailedException($this->translateStatus($status), (int) $status)
            ->withGatewayCode($this->gatewayCode($status));
    }

    /**
     * Fail the verification with the translated status of the gateway.
     *
     * @throws InvalidPaymentException
     */
    protected function verifyFailed(int|string|null $status) : never
    {
        throw new InvalidPaymentException($this->translateStatus($status), (int) $status)
            ->withGatewayCode($this->gatewayCode($status));
    }

    private function gatewayCode(int|string|null $status): int|null
    {
        return isset(self::STATUSES[$status ?? '']) ? (int) $status : null;
    }

    /**
     * The message of the given status code of the gateway.
     */
    protected function translateStatus(int|string|null $status) : string
    {
        return self::STATUSES[(int) $status] ?? 'خطای ناشناخته ای رخ داده است.';
    }
}
