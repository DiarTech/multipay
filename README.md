<p align="center"><img src="resources/images/payment.png?raw=true"></p>

# PHP Payment Gateway

[![Software License][ico-license]](LICENSE.md)
[![Latest Version on Packagist][ico-version]][link-packagist]
[![Total Downloads on Packagist][ico-download]][link-packagist]
[![Tests][ico-tests]][link-tests]
[![Code Style][ico-code-style]][link-code-style]
[![Static Analysis][ico-static-analysis]][link-static-analysis]
[![Code Coverage][ico-coverage]][link-coverage]

> **Do you use Go?** Then install [shetabit/gopay](https://github.com/shetabit/gopay).

This is a PHP Package for Payment Gateway Integration. This package supports `PHP 8.4+`.

[Donate me](https://yekpay.me/mahdikhanzadi) if you like this package :sunglasses: :bowtie:

For **Laravel** integration you can use [shetabit/payment](https://github.com/shetabit/payment) package.

> This package works with multiple drivers, and you can create custom drivers if you can't find them in the [current drivers list](#list-of-available-drivers) (below list).

- [داکیومنت فارسی][link-fa]
- [English documents][link-en]
- [中文文档][link-zh]
- [Türkçe belgeler][link-tr]
- [الوثائق العربية][link-ar]
- [हिन्दी दस्तावेज़][link-hi]

# List of contents

- [PHP Payment Gateway](#php-payment-gateway)
- [List of contents](#list-of-contents)
- [List of available drivers](#list-of-available-drivers)
  - [Install](#install)
  - [Configure](#configure)
  - [How to use](#how-to-use)
    - [Working with invoices](#working-with-invoices)
    - [Purchase invoice](#purchase-invoice)
    - [Pay invoice](#pay-invoice)
    - [Verify payment](#verify-payment)
    - [Long-running applications](#long-running-applications)
    - [Optional features](#optional-features)
    - [Useful methods](#useful-methods)
    - [Create custom drivers:](#create-custom-drivers)
    - [Events](#events)
  - [Local driver (for development)](#local-driver)
  - [Testing](#testing)
  - [Change log](#change-log)
  - [Contributing](#contributing)
  - [Security](#security)
  - [Credits](#credits)
  - [License](#license)

# List of available drivers

- [aqayepardakht](https://aqayepardakht.ir/) :heavy_check_mark:
- [asanpardakht](https://asanpardakht.ir/) :heavy_check_mark:
- [atipay](https://www.atipay.net/) :heavy_check_mark:
- [azkiVam (Installment payment)](https://www.azkivam.com/) :heavy_check_mark:
- [bajet (Bajet / JETPAY credit payment)](src/Drivers/Bajet/README.md) :heavy_check_mark:
- [behpardakht (mellat)](http://www.behpardakht.com/) :heavy_check_mark:
- [bitpay](https://bitpay.ir/) :heavy_check_mark:
- [cryptomus](https://cryptomus.com/) :heavy_check_mark:
- [daracard](https://daracard.co/) :heavy_check_mark:
- [digify](https://digify.ir/) :heavy_check_mark:
- [digipay](https://www.mydigipay.com/) :heavy_check_mark:
- [etebarino (Installment payment)](https://etebarino.com/) :heavy_check_mark:
- [fanavacard](https://www.fanava.com/) :heavy_check_mark:
- [gooyapay](https://gooyapay.ir/) :heavy_check_mark:
- [irandargah](https://irandargah.com/) :heavy_check_mark: (`irandargahv2` for the second version of its services)
- [irankish](http://irankish.com/) :heavy_check_mark:
- [jibit](https://jibit.ir/) :heavy_check_mark:
- [local](#local-driver) :heavy_check_mark:
- [minipay](https://minipay.me/) :heavy_check_mark:
- [nano (XNO)](src/Drivers/Nano/README.md) :heavy_check_mark:
- [nextpay](https://nextpay.ir/) :heavy_check_mark:
- [novinopay](https://novinopay.com/) :heavy_check_mark:
- [omidpay](https://omidpayment.ir/) :heavy_check_mark:
- [panapal](https://panapal.ir/) :heavy_check_mark:
- [parsian](https://www.pec.ir/) :heavy_check_mark:
- [parspal](https://parspal.com/) :heavy_check_mark:
- [pasargad](https://bpi.ir/) :heavy_check_mark:
- [payfa](https://payfa.com/) :heavy_check_mark:
- [paypal](http://www.paypal.com/) :heavy_check_mark:
- [payping](https://www.payping.ir/) :heavy_check_mark:
- [paystar](http://paystar.ir/) :heavy_check_mark:
- [pna](https://www.pna.co.ir/) :heavy_check_mark:
- [poolam](https://poolam.ir/) :heavy_check_mark:
- [rayanpay](https://rayanpay.com/) :heavy_check_mark:
- [refah](https://kh-poshtibani.ir/) :heavy_check_mark:
- [sadad (melli)](https://sadadpsp.ir/) :heavy_check_mark:
- [saman](https://www.sep.ir) :heavy_check_mark:
- [sep (saman electronic payment) Keshavarzi & Saderat](https://www.sep.ir) :heavy_check_mark:
- [sepehr (saderat)](https://www.sepehrpay.com/) :heavy_check_mark:
- [sepordeh](https://sepordeh.com/) :heavy_check_mark:
- [shepa](https://shepa.com/) :heavy_check_mark:
- [sizpay](https://www.sizpay.ir/) :heavy_check_mark:
- [skrill](https://www.skrill.com/) :heavy_check_mark:
- [snapppay](https://snapppay.ir/) :heavy_check_mark:
- [stripe](https://stripe.com/) :heavy_check_mark:
- [toman](https://tomanpay.net/) :heavy_check_mark:
- [torobpay (Installment payment)](https://torobpay.com/) :heavy_check_mark:
- [vandar](https://vandar.io/) :heavy_check_mark:
- [vibe (credit payment)](src/Drivers/Vibe/README.md) :heavy_check_mark:
- [xendit](https://xendit.co/) :heavy_check_mark:
- [yekpay](https://yekpay.com/) :heavy_check_mark:
- [zarinpal](https://www.zarinpal.com/) :heavy_check_mark:
- [zibal](https://www.zibal.ir/) :heavy_check_mark:

- Others are under way.

**Help me to add the gateways below by creating `pull requests`**

- authorize
- 2checkout
- braintree
- payU
- amazon payments
- wepay
- payoneer
- paysimple

> you can create your own custom drivers if it doesn't exist in the list, read the `Create custom drivers` section.

## Install

Via Composer

```bash
composer require shetabit/multipay
```

This fork keeps the name and the namespace of the package, so it takes the place of the original. Tell Composer where it
is, and which branch you want:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/DiarTech/multipay", "no-api": true }
    ],
    "require": {
        "shetabit/multipay": "dev-diartech as 4.3.0"
    }
}
```

`no-api` lets Composer read it over git, so that it does not run into the limit of the GitHub API without a token.

What it adds is on top of the [CHANGELOG](CHANGELOG.md), and [the gateways and their documents](docs/gateways.md) tells
what every driver follows.

## Configure

a. Copy `config/payment.php` into somewhere in your project. (you can also find it in `vendor/shetabit/multipay/config/payment.php` path).

b. In the config file you can set the `default driver` to be used for all your payments and you can also change the driver at runtime.

Choose what gateway you would like to use in your application. Then make that as default driver so that you don't have to specify that everywhere. But, you can also use multiple gateways in a project.

```php
// Eg. if you want to use zarinpal.
'default' => 'zarinpal',
```

Then fill the credentials for that gateway in the drivers array.

```php
'drivers' => [
    'zarinpal' => [
        // Fill in the credentials here.
        'apiPurchaseUrl' => 'https://www.zarinpal.com/pg/rest/WebGate/PaymentRequest.json',
        'apiPaymentUrl' => 'https://www.zarinpal.com/pg/StartPay/',
        'apiVerificationUrl' => 'https://www.zarinpal.com/pg/rest/WebGate/PaymentVerification.json',
        'merchantId' => '',
        'callbackUrl' => 'http://yoursite.com/path/to',
        'description' => 'payment in '.config('app.name'),
    ],
    ...
]
```

The `http` key changes how the drivers reach their gateways: the time limits, a proxy, a certificate bundle, or a handler
that logs or answers the requests. It takes the [request options of Guzzle](https://docs.guzzlephp.org/en/stable/request-options.html),
at the top of the config for every driver, or in the settings of one driver, and SOAP gateways follow it too:

```php
'http' => [
    'connect_timeout' => 10,
    'timeout' => 30,
    'proxy' => 'http://10.0.0.1:8080',
    'verify' => '/path/to/ca-bundle.pem', // only when PHP does not know the certificate of the gateway
    // read a local copy of the description of a SOAP service instead of the one at this address
    'wsdl' => ['https://bpm.shaparak.ir/pgwchannel/services/pgw?wsdl' => '/path/to/pgw.wsdl'],
],
```

The certificate of a gateway is always checked: a setting that switches the check off throws an
`InvalidArgumentException`.

c. Instantiate the `Payment` class and **pass configs to it** like the below:

```php
    use Shetabit\Multipay\Payment;

    // load the config file from your project
    $paymentConfig = require('path/to/payment.php');

    $payment = new Payment($paymentConfig);
```

## How to use

your `Invoice` holds your payment details, so initially we'll talk about `Invoice` class.

#### Working with invoices

before doing any thing you need to use `Invoice` class to create an invoice.

In your code, use it like the below:

```php
// At the top of the file.
use Shetabit\Multipay\Invoice;
...

// Create new invoice.
$invoice = new Invoice;

// Set invoice amount.
$invoice->amount(1000);

// Add invoice details: There are 4 syntax available for this.
// 1
$invoice->detail(['detailName' => 'your detail goes here']);
// 2 
$invoice->detail('detailName','your detail goes here');
// 3
$invoice->detail(['name1' => 'detail1','name2' => 'detail2']);
// 4
$invoice->detail('detailName1','your detail1 goes here')
        ->detail('detailName2','your detail2 goes here');
```

Available methods:

- `uuid`: set the invoice unique id
- `getUuid`: retrieve the invoice current unique id
- `detail`: attach some custom details into invoice
- `getDetails`: retrieve all custom details
- `amount`: set the invoice amount
- `getAmount`: retrieve invoice amount
- `transactionId`: set invoice payment transaction id
- `getTransactionId`: retrieve payment transaction id
- `referenceId`: set the reference id the gateway gave the verified payment, after the transaction id
- `getReferenceId`: retrieve the reference id
- `via`: set a driver we use to pay the invoice
- `getDriver`: retrieve the driver

Some gateways only take a number as the order id of a payment: asanpardakht, behpardakht, etebarino, fanavacard,
gooyapay, nextpay, parsian, pasargad, pna, refah, sadad, snapppay and yekpay. They get the uuid of the invoice as it
is when it is a whole number of at most 18 digits, and any other uuid as a 15 digit number derived from it, the same
every time. The drivers never change the uuid itself. To see your own id at the gateway, give the invoice a numeric
uuid, a new one for every payment: many of these gateways refuse an order id they have seen before, even when its
payment failed.

```php
$invoice->uuid(1234); // For example the id of the payment in your database.
```

#### Purchase invoice

In order to pay the invoice, we need the payment transactionId.
We purchase the invoice to retrieve transaction id:

```php
// At the top of the file.
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
...

// load the config file from your project
$paymentConfig = require('path/to/payment.php');

$payment = new Payment($paymentConfig);


// Create new invoice.
$invoice = (new Invoice)->amount(1000);

// Purchase the given invoice.
$payment->purchase($invoice,function($driver, $transactionId) {
	// We can store $transactionId in database.
});

// Purchase method accepts a callback function.
$payment->purchase($invoice, function($driver, $transactionId) {
    // We can store $transactionId in database.
});

// You can specify callbackUrl
$payment->callbackUrl('http://yoursite.com/verify')->purchase(
    $invoice,
    function($driver, $transactionId) {
    	// We can store $transactionId in database.
	}
);
```

#### Pay invoice

After purchasing the invoice, we can redirect the user to the bank payment page:

```php
// At the top of the file.
use Shetabit\Multipay\Invoice;
use Shetabit\Multipay\Payment;
...

// load the config file from your project
$paymentConfig = require('path/to/payment.php');

$payment = new Payment($paymentConfig);


// Create new invoice.
$invoice = (new Invoice)->amount(1000);

// Purchase and pay the given invoice.
// You should use return statement to redirect user to the bank page.
return $payment->purchase($invoice, function($driver, $transactionId) {
    // Store transactionId in database as we need it to verify payment in the future.
})->pay()->render();

// Do all things together in a single line.
return $payment->purchase(
    (new Invoice)->amount(1000), 
    function($driver, $transactionId) {
    	// Store transactionId in database.
        // We need the transactionId to verify payment in the future.
	}
)->pay()->render();

// Retrieve json format of Redirection (in this case you can handle redirection to bank gateway)
return $payment->purchase(
    (new Invoice)->amount(1000), 
    function($driver, $transactionId) {
    	// Store transactionId in database.
        // We need the transactionId to verify payment in the future.
	}
)->pay()->toJson();
```

When the gateway refuses the payment, `purchase()` throws a `PurchaseFailedException`. Pasargad registers the
payment only in `pay()`, which throws it there.

#### Verify payment

When user has completed the payment, the bank redirects them to your website, then you need to **verify your payment** in order to ensure the `invoice` has been **paid**.

```php
// At the top of the file.
use Shetabit\Multipay\Payment;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
...

// load the config file from your project
$paymentConfig = require('path/to/payment.php');

$payment = new Payment($paymentConfig);


// You need to verify the payment to ensure the invoice has been paid successfully.
// We use transaction id to verify payments
// It is a good practice to add invoice amount as well.
try {
	$receipt = $payment->amount(1000)->transactionId($transaction_id)->verify();

    // You can show payment referenceId to the user.
    echo $receipt->getReferenceId();

    // And also you can access verify receipt detail
    echo $receipt->getDetail('give-a-name')
    // Or if you want all details
    $receiptDetails = $receipt->getDetails()
    ...
} catch (InvalidPaymentException $exception) {
    /**
    	when payment is not verified, it will throw an exception.
    	We can catch the exception to handle invalid payments.
    	getMessage method, returns a suitable message that can be used in user interface.
    **/
    echo $exception->getMessage();
}
```

Every driver throws an `InvalidPaymentException` when the payment is not verified. Two special cases extend it, so
catch them first to tell them apart:

- `PreviouslyVerifiedException`: the gateway verified the payment before, for example when the payer reloads the
  callback page. It has a receipt when the gateway tells the payment again.
- `TimeoutException`: the gateway did not answer, so it is unknown whether it verified the payment (snapppay), the
  gateway is still verifying the payment and asks you to verify it again (payping), or the Nano network has not
  confirmed the payment yet (nano).

##### What a failed step means

`PurchaseFailedException` and `InvalidPaymentException` still catch every failure. Two contracts tell the failures apart,
for the purchase, the verification, the refund and every other step alike:

| What happened | The purchase throws | The verification and the features throw | A refund or a reversal throws |
|---|---|---|---|
| The gateway clearly said no, `GatewayRefusal` | `PurchaseRefusedException` | `PaymentRefusedException` | `RefundRefusedException` |
| Nobody knows: no answer, an error page, a gateway out of order, `UnclearAnswer` | `UnclearPurchaseException` | `UnclearPaymentException` | `UnclearRefundException` |
| It failed in another way, like a wrong setting or a code its document does not have | `PurchaseFailedException` | `InvalidPaymentException` | `InvalidRefundException` |

Only cancel an order for a `GatewayRefusal`. After anything else the money may have moved: keep the order open, and ask
again.

```php
use Shetabit\Multipay\Contracts\GatewayRefusal;
use Shetabit\Multipay\Exceptions\AmountMismatchException;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\PreviouslyVerifiedException;
use Shetabit\Multipay\Exceptions\SettlementFailedException;

try {
    $receipt = $payment->amount(1000)->transactionId($transactionId)->verify();
} catch (PreviouslyVerifiedException $exception) {
    // The payment was verified before. The receipt is null when the gateway does not tell it again. Look whether you
    // used the payment already, and compare the amount of its facts, if it has one, with the one of the order.
    $receipt = $exception->getReceipt();
} catch (SettlementFailedException $exception) {
    // The payment is verified, but the gateway did not settle it: call settle() again later.
    $receipt = $exception->getReceipt();
} catch (AmountMismatchException $exception) {
    // The payer paid another amount. The receipt tells which payment to look into.
    $receipt = $exception->getReceipt();
} catch (InvalidPaymentException $exception) {
    if ($exception instanceof GatewayRefusal) {
        // The payment was not made: the order can be canceled.
    }

    // Nobody knows yet: keep the order open, and verify again later.
}
```

Do not take the receipt of a repeated payment for the payment of an order before you made sure that no other order has its
reference id. When the invoice has no transaction id, the exception has no receipt: the gateway was asked about what the
browser of the payer brought. Zarinpal and Pna give a repeated payment its receipt again without an exception, when the
invoice has the transaction id.

##### The facts of a payment

`getFacts()` of a receipt, and of an inquiry, tells the payment by the same names for every driver. A fact that the
gateway did not tell is null.

```php
$facts = $receipt->getFacts();

$facts->amount;           // in rials
$facts->referenceNumber;  // the number of the payment in the banking network
$facts->cardNumber;       // masked
$facts->cardHash;
$facts->fee;              // in rials
$facts->paidAt;           // a CarbonImmutable
$facts->cardFromCallback; // true when the card came with the browser of the payer, who can change it
```

#### Long-running applications

RoadRunner, Swoole, FrankenPHP in worker mode and Laravel Octane handle many requests in the same PHP process. The
package keeps no state of its own between them, so two rules are enough:

- Create a `Payment` for every payment, and never share one between requests: it keeps the invoice, the driver and
  the listeners of the payment it works on.
- Give the payment the request the gateway sent the payer back with, before `verify()`. Otherwise the drivers read the
  super globals, which hold the current request only where PHP starts afresh for every request, like PHP-FPM.

```php
use Shetabit\Multipay\Request;

// a PSR-7 request, like the one a RoadRunner worker receives
$payment->request(Request::fromPsr($request));

// or the query string and the body of any other request, like Laravel's
$payment->request(new Request($request->query(), $request->post()));

$receipt = $payment->amount(1000)->transactionId($transactionId)->verify();
```

#### Optional features

Besides purchase, pay and verify, some gateways can do more: look a payment up, settle it, refund it, and so on.
These are the optional features of the drivers. Each feature is a case of the `Shetabit\Multipay\Constants\Feature`
enum, a small contract in `Shetabit\Multipay\Contracts` that a driver implements, and a method of `Payment` with the
same name.

| Feature | `Payment` method | Contract | What it does | Drivers |
|---|---|---|---|---|
| `Feature::INQUIRY` | `inquiry(): Inquiry` | `Inquirable` | Asks the gateway for the state of the payment, without changing it. | asanpardakht, bajet, behpardakht, cryptomus, fanavacard, irandargahv2, irankish, jibit, pasargad, paypal, payping, paystar, pna, sepordeh, skrill, snapppay, stripe, toman, torobpay, vandar, xendit, zarinpal, zibal |
| `Feature::CHECK_ELIGIBILITY` | `checkEligibility(): Eligibility` | `EligibilityCheckable` | Asks the gateway, before the purchase, whether the amount of the invoice can be paid with it. | snapppay, torobpay |
| `Feature::SETTLE` | `settle(): ReceiptInterface` | `Settleable` | Settles a verified payment, for the gateways that do not finish a payment without it, for example once its goods are delivered. | asanpardakht, behpardakht, digipay, pasargad, snapppay, torobpay |
| `Feature::CANCEL` | `cancel(): ReceiptInterface` | `Cancelable` | Cancels the whole payment. | asanpardakht, snapppay, toman, torobpay |
| `Feature::REFUND` | `refund(int\|float\|null $amount = null): ReceiptInterface` | `Refundable` | Gives the given amount of a payment back to the payer, or its whole amount when none is given. A gateway that can only give the whole amount back refuses any other amount: `supportsPartialRefunds()` tells whether the driver can give a part back. | asanpardakht, behpardakht, cryptomus, digipay, irandargahv2, jibit, paypal, shepa, skrill, snapppay, stripe, torobpay, vandar, xendit, zarinpal, zibal |
| `Feature::REVERSE` | `reverse(): ReceiptInterface` | `Reversible` | Takes the whole payment back shortly after it was made, before its money moves. `reversalMinutes()` tells for how long, or null when the document of the gateway does not. | asanpardakht, behpardakht, fanavacard, irankish, jibit, nextpay, pasargad, payping, pna, saman, sep, sepehr, zarinpal |
| `Feature::UPDATE` | `update(): ReceiptInterface` | `Updatable` | Sends the changed order of a settled payment to the gateway, for example after the payer returned an item. | snapppay, torobpay |
| `Feature::INQUIRE_REFUND` | `inquireRefund(string\|int\|null $refundId = null): RefundInquiry` | `RefundInquirable` | Asks the gateway for the state of one refund, without changing it. | digipay, jibit |

##### Check a feature before you use it

Not every driver supports every feature, and the driver of your payments may change later. Ask the payment first:

```php
use Shetabit\Multipay\Constants\Feature;
use Shetabit\Multipay\Payment;

$payment = new Payment($paymentConfig);

if ($payment->via('snapppay')->supports(Feature::CHECK_ELIGIBILITY)) {
    $eligibility = $payment->amount(1000)->checkEligibility();

    if ($eligibility->isEligible()) {
        echo $eligibility->getTitle(); // The offer of the gateway, for example "pay in 4 installments".
    }
}

// Or list the features of a driver.
$features = $payment->via('digipay')->features(); // [Feature::SETTLE, Feature::REFUND, Feature::INQUIRE_REFUND]

// And whether it can refund a part of a payment.
$partialRefunds = $payment->via('digipay')->supportsPartialRefunds(); // true
```

`supports()`, `features()` and `supportsPartialRefunds()` only look at the class of the driver: they do not create the
driver, so they never send a request to the gateway.

Using a feature that the driver does not support throws a `Shetabit\Multipay\Exceptions\FeatureNotSupportedException`
(a `BadMethodCallException`) before anything is sent to the gateway. When the gateway refuses a feature, the method
throws an `InvalidPaymentException` with the message of the gateway. Every failure of `refund()` throws an
`InvalidRefundException`, which extends `InvalidPaymentException`, so you can catch a failed refund on its own.

##### Use a feature

A feature finds the payment by the ids of the invoice:

- **The transaction id**: the id the gateway gave the purchase, which you store when you purchase the invoice.
- **The reference id**: the id the gateway gave the payment when it was verified, the reference id of the receipt.
  `verify()` keeps it on the invoice, so a feature right after the verification needs nothing more. To use a feature
  later, store it after the verification and give it back with `referenceId()`. Another transaction id forgets the
  reference id of the previous payment, so give the reference id after the transaction id.
- **The amount and the details of the invoice**, for the features that need them (see the notes on the drivers below).

```php
use Shetabit\Multipay\Constants\Feature;
use Shetabit\Multipay\Exceptions\InvalidRefundException;

// In the callback, right after the verification.
$receipt = $payment->amount(1000)->transactionId($transactionId)->verify();

// Store $receipt->getReferenceId() with the transaction id of the order.

if ($orderCanNotBeShipped && $payment->supports(Feature::REFUND)) {
    $payment->refund();
}

// Later, in another request: give 300 of the 1000 back.
$payment = new Payment($paymentConfig);
$payment->via($order->driver)
    ->amount($order->amount)
    ->transactionId($order->transactionId)
    ->referenceId($order->referenceId);

if ($payment->supportsPartialRefunds()) {
    try {
        $receipt = $payment->refund(300);
    } catch (InvalidRefundException $exception) {
        echo $exception->getMessage();
    }
}
```

A refund without an exception is one the gateway accepted, and not always one that is finished. `getRefundStatus()` of
its receipt gives a case of the `Shetabit\Multipay\Constants\RefundStatus` enum: `DONE` when the gateway told that the
refund is finished, `PENDING` when it only took it, or null when it does not tell. A `PENDING` refund can still fail, so
look it up at the gateway before you call it paid back, and never ask for a second one meanwhile. When vandar, jibit or
irandargahv2 made the refund and calls it failed at once, `refund()` throws an `UnclearRefundException` whose
`getRefundId()` is the id of the refund, since these gateways can send a failed one again. For stripe, paypal, xendit
and skrill a failed refund is a `RefundRefusedException`, unless the gateway gives no clear reason.

| Driver | `getRefundStatus()` of a refund |
|---|---|
| irandargahv2, jibit, paypal, skrill, stripe, xendit, zibal | `DONE` or `PENDING` |
| cryptomus, digipay (a refund request), vandar | always `PENDING` |
| asanpardakht, digipay (a reversed purchase), snapppay, torobpay, zarinpal | null: the refund is a reversal or a cancellation of the payment |
| behpardakht, shepa | null: their documents do not tell |

Where the driver supports `Feature::INQUIRE_REFUND`, ask for a `PENDING` refund, or for an unclear one, until it is
finished. Store the reference id of the receipt of the refund, and give it to `inquireRefund()`:

```php
use Shetabit\Multipay\Constants\RefundStatus;
use Shetabit\Multipay\Contracts\UnclearAnswer;
use Shetabit\Multipay\Exceptions\InvalidRefundException;

try {
    $status = $payment->transactionId($transactionId)->inquireRefund($refundId)->getStatus();

    // RefundStatus::DONE:    the payer has the money
    // RefundStatus::PENDING: ask again later
    // RefundStatus::FAILED:  it failed for good, a new refund is safe
} catch (UnclearAnswer $exception) {
    // nobody knows: ask again later, or look at the panel of the gateway
} catch (InvalidRefundException $exception) {
    // the inquiry failed, which tells nothing about the refund
}
```

- **digipay** takes the tracking code of the refund or its `refundKey`, which you know without an answer too, and gives
  all three states. Give it the `type` and `refundType` details of the refund. A failed refund is only `FAILED` for a
  cause the document explains, the `resultCode` of the answer, and an unclear one for any other. A new refund needs a new
  `refundKey`. When the gateway does not know the refund request, with 1121 as `getGatewayCode()`, send the same one
  again: the same `refundKey`, amount, `type` and `refundType` can not pay twice. **Not so for a whole refund without an
  amount:** that reverses the purchase, has no `refundKey`, and can not be looked up. Turn the `reverseWholeRefund`
  setting off to send a refund request for it too.
- **jibit** needs the transaction id of the payment and the id of the refund, and gives `DONE` or `PENDING`. A failed or
  a cancelled refund is an unclear one, with its state as `getGatewayCode()`: the gateway can send it again. The id of
  the purchase, which older receipts of a refund have, is refused, since a payment can have more refunds. A refund in the
  state `ON_HOLD_WAIT_FOR_VERIFY` stays `PENDING` until you verify it at the gateway: only a terminal with that option
  has it, and the driver does not do it.

The details of every inquiry hold the answer of the gateway, which can have the card, the IBAN or the name of the payer:
mind that before you store or log them.

`inquiry()` returns an `Inquiry`. Its `getStatus()` gives a case of the `Shetabit\Multipay\Constants\PaymentStatus`
enum, the same for every driver: `PENDING`, `PAID`, `VERIFIED`, `SETTLED`, `CANCELED`, `REFUNDED`, `FAILED` or
`UNKNOWN`. Its details hold the answer of the gateway, as it is. A `VERIFIED` payment still waits for `settle()`. A
`SETTLED` one is complete: a gateway without a settlement reports a verified payment as `SETTLED`. A `REFUNDED` one
gave its money, or a part of it, back to the payer, before its settlement or after it. asanpardakht, fanavacard and
sepordeh do not tell whether a payment was verified: a `PAID` one may be verified there already. Compare the amount of
`getFacts()` with the one of the order, since an inquiry does not.

```php
use Shetabit\Multipay\Constants\PaymentStatus;

if ($payment->supports(Feature::INQUIRY)) {
    $inquiry = $payment->transactionId($transactionId)->inquiry();

    if ($inquiry->getStatus() === PaymentStatus::PAID) {
        // The payer paid, and the gateway does not tell that the payment is verified.
    }

    $answer = $inquiry->getDetails();
}
```

`checkEligibility()` returns an `Eligibility` (`isEligible()`, `getTitle()`, `getDescription()` and the answer of the
gateway in its details). The other features return a receipt, like `verify()` does, with the answer of the gateway
in its details.

##### Notes on the drivers

[The gateways and their documents](docs/gateways.md) tells the time limits of every gateway. `verify()` keeps the
details a feature needs on the receipt: store them with the order, and give them back with `detail()`.

- **behpardakht**: `verify()` settles the payment, and gives it back when the gateway clearly refuses to settle it: the
  `autoSettle` and `reverseUnsettled` settings switch that off. It also gives a payment back that the gateway did not
  verify: `reverseUnverified` switches that off. The features use the transaction id, and the
  `SaleOrderId` detail with the reference id. **Give the `SaleOrderId` detail of the purchase to `verify()`, or turn
  `checkOrderId` on**: the gateway does not tell the amount or the order of a payment, so without it a payer can come
  back with the payment of another, cheaper order. The `orderChecked` detail of the receipt tells whether it was
  checked.
- **saman**, **sep** and **sepehr**: the gateway verifies the same payment more than once, and does not tell its order.
  Refuse a reference id (`digitalreceipt` for sepehr) that another order of yours has already.
- **saman**: `reverseMismatch` gives a payment of another amount back by itself. Leave it off unless you checked that the
  reference id is new.
- **pasargad**: `verify()` confirms the payment, and a confirmed payment can not be reversed. With `autoSettle` off,
  call `settle()` or `reverse()` yourself. Both need the `urlId` detail of the receipt.
- **fanavacard**: `verify()` gives a payment of another amount back by itself: `reverseMismatch` switches that off. Then
  it throws an `AmountMismatchException`, and what becomes of the payment is yours to decide. `inquiry()` uses the
  transaction id and tells that the payer paid, as `PAID`, but not whether the payment was verified or given back since.
  Call `verify()` with the callback you stored to find out: it confirms a payment that was not verified, and throws a
  `PreviouslyVerifiedException` for one that was. `verify()` can not do without the callback, so a payment whose payer
  did not come back needs a look at the panel of the gateway.
- **nextpay**, **irandargah** and **digify**: the purchase keeps the order number it sent as the `purchaseOrderId`
  detail of the invoice. Give it back to `verify()`: without it, the driver sends the one of the browser of the payer.
- **payping**: `reverse()` needs a purchase that was made with the `isReversible` setting on.
- **sepehr**: `reverse()` needs the `digitalreceipt` detail; **irankish** the `systemTraceAuditNumber` detail and the
  reference id; **fanavacard** the `RefNum` detail.
- **zibal**: `refund()` needs the `accessToken` and the `refundAccountId` of the platform. **vandar**: the `business`,
  the `accessToken` and the `transId` detail. **shepa**: the `transaction_id` detail.
- **irandargahv2**: the second version of the services of IranDargah, with a token. A refund that the bank leaves open
  throws an `UnclearRefundException`: repeat it with the same `refundKey`, which it needs, within 24 hours. When the
  refund was made but not sent to the bank, `getRefundId()` of the exception tells its id. To send that one again after
  it failed, give its id as the `refundId` detail with another `refundKey`, and call `refund()` without an amount; without the id, another key makes a second
  refund. Every purchase is a new one, unless you give the same `purchaseKey` detail again.
- **cryptomus**: the gateway answers an order id it knows with its old invoice. The purchase fails when that one is of
  another amount: give another `orderId` detail then.
- **yekpay**: the gateway does not tell in which currency the paid amount is, so it is compared only when
  `fromCurrencyCode` and `toCurrencyCode` are the same, or with the `checkAmount` setting on. **Give `verify()` the
  transaction id of the purchase**: without it, a payer can come back with the payment of another order.
- **azki**, **bajet**, **daracard**, **digify**, **etebarino**, **minipay**, **omidpay**, **parsian**, **payfa**,
  **refah**, **snapppay**, **torobpay** and **vibe** have no public document, and the one of this version of
  **rayanpay** is gone. Their drivers follow the code of the original, and none of their codes counts as a refusal. Try
  them with a payment of your own first: etebarino may still take an error it words in an unknown way for a success.
- **payfa** and **minipay**: give `verify()` the transaction id of the purchase. Without it, a payer can come back with
  the payment of another order, and the gateways tell no amount that could be compared.
- **parspal**: when the answer of `verify()` was lost, call it again with the callback you stored: the gateway counts
  nothing twice, and a payment that was verified throws a `PreviouslyVerifiedException`.
- **parspal**: a payment above the amount of the invoice counts as paid, as in the original. `acceptHigherAmount` off
  refuses it.
- **atipay**: the answer of the gateway does not name the order, so refuse a `referenceNumber` that another order of yours
  has already.
- **parspal** and **digify**: the gateway verifies what the browser of the payer brings. Refuse a reference id that
  another order of yours has already, and give `verify()` of digify the transaction id of the purchase. Digify does not
  document the amount it answers with, so compare the details of its receipt with your order.
- **skrill**: `refund()` takes the amount in the currency of your account at Skrill, so a part of a payment in another
  currency is not refunded. The driver asks the gateway for both currencies when the invoice does not have the
  `currency` and the `mb_currency` detail of the receipt.
- **stripe** refunds by the reference id, and **paypal** by the `captureId` detail of the receipt. **xendit** needs the `payment_id` detail, and takes the reason from `refundReason`. **cryptomus** needs the
  address of the payer in `refundAddress`.
- A driver with a `refundKey` detail sends it as the id of the refund, so that the gateway makes one refund of a request
  that is repeated. Give every refund a key of its own, store it before you ask, and repeat an unclear refund with the
  same key. **xendit** and **vandar** do not document that they take a key only once: look an unclear refund up at the
  gateway before you repeat it. **behpardakht** does not refund without a key, and its guide asks to look a refund up
  after every code but the success.
- **asanpardakht**: `verify()` settles the payment already, unless the `autoSettle` setting is off. `refund()` and `cancel()` use the reference id, which is
  the `payGateTranID` of the gateway. `refund()` reverses the whole payment, so it takes no other amount.
- **bajet**: `inquiry()` uses the transaction id, and does not settle the payment.
- **digipay**: the purchase needs the mobile number of the payer in the `phone`, `cellphone` or `mobile` detail. The
  `providerId` detail sets the providerId of the purchase, which is the uuid of the invoice without it, and the
  purchase keeps it as the `purchaseProviderId` detail of the invoice: store it, and give it back to `verify()`, which
  sends the `providerId` detail without it, and the providerId of the callback without both. It needs the amount of the invoice: a callback of another amount is not verified, so Digipay
  reverses its payment after 3 minutes, and an answer of another amount throws too, although Digipay verified that
  payment, which then has to be refunded. The features use the reference id (the tracking code) and need the `type`
  detail, the type of the ticket that the gateway sends to your callback: `$payment->detail('type', $type)`.
  `refund()` without an amount reverses the purchase, which gives its whole amount back, and sends the
  `purchaseProviderId` detail, or the `providerId` one, or the transaction id. The page of Digipay does not have this
  reverse any more: with `reverseWholeRefund` off, a refund request gives the whole amount back. `refund()` with an
  amount sends a refund request for it, and needs a `refundKey` detail (or a `providerId` one): an id of its own for
  every refund, not the providerId of the purchase, which is only checked when the invoice has the `purchaseProviderId`
  detail. The `refundType` detail tells another type than the one of the
  ticket. `settle()`
  tells Digipay that the goods were delivered: it also needs the `invoiceNumber`, `deliveryDate` and `products`
  details, and works for tickets of type 5 and 13 only. `deliveryDate` is a `DateTimeInterface`, or a `Y-m-d` date
  that takes the time of the request; Digipay gets it in epoch milliseconds.
- **snapppay**: settle a payment after its verification; before that, `refund()` gives its whole amount back.
  `update()` sends the amount of the invoice and its `cartList` detail, like the purchase does, and the optional
  `discountAmount` and `externalSourceAmount` details.
- **torobpay**: the features use the transaction id. `refund()` gives the whole amount back, and only before the
  verification; later, `cancel()` the payment. `update()` can only lower the amount, and refuses an order with a
  discount: it sends the amount of the invoice and its `cartItems` detail, like the purchase does. The purchase needs
  the `address`, `postalCode`, `customer_full_name`, `city`, `province` and `registration_phone_number` keys of the
  `optionalField` detail, which also takes the optional `discountAmount` and `externalSourceAmount`. `inquiry()`
  reports the `REVERT` status of TorobPay as `PaymentStatus::FAILED`, because TorobPay reports a failed, a reverted
  and a canceled order alike.
- **xendit**: the features use the transaction id.
- **zarinpal**: `inquiry()` and `refund()` use the transaction id (the authority of the payment), in every mode.
  `refund()` gives the whole amount back, which Zarinpal allows only within 30 minutes of the payment, and only when
  the IP address of your server is set on the terminal in the Zarinpal panel. `inquiry()` only reports the state of a
  payment: never use it instead of `verify()`.

##### Keep your code ready for another driver

The features are made so that you can switch to another driver later without rewriting your code:

- Check `supports()` before you use a feature, or catch `FeatureNotSupportedException`, so a driver without the
  feature does not break your flow.
- Check `supportsPartialRefunds()` before you refund a part of a payment: most gateways only give the whole amount
  back.
- Store the driver, the transaction id and the reference id of every payment: the features of a later request need
  them, whichever driver it is.
- Decide on `Inquiry::getStatus()` and the `PaymentStatus` cases, not on the details: the details are different for
  every gateway. For your logs, `getGatewayCode()` of an exception tells the code of the gateway as it came,
  or null when the driver has none.
- Give amounts in the currency of the invoice, as everywhere in the package: the drivers convert them for their
  gateway.
- Catch `PurchaseFailedException` around the purchase, and `InvalidPaymentException` around the verification and the
  features: every driver throws them when the gateway refuses.

#### Useful methods

- ###### `callbackUrl`: can be used to change callbackUrl on the runtime.


  ```php
  // At the top of the file.
  use Shetabit\Multipay\Invoice;
  use Shetabit\Multipay\Payment;
  ...

  // load the config file from your project
  $paymentConfig = require('path/to/payment.php');

  $payment = new Payment($paymentConfig);


  // Create new invoice.
  $invoice = (new Invoice)->amount(1000);

  // Purchase the given invoice.
  $payment->callbackUrl($url)->purchase(
      $invoice, 
      function($driver, $transactionId) {
      // We can store $transactionId in database.
  	}
  );
  ```
- ###### `amount`: you can set the invoice amount directly


  ```php
  // At the top of the file.
  use Shetabit\Multipay\Invoice;
  use Shetabit\Multipay\Payment;
  ...

  // load the config file from your project
  $paymentConfig = require('path/to/payment.php');

  $payment = new Payment($paymentConfig);


  // Purchase (we set invoice to null).
  $payment->callbackUrl($url)->amount(1000)->purchase(
      null,
      function($driver, $transactionId) {
      // We can store $transactionId in database.
  	}
  );
  ```
- ###### `via`: change driver on the fly


  ```php
  // At the top of the file.
  use Shetabit\Multipay\Invoice;
  use Shetabit\Multipay\Payment;
  ...

  // load the config file from your project
  $paymentConfig = require('path/to/payment.php');

  $payment = new Payment($paymentConfig);


  // Create new invoice.
  $invoice = (new Invoice)->amount(1000);

  // Purchase the given invoice.
  $payment->via('driverName')->purchase(
      $invoice, 
      function($driver, $transactionId) {
      // We can store $transactionId in database.
  	}
  );
  ```
- ###### `config`: set driver configs on the fly


  ```php
  // At the top of the file.
  use Shetabit\Multipay\Invoice;
  use Shetabit\Multipay\Payment;
  ...

  // load the config file from your project
  $paymentConfig = require('path/to/payment.php');

  $payment = new Payment($paymentConfig);


  // Create new invoice.
  $invoice = (new Invoice)->amount(1000);

  // Purchase the given invoice with custom driver configs.
  $payment->config('mechandId', 'your mechand id')->purchase(
      $invoice,
      function($driver, $transactionId) {
      // We can store $transactionId in database.
  	}
  );

// We can also change multiple config values at the same time.
// To use wages in Zarinpal, you can configure it as shown in the example below.
$payment->config(['wages' => [use Zarinpal documentation for values], 'key1' => 'value1', 'key2' => 'value2'])->purchase(
    $invoice,
    function ($driver, $transactionId) {
        // We can store $transactionId in the database.
    }
);
  ```
- `custom fileds`: Use custom fields of gateway (Not all gateways support this feature)
  SEP gateway support up to 4 custom fields and you can set the value to a string up to 50 characters.
  These custom fields are shown only when viewing reports in the user's panel.

  ```php
  // At the top of the file.
  use Shetabit\Multipay\Invoice;
  ...


  // Create new invoice.
  $invoice = (new Invoice)->amount(1000);

  // Use invoice bag to store custom field values.
  $invoice->detail([
              'ResNum1' => $order->orderId,
              'ResNum2' => $customer->verifiedCode,
              'ResNum3' => $someValue,
              'ResNum4' => $someOtherValue,
              ]);
  ```
- `jibit details`: The jibit driver sends these details of the invoice with the purchase, all of them optional.
  Jibit ignores a check on the payer that it has not enabled for your account.

  ```php
  // Send more about the payment to Jibit with the purchase.
  $invoice->detail([
      // The mobile number of the payer, filled in on the payment page. The `mobile` detail works too.
      'payerMobileNumber' => '09120000000',
      // Only a card of the owner of this mobile number can pay.
      'checkPayerMobileNumber' => true,
      // Only this card can pay. `payerCardNumbers` takes a list of cards instead.
      'payerCardNumber' => '6037990000000000',
      // Only a card of the owner of this national code can pay.
      'payerNationalCode' => '0012345678',
      // Paid on top of the amount, in the currency of the invoice: at most 15% of the amount.
      'wage' => 50,
      // Your id of the payer, at most 50 characters. The mobile number of the payer when missing.
      'userIdentifier' => 'user-12',
      // At most 256 characters. The description of the configuration when missing.
      'description' => 'Order 12',
      // Your own data, which Jibit keeps with the payment.
      'additionalData' => ['orderId' => 12],
      // The terminals to try first, in this order. With `autoSwitching` false, only these.
      'switching' => ['terminalIds' => ['terminal-1', 'terminal-2'], 'autoSwitching' => false],
  ]);
  ```

#### Create custom drivers:

First you have to add the name of your driver, in the drivers array and also you can specify any config parameters you want.

```php
'drivers' => [
    'zarinpal' => [...],
    'my_driver' => [
        ... // Your Config Params here.
    ]
]
```

Now you have to create a Driver Map Class that will be used to pay invoices.
In your driver, You just have to extend `Shetabit\Multipay\Abstracts\Driver`.

Eg. You created a class: `App\Packages\Multipay\Driver\MyDriver`.

```php
namespace App\Packages\Multipay\Driver;

use Shetabit\Multipay\Abstracts\Driver;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\{Contracts\ReceiptInterface, Invoice, RedirectionForm, Receipt};

class MyDriver extends Driver
{
    // The invoice and the settings are declared by the Driver class already,
    // do not redeclare them here.
    public function __construct(Invoice $invoice, array|object $settings)
    {
        $this->invoice($invoice); // Set the invoice.
        $this->settings = (object) $settings; // Set settings.
    }

    // Purchase the invoice, save its transactionId and finaly return it.
    public function purchase() : string|int|null {
        // Request for a payment transaction id.
        ...

        $this->invoice->transactionId($transId);

        return $transId;
    }

    // Redirect into bank using transactionId, to complete the payment.
    public function pay() : RedirectionForm {
        // It is better to set bankApiUrl in config/payment.php and retrieve it here:
        $bankUrl = $this->settings->bankApiUrl; // bankApiUrl is the config name.

        // Prepare payment url.
        $payUrl = $bankUrl.$this->invoice->getTransactionId();

        // Redirect to the bank.
        $url = $payUrl;
        $inputs = [];
        $method = 'GET';

        return $this->redirectWithForm($url, $inputs, $method);
    }
  
    // Verify the payment (we must verify to ensure that user has paid the invoice).
    public function verify(): ReceiptInterface {
        // Read what the gateway sent back from $this->getRequest(), never from $_GET or $_POST.
        $status = $this->getRequest()->input('status');

        $verifyPayment = $this->settings->verifyApiUrl;
  
        $verifyUrl = $verifyPayment.$this->invoice->getTransactionId();
  
        ...
  
        /**
			Then we send a request to $verifyUrl and if payment is not valid we throw an InvalidPaymentException with a suitable message.
        **/
        throw new InvalidPaymentException('a suitable message');
  
        /**
        	We create a receipt for this payment if everything goes normally.
        **/
        return new Receipt('driverName', 'payment_receipt_number');
    }
}
```

Once you create that class you have to specify it in the `payment.php` config file `map` section.

```php
'map' => [
    ...
    'my_driver' => App\Packages\Multipay\Driver\MyDriver::class,
]
```

**Note:** You have to make sure that the key of the `map` array is identical to the key of the `drivers` array.

To offer an [optional feature](#optional-features), implement its contract in your driver. `supports()`,
`features()` and the methods of `Payment` find it on their own.

```php
use Shetabit\Multipay\Constants\PaymentStatus;
use Shetabit\Multipay\Contracts\Inquirable;
use Shetabit\Multipay\Contracts\Refundable;
use Shetabit\Multipay\Exceptions\InvalidPaymentException;
use Shetabit\Multipay\Exceptions\InvalidRefundException;
use Shetabit\Multipay\Inquiry;

class MyDriver extends Driver implements Inquirable, Refundable
{
    ...

    public function inquiry(): Inquiry
    {
        $transactionId = $this->invoice->getTransactionId();

        if ($transactionId === null || $transactionId === '') {
            throw new InvalidPaymentException('The transaction id of the payment is missing.');
        }

        // Ask the gateway for the state of the payment.
        ...

        return new Inquiry('my_driver', PaymentStatus::SETTLED)->detail($answer);
    }

    public function refund(int|float|null $amount = null): ReceiptInterface
    {
        // Throws an InvalidRefundException when the invoice has no reference id.
        $referenceId = $this->requireReferenceId(InvalidRefundException::class);
        $amount ??= $this->invoice->getAmount();

        // Ask the gateway to refund the amount, and throw an InvalidRefundException when it refuses.
        ...

        return new Receipt('my_driver', $referenceId)->detail($answer);
    }

    public static function supportsPartialRefunds(): bool
    {
        // The gateway refunds any amount, so refund() takes a part of the payment too.
        return true;
    }
}
```

Keep the other methods of your driver `protected` or `private`. A public method that only one driver has ties the code
of your users to that driver. If your gateway can do something that no feature covers yet, please open an issue, so
that a feature can be added for every driver.

If your gateway only takes a number as the order id, send `$this->numericUuid()` instead of the uuid of the invoice.
Never change the uuid: the application that gave it needs it back.

Throw an `InvalidRefundException` for every failure of `refund()`. `requireReferenceId()` takes the class of the
exception it throws, `InvalidPaymentException` by default. If your gateway can only give the whole amount of a payment
back, return `false` from `supportsPartialRefunds()` and call `$this->requireWholeRefund($amount)` first in
`refund()`: it throws an `InvalidRefundException` for any other amount before anything is sent.

#### Events:

**Notice 1:** event listeners belong to the payment they are added to. To listen to every payment, add them
where your application creates its payments.

**Notice 2:** if you want your listeners work correctly, you **must** subcribe them before the target event dispatches.

---

You can listen for 3 events:

1. **purchase**
2. **pay**
3. **verify**.

- **purchase**: Occurs when an invoice is purchased (after purchasing invoice is done successfully).

```php
// add purchase event listener
$payment->addPurchaseListener(function($driver, $invoice) {
    echo $driver;
    echo $invoice;
});
```

- **pay**: Occurs when an invoice is prepared to pay.

```php
// add pay event listener
$payment->addPayListener(function($driver, $invoice) {
    echo 'first listener';
});

// we can add multiple listeners
$payment->addPayListener(function($driver, $invoice) {
    echo 'second listener';
});
```

- **verify**: Occurs when an invoice is verified successfully.

```php
// we can add multiple listeners and also remove them!!!

$firstListener = function($driver, $invoice) {
    echo 'first listener';
};

$secondListener = function($driver, $invoice) {
    echo 'second listener';
};

$payment->addVerifyListener($firstListener);
$payment->addVerifyListener($secondListener);

// remove first listener
$payment->removeVerifyListener($firstListener);

// if we call remove listener without any arguments, it will remove all listeners
$payment->removeVerifyListener(); // remove all verify listeners :D
```

## Local driver

`Local` driver can simulate payment flow of a real gateway for development purpose.

Payment can be initiated like any other driver

```php
$invoice = (new Invoice)->amount(10000);
$payment->via('local')->purchase($invoice, function($driver, $transactionId) {
    // a fake transaction ID is generated and returned.
})->pay()->render();
```

<p align="center"><img src="resources/images/local-form.png?raw=true"></p>

Calling `render()` method will render a `HTML` form with **Accept** and  **Cancel** buttons, which simulate corresponding action of real payment gateway. and redirects to the specified callback url.
`transactionId` parameter will allways be available in the returned query url.

Payment can be verified after receiving the callback request.

```php
$receipt = $payment->via('local')->verify();
```

In case of succesful payment, `$receipt` will contains the following parameters

```php
[
'orderId' => // fake order number 
'traceNo' => // fake trace number (this should be stored in databse)
'referenceNo' => // generated transaction ID in `purchase` method callback
'cardNo' => // fake last four digits of card 
]
```

In case of canceled payment, `InvalidPaymentException` will be thrown to simulate the failed verification of gateway.

Driver functionalities can be configured via `Invoice` detail bag.

- ###### `available parameters`

```php
$invoice->detail([
    // setting this value will cause `purchase` method to throw an `PurchaseFailedException` 
    // to simulate when a gateway can not initialize the payment.
        'failedPurchase' => 'custom message to decribe the error',

    // Setting this parameter will be shown in payment form.
        'orderId' => 4444,
]);
```

- ###### `appearance`

Appearance of payment form can be customized via config parameter of `local` driver in `payment.php` file.

```php
'local' => [
    // default callback url of the driver
    'callbackUrl' => '/callback',

    // main title of the form
    'title' => 'Test gateway',
  
    // a description to show under the title for more clarification
    'description' => 'This gateway is for using in development environments only.',
  
    // custom label to show as order No.
    'orderLabel' => 'Order No.',
  
    // custom label to show as payable amount
    'amountLabel' => 'Payable amount',
  
    // custom label of successful payment button
    'payButton' => 'Successful Payment',
  
    // custom label of cancel payment button
    'cancelButton' => 'Cancel Payment',
],
```

## Testing

Every pull request and every push to `master` is checked by [GitHub Actions][link-actions]: the test suite runs on
PHP 8.4 and 8.5 (against both the lowest and the highest supported dependencies), the coding style is checked with
PHP_CodeSniffer, the sources are analysed with PHPStan and the code coverage of the test suite is measured and has to
stay above 75%.

The drivers are tested without touching the network: the test suite answers their HTTP calls from a queue of prepared
responses, and checks the requests they send along the way.

You can run the same checks locally. With PHP and Composer installed on your machine:

```bash
composer install

composer test           # run the test suite
composer test-coverage  # run the test suite and report code coverage
composer check-style    # check the coding style
composer fix-style      # fix the coding style where possible
composer analyse        # run static analysis
composer ci             # run all of the checks above
```

If you would rather not install PHP on your machine, the shipped `Dockerfile` and `Makefile` run everything inside a
container:

```bash
make test              # run the test suite
make coverage          # run the test suite and report code coverage
make check-style       # check the coding style
make fix-style         # fix the coding style where possible
make analyse           # run static analysis
make ci                # run all of the checks above
make shell             # open a shell inside the container
make help              # list every available target
```

Another PHP version can be used with `make test PHP_VERSION=8.5`.

## Change log

Please see [CHANGELOG](CHANGELOG.md) for more information on what has been changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) and [CONDUCT](CONDUCT.md) for details.

## Security

If you discover any security related issues, please email khanzadimahdi@gmail.com instead of using the issue tracker.

## Credits

- [Mahdi khanzadi][link-author]
- [All Contributors][link-contributors]

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

[ico-version]: https://img.shields.io/packagist/v/shetabit/multipay.svg?style=flat-square
[ico-download]: https://img.shields.io/packagist/dt/shetabit/multipay.svg?color=%23F18&style=flat-square
[ico-license]: https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square
[ico-tests]: https://img.shields.io/github/actions/workflow/status/shetabit/multipay/tests.yml?branch=master&label=Tests&style=flat-square
[ico-code-style]: https://img.shields.io/github/actions/workflow/status/shetabit/multipay/code-style.yml?branch=master&label=Code%20Style&style=flat-square
[ico-static-analysis]: https://img.shields.io/github/actions/workflow/status/shetabit/multipay/static-analysis.yml?branch=master&label=Static%20Analysis&style=flat-square
[ico-coverage]: https://img.shields.io/codecov/c/github/shetabit/multipay/master?label=Coverage&style=flat-square
[link-fa]: README-FA.md
[link-en]: README.md
[link-zh]: README-ZH.md
[link-tr]: README-TR.md
[link-ar]: README-AR.md
[link-hi]: README-HI.md
[link-packagist]: https://packagist.org/packages/shetabit/multipay
[link-actions]: https://github.com/shetabit/multipay/actions
[link-tests]: https://github.com/shetabit/multipay/actions/workflows/tests.yml
[link-code-style]: https://github.com/shetabit/multipay/actions/workflows/code-style.yml
[link-static-analysis]: https://github.com/shetabit/multipay/actions/workflows/static-analysis.yml
[link-coverage]: https://codecov.io/gh/shetabit/multipay
[link-author]: https://github.com/khanzadimahdi
[link-contributors]: ../../contributors
