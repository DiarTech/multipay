<?php

namespace Shetabit\Multipay\Drivers\Fanavacard;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Contracts\Reversible;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Inquiry;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;
use const CURLOPT_SSL_CIPHER_LIST;

/**
 * Fanava Card, with the services of its guide, version 1/4 (1399/08/28), read on 2026-12-26.
 *
 * @see https://fanavacard.ir/?page_id=489
 */
class Fanavacard extends Driver implements Inquirable, Reversible
{
    use AsksGateway;
    use HasIranCurrency;

    private const string INQUIRY_URL = 'ref-payment/RestServices/mts/inquiryMerchantToken/';

    private const string SUCCEEDED = 'erSucceed';

    private const string VERIFIED_BEFORE = 'erScm_OrgTransVerifiedBefore';

    private const string REVERSED_BEFORE = 'erScm_OrgTransReversedBefore';

    /**
     * The results of a token request that was not accepted: the settings of the merchant, or the data of the purchase.
     */
    private const array PURCHASE_REFUSALS = [
        'erAAS_UseridOrPassIsRequired', 'erAAS_InvalidUseridOrPass', 'erAAS_InvalidUserType', 'erAAS_UserExpired',
        'erAAS_UserNotActive', 'erAAS_UserTemporaryInActive', 'erAAS_UserPassMinLengthError',
        'erAAS_UserPassMaxLengthError', 'erAAS_InvalidUserCertificate', 'erAAS_InvalidPasswordChars',
        'erAAS_InvalidSession', 'erAAS_InvalidChannelId', 'erAAS_InvalidParam', 'erAAS_NotAllowedToService',
        'erAAS_SessionIsExpired', 'erAAS_InvalidData', 'erAAS_InvalidSignature', 'erAAS_InvalidToken',
        'erAAS_InvalidSourceIp', 'erMts_ParamIsNull', 'erMts_InvalidAmount', 'erMts_InvalidGoodsReferenceIdLen',
        'erMts_InvalidMerchantGoodsReferenceIdLen', 'erMts_InvalidMobileNo', 'erMts_InvalidPorductId',
        'erMts_InvalidRedirectUrl', 'erMts_InvalidRequestParam', 'erMts_InvalidReserveNum', 'erMts_InvalidSignature',
        'erMts_InvalidTerminal', 'erMts_InvalidTransType', 'erMts_InvalidUseridOrPass', 'erScm_ParamIsNull',
        'erScm_ParamItemIsNull', 'erScm_InvalidAcceptor', 'erScm_InvalidTerminal', 'erScm_NotBelongTerminalToAcceptor',
        'erScm_InvalidAmount', 'erScm_InvalidTransType', 'erScm_InvalidReserveNum', 'erScm_InvalidSignature',
        'erScm_InvalidRedirectUrl', 'erScm_InvalidParam', 'erScm_InvalidRequestParam', 'erScm_InvalidMobileNo',
        'erScm_TransactionNotPermitted', 'erScm_InvalidParamLength', 'erScm_InvalidSourceIP',
        'erScm_AcceptorWebInfoNotDefined', 'erScm_InvalidAcceptorStatus', 'erScm_InvalidTerminalStatus',
        'erScm_InvalidUseridOrPass', 'erScm_UseridOrPassIsRequired', 'erScm_UserExpired', 'erScm_UserNotActive',
        'erScm_NotAllowedToService', 'erScm_InvalidUserSourceIp',
    ];

    /**
     * The results of a payment that was not made, or that was given back.
     */
    private const array PAYMENT_REFUSALS = [
        'erScm_OrgTransNotApproved', self::REVERSED_BEFORE,
    ];

    /**
     * The result of a payment that is not given back. Not that it is not found, or not allowed any more: an earlier
     * request for the same reversal may be the reason of them.
     */
    private const array REVERSAL_REFUSALS = ['erScm_OrgTransNotApproved'];

    /**
     * What the results of a gateway or a switch that is out of order, or that asks for the request again, end with after
     * the name of the service.
     */
    private const string UNCLEAR_RESULTS = '/^er(AAS|Mts|Scm)_(UnknownError|AASError|SCMError|QueueStoreError'
        .'|TimeoutFromSwitch|NotConnectSwitch|ProcessException|DBException|Repeat)$/i';
    /**
     * client
     */
    protected Client $client;

    /**
     * Etebarino constructor.
     * Construct the class with the relevant settings.
     *
     * @param $settings
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->httpClientInit();
    }

    /**
     * Purchase Invoice
     *
     * @return string
     *
     * @throws PurchaseFailedException
     */
    public function purchase(): string|int|null
    {
        $token  = $this->getToken();
        $this->invoice->transactionId($token['Token']);

        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        $url = rtrim($this->settings->baseUri, '/')."/{$this->settings->apiPaymentUrl}";

        return $this->redirectWithForm($url, [
            'token' => $this->invoice->getTransactionId(),
            'language' => 'fa'
        ], 'POST');
    }

