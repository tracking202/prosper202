# 3rd Party Integrations

Currently inside your Prosper202 Install, we support a number of 3rd party integrations available to you. Below are some of the integrations you will find:

## At a glance

| Integration | Direction | What the secret does | Secret | URLs to give the provider | Holds a sale in another currency |
| ----------- | --------- | -------------------- | ------ | ------------------------- | -------------------------------- |
| [ClickBank](#clickbank-sales-notification) | inbound | decrypts each notification | `cb_key` | INS URL (`tracking202/static/cb202.php`) |  |
| [Digistore24](#digistore24) | inbound | verifies the signature of each notification | `digistore24_passphrase` | IPN URL (`tracking202/static/digistore24.php`) | yes |
| [IPQualityScore](#ipqualityscore) | outbound | sent to the provider with each request | `ipqs_api_key` |  |  |
| [JVZoo](#jvzoo) | inbound | verifies the signature of each notification | `jvzoo_ipn_secret_key` | Affiliate IPN URL (`tracking202/static/jvzoo.php?role=affiliate`), Vendor JVZIPN URL (`tracking202/static/jvzoo.php?role=vendor`) |  |
| [PayKickstart](#paykickstart) | inbound | verifies the signature of each notification | `paykickstart_ipn_secret_keys` | IPN URL (`tracking202/static/paykickstart.php`) | yes |
| [Shopify](#shopify) | inbound | verifies the signature of each notification | `shopify_webhook_secret` | Webhook URL (`tracking202/static/shopify.php`) | yes |
| [Slack](#slack-integration) | outbound | the address each message is sent to | `user_slack_incoming_webhook` |  |  |
| [Stripe](#stripe) | inbound | verifies the signature of each notification | `stripe_webhook_secrets` | Webhook URL (`tracking202/static/stripe.php`) | yes |
| [Telegram](#telegram-integration) | outbound | sent to the provider with each request | `user_telegram_bot` |  |  |
| [Zaxaa](#zaxaa) | inbound | verifies the signature of each notification | `zaxaa_api_signature` | ZPN URL (`tracking202/static/zpn.php`) | yes |

Each secret is saved on **Account › API integrations**, with `p202 user prefs update <user_id>` or with `PUT /users/{id}/preferences`, under the name in the table, and is never shown back. A URL starts with your tracking domain; the page and `p202 system integrations` give it whole.

This table, the lists of integrations in the API and CLI docs and the Go CLI's own lists come from one class for each integration in `202-config/Integrations/Providers/`. To add one, add its class there, run `php scripts/generate-integrations.php`, and add its section below. An integration that notifies Prosper202 also needs its adapter (`Prosper202\PaymentNotification\ProviderAdapter`), its source in `ConversionSource`, and the served script its URL names.

The page opens with **Your connections**: whether each one works, its last event and its failures. Open one to test it, read its newest events or disconnect it. See [Connections](../features/connections.md).

## Direct Network Integration

Direct Network Integration allows you to quickly find and setup offers directly inside of Prosper202 without any manual work. You can review the section on Direct Network Integrations for more details about this. [Click here to go there now](10-direct-network-integrations-dni.md).

Each user's networks are their own: My Account › 3rd Party API Integrations lists the networks the signed-in user added, and no one else's. A network's API key is never shown once it is saved; the list says that a key is saved and, for a key of 12 characters or more, its last four characters. To change a network, choose Edit: leave New API key empty to keep the saved key, or paste a new one to replace it. Moving the integration to a different network needs that network's key.

The integrations' secrets are never shown back either: each card says **Saved, ends in** and the last four characters for one of 12 characters or more, **Saved** for a shorter one, and **Not saved** when there is none. To change one, open **Update**, paste the new value into its empty field and save; saving the field empty keeps the stored value as it is.

## Landing Page Optimizer

Once the Landing Page Optimizer is connected, its card no longer shows the site key on its own: it says **Saved, ends in** and the key's last four characters. Instead it gives the snippet to paste into your landing pages, ready made, with a **Copy** button:

```html
<script async src="https://…/b.js" data-site="p202_…"></script>
```

The snippet holds the site key, because the optimizer's script needs it to know which site a page belongs to, so treat it as you would the page itself. The install builds it from the pairing it made when you connected, as the optimizer's own Sites page does. If that pairing's webhook was deleted, the card says the snippet could not be built: copy it from **Sites** in the optimizer, or disconnect and connect again. `GET /users/{id}/preferences` answers only whether a site key is stored. What the snippet stores in a visitor's browser and sends to the optimizer is in [What to put in your privacy policy](../features/privacy-policy.md#maxx-the-landing-page-optimizer).

## IPQualityScore

With an IPQualityScore (IPQS) API key saved under **Account › API
integrations › IPQualityScore**, Prosper202 scores your clicks for fraud. The
redirect never waits for it: the cron job looks at each new click a minute or
a few after it arrives, asks IPQualityScore for the fraud score (0 to 100) of
the visitor's IP address, and filters a click scoring **90 or more**. A
filtered click is still recorded; it leaves "Real clicks" and shows under
"Filtered clicks", and `GET /clicks` (`p202 click get`) gives its
`filter_reason` as `fraud_score`. The reports, the Spy view and the API all
count it as filtered once its report row is rolled up again, which the same
run does. A click that has converted is never filtered, and one already
filtered for another reason keeps that reason.

**Visitors** and **Spy** show why each filtered click was filtered, the
**Show** select above the list lists only the clicks filtered for one
reason, and a click filtered for its score has a **Not fraud** button
(`p202 click not-fraud <id>`, `POST /clicks/{id}/not-fraud`). Choosing it counts
that click again, with your other clicks from the same address that were
filtered for their score (200 at a time), and puts the address on your click
filter list (**My Account › Personal Settings**) as *always count*: an
address on that list as always count is never sent to IPQualityScore. The
card says how many addresses were scored and how many clicks were filtered in
the last 24 hours.

What is sent, and what is not:

- **Only the visitor's IP address**, as Prosper202 stored it, with
  IPQualityScore's fixed lookup options. No user agent, referer, click id,
  keyword or anything else about the click.
- **Nothing while your privacy setting is "all"** (or the install's is): no
  click is sent or scored, and the redirector's "High fraud score" rule is
  skipped. A click whose address was stored masked (under "eu") is never
  sent or scored either: a masked address is no visitor's, and one score for
  it would filter a whole network's clicks.
- **Never a visitor from the EU, the EEA, the UK or Switzerland, nor one whose
  country is unknown.** The country is the one GeoIP recorded for the click;
  those clicks are not sent, not scored and stay as they were. There is no
  setting that changes this. Places GeoIP records under codes of their own
  count as Europe too: the EU's outermost regions (Réunion, Guadeloupe,
  Martinique, French Guiana, Mayotte, Saint Martin) and Åland, and, to stay
  on the safe side, Gibraltar, the Isle of Man, Jersey, Guernsey and Svalbard
  and Jan Mayen.
- Nothing is sent for an account without a key, and an address is looked up
  at most once a day per account: a repeat visitor uses the score already
  fetched, which saves your IPQS credits.

IPQualityScore is a company in the USA, and the addresses go there for fraud
prevention; name it in your own privacy policy as a processor of your
visitors' IP addresses ([sample wording](../features/privacy-policy.md#preventing-fraud)). Prosper202 keeps only the score of each address, for
24 hours, after which it is deleted, and why each click was filtered.
Deleting a user deletes the account's scores.

Up to 50 addresses are looked up a minute across the install, and a click is
scored within a day of its arrival or not at all. When a lookup fails (the key
is refused, the credits are spent, IPQualityScore cannot be reached), the
card says so with IPQualityScore's reason, and the account waits two
minutes, doubling up to 30, before trying again from the same click; saving a
corrected key takes effect at the next try.

## Clickbank Sales Notification

Clickbank doesn't support Postback or custom conversion pixels, so to get real-time reporting of sales you can setup our Clickbank Sales Notification integration.

**Video:** [Setting Up Prosper202 and Clickbank Instant Notification](https://www.youtube.com/watch?v=M6zo3XuExL0&feature=youtu.be)

Prosper202 takes ClickBank's Instant Notification Service (INS), version 6.0
or later (8.0 is current), and records each sale and rebill on the click that
sent the buyer; a refund or chargeback takes it back. Every Prosper202 account that sells or promotes through ClickBank sets
it up for itself, under **Account › API integrations › ClickBank**:

1. Make the campaign's offer URL your HopLink with `tid=[[subid]]` added, such
   as `https://affiliate.vendor.hop.clickbank.net/?tid=[[subid]]`. A tracker
   fills `[[subid]]` with the click id, and ClickBank sends it back as the
   order's first tracking code. An affiliate on version 8.0 can use
   `extclid=[[subid]]` instead: it is read when the order has no tracking
   code. For a subscription, set the campaign's **When a click converts more
   than once** (under Advanced) to **Add them up**: with **Keep the latest**,
   each rebill replaces the click's value rather than adding to it.
2. Save your ClickBank account's **secret key** on the page (ClickBank: up to
   16 capital letters and digits, under Vendor Settings › My Site › Advanced
   Tools). Each notification is encrypted with it, and the account whose key
   decrypts it is the one it records for. A key that two Prosper202 accounts
   store is refused (`409`), since it cannot say whose sale it is: keep it in
   the account it belongs to. A deleted account's key decrypts nothing, so it
   is no second account.
3. In ClickBank, paste the page's INS URL
   (`https://<your tracking domain>/tracking202/static/cb202.php`), choose
   version 8.0, and press **Test URL**: the test marks the key Verified on the
   page and posts to your Slack webhook, if you have one.

What each notification does, and the status ClickBank's INS log shows for it
(ClickBank sends a notification again every four hours, five times, until it
is answered with a 2xx):

| Notification | Prosper202 | Status |
| ------------ | ---------- | ------ |
| `SALE` | a conversion on the click, source `clickbank`, under its `receipt`, worth its `totalAccountAmount` (USD) | `200 recorded` |
| the same `SALE` again | nothing; a retry stating another amount is refused | `200 duplicate` / `409` |
| `BILL` (a subscription's rebill) | another conversion on the click, under its own `receipt` (the first payment's with `-0001`, `-0002` after it), worth its `totalAccountAmount` | `200 recorded` |
| `RFND`, `CGBK`, `INSF` (a refund, a chargeback, an eCheck the buyer's bank returned) | a reversal of the conversion under its `receipt`, by what its `totalAccountAmount` says the account lost (the whole of it when it states none or 0, or more than the payment recorded: the answer then names both amounts); a payment is reversed once | `200 reversed`, `404` when no such conversion is on the click |
| the same reversal again (ClickBank's retry of it) | nothing | `200 duplicate` |
| another reversal of a payment already reversed (a second refund, or a chargeback of a refunded payment), whatever amount it states | nothing: a payment is reversed once; the answer names the reversal on file and how much of the payment is still credited | `409` |
| `TEST`, and `TEST_SALE`, `TEST_BILL`, `TEST_RFND`, `CANCEL-TEST-REBILL`, `UNCANCEL-TEST-REBILL` | the key is marked Verified; nothing is recorded | `200 test` |
| `CANCEL-REBILL` and `UNCANCEL-REBILL` (a subscription cancelled, a cancellation undone), `SUBSCRIPTION-CHG`, `ABANDONED_ORDER`, `CUSTOMER_AUTH_FAILURE`, `CUSTOMER_EMAIL_UPDATE`, `CUSTOMER_UPDATE_CC_NOTIFICATION`, `PURCHASE_DETAILS_EMAIL_RESPONSE` | nothing: no money moves | `200 ignored` |
| a type ClickBank's INS article does not list | nothing | `400`, naming it |
| a sale, rebill or reversal with no tracking code and no `extclid` | nothing: no click to credit; the answer says the HopLink had no `tid=[[subid]]` or `extclid=[[subid]]` | `200 no_click` |
| a tracking code (or `extclid`) that is not a click of the account | nothing; the answer names the field, and the HopLink's `tid=[[subid]]` or `extclid=[[subid]]` that fills it | `404` |
| a notification no stored key decrypts | nothing | `403` |
| a key more than one account stores | nothing | `409` |
| an account that counts in a currency other than USD | the sale as ClickBank states it: its amounts are USD, Prosper202 does not convert them, and the answer says the amount stands unconverted | `200 recorded` |
| a malformed field (a tracking code such as `42.9`, an amount such as `1,000.00`, a `transactionTime` without its offset) | nothing | `400`, naming the field |
| a legacy notification (version 4.0 or earlier, signed with `cverify`) | nothing | `415`, saying to choose version 8.0 |
| a notification that arrives while the database's upgrade has not run | nothing | `503`, naming the upgrade |
| a notification that could not be recorded just now | nothing that a retry would double: a receipt is recorded once | `500` |

A sale is dated by its `transactionTime`, read with the offset it carries
(`2023-10-05T13:47:51-06:00`, or 7.0's `20231005T134751-0600`), so one
ClickBank sends again hours later still falls on the day it happened; without
one, it is dated when it arrives. A time before the click is dated at the
click, and one ahead of this server's clock at its arrival; the answer says
so.

Each notification is logged in the server's error log in one line: the
outcome, the type, the click, the receipt and the account, never a key or the
buyer's details.

## PayKickstart

For a **vendor** selling through PayKickstart: Prosper202 records each sale and
rebill of your product on the click that sent the buyer, and a refund reverses
the sale, from PayKickstart's product IPN. Under **Account › API integrations ›
PayKickstart**:

1. Make each campaign's offer URL its PayKickstart checkout link with
   `subid=[[subid]]` added, such as
   `https://app.paykickstart.com/checkout/123?subid=[[subid]]`. A tracker fills
   `[[subid]]` with the click id, and PayKickstart sends it back in the IPN as
   `custom_subid`. For a subscription, set the campaign's **When a click
   converts more than once** (under Advanced) to **Add them up**: with **Keep
   the latest**, each rebill replaces the click's value rather than adding to
   it.
2. In PayKickstart, paste the page's IPN URL
   (`https://<your tracking domain>/tracking202/static/paykickstart.php`) into
   the **IPN Integration** tab of each product.
3. Store the **IPN secret key** of each PayKickstart campaign on the page (every
   campaign has its own, in its settings). Prosper202 verifies each IPN's
   `hash` with the stored keys, and the account whose key verifies it is the
   one it records for (a deleted account's keys verify nothing); an IPN no
   stored key verifies is refused. The keys are
   never shown back: the page lists each by its last four characters (a key
   shorter than 12 characters by its place, Key 1, Key 2), and the API
   (`PUT /users/{id}/preferences`, `p202 user prefs update
   --paykickstart-ipn-secret-keys`) how many are stored.

What each IPN does, and what PayKickstart's IPN log shows for it:

| IPN | Prosper202 | Status |
| --- | ---------- | ------ |
| `sales` (a first payment or a rebill) | a conversion on the click, source `paykickstart`, under its `transaction_id`, worth its `amount` | `200 recorded` |
| the same `sales` again | nothing; a retry stating another amount is refused, and so is a sale whose refund is on file, naming the reversal to delete if the refund was undone | `200 duplicate` / `409` |
| `refund` | a reversal of the sale its `transaction_id` names, by its `amount` (the whole sale when it carries none or 0, or more than the sale recorded: the answer then names both amounts); a sale is reversed once | `200 reversed`, `404` when no such sale is on the click |
| a `refund` of a sale already reversed | nothing. The same refund sent again (the same `transaction_time`; PayKickstart's retry repeats it, whatever else it renders again) is a duplicate. Another refund, at another `transaction_time`, is refused naming the reversal on file, even when it takes back the same amount: a refund carries no id of its own, and a second partial refund is never answered as the first. One at the same time that takes back another amount is refused naming both: a full refund after a partial one says how much is still credited. Two refunds with the same `transaction_time` (or none) and the same amount cannot be told apart and read as one. Once that reversal is deleted, a later refund (another time, or another amount) reverses the sale again; the deleted one's own refund, sent again, changes nothing | `200 duplicate` / `409` |
| test mode (`mode=test`) | nothing | `200 test` |
| `subscription-payment` and every other event | nothing (`sales` already counts every payment) | `200 ignored` |
| a sale or refund with no `custom_subid` (the checkout link carried no `subid=[[subid]]`) | nothing: no click to credit; the answer names both | `200 no_click` |
| a `custom_subid` that is not a click of the account | nothing; the answer names `custom_subid`, and the checkout link's `subid=[[subid]]` that fills it | `404` |
| a hash no stored key verifies | nothing | `403` |
| a malformed field (an amount such as `1,000`, `custom_subid=[[subid]]`, a `transaction_time` that is not a Unix time) | nothing | `400`, naming the field |
| an IPN that arrives while the database's upgrade has not run | nothing | `503`, naming the upgrade |
| an IPN that could not be recorded, or held for its currency, just now | nothing that a retry would double: a transaction id is recorded once, and held once | `500` |

A sale or refund is dated by its `transaction_time`, so one PayKickstart sends
again days later still falls on the day it happened; without one, it is
dated when it arrives. A time before the click (for a refund, before its
sale) is dated at the click (the sale), and one ahead of this server's
clock at its arrival; the answer says so. Reports by click day (`p202
report`) are unchanged by this: they count a conversion on its click's day.

Each IPN is logged in the server's error log in one line: the outcome, the
event, the click, the transaction and the account, never a key or the
buyer's details. Use an `https://` IPN URL: PayKickstart's signature covers the
values of an IPN but not which field each one is in, so whoever holds a signed
IPN can move its values between fields.

For an **affiliate** promoting PayKickstart products: PayKickstart's Affiliate
IPN cannot update conversions. It carries no click (PayKickstart allows no
custom variables in it, and the `tid` on your affiliate link shows only in
your PayKickstart account) and it is not signed. Leave the IPN URL out of the
Affiliate IPN setting; if you have it there, Prosper202 answers it `415`,
saying so.

## JVZoo

Prosper202 records each JVZoo sale and rebill on the click that sent the
buyer, and a refund or chargeback takes it back, from JVZoo's JVZIPN. It works
for an affiliate promoting a JVZoo product and for a vendor selling one; the
two have their own URL under **Account › API integrations › JVZoo**, because
the click comes from a different field for each.

For an **affiliate**:

1. Make the campaign's offer URL your JVZoo affiliate link with
   `?tid=[[subid]]` added, such as
   `https://www.jvzoo.com/c/12345/67890/?tid=[[subid]]`. A tracker fills
   `[[subid]]` with the click id, and JVZoo sends the tid back in the
   notification as `caffitid`.
2. In JVZoo, under **Affiliates › Approved Products**, open the product's
   **Integrations** and paste the page's **Affiliate IPN URL**
   (`https://<your tracking domain>/tracking202/static/jvzoo.php?role=affiliate`)
   into **Affiliate IPN**.
   The URL 1.9.56 showed, with no `?role=`, is read the same way, so an
   Affiliate IPN set before the upgrade keeps recording.

A **vendor** whose product still posts to the URL 1.9.56 showed: a
notification there that names no affiliate (no `caffitid` and no
`ctransaffiliate`) can only be the vendor's, so it is read as one and recorded
on the `subid` in `cvendthru`, and the answer says so. A sale an affiliate
referred is read there as the account chose (an affiliate's unless you choose
vendor). The JVZoo card counts what that URL received in the last 30 days and,
when it looks like a vendor's, offers one button that reads it as a vendor's.

For a **vendor**:

1. Make the campaign's offer URL your product's JVZoo buy link with
   `?subid=[[subid]]` added at its end, and send buyers to it through the
   tracker (or a landing page's outbound link). JVZoo sends the buy link's
   variables back in the notification as `cvendthru`, and `subid` is the click.
2. In JVZoo, edit the product and, under **Advanced Settings**, choose
   **JVZIPN v1** and paste the page's **Vendor JVZIPN URL**
   (`https://<your tracking domain>/tracking202/static/jvzoo.php?role=vendor`)
   as its JVZIPN URL. Not the v2 URL: JVZIPN v2's `cverify` covers five fields
   and neither the amount nor the tid, so Prosper202 answers it `415`.

Either way, store your **JVZIPN secret key** on the page (JVZoo shows it under
**My Account › Account Details › Seller Settings**; one JVZoo account has one,
for both roles). Prosper202 checks each notification's `cverify` with the
stored keys, and the account whose key verifies it is the one it records for
(a deleted account's key verifies nothing). The vendor URL never reads `caffitid`, which is whatever tid an affiliate
chose, and the affiliate URL never reads `cvendthru`, which is the vendor's.
For a subscription, set the campaign's **When a click converts more than
once** (under Advanced) to **Add them up**, so each rebill adds to the sale.

What each notification does, and the status JVZoo sees (anything but `200`
is sent again every hour for 72 hours):

| `ctransaction` | Prosper202 | Status |
| -------------- | ---------- | ------ |
| `SALE`, `BILL` (a rebill, under its own receipt) | a conversion on the click, source `jvzoo`, under its `ctransreceipt`, worth its `ctransamount` (what JVZoo pays you: an affiliate's commission, a vendor's share) | `200 recorded` |
| the same `SALE` again | nothing; one stating another amount is refused | `200 duplicate` / `409` |
| `RFND`, `CGBK`, `INSF` (an eCheck chargeback) | a reversal of the whole sale its `ctransreceipt` names (JVZoo refunds a payment whole); a sale is reversed once, so a chargeback after a refund changes nothing | `200 reversed` / `200 duplicate`, `404` when no such sale is on the click |
| a `SALE` again after its refund (JVZoo's way of undoing a refund) | nothing: the answer names the reversal; delete it (`p202 conversion delete <id>`) to count the sale again. A refund sent after that reverses the sale again; the first refund sent again unchanged is a retry and changes nothing | `409` |
| `CANCEL-REBILL`, `UNCANCEL-REBILL` | nothing | `200 ignored` |
| `TEST` | nothing | `200 test` |
| a notification with no click (no `caffitid` on the affiliate URL, a tid that is not a click id, no `subid` in `cvendthru` on the vendor URL) | nothing; the answer names the field the URL reads and the link's `?tid=[[subid]]` or `?subid=[[subid]]` that fills it | `200 no_click` |
| a click that is not one of the account's | nothing; the answer names the field it came in | `404` |
| a `cverify` no stored key verifies | nothing | `403` |
| a malformed field (a `ctranstime` that is not a Unix time among them), a field JVZIPN v1 does not post, a `?role=` that is neither `affiliate` nor `vendor` | nothing | `400`, naming it |
| a notification that arrives while the database's upgrade has not run | nothing | `503`, naming the upgrade |

A few things JVZoo's documentation leaves to the receiver:

- **Amounts.** JVZoo's field table calls `ctransamount` pennies
  (`1000` = $10.00) while its sample and its notifications state dollars
  (`10.00`). Prosper202 reads a decimal such as `47.00` as dollars and refuses
  a whole number such as `1000`, rather than guess which it is. JVZIPN states
  no currency: the amount is recorded in the account's.
- **Dates.** JVZoo resends an unanswered notification every hour for 72 hours,
  so a conversion or reversal is dated by `ctranstime`, when the payment or
  refund happened, not when the notification arrived. A time before the click
  is held to the click, one before the sale a refund takes back to the sale,
  and one ahead of this server's clock to its arrival; the answer says so.
- **Tests.** JVZoo marks no notification as a test. A test purchase (Test
  Purchase Mode) is a real sale at a test price and is recorded; refund it in
  JVZoo and the refund reverses it.
- **The signature.** `cverify` is 8 hex digits (32 bits) and covers the values
  but not the field names, so Prosper202 takes only the fields JVZIPN v1
  documents. Use an `https://` URL, so that no one between JVZoo and the
  install can read a signed notification.

Each notification is logged in the server's error log in one line: the
outcome, the type, the click, the receipt and the account, never the key or
the buyer's details.

### JVZoo's affiliate server-to-server postback

An affiliate can use JVZoo's server-to-server (S2S) postback instead of the
Affiliate IPN. One URL covers every product you promote, where the Affiliate
IPN is set product by product.

**Use one of the two for a product, not both.** A sale both report is counted
once only when both give it the same transaction id, and JVZoo's help pages do
not say that the postback's `{transaction_id}` is JVZIPN's `ctransreceipt`. If
they differ, the sale is recorded twice.

| | Affiliate IPN (JVZIPN) | S2S postback |
| --- | --- | --- |
| Set in JVZoo | on each product | once, for all products or the ones you choose |
| Shown to be JVZoo's by | a signature made with your JVZIPN secret key | the token in the URL; JVZoo documents no signature |
| Refunds | refunds and chargebacks | refunds, but none for CPA campaigns |

1. Make the campaign's offer URL your JVZoo affiliate link with
   `?tid=[[subid]]` added, as for the Affiliate IPN.
2. In JVZoo, open **My Account › Account Details › Affiliate Settings ›
   Manage S2S Postbacks** and choose **Add New Postback**.
3. Set **Type** to **Purchase**. *Initiated* fires when a visitor opens the
   checkout, and each would be recorded as a sale.
4. Paste the **Affiliate postback URL** from **Account › API integrations ›
   JVZoo** (under *Use JVZoo's server-to-server postback instead*):
   `https://<your tracking domain>/tracking202/static/gpb.php?amount={affiliate_amount}&subid={tid}&txid={transaction_id}&status={transaction_type}&p202_token=<your token>`.
   Leave **Exclude refunded transactions** off, and set it to **Active**.

`{transaction_type}` is `SALE` or `RFND`. A sale is recorded at your
commission, in the campaign's currency, under JVZoo's transaction id, and a
repeat of it changes nothing. `status=RFND` takes back the sale with that
transaction id, once: the amount sent, or the whole sale when the amount is
empty or 0. One that names no sale on the click is answered `404` and shows as
*Failed* in JVZoo's postback log.

An account that accepts **signed postbacks only** refuses this URL, since JVZoo
documents no way to sign it: use the Affiliate IPN there.

## A sale in another currency than the account's

Some payment platforms state each amount's currency ([the table](#at-a-glance)
says which), and Prosper202 does not convert amounts: a notification in another currency than the
account's records nothing. It is not lost: Prosper202 holds what it read of
it (the transaction, the amount and currency, the click and the time; never
the body, a secret or the buyer), and its answer and its line on Setup ›
Inbound Log name both currencies and the setting to change, Account ›
Personal Settings › Account currency.

The integration's card on Account › API integrations shows how many are held
and in which currency. Once the account counts in that currency, the card
offers **Record them**: each held notification goes through the same checks
as one arriving now, for your account only, in the order it arrived, dated
when it happened. Pressing twice records each once; one the checks refuse
as they would refuse it arriving now (its click was deleted since, say) is
held no longer, and the page says why.
`GET /system/integrations` reports the same counts as `held_notifications`,
and `POST /system/integrations/record-held` (`p202 system integrations
record-held shopify`) is the same button.
A notification is held for 90 days, and only in a currency an account can
count in; a refund is recorded after the sale it takes back, and waits while
that sale is still held in the refund's currency. One the database could not
hold just then is answered `500`, as any other failure is, so that it can be
sent again: it is held once however often it arrives. A refund that arrives while its sale is held is held
with it, also when the account already counts in that currency and the sale has
not been recorded yet, or when the refund names no click (a Shopify refund of
an amount alone): the held sale says which click. One in another currency than
its held sale's is refused and not held, since the two would never net; a
Shopify one is then listed on Setup › Inbound Log to settle by hand. ClickBank
is different: its amounts are always USD and are recorded as stated.

## Shopify

Prosper202 records each Shopify order on the click that sent the buyer, at the
order's `total_price`, and a refund takes back what it returned, from Shopify's
webhooks. Under **Account › API integrations › Shopify**:

1. On your store, add the click id to the cart as the line item property
   `t202subid` (or `_t202subid`, which checkout hides), filled from the
   tracker's `[[subid]]`. Prosper202 reads it from the first line item that
   carries it, as paid 1.9.56 did. The page gives a theme snippet that does
   this: end the URL your tracker sends buyers to with
   `?t202subid=[[subid]]`, and paste the snippet into `theme.liquid` just
   before `</body>` (Online Store › Themes › Edit code). It keeps the click
   id in the buyer's browser for 30 days and adds it to every add-to-cart
   form as `_t202subid`. It works with themes that add to the cart through
   the product form, as Shopify's own themes do.
2. In Shopify, under **Settings › Notifications › Webhooks**, create a JSON
   webhooks for **Order payment**, **Refund create**, and **Transaction creation**
   (`order_transactions/create`), all to the
   page's Webhook URL
   (`https://<your tracking domain>/tracking202/static/shopify.php`). Webhooks
   already pointed at the global postback (`tracking202/static/gpb.php`) by a
   paid 1.9.56 install keep working: a request carrying Shopify's headers is
   handed to the same code.
3. Store the secret Shopify shows under the webhooks list ("Your webhooks will
   be signed with …"), or a custom app's client secret, on the page. Each
   webhook's `X-Shopify-Hmac-Sha256` is checked against it, and the account
   whose secret verifies it is the one it records for. A webhook no stored
   secret verifies, or one that arrives before any secret is stored, is
   refused (`403`) and logged with the reason; nothing is recorded.

An order counts once, under its order id. Order creation records only an order
already paid when it is placed (not a bank transfer, cash on delivery or a held
card), so subscribe to Order payment. A test order and other topics are
acknowledged and record nothing. A refund reverses the order on the click it
was recorded on, whichever item it refunds, or, when the order is not on file,
on the click of a refunded line item; one that returns no money (a restock)
records nothing. A refund that names no click and whose order is not on file
records nothing. Multiple partial refunds are recorded once each, capped at
the remaining sale amount. A refund with pending transactions is saved until
all of them settle and its order is recorded. Transaction creation reports the
terminal transaction statuses; without that subscription, a pending refund
is never settled by itself. A pending
refund whose transaction details disagree with what Shopify sent before is
refused once, on its own, with the reason in the Inbound Log; the order's other
refunds are still recorded. A refund refused this way is not tried again and
its amount stays counted in the sale, so check it in Shopify.

**Setup › Inbound Log** lists every refund that is not recorded while its
order's sale is, above the log: the ones still waiting for a transaction to
settle, with how long each has waited, and the ones refused for good, with
the reason. A refund that has waited more than a day is flagged, and the
page says so when the Transaction creation webhook has never arrived. Check
the refund in Shopify, then **Record refund** with what it returned, in your
account's currency: it is taken from the order's sale, at most what is left
of it, so an order that already has a refund can take another. An order
recorded on more than one click asks which click the refund takes back from.
Prosper202 does not convert money: a refund Shopify states in another
currency than your account's is listed with its own figure and currency,
and its amount box is left empty for what it returned in your currency.
**Close** removes a refund from the list with nothing recorded (no money
went back), and it stays closed if Shopify sends the refund again. A refund recorded there is not recorded again if Shopify settles
it later. Recording or closing needs a role with access to the Update
section beside Setup, or to Account › API Integrations: the person who runs
the Shopify connection sees, records and closes these refunds from the
card's link even without the Setup section, and is shown only them, not
the rest of the log. The same list and actions are `GET /conversions/shopify-refunds`
and its `record` and `close` routes in the API, and `p202 conversion
shopify-refunds` in the CLI. The amount offered is what the refund returns
as far as is known, less any transaction Shopify reported as failed.

The Shopify card says whether webhooks are arriving: the last one and when,
the last order recorded, and how many refunds are left to settle. When a
Shopify webhook arrives that no saved secret verifies, the card says so. It
may be from your store or from another store pointed at this install: if
your orders are not arriving, the saved secret is not the one Shopify signs
with. An account that stores a Shopify secret sees those webhooks in the
Inbound Log as account "—", without their fields.
Early development installations already marked 1.9.80 may need the new refund
tables: open `202-config/upgrade.php` and run the repair before enabling the
Transaction creation webhook.

A webhook that verifies but cannot be recorded (a cart value that is not a
click id, a click of another account, an order in a currency other than the
account's, or a changed total) is logged with the reason and
answered `200` with the outcome in the body: Shopify retries any other answer
and removes a subscription made through its API after 8 failures in a row,
which would lose every later order. A refund naming a click whose order is not
recorded is answered `404` for an hour after the refund, so Shopify's retry
reverses it if the order arrives late, and `200` after that (an order placed
before the secret was stored never arrives). An unverified webhook is answered
`403`. The server log names the status each webhook was answered with.

## Zaxaa

Prosper202 records Zaxaa sales from Zaxaa Payment Notifications (ZPN).

1. In Zaxaa, open **Settings › Account Settings** and click **Show API Signature**. Paste it into **Account › API integrations › Zaxaa** in Prosper202 and save.
2. Copy the **ZPN URL** from that card (`https://your-tracker/tracking202/static/zpn.php`). In Zaxaa, edit your front-end product, set **Third Party Script Integration** to **Yes** and paste the URL into **Notification Handler URL** (one for each price variant you use). Use the `https://` form of the ZPN URL.
3. Send buyers to the Zaxaa order link through a Prosper202 tracker with `?custom=[[subid]]` on it, so the click id comes back in the notification.

A notification is accepted only when its `hash_key` verifies with your saved API signature. `SALE` and `FIRST_BILL` record a conversion at `trans_amount` under the Zaxaa receipt number, `REBILL` records another, `REFUND` reverses the sale its receipt names, and `CANCELED` and test-mode notifications record nothing.

## Stripe

For a **seller** taking payments with Stripe: Prosper202 records each one-time
payment and each subscription payment on the click that sent the buyer, and a
refund or a lost dispute takes it back, from Stripe's webhooks. It works with
Payment Links, the buy button, the pricing table and Checkout sessions your own
code makes. Under **Account › API integrations › Stripe**:

1. Make the campaign's offer URL your Payment Link with
   `client_reference_id=p202_[[subid]]` added, such as
   `https://buy.stripe.com/abc123?client_reference_id=p202_[[subid]]`. A
   tracker fills `[[subid]]` with the click id. Keep the `p202_`: a reference
   without it is taken for one of your own and names no click. For a
   subscription, set the campaign's **When a click converts more than once**
   (under Advanced) to **Add them up**: with **Keep the latest**, each renewal
   replaces the click's value rather than adding to it.
2. In Stripe, open **Workbench › Webhooks** and create an event destination for
   your account with the **Snapshot** payload style, of the type **Webhook
   endpoint**, with the page's webhook URL
   (`https://<your tracking domain>/tracking202/static/stripe.php`). Send these
   events:
   - `checkout.session.completed` and `checkout.session.async_payment_succeeded`
   - `invoice.paid` and `invoice_payment.paid`, for subscriptions
   - `refund.created`, `refund.updated` and `refund.failed`
   - `charge.dispute.funds_withdrawn` and `charge.dispute.funds_reinstated`
   - `payment_intent.succeeded`, only if your own code makes payments (below)
3. Reveal the endpoint's **signing secret** (it starts with `whsec_`) and store
   it on the page. Every endpoint has its own, and a sandbox's is another than
   the live one's: to use several, paste them all, with a space between them.
   What you save replaces every secret stored before. Prosper202 verifies each
   webhook's `Stripe-Signature` with them, and the account whose secret verifies
   it is the one it records for.

**On your own page or in your own code.** A buy button or pricing table takes
the reference in its `client-reference-id` attribute: `p202_` and the click id,
which your landing page has as `t202subid`. Code that makes a Checkout session
can set `client_reference_id` the same way, or put the click id in
`metadata[t202subid]`. Code that makes the payment itself puts it in the
PaymentIntent's `metadata[t202subid]`, or for a subscription in the
subscription's.

What each event does, and what Stripe shows as the answer:

| Event | Prosper202 | Status |
| ----- | ---------- | ------ |
| `checkout.session.completed`, paid once | a conversion on the click, source `stripe`, under the payment's id (`pi_…`), worth `amount_total` | `200 recorded` |
| `checkout.session.completed` for a subscription | a conversion under its first invoice's id (`in_…`). The click is kept for the renewals, also when a free trial means nothing is paid yet | `200 recorded` / `200 ignored` |
| `checkout.session.completed` not paid yet (a bank debit) | nothing; `checkout.session.async_payment_succeeded` records it when the money comes | `200 ignored` |
| `invoice.paid` for a subscription | a conversion under the invoice's id, worth `amount_paid`: the first payment, unless the checkout already recorded it, or a renewal | `200 recorded` / `200 duplicate` |
| `invoice.paid` for a subscription whose checkout named no click | nothing: no click to credit | `200 no_click` |
| `payment_intent.succeeded` with `metadata[t202subid]` | a conversion under the payment's id | `200 recorded` |
| a refund that succeeded | a reversal of the payment's sale by the refund's amount. Several partial refunds each count | `200 reversed` |
| a refund that is still pending | nothing until it succeeds | `200 ignored` |
| a refund that failed, or was canceled | its reversal is taken off, so the sale counts again | `200 restored` |
| `charge.dispute.funds_withdrawn` | a reversal of the payment's sale by the disputed amount | `200 reversed` |
| `charge.dispute.funds_reinstated` (you won) | its reversal is taken off, so the sale counts again | `200 restored` |
| a refund or dispute of a payment that is not on file | nothing. In its first hour Stripe is asked to send it again, since the sale's own webhook may still be on its way | `404`, then `200 no_click` |
| an event from a sandbox or test mode | nothing | `200 test` |
| every other event | nothing | `200 ignored` |
| a reference such as `p202_abc`, or a click that is not the account's | nothing; the answer and Setup › Inbound Log say why | `200` |
| a signature no stored secret verifies, or one made over 5 minutes ago | nothing | `403` |
| a webhook that arrives while the database's upgrade has not run | nothing | `503`, naming the upgrade |
| a webhook that could not be recorded just now | nothing that a retry would double | `500` |

Stripe sends anything but a `200` again for three days, so a webhook Prosper202
refuses for good is answered `200`; the answer's text and Setup › Inbound Log
still call it refused.

Amounts are what the buyer paid, tax and shipping included and Stripe's fee not
taken off, in the currency they paid in. A payment is dated when it happened,
not when its webhook came. Only the event's type and id are kept of a webhook
in Setup › Inbound Log, never the buyer's details.

A subscription started before you set this up has no click on file, so its
renewals are not recorded.

## Digistore24

For a **vendor** selling through Digistore24: Prosper202 records each payment on
the click that sent the buyer, and a refund or chargeback takes it back, from
Digistore24's generic IPN. Under **Account › API integrations › Digistore24**:

1. Make the campaign's offer URL your order form link with `custom=[[subid]]`
   added, such as `https://www.digistore24.com/product/12345?custom=[[subid]]`.
   A tracker fills `[[subid]]` with the click id, and Digistore24 sends it back
   as `custom`. For a subscription or instalments, set the campaign's **When a
   click converts more than once** (under Advanced) to **Add them up**.
2. Make up a passphrase of at least 8 letters and digits and store it on the
   page.
3. In Digistore24, open **Settings › Integrations (IPN)** and add a connection
   of the type **Generic** with the page's IPN URL
   (`https://<your tracking domain>/tracking202/static/digistore24.php`) and the
   same **SHA passphrase**, for the events payment, refund and chargeback. Its
   connection test should answer `OK`.

What each notification does. Digistore24 reads the answer's text: `OK` ends the
delivery, and it sends one answered with anything else again for ten days.

| Notification | Prosper202 | Answer |
| ------------ | ---------- | ------ |
| `on_payment` | a conversion on the click, source `digistore24`, under its `transaction_id`, worth its `transaction_amount`; a later payment of the same order is a rebill | `OK` |
| the same payment again | nothing | `OK` |
| `on_refund`, `on_chargeback` | a reversal of the payment it names, by its amount | `OK` |
| a refund of a payment that is not on file | nothing | `OK` |
| the connection test, or an order in test mode | nothing | `OK` |
| every other event | nothing | `OK` |
| a payment with no `custom`, or one that is not a click of the account | nothing | `OK` |
| a signature your passphrase does not verify | nothing | `403`, saying so |
| one that arrives while the database's upgrade has not run | nothing | `503`, naming the upgrade |
| one that could not be recorded just now | nothing that a retry would double | `500` |

`OK` for a payment that was not recorded only stops the retries: Setup › Inbound
Log lists it as refused, with the reason.

Amounts are what the buyer paid, VAT included, not your share after Digistore24
and affiliates took theirs. Digistore24 does not say which time zone its times
are in, so a payment is dated when its notification arrives. An order with
several products sends one notification for each, and each is a conversion of its
own.

## Slack Integration

If you love using Slack and use it often as part of your workflow, then you might want to integrate Prosper into Slack. Our team uses Slack and we thought what could we do to help improve the process. By integrating Prosper202 into Slack, it will enable you to know exactly what every team member does in Prosper202 as soon as it happens? These notifications could then trigger a meaningful conversation.

Imagine this scenario, you get a notification on your phone alerting you that John just increased the payout settings on one of your top campaigns. This is going to affect your profitability and ability to scale in a good way. You ping John via Slack and find out the advertiser loves your traffic and can pay you more per lead. Jane, the campaign optimizer, immediately knows that she can start test bidding more aggressively to scale even faster. Before you even finish typing, you see a message from her stating that she's ramping up bids.

All this happens in a matter of minutes, and because everyone is on the same page, your team is in sync and working efficiently like a well tuned race car. This is just one example of what's possible once you setup your Slack integration in Prosper202. We've instrumented it to send meaningful notification for almost all actions that happen inside of Prosper202 Pro.

Another example is a feature that will help you to sleep soundly is the new intrusion detection alerts. We've always kept a log of the last 50 successful and non-successful login attempts into your Prosper202 account. But with our new integration with Slack, you also get real-time alerts when someone tries to login to your Prosper202 account unsuccessfully. You can then take immediate action to lock the user out. We are exploring providing a way to immediately block the user right from your Phone.

**Slack Integration Setup**

Step 1: At the bottom of the Slack integrations page, select the incoming webhooks option and click add
![incomingwebhook1.png](../images/3rd-party-integrations-1.png)
Step 2: Copy the generated Webhook URL
![incomingwebhook2.png](../images/3rd-party-integrations-2.png)
Step 3: Go to the My Account menu in Prosper202 Pro and select 3rd Party API Integrations
![incomingwebhook3.png](../images/3rd-party-integrations-3.png)
Step 4: Paste the webhook URL here and save (once saved, the page shows only its last four characters; to change it, paste a new one)
![incomingwebhook4.png](../images/3rd-party-integrations-4.png)
Step 5: There is no step 5. Start receiving real time Prosper202 Pro notifications sent to your Slack
![slacknotifications.jpg](../images/3rd-party-integrations-5.jpg)

Notices are queued and sent by the minute's cron job, so a page never waits on Slack. On PHP-FPM or LiteSpeed the page sends them itself once it has answered; on Apache's mod_php they wait for the cron job. A notice Slack does not answer, or answers with an error, is tried again for about three days; one Slack refuses (a removed or revoked webhook) fails at once. Setup › Outbound Log lists every notice of the last 30 days, by name and without its text, with why it failed and a button to send a failed one again. A notice goes to the webhook saved when it is sent, so a webhook you change or remove applies to notices still waiting.

## Telegram Integration

Every notification and alert Slack gets can go to a Telegram chat, group or channel too: changes to your set-up and who made them, failed sign-ins, proposed changes and [money-loss alerts](../features/money-loss-alerts.md). You can use Telegram, Slack or both. The messages come from a bot of your own, so no other service sees them.

1. In Telegram, open [@BotFather](https://t.me/BotFather), send `/newbot`, and answer its two questions. It gives you the bot's token.
2. Open your new bot and press **Start**. To use a group, add the bot to it instead. To use a channel, add the bot to it as an administrator that may post.
3. In Prosper202, open Account › API integrations › Telegram, paste the token and press **Connect**. Leave Chat ID empty: Prosper202 finds the chat the bot was started in or added to within the last day. For a public channel enter its `@name`.

Prosper202 sends a test message to the chat first and saves the bot only when Telegram takes it. If the bot is in several chats, the page lists them with their IDs: paste the token again with the ID of the one to use. A bot that already answers messages in another program cannot list its chats, so enter the chat ID yourself.

The token is stored encrypted and never shown again. **remove** on the card stops everything sent to Telegram. If the token leaks, send `/revoke` to @BotFather and connect the new one.

With the API or the CLI, give the token and the chat ID together, with a space between: `p202 user prefs update <id> --user-telegram-bot "<token> <chat ID>"`. No test message is sent then; `p202 integration test telegram` sends one.

Notices are queued and tried again as [Slack's are](#slack-integration), and Setup › Outbound Log lists them the same way. One Telegram refuses (the bot was blocked, removed from the group, or its token revoked) fails at once, and the log says which. When a group becomes a supergroup its ID changes, and notices follow it. In a chat that hears from more than one install, each message ends with the name of the one it came from.
