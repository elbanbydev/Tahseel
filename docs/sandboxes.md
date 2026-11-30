# Testing against the real sandboxes

The mock in `mock/gateway.php` proves the drivers agree with each other. Only a provider's own sandbox proves they agree with the provider. This page records what each provider publishes about test accounts, checked against their own documentation in November 2026, and what is still unverified.

## Can you get a test account, and what does it cost

| Gateway | Test account | Cost | Test host | What you need first |
| --- | --- | --- | --- | --- |
| Paymob | Free signup at [eg.dashboard.paymob.com](https://eg.dashboard.paymob.com/). Test and live are a mode toggle in the same dashboard; keys and integration IDs are mode-specific | Free | Same host as live, `https://accept.paymob.com`. The mode travels in the key: `sk_test_` / `pk_test_` | An account and a test integration ID |
| Kashier | Self-serve. Every new account starts as a **Test** account, and Kashier says you can test features before you are onboarded and activated | Free | `https://test-api.kashier.io` and `https://test-fep.kashier.io` | A signup, nothing else |
| Fawry | No self-serve API signup found. Fawry publishes a staging merchant code in its own Postman collection, but not the staging secure key | Needs a merchant account | `https://atfawry.fawrystaging.com` | A Fawry merchant account or a contact who can issue staging credentials |
| Geidea | The docs offer "create a test account", while the test-cards page says to ask your Geidea contact for a test merchant public key. Both statements are on Geidea's site | Free signup offered | No separate test host is documented; the Egypt endpoint is `https://api.merchant.geidea.net`, so treat the key as the mode switch | A test merchant public key and API password |

Practical reading: **Kashier is the only one a developer can test end to end today with nothing but an email address.** Paymob is next, assuming the free signup gives test mode before activation (see the open questions below). Fawry and Geidea both route you through a human.

## Pointing Tahseel at a sandbox

```dotenv
# Paymob: same host, test keys
PAYMOB_BASE_URL=https://accept.paymob.com
PAYMOB_SECRET_KEY=sk_test_...
PAYMOB_PUBLIC_KEY=pk_test_...
PAYMOB_HMAC_SECRET=...

# Kashier: test hosts
KASHIER_BASE_URL=https://test-api.kashier.io
KASHIER_OPERATION_BASE_URL=https://test-fep.kashier.io
KASHIER_SECRET_KEY=ksk_test_...
KASHIER_PAYMENT_API_KEY=...
KASHIER_MERCHANT_ID=MID-...

# Fawry: staging host
FAWRY_BASE_URL=https://atfawry.fawrystaging.com
FAWRY_MERCHANT_CODE=...
FAWRY_SECURE_KEY=...

# Geidea: same host, test merchant key
GEIDEA_BASE_URL=https://api.merchant.geidea.net
GEIDEA_PUBLIC_KEY=...
GEIDEA_API_PASSWORD=...
```

The webhook route is the same in every mode. A sandbox needs a public URL for the callback: a tunnel to your local app is enough.

## Test data each provider publishes

### Paymob

| Kind | Value |
| --- | --- |
| Mastercard | `5123456789012346`, exp `01/39`, CVV `123` |
| Mastercard | `5123450000000008`, exp `01/39`, CVV `123` |
| Visa | `4111111111111111`, exp `01/39`, CVV `123` |
| Wallet | `01010101010`, MPIN `123456`, OTP `123456` |

### Kashier

Cards: `5111111111111118`, `5123456789012346`, `5123450000000008` (3-D Secure enrolled), `4012000033330026`, `4508750015741019` (3-D Secure enrolled).

The CVV and the expiry date choose the outcome in test mode. The expiry is matched literally, not read as a date:

| Expiry | Result |
| --- | --- |
| `06/25` | `APPROVED` |
| `05/25` | `DECLINED` |
| `04/27` | `EXPIRED_CARD` |
| `08/28` | `TIMED_OUT` |
| `01/37` | `ACQUIRER_SYSTEM_ERROR` |
| `02/37` | `UNSPECIFIED_FAILURE` |
| `05/37` | `UNKNOWN` |

CVV: `100` match, `101` not processed, `102` no match. Wallets: `01010101010` for Vodafone Cash, `01001001001` for any other wallet.

### Fawry

Staging accepts only these cards:

| Card | Number | CVV | Expiry | Result |
| --- | --- | --- | --- | --- |
| Visa | `4508 7500 1574 1019` | `100` | `01/39` | success |
| Mastercard | `5123 4500 0000 0008` | `100` | `01/39` | success |
| Yellow Card | `5078 0867 0005 3445` | `100` | `01/39` | success, OTP `123456` |
| Yellow Card | `5078 0967 0005 3444` | `100` | `01/39` | rejected by the provider, OTP `123456` |

### Geidea

Cards: `5123450000000008` and `5555555555554444` (3-D Secure challenge), `5123456789012346` (frictionless), `4440000009900010` and `4440000042200014` (Visa), `5588480000000003` (Mada), `340000099900051` (Amex). Expiry `01/39` or `01/35` succeeds; `05/39` is declined, `04/27` expired, `08/28` provider timeout, `02/37` unspecified failure, `05/37` unknown. CVV `100` matches, `101` not processed, `102` no match.

## What this page does not establish

- Nothing here was run against a live sandbox. There is no account behind it; the values are what each provider publishes, quoted with the sources below.
- No provider's real server has been seen answering these drivers. The signatures, field orders and endpoint shapes in this package come from documentation and public API explorers. A sandbox run is the only thing that turns that into proof.
- Paymob's free signup was not exercised. Whether a new account can use test mode before any business verification is an open question, and Paymob's docs do not answer it in one place.
- Geidea's overview says "create a test account", and its test-cards page says to ask your contact for a public key. Which of the two applies to a new self-serve signup is unclear.
- Fawry's staging merchant code appears in Fawry's public Postman collection, but the matching secure key does not, so that collection cannot be replayed by an outsider as-is.

## Sources

- Paymob credentials: <https://developers.paymob.com/paymob-docs/need-help/setup-guides/getting-integration-credentials>
- Paymob test credentials: <https://developers.paymob.com/paymob-docs/need-help/setup-guides/test-credentials>
- Kashier API keys and modes: <https://developers.kashier.io/docs/get-started/api-keys>
- Kashier test cards: <https://developers.kashier.io/docs/get-started/testing>
- Kashier going live: <https://developers.kashier.io/docs/get-started/going-live>
- Fawry staging test cards: <https://developer.fawrystaging.com/docs/testing/testing/testing>
- Fawry Postman collection: <https://documenter.getpostman.com/view/18669092/2s935uG13d>
- Geidea overview: <https://docs.geidea.net/docs/overview>
- Geidea pre-requisites: <https://docs.geidea.net/docs/pre-requisites>
- Geidea test cards: <https://docs.geidea.net/docs/test-cards>
- Geidea regional endpoints: <https://docs.geidea.net/docs/express-checkout-wallets>

## Verified against the real Kashier test mode (2026-11-30)

Run with a free Kashier account in Test Mode, host `https://test-api.kashier.io` and `https://test-fep.kashier.io`. No live money, no merchant activation.

| Step | Result |
| --- | --- |
| `tahseel:check` and `tahseel:smoke --gateway=kashier` | Session created, hosted page opened with the test-mode badge |
| Pay with the page's own "use testing data" card and the 3-D Secure emulator | Paid, redirected back with `paymentStatus=SUCCESS` |
| Verify the signed redirect with `KashierSignature::verifyRedirect()` | Passed after a fix: the real signature is over raw values (the `******` in `maskedCard` is not encoded) |
| Full refund through `refund()` | `REFUNDED`, result `SUCCESS` |

Two things the real run found and fixed: Kashier's sandbox rejects a session with no `merchantRedirect`, so the driver now refuses early with a clear message and the smoke command sends a placeholder return URL; and the redirect signature recipe above.

Not run: the webhook (it needs a public URL to call), voids and captures.

## Verified against the real Paymob test mode (2026-11-30)

A free Paymob account (phone + SMS code, no documents) gives test mode, test API keys and one card integration straight away.

| Step | Result |
| --- | --- |
| Create an intention with the live test keys (`tahseel:smoke --gateway=paymob`) | Works. Real order and hosted checkout URL returned. |
| Pay on the hosted checkout with the published test cards (3-D Secure emulator, answer `Y`) | **Declined** for all three cards with "Merchant acquirer relationship does not support this Merchant Transaction Frequency". This is a limit on the fresh test merchant, not a Tahseel fault. No successful payment was reached. |
| Verify the signed redirect `hmac` with the real HMAC key | **Matches** the 20-field HMAC-SHA512 recipe. |
| Webhook delivery, refund, void, capture | **Not tested live.** No successful transaction, and no public callback URL. |

Found and fixed: the redirect Paymob sends the customer back to is a flat query (`order` is the order id, nested fields arrive as `source_data.pan`, or `source_data_pan` after PHP parses it). Tahseel could only verify the nested webhook body. `PaymobSignature::verifyRedirect()` now verifies the redirect, with a regression test.

## Geidea and Fawry: not testable without a human (2026-11-30)

- **Geidea:** the "Sign Up" link on the portal login points to a test host that does not exist. The real onboarding page (Geidea Pay, Payment Gateway) verifies your phone by SMS and then asks for a **National ID number** before creating the account. That is merchant KYC on the production portal, so no account was created. The Geidea driver is verified against recorded fixtures only.
- **Fawry:** there is no self-serve signup for the staging merchant code and secure key. The Fawry driver is verified against recorded fixtures only.
