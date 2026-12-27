<?php

namespace Shetabit\Multipay\Drivers\Panapal;

use GuzzleHttp\Client;
use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\PurchaseFailedException;
use Shetabit\Multipay\Exceptions\UnclearPaymentException;
use Shetabit\Multipay\Contracts\ReceiptInterface;
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\PaymentFacts;
use Shetabit\Multipay\Receipt;
use Shetabit\Multipay\RedirectionForm;
use Shetabit\Multipay\Traits\AsksGateway;
use Shetabit\Multipay\Traits\HasIranCurrency;

/**
 * Panapal, with the services of its web service page (no version or date), read on 2026-12-26.
 *
 * @see https://www.paanapardakht.com/document
 */
class Panapal extends Driver
{
    use AsksGateway;
    use HasIranCurrency;

    /**
     * The statuses of a purchase that was not accepted.
     */
    private const array PURCHASE_REFUSALS = [-1, -2, -3, -4, -5, -6, -7, -8, -9, -10, -20, -26];

    /**
     * The statuses of a payment that is not known, or was not made.
     */
    private const array PAYMENT_REFUSALS = [-12, -14, -15];

    /**
     * The statuses of a paid payment the gateway could not finish, of one it does not know the state of, and of a
     * gateway without a connection.
     */
    private const array UNCLEAR_STATUSES = [-18, -19, 102];

    public const string PURCHASE_URL = '/webservice/rest/PaymentRequest';
    public const string PAYMENT_URL = '/startPay/';
    public const string VERIFICATION_URL = '/webservice/rest/PaymentVerification';

    /**
     * Panapal Client.
     */
    protected Client $client;

    /**
     * Panapal constructor.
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

        $name = '';
        if (!empty($details['name'])) {
            $name = $details['name'];
        }

        $mobile = '';
        if (!empty($details['mobile'])) {
            $mobile = $details['mobile'];
        } elseif (!empty($details['phone'])) {
            $mobile = $details['phone'];
        }

        $email = '';
        if (!empty($details['mail'])) {
            $email = $details['mail'];
        } elseif (!empty($details['email'])) {
            $email = $details['email'];
        }

        $desc = '';
        if (!empty($details['desc'])) {
            $desc = $details['desc'];
        } elseif (!empty($details['description'])) {
            $desc = $details['description'];
        }

        $amount = intval(ceil($this->convertAmountToToman($this->invoice->getAmount())));

        $uuid = str_replace('-', '', $this->invoice->getUuid());
        $hash = unpack('J', hash('sha256', $uuid, true))[1];
        $random = random_int(1000, 9999);

        $orderId = abs($hash) . $random;

        if (!empty($details['orderId'])) {
            $orderId = $details['orderId'];
        } elseif (!empty($details['order_id'])) {
            $orderId = $details['order_id'];
        }

        $data = [
            'MerchantID'    => $this->settings->merchantId,
            'Amount'        => $amount,
            'InvoiceID'     => $orderId,
            'Description'   => $desc,
            'FullName'      => $name,
            'Email'         => $email,
            'Mobile'        => $mobile,
            'CallbackURL'   => $this->settings->callbackUrl,
        ];

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::PURCHASE_URL),
            ['json' => $data],
            PurchaseFailedException::class
        ));
        $status = $this->statusOf($body);

        if ($status !== 100 || empty($body['Authority'])) {
            throw $this->failure(
                PurchaseFailedException::class,
                $this->translateStatusCode($status),
                $status,
                self::PURCHASE_REFUSALS,
                self::UNCLEAR_STATUSES
            );
        }

        $this->invoice->transactionId($body['Authority']);

        // return the transaction's id
        return $this->invoice->getTransactionId();
    }

    /**
     * Pay the Invoice
     */
    public function pay() : RedirectionForm
    {
        $payUrl = $this->buildUrl(self::PAYMENT_URL) . $this->invoice->getTransactionId();

        return $this->redirectWithForm($payUrl, [], 'GET');
    }

    /**
     * Verify payment
     *
     * @throws InvalidPaymentException
     */
    public function verify() : ReceiptInterface
    {
        $PaymentStatus = $this->getRequest()->input('PaymentStatus');
        if ($PaymentStatus != 'OK') {
            throw new InvalidPaymentException('تراکنش از سوی کاربر لغو شد');
        }

        $Authority = $this->getRequest()->input('Authority');
        $InvoiceID = $this->getRequest()->input('InvoiceID');

        if ($Authority != $this->invoice->getTransactionId()) {
            throw new InvalidPaymentException('اطلاعات تراکنش دریافتی با صورتحساب همخوانی ندارد');
        }

        $amount = intval(ceil($this->convertAmountToToman($this->invoice->getAmount())));

        //start verfication
        $data = [
            'MerchantID'    => $this->settings->merchantId,
            'Authority'     => $Authority,
            'Amount'        => $amount,
        ];

        $body = $this->fields($this->ask(
            'POST',
            $this->buildUrl(self::VERIFICATION_URL),
            ['json' => $data],
            InvalidPaymentException::class
        ));
        $status = $this->statusOf($body);

        if ($status === 101 && empty($body['RefID'])) {
            throw new PreviouslyVerifiedException($this->translateStatusCode($status), 101)->withGatewayCode(101);
        }

        if ($status !== 100 && $status !== 101) {
            throw $this->failure(
                InvalidPaymentException::class,
                $this->translateStatusCode($status),
                $status,
                self::PAYMENT_REFUSALS,
                self::UNCLEAR_STATUSES
            );
        }

        if (empty($body['RefID'])) {
            throw new UnclearPaymentException('پاسخ درگاه شماره پیگیری پرداخت را ندارد');
        }

        $receipt = $this->receiptOf($body, $data, $InvoiceID);

        // the gateway takes whole tomans
        $this->requireInvoiceAmount($receipt, sent: $amount * 10);

        if ($status === 101) {
            throw new PreviouslyVerifiedException($this->translateStatusCode($status), 101)
                ->withGatewayCode(101)
                ->withReceipt($receipt);
        }

        return $receipt;
    }

