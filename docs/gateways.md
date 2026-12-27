# The gateways and their documents

What the document of every gateway says about the time after a payment, and what its driver makes of it. The documents
were read on 2026-12-26, and no gateway was called: the code follows the documents, and its tests answer with prepared
responses. Try a gateway with a payment of your own before you rely on a refund or a reversal.

- **Verify within**: how long the gateway waits for `verify()`, before it gives the money back by itself. A dash means
  that the document does not tell.
- **Reversal**: `reverse()`, which takes the whole payment back shortly after it was made.
- **Refund**: `refund()`; *part* means that a part of the payment can go back too.
- **Ask**: `inquiry()`.

## Gateways of Iran

| Driver | Document | Verify within | Reversal | Refund | Ask | Left out, and why |
|---|---|---|---|---|---|---|
| aqayepardakht | [Web service, version 2](https://aqayepardakht.ir/api/), 1405/06/05 | - | not documented | not documented | - | The values of its inquiry are not documented. |
| asanpardakht | [REST gateway 1.2](http://mincdn.ir/userfiles/files/asanpardakht/RESTGate12.pdf), 1398/02/11 | 30 min | 3 hours, before the settlement | see the note below | yes | The document is a copy on a host that is not proven to be the one of the company. |
| atipay | [Payment service 1.3](https://www.atipay.net/wp-content/uploads/2026/08/AtipayPGV1.pdf), 1400/06; [errors 1.1](https://www.atipay.net/wp-content/uploads/2026/08/AtiPay-FAQ-V1.0.pdf), 1405/03 | 30 min | not documented | not documented | - | |
| azki | not found in public | - | - | - | - | Given with the contract. |
| bajet | not found in public | - | - | - | yes | The driver follows a document its author was given. |
| behpardakht | [Users guide 1.29](https://fullkade.com/behpardakht/), 1402/04, a copy | 20 min | 3 hours, before the settlement | part | yes | The document gives a second limit for the reversal: the end of the day. |
| bitpay | [Guide 2.2](https://bitpay.ir/codes/PDF/gateway-help-v2.2.pdf), 1404/07/21 | - | not documented | not documented | - | |
| daracard | not found in public | - | - | - | - | Given with the contract. |
| digify | not found in public | - | - | - | - | Given with the contract. |
| digipay | [UPG](https://www.mydigipay.com/developers/docs/upg/) | 3 min | not documented any more | part | - | There is an inquiry of refunds, but none of payments. |
| etebarino | not found: the certificate of its site is not valid | - | - | - | - | |
| fanavacard | [Token based REST 1/4](https://fanavacard.ir/?page_id=489), 1399/08/28 | - | yes, no limit told | not documented | yes | The inquiry tells that the payer paid, and not whether the payment was verified or given back. |
| gooyapay | [Web service](https://gooyapay.ir/public/document) | - | not documented | not documented | - | |
| irandargah | none for the first version any more | - | - | - | - | Use `irandargahv2`. |
| irandargahv2 | [API 2.5.4](https://docs.irandargah.com/) | - | not documented | part | yes | The refund is only in the SDK of the company (1.1.0). A repeated key counts for 24 hours. |
| irankish | [Technical guide V11](https://www.irankish.com/App_Data_Public/IPG/IPG_TechnicalGuide.V11.pdf), 1405/02/26; the inquiry in V9, 1399/10/09 | 20 min | the same day, until 23:45 minus the time set for the merchant | not documented | yes | |
| jibit | [PPG 3.2.0](https://napi.jibit.ir/ppg/v3/static/docs/index.html), 2025-06-10 | 15 min | yes, when it is enabled; no limit told | part | yes | |
| minipay | not found in public | - | - | - | - | |
| nextpay | [Web service](https://nextpay.org/nx/docs) | 10 min | 20 min after `verify()` | not documented | - | |
| novinopay | [Technical documents](https://novinopay.com/docs) | 10 min | not documented | not documented | - | The answer of its inquiry is not documented. |
| omidpay | not found: the site of the service does not answer | - | - | - | - | |
| panapal | [Web service](https://www.paanapardakht.com/document) | - | not documented | not documented | - | |
| parsian | only with a [contract](https://pec.ir/) | - | - | - | - | The public copy describes a service that is gone. |
| parspal | [Guide](https://parspal.com/helpcenter/merchants/guide), [error codes](https://parspal.com/helpcenter/merchants/error-codes) | - | not documented | not documented | - | The fields of its inquiry could not be read. |
| pasargad | [Dorsa](https://github.com/pep-ipg/Dorsa-IPG-pasargad) | 10 min, or as set for the merchant (25 min) | 25 min by default, before the confirmation | left out | yes | The refund asks for the full number of the card. |
| payfa | could not be read: the site of the document did not answer | - | - | - | - | |
| payping | [Platform API, v3](https://docs.payping.ir/) | 10 min | 30 min, when the purchase had `isReversible` | not documented | yes | |
| paystar | [Internet gateway](https://docs.paystar.ir/docs/gateway/) | 10 min | not documented | not documented | yes | |
| pna | [Purchase, I.P.IT.012.00](https://pna.co.ir/Home/StaticPage/24), 1404/07/23 | 15 min; another page says 35 | 15 min; another page says 35 | not documented | yes | |
| poolam | [Internet gateway](https://polam.io/documents/ipg-mpg/), 2026-11-29 | - | not documented | only in the panel | - | A payment can be verified once. |
| rayanpay | an old copy, of other services than the ones the driver calls | - | - | - | - | The site of the company is gone. |
| refah | not found in public | - | - | - | - | |
| sadad | [Purchase guide 1.11](https://sadadpsp.ir/dargah-pardakht), 1401/06/07 | 15 min | not documented | not documented | - | |
| saman | [Guide of the SOAP service](https://sepidan.net/sites/default/files/content/gateways/saman-mp-specifications.pdf), 1395/12, a copy | 30 min | 30 min | not documented | - | |
| sep | [IPG 3.6](https://sep.ir/uploads/1/2026/May/11/IPG_Doc.zip), 1404/10 | 30 min | 50 min | not documented | - | |
| sepehr | [Token 3.0.0](https://sepehrpay.com/wp-content/uploads/2024/08/SepehrPay-Gateway-Manual-3.0.0-Token.pdf), 1399/10/15 | 30 min | 30 min, when it is enabled | not documented | - | |
| sepordeh | [Web service](https://sepordeh.com/webservice/) | - | not documented | not documented | yes | |
| shepa | [Rial gateway](https://shepa.com/doc/rial-gateway/), 2025-09-13 | 15 min | not documented | whole, when it is enabled | - | |
| sizpay | [REST service and result codes](https://www.sizpay.ir/docs/downloads) | 10 min | left out | not documented | - | The driver calls the second version of the services, whose reversal is not documented. |
| snapppay | behind a login | - | - | whole | yes | Its features were there before. |
| toman | [Escrow](https://docs.tomanpay.net/) | - | - | not documented | yes | |
| torobpay | the page of the document is empty | - | - | whole | yes | Its features were there before. |
| vandar | [Vandar API](https://docs.vandar.io/) | 20 min | not documented | part | yes | |
| vibe | not found in public | - | - | - | - | |
| zarinpal | [Documents](https://www.zarinpal.com/docs/) | not told in minutes | 30 min | whole, the same reversal | yes | The page of its GraphQL refund is empty. |
| zibal | [IPG](https://api.zibal.ir/static/helpdocs/ipg.json), 2026-12-12; [platform](https://api.zibal.ir/static/helpdocs/platform.json), 2026-12-14 | not told for the usual way | with the `tryReverse` setting, usually within an hour | part | yes | |

**asanpardakht**: `refund()` and `cancel()` call the services the driver called before. The document allows the reverse
service only for a payment that was not verified, and the cancel service within 3 hours, before the settlement:
`reverse()` uses the last one.

## Other gateways

| Driver | Document | Refund | Ask |
|---|---|---|---|
| cryptomus | [Merchant API](https://doc.cryptomus.com/merchant-api/) | whole, to an address you give | yes |
| nano | the driver reads a [node](../src/Drivers/Nano/README.md) | - | - |
| paypal | [Orders v2](https://developer.paypal.com/api/orders/v2/), [Payments v2](https://developer.paypal.com/api/payments/v2/) | part, within 180 days | yes |
| skrill | [Quick Checkout 10.5](https://www.skrill.com/fileadmin/content/pdf/Skrill_Quick_Checkout_Guide_v10.5.pdf), 2024-05; [Automated Payments Interface 3.3](https://www.skrill.com/fileadmin/content/pdf/Skrill_Automated_Payments_Interface_Guide.pdf), 2023 | part | yes |
| stripe | [Checkout Sessions](https://docs.stripe.com/api/checkout/sessions), [Refunds](https://docs.stripe.com/api/refunds) | part | yes |
| xendit | [Invoices](https://archive.developers.xendit.co/api-reference/), [Refunds v3](https://docs.xendit.co/apidocs/create-a-refund.md) | part, as the channel allows | yes |
| yekpay | [API](https://docs.yekpay.com/), 2024-09-26 | not documented | - |