    /**
     * Verify payment
     *
     * A payment of another amount is given back, unless the `reverseMismatch` setting is off.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $transaction_amount = $this->getRequest()->input('transactionAmount');
        $amount = $this->convertAmountToRial($this->invoice->getAmount());

        $has_amount = $transaction_amount !== null && $transaction_amount !== '';

        // a callback without the amount of the invoice is not a payment of the invoice: it must not
        // pass as one without asking the gateway (a forged callback, or a verification without one).
        // The guide does not have the amount in the callback, so the setting lets one without it pass:
        // the gateway tells the amount again below.
        if ($has_amount ? $amount != $transaction_amount : ($this->settings->requireCallbackAmount ?? true)) {
            throw new InvalidPaymentException('مبلغ تراکنش با مبلغ فاکتور مطابقت ندارد');
        }

        $token = $this->getRequest()->input('token');
        $transactionId = $this->invoice->getTransactionId();

        if (!empty($transactionId) && (!is_scalar($token) || (string) $token !== (string) $transactionId)) {
            throw new InvalidPaymentException('توکن بازگشتی از درگاه با توکن پرداخت مطابقت ندارد.');
        }

        $reserveNumber = $this->getRequest()->input('ResNum');
        $param = ['Token' => $token, 'RefNum' => $this->getRequest()->input('RefNum')];
        $response_data = $this->send($this->settings->apiVerificationUrl, $param, InvalidPaymentException::class);
        $result = $this->resultOf($response_data);

        if ($result === self::VERIFIED_BEFORE) {
            throw new PreviouslyVerifiedException($result)->withGatewayCode($result);
        }

        if ($result !== self::SUCCEEDED) {
            throw $this->failed(InvalidPaymentException::class, $result, self::PAYMENT_REFUSALS);
        }

        $receipt = $this->createReceipt(is_scalar($reserveNumber) ? (string) $reserveNumber : '');
        $receipt->withFacts(PaymentFacts::read(
            amount: $response_data['Amount'] ?? null,
            referenceNumber: $this->getRequest()->input('CustomerRefNum'),
            cardNumber: $this->getRequest()->input('CardMaskPan'),
            cardFromCallback: true,
        ));

        if (!isset($response_data['Amount'])) {
            throw new UnclearPaymentException('درگاه مبلغ تراکنش را اعلام نکرد.');
        }

        if ($amount != $response_data['Amount']) {
            throw new AmountMismatchException($receipt, match (true) {
                !($this->settings->reverseMismatch ?? true) => 'مبلغ تراکنش با مبلغ فاکتور مطابقت ندارد',
                $this->isReversed($param) => 'مبلغ تراکنش برگشت داده شد',
                default => 'مبلغ تراکنش با مبلغ فاکتور مطابقت ندارد و برگشت آن تایید نشد',
            });
        }

        return $receipt;
    }

    /**
     * Ask the gateway for the payment of the token of the invoice, for example when the payer did not come back.
     *
     * The gateway gives the data of the payment only when it was made. It does not tell whether the payment was verified
     * or given back after that, so a `PAID` payment may be any of these. The gateway tells which one when the payment is
     * verified again, which confirms it when it was not: verify() does that with the callback of the payment.
     *
     * @throws InvalidPaymentException
     */
    public function inquiry(): Inquiry
    {
        $token = (string) $this->requireTransactionId();
        $answer = $this->send(
            $this->settings->apiInquiryUrl ?? self::INQUIRY_URL,
            ['Token' => $token],
            InvalidPaymentException::class
        );
        $result = $this->resultOf($answer);

        // a refused inquiry is no refused payment: the payer may still pay with the token
        if ($result !== self::SUCCEEDED) {
            throw $this->failed(InvalidPaymentException::class, $result, []);
        }

        if (($answer['Token'] ?? null) !== $token) {
            throw new UnclearPaymentException('درگاه اطلاعات پرداخت این توکن را اعلام نکرد.');
        }

        // the guide explains no other response code than the one of its sample
        $isPaid = in_array($answer['ResponseCode'] ?? null, ['0', 0], true)
            && $this->isId($answer['ReferenceNum'] ?? null)
            && trim((string) $answer['ReferenceNum'], ' 0') !== ''
            && is_numeric($answer['Amount'] ?? null)
            && $answer['Amount'] >= 1;

        if (!$isPaid) {
            return new Inquiry('fanavacard', PaymentStatus::UNKNOWN)->detail($answer);
        }

        return new Inquiry('fanavacard', PaymentStatus::PAID)
            ->detail($answer)
            ->withFacts(PaymentFacts::read(
                amount: $answer['Amount'],
                referenceNumber: $answer['Rrn'] ?? null,
                cardNumber: $answer['MaskPan'] ?? null,
                paidAt: $this->timeOf($answer['TransDate'] ?? null),
            ));
    }

