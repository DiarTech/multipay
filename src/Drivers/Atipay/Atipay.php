<?php
namespace Shetabit\Multipay\Drivers\Atipay;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

require_once __DIR__ . '/Core/fn.atipay.php';

/**
 * Atipay, with the services of its payment document, version 1.3 (Shahrivar 1400), and the deadline of its document of
 * errors and questions, version 1.1 (Khordad 1405), both read on 2026-12-26.
 *
 * Neither has a list of the errors of its services, so none of them is taken as a refusal.
 *
 * @see https://www.atipay.net/wp-content/uploads/2026/08/AtipayPGV1.pdf
 * @see https://www.atipay.net/wp-content/uploads/2026/08/AtiPay-FAQ-V1.0.pdf
 */
class Atipay extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    public const string TOKEN_URL = '/v1/get-token';
    public const string PAYMENT_URL = '/v1/redirect-to-gateway';
    public const string VERIFICATION_URL = '/v1/verify-payment';

    /**
     * Atipay Client.
     */
    protected Client $client;

    public string|int|null $tokenId = null;

    /**
     * Atipay constructor.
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
     * Retrieve data from details using its name.
     */
    private function extractDetails(string $name) : mixed
    {
        return empty($this->invoice->getDetails()[$name]) ? null : $this->invoice->getDetails()[$name];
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
        $amount = $this->convertAmountToRial($this->invoice->getAmount());

        $order_id = $this->invoice->getUuid();
        $mobile = $this->extractDetails('mobile');
        $apikey = $this->settings->apikey;
        $redirectUrl = $this->settings->callbackUrl;

        $token_params = ['apiKey'=>$apikey,
            'redirectUrl'=>$redirectUrl,
            'invoiceNumber'=>$order_id,
            'amount'=>$amount,
            'cellNumber'=>$mobile,
            'description'=>$this->extractDetails('description') ?? $this->settings->description ?? null,
        ];

        $r = fn_atipay_get_token(
            $token_params,
            fn (string $url, array $params) => $this->post(self::TOKEN_URL, $params, PurchaseFailedException::class)
        );
        if ($r['success'] == 1) {
            $token = $r['token'];
            $this->tokenId = $token;
            $this->invoice->transactionId($order_id);
            return $this->invoice->getTransactionId();
        }
        $error_message = $r['errorMessage'];
        throw new PurchaseFailedException($error_message);
    }

    /**
     * Pay the Invoice
     */
    public function pay(): RedirectionForm
    {
        //$token = $this->invoice->getTransactionId();
        $token = $this->tokenId;
        $payUrl = $this->buildUrl(self::PAYMENT_URL);
        return $this->redirectWithForm($payUrl, ['token'=>$token], 'POST');
    }

    /**
     * Verify payment, which the gateway accepts within 30 minutes of it.
     *
     * The gateway does not tell which invoice the `referenceNumber` of the callback belongs to: take each one only once.
     *
     * @throws InvalidPaymentException
     */
    public function verify(): ReceiptInterface
    {
        $params = $this->getRequest()->postData();
        $result = fn_check_callback_data($params);
        if ($result['success'] == 1) { //will verify here
            $apiKey = $this->settings->apikey;
            $amount = $this->convertAmountToRial($this->invoice->getAmount());
            $referenceNumber = $params['referenceNumber'] ?? null;
            $reservationNumber = $params['reservationNumber'] ?? null;
            $transactionId = (string) $this->invoice->getTransactionId();

            if (!is_scalar($referenceNumber) || (string) $referenceNumber === '') {
                throw new InvalidPaymentException('شماره پیگیری پرداخت در بازگشت از درگاه نیست.');
            }

            // the callback has to be about the payment of the invoice
            if ($transactionId !== ''
                && (!is_scalar($reservationNumber) || (string) $reservationNumber !== $transactionId)
            ) {
                throw new InvalidPaymentException('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
            }

            $verify_params = ['apiKey' => $apiKey,
                'referenceNumber' => $referenceNumber
            ];
            $answer = null;

            $r = fn_atipay_verify_payment(
                $verify_params,
                $amount,
                function (string $url, array $params) use (&$answer): mixed {
                    return $answer = $this->post(self::VERIFICATION_URL, $params, InvalidPaymentException::class);
                }
            );
            $rrn = $this->getRequest()->input('rrn');
            $pan = $params['maskedPan'] ?? null;
            $receipt = $this->createReceipt($referenceNumber)
                ->detail([
                    'referenceNo' => $referenceNumber,
                    // the callback was about this order; the answer of the gateway names none
                    'reservationNumber' => $reservationNumber,
                    'rrn' => $rrn,
                    'pan' => $pan,
                ])
                ->withFacts(PaymentFacts::read(
                    amount: $answer['amount'] ?? null,
                    referenceNumber: $rrn,
                    cardNumber: $pan,
                    cardFromCallback: true,
                ));

            if ($r['success'] == 0) { //veriy failed
                $error_message = $r['errorMessage'];

                if (!empty($answer['amount'])) {
                    throw new AmountMismatchException($receipt, $error_message);
                }

                $code = $answer['errorCode'] ?? null;

                throw new InvalidPaymentException($error_message, is_numeric($code) ? (int) $code : 0)
                    ->withGatewayCode(is_scalar($code) ? (string) $code : null);
            }

            return $receipt;
        }
        $error_message = $result['error'];
        throw new InvalidPaymentException($error_message, (int)$result['success']);
    }

    /**
     * Send the params to the gateway, and retrieve its answer.
     *
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function post(string $path, array $params, string $exception): mixed
    {
        $response = $this->ask('POST', $this->buildUrl($path), ['json' => $params], $exception);

        return $response->getStatusCode() === 200
            ? json_decode((string) $response->getBody(), true)
            : ['error' => 'Y', 'message' => $response->getStatusCode()];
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
        return new Receipt('Atipay', $referenceId);
    }
}
