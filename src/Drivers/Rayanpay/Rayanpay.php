<?php

namespace Shetabit\Multipay\Drivers\Rayanpay;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use DOMDocument;
use DOMXPath;
use DOMNodeList;
use DOMElement;
use Shetabit\Multipay\Traits\HasIranCurrency;

class Rayanpay extends Driver
{
    use HasIranCurrency;

    /**
     * Rayanpay Client.
     */
    protected Client $client;

    /**
     * The RefId the bank gave the purchase, which pay() sends the payer to the bank with.
     */
    protected string|null $refId = null;

    /**
     * Rayanpay constructor.
     * Construct the class with the relevant settings.
     */
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice);
        $this->settings = (object)$settings;
        $this->client = $this->newHttpClient(['base_uri' => $this->settings->apiPurchaseUrl]);
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the gateway refuses
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function auth(string $exception): string
    {
        $data = [
            'clientId' => $this->settings->client_id,
            'userName' => $this->settings->username,
            'password' => $this->settings->password,
        ];
        return $this->makeHttpChargeRequest(
            $data,
            $this->settings->apiTokenUrl,
            'token',
            $exception,
            false
        );
    }

    /**
     * Purchase Invoice.
     *
     * @return string
     *
     * @throws PurchaseFailedException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function purchase(): string|int|null
    {
        $this->auth(PurchaseFailedException::class);

        $details = $this->invoice->getDetails();

        if (!empty($details['mobile'])) {
            $mobile = $details['mobile'];
        }
        if (!empty($details['phone'])) {
            $mobile = $details['phone'];
        }

        if (empty($mobile)) {
            throw new PurchaseFailedException('شماره موبایل را وارد کنید.');
        }

        if (preg_match('/^(?:98)?9\d{9}$/', $mobile) == false) {
            $mobile = '';
        }

        $amount = $this->convertAmountToRial($this->invoice->getAmount());

        if ($amount <= 10000) {
            throw new PurchaseFailedException('مقدار مبلغ ارسالی بزگتر از 10000 ریال باشد.');
        }

        $referenceId = hexdec(uniqid());

        $callback = $this->settings->callbackUrl
            . (str_contains((string) $this->settings->callbackUrl, '?') ? '&' : '?')
            . 'referenceId=' . $referenceId . '&price=' . $amount . '&mobile=' . $mobile;

        $data = [
            'referenceId' => $referenceId,
            'amount' => $amount,
            'msisdn' => $mobile,
            'gatewayId' => 100,
            'callbackUrl' => $callback,
            'gateSwitchingAllowed' => true,
        ];

        $response = $this->makeHttpChargeRequest(
            $data,
            $this->settings->apiPayStart,
            'payment_start',
            PurchaseFailedException::class,
            true
        );

        $body = json_decode($response, true);

        $this->invoice->transactionId($referenceId);

        // Get RefIf From Html Form Becuese GetWay Not Provide In Api
        $html = $body['bankRedirectHtml'] ?? null;

        if (!is_string($html) || trim($html) === '') {
            throw new PurchaseFailedException('پاسخ درگاه فاقد شناسه پرداخت (RefId) است.');
        }

        $dom = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $xp = new DOMXPath($dom);
        $nodes = $xp->query('//input[@name="RefId"]');
        $node = $nodes instanceof DOMNodeList ? $nodes->item(0) : null;

        if (!$node instanceof DOMElement) {
            throw new PurchaseFailedException('پاسخ درگاه فاقد شناسه پرداخت (RefId) است.');
        }

        $this->refId = $node->getAttribute('value') ?: null;

        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice render html redirect to getway
     */
    public function pay(): RedirectionForm
    {
        return $this->redirectWithForm($this->settings->apiPurchaseUrl, [
            'x_GateChanged' => 0,
            'RefId' => $this->refId,
        ], 'POST');
    }

    /**
     * Verify payment
     *
     *
     * @throws InvalidPaymentException
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function verify(): ReceiptInterface
    {
        $data = [
            'referenceId' => (int)$this->getInvoice()->getTransactionId(),
            'header' => '',
            'content' => http_build_query($this->getRequest()->postData()),
        ];

        $response = $this->makeHttpChargeRequest(
            $data,
            $this->settings->apiPayVerify,
            'payment_parse',
            InvalidPaymentException::class,
            true
        );

        $body = json_decode($response, true);

        if (!$this->isId($body['paymentId'] ?? null)) {
            throw new InvalidPaymentException('درگاه شماره‌ی تراکنش را برنگرداند.');
        }

        $receipt = $this->createReceipt($body['paymentId']);

        $receipt->detail([
            'paymentId' => $body['paymentId'],
            'hashedBankCardNumber' => $body['hashedBankCardNumber'] ?? null,
            'endDate' => $body['endDate'] ?? null,
        ]);

        return $receipt;
    }

    /**
     * Generate the payment's receipt
     *
     * @param $referenceId
     */
    protected function createReceipt(string|int $referenceId): Receipt
    {
        return new Receipt('rayanpay', $referenceId);
    }


    /**
     * The message of the status the gateway answered the given request with.
     */
    private function translateStatus(int|string|null $status, string $method): string
    {
        $message = '';
        if ($method === 'token') {
            switch ($status) {
                case '400':
                    $message = 'نقص در پارامترهای ارسالی';
                    break;

                case '401':
                    $message = 'کد کاربری/رمز عبور /کلاینت/آی پی نامعتبر است';
                    break;

                case '500':
                    $message = 'خطایی سمت سرور رخ داده است';
                    break;
            }
        } elseif ($method === 'payment_start') {
            switch ($status) {
                case '400':
                    $message = 'شناسه ارسالی تکراری می باشد ';
                    break;
                case '401':
                    $message = 'توکن نامعتبر';
                    break;

                case '601':
                    $message = 'اتصال به درگاه خطا دارد (پرداخت ناموفق)';
                    break;

                case '500':
                    $message = 'خطایی سمت سرور رخ داده است (احتمال تکراری بودن شماره ref شما یا اگر شماره موبایل دارید باید فرمت زیر باشد 989121112233 )';
                    break;
            }
        } elseif ($method === 'payment_status') {
            switch ($status) {
                case '401':
                    $message = 'توکن نامعتبر است';
                    break;
                case '601':
                    $message = 'پرداخت ناموفق';
                    break;

                case '600':
                    $message = 'پرداخت در حالت Pending می باشد و باید متد fullfill برای تعیین وضعیت صدا زده شود';
                    break;
            }
        } elseif ($method === 'payment_parse') {
            switch ($status) {
                case '401':
                    $message = 'توکن نامعتبر است';
                    break;

                case '500':
                    $message = 'خطایی سمت سرور رخ داده است';
                    break;

                case '600':
                    $message = 'وضعیت نامشخص';
                    break;

                case '601':
                    $message = 'پرداخت ناموفق';
                    break;

                case '602':
                    $message = 'پرداخت یافت نشد';
                    break;

                case '608':
                    $message = 'قوانین پرداخت یافت نشد (برای پرداخت هایی که قوانین دارند)';
                    break;

                case '609':
                    $message = 'وضعیت پرداخت نامعتبر میباشد';
                    break;
            }
        }
        return $message !== '' ? $message : 'خطای ناشناخته ای رخ داده است.';
    }

    /**
     * @param class-string<PurchaseFailedException|InvalidPaymentException> $exception thrown when the gateway refuses
     *
     * @throws PurchaseFailedException|InvalidPaymentException
     */
    private function makeHttpChargeRequest(
        array $data,
        string $url,
        string $method,
        string $exception,
        bool $forAuth = true
    ): string {
        $headers = $forAuth ? ['Authorization' => 'Bearer ' . $this->auth($exception)] : [];

        $http_code = 0;
        // the gateway has statuses above 599, which the http client takes as no answer at all: only its log tells them.
        // curl needs a real file, which is gone as soon as it is closed
        $log = fopen('php://temp', 'w+b');

        try {
            $response = $this->client->request('POST', $url, [
                'headers' => $headers,
                'json' => $data,
                'http_errors' => false,
                'debug' => $log,
            ]);
            $http_code = $response->getStatusCode();
        } catch (GuzzleException $guzzleException) {
            $http_code = self::loggedStatus($log);

            if ($http_code < 600) {
                throw new $exception('خطا در اتصال به درگاه رخ داده است.', 0, $guzzleException);
            }
        } finally {
            // it holds the token of the merchant
            fclose($log);
        }

        if ($http_code != 200) {
            // the document of this version of the api is not public any more, so none of them counts as a refusal
            throw new $exception($this->translateStatus($http_code, $method), $http_code);
        }
        return (string) $response->getBody();
    }

    /**
     * The status of the last answer in the log of the http client, or 0 without one.
     *
     * @param resource $log
     */
    private static function loggedStatus($log): int
    {
        rewind($log);

        return preg_match_all('~^< HTTP/[\d.]+ (\d{3})\b~m', (string) stream_get_contents($log), $matches) > 0
            ? (int) end($matches[1])
            : 0;
    }
}