    /**
     * Take the whole verified payment back. The gateway does not tell until when.
     *
     * The invoice needs the transaction id of the purchase and the `RefNum` detail of the receipt.
     *
     * @throws InvalidRefundException
     */
    public function reverse(): ReceiptInterface
    {
        $token = $this->requireTransactionId(InvalidRefundException::class);
        $refNum = $this->invoice->getDetail('RefNum');

        if (!is_scalar($refNum) || (string) $refNum === '') {
            throw new InvalidRefundException('The "RefNum" of the payment is missing.');
        }

        $answer = $this->send(
            $this->settings->apiReverseAmountUrl,
            ['Token' => $token, 'RefNum' => $refNum],
            InvalidRefundException::class
        );
        $result = $this->resultOf($answer);

        // a payment that was reversed before is what was asked for
        if ($result !== self::SUCCEEDED && $result !== self::REVERSED_BEFORE) {
            throw $this->failed(InvalidRefundException::class, $result, self::REVERSAL_REFUSALS);
        }

        return new Receipt('fanavacard', $this->invoice->getReferenceId() ?? (string) $refNum)
            ->detail(['RefNum' => $refNum, 'token' => $token]);
    }

    /**
     * The gateway does not tell until when it takes a payment back.
     */
    public static function reversalMinutes(): int|null
    {
        return null;
    }

    /**
     * The time of the gateway, like 20190428192721, in a form that can be read.
     */
    private function timeOf(mixed $time): string|null
    {
        return is_scalar($time) && preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)$/', (string) $time, $parts) === 1
            ? vsprintf('%s-%s-%s %s:%s:%s', array_slice($parts, 1))
            : null;
    }

    /**
     * Whether the gateway gave the payment of another amount back.
     */
    private function isReversed(array $param): bool
    {
        try {
            $answer = $this->send($this->settings->apiReverseAmountUrl, $param, InvalidPaymentException::class);
        } catch (InvalidPaymentException) {
            return false;
        }

        return in_array($this->resultOf($answer), [self::SUCCEEDED, self::REVERSED_BEFORE], true);
    }

    /**
     * Send the given data with the credentials of the merchant, and retrieve the fields of the answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown without an answer
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function send(string $url, array $data, string $exception): array
    {
        return $this->fields(
            $this->ask('POST', $url, ['json' => ['WSContext' => $this->getWsContext(), ...$data]], $exception)
        );
    }

    /**
     * The result of an answer, or an empty one when it has none.
     */
    private function resultOf(array $answer): string
    {
        return is_string($answer['Result'] ?? null) ? $answer['Result'] : '';
    }

    /**
     * The exception for a result without success.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception what the step throws
     * @param list<string>                                                  $refused   the results of a refusal
     */
    private function failed(
        string $exception,
        string $result,
        array $refused,
        string|null $message = null
    ): PurchaseFailedException|InvalidPaymentException {
        $isUnclear = $result === '' || preg_match(self::UNCLEAR_RESULTS, $result) === 1;

        return $this->failure(
            $exception,
            $message ?? ($result === '' ? 'پاسخی از درگاه دریافت نشد.' : $result),
            $result,
            $refused,
            $isUnclear ? [$result] : []
        );
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        $receipt = new Receipt('fanavacard', $referenceId);
        $receipt->detail([
                             'ResNum'=>$this->getRequest()->input('ResNum'),
                             'RefNum'=>$this->getRequest()->input('RefNum'),
                             'token'=>$this->getRequest()->input('token'),
                             'CustomerRefNum'=>$this->getRequest()->input('CustomerRefNum'),
                             'CardMaskPan'=>$this->getRequest()->input('CardMaskPan'),
                             'transactionAmount'=>$this->getRequest()->input('transactionAmount'),
                             'emailAddress'=>$this->getRequest()->input('emailAddress'),
                             'mobileNo'=>$this->getRequest()->input('mobileNo'),
                         ]);
        return $receipt;
    }

    /**
     * call create token request
     *
     * @throws PurchaseFailedException
     */
    protected function getToken(): array
    {
        $response_data = $this->send($this->settings->apiPurchaseUrl, [
            'TransType'=>'EN_GOODS',
            'ReserveNum'=>$this->invoice->getDetail('invoice_number') ?? $this->numericUuid(),
            'Amount'=> $this->convertAmountToRial($this->invoice->getAmount()),
            'RedirectUrl'=>$this->settings->callbackUrl,
        ], PurchaseFailedException::class);
        $result = $this->resultOf($response_data);

        if ($result !== self::SUCCEEDED || empty($response_data['Token'])) {
            throw $this->failed(
                PurchaseFailedException::class,
                $result === self::SUCCEEDED ? '' : $result,
                self::PURCHASE_REFUSALS,
                "cant get token |  {$result}"
            );
        }

        return $response_data;
    }

    private function httpClientInit(): void
    {
        $this->client = $this->newHttpClient([
            'curl' => [CURLOPT_SSL_CIPHER_LIST => 'DEFAULT@SECLEVEL=1'],
            'base_uri' => $this->settings->baseUri,
            'headers' => ['Content-Type' => 'application/json'],
        ]);
    }

    private function getWsContext(): array
    {
        return ['UserId' => $this->settings->username, 'Password' => $this->settings->password];
    }
}