    /**
     * The receipt of a verified payment.
     *
     * @param array<array-key, mixed> $body the answer of the gateway
     * @param array<string, mixed>    $data the fields it was asked with
     */
    private function receiptOf(array $body, array $data, mixed $invoiceId): Receipt
    {
        $amount = $body['Amount'] ?? null;
        $time = $body['PaymentTime'] ?? null;

        return (new Receipt('panapal', $body['RefID']))
            ->detail([
                'Authority'     => $data['Authority'],
                'InvoiceID1'    => $invoiceId,
                'InvoiceID2'    => $body['InvoiceID'] ?? null,
                'Amount1'       => $data['Amount'],
                'Amount2'       => $amount,
                'CardNumber'    => $body['MaskCardNumber'] ?? null,
                'PaymentTime'   => $time,
                'PaymenterIP'   => $body['BuyerIP'] ?? null,
            ])
            ->withFacts(PaymentFacts::read(
                // the gateway counts in toman
                amount: is_numeric($amount) ? $amount * 10 : null,
                referenceNumber: $body['RefID'],
                cardNumber: $body['MaskCardNumber'] ?? null,
                paidAt: is_numeric($time) ? (int) $time : $time,
            ));
    }

    /**
     * The status in an answer, or 0 for an answer without one.
     *
     * @param array<array-key, mixed> $body
     */
    private function statusOf(array $body): int
    {
        return is_numeric($body['Status'] ?? null) ? (int) $body['Status'] : 0;
    }

    /**
     * Combine the configured base url with a relative endpoint path.
     */
    protected function buildUrl(string $path): string
    {
        return rtrim($this->settings->normalBaseUrl, '/') . $path;
    }

    /**
     * Convert status to a readable message.
     *
     * @param $code
     */
    private function translateStatusCode(int $code): string
    {
        $translations = [
            -1 => 'درخواست باید از طریق وب سرویس ارسال شود',
            -2 => 'مقداری برای MerchantID ارسال نشده است',
            -3 => 'مقداری برای Amount ارسال نشده است',
            -4 => 'مقداری برای CallbackURL ارسال نشده است',
            -5 => 'حداقل مبلغ قابل پرداخت 2,000 تومان می‌باشد',
            -6 => 'MerchantID وارد شده در سیستم یافت نشد',
            -7 => 'MerchantID وارد شده فعال نیست',
            -8 => 'سطح اکانت شما بنفش نیست، لذا امکان استفاده از وبسرویس را ندارید',
            -9 => 'IP معتبر نیست',
            -10 => 'آدرس بازگشتی با آدرس درگاه پرداخت ثبت شده همخوانی ندارد',
            -11 => 'خطا در وب سرویس - ایجاد تراکنش با خطا مواجه شد',
            -12 => 'مقدار Authority ارسالی معتبر نیست - تراکنش یافت نشد',
            -13 => 'مقداری برای Authority ارسال نشده است',
            -14 => 'اطلاعات تراکنش یافت نشد، مقدار Authority را بررسی کنید',
            -15 => 'تراکنش پرداخت نشده است',
            -16 => 'مبلغ ارسال شده با مبلغ تراکنش یکسان نیست',
            -17 => 'دسترسی شما به این تراکنش رد شد (Authority این تراکنش برای MerchantID شما نیست)',
            -18 => 'پرداخت موفق بوده، اما بروزرسانی کیف پول پذیرنده با مشکل مواجه شد',
            -19 => 'وضعیت تراکنش نامشخص است',
            -20 => 'شماره کارت ارسال شده معتبر نیست',
            -21 => 'شماره کارت پرداخت‌کننده با کارت مجاز به پرداخت مطابقت ندارد',
            100 => 'عملیات موفقیت‌آمیز',
            101 => 'عملیات پرداخت موفق بوده و قبلا PaymentVerification انجام شده است',
            102 => 'اتصال به وب سرویس انجام نشد',
        ];

        $unknownError = 'خطای ناشناخته رخ داده است. لطفا مجدد تلاش کنید';

        return $translations[$code] ?? $unknownError;
    }
}
