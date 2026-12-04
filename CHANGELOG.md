# Changelog

All notable changes to Paykit (called Tahseel up to 0.4.0) are documented here. This project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Nothing yet.

## [0.5.0] - 2026-12-05

**Tahseel is now Paykit.** Same code, same drivers, same behaviour; only the name changed. This is a breaking release for anyone who installed `elbanbydev/tahseel`, because every public name moved. Entries below this one keep the old names as they were written at the time.

### Upgrading from Tahseel 0.4.x

1. `composer remove elbanbydev/tahseel && composer require elbanbydev/paykit`. The old package is not updated any more.
2. Replace the namespace: `Tahseel\` becomes `Paykit\` (`use Tahseel\...` statements, the `Tahseel` facade and alias, `TahseelManager`, `TahseelException`, `FakeTahseelManager`, `TahseelServiceProvider`).
3. Config: publish `config/paykit.php` and move your values over from `config/tahseel.php`, then delete the old file. The config key is `paykit.*`, not `tahseel.*`.
4. Env vars: every `TAHSEEL_*` variable is now `PAYKIT_*` (for example `PAYKIT_GATEWAY`, `PAYKIT_WEBHOOKS_PATH`, `PAYKIT_MANUAL_PANEL_LOCALE`). Gateway credential variables such as `PAYMOB_*` and `STRIPE_*` are unchanged. The old names are not read as a fallback.
5. **Webhook URLs move** from `/tahseel/webhooks/{gateway}` to `/paykit/webhooks/{gateway}`. Either update the URL in each gateway dashboard, or keep the old URL by setting `PAYKIT_WEBHOOKS_PATH=tahseel/webhooks/{gateway}`. Do this before deploying or webhooks will return 404. The manual-transfer routes move the same way (`tahseel/manual` to `paykit/manual`, override with `PAYKIT_MANUAL_PROOF_PATH`), and so do the route names (`tahseel.*` to `paykit.*`) and the view namespace (`tahseel::` to `paykit::`).
6. Artisan commands: `tahseel:check`, `tahseel:smoke`, `tahseel:manual:expire`, `tahseel:manual:prune-proofs` are now `paykit:*`. Update your scheduler entries.
7. Database: run `php artisan migrate`. The manual-transfer tables `tahseel_manual_payments` and `tahseel_manual_events` are renamed in place to `paykit_manual_payments` and `paykit_manual_events` with their rows kept. Back up first.
8. Cache: keys prefixed `tahseel:` (idempotency records, webhook replay markers) are not carried over. In-flight idempotency keys and replay protection restart empty; a webhook redelivered across the upgrade can be processed once more.
9. Published views or translations under `resources/views/vendor/tahseel` need to move to `resources/views/vendor/paykit` (same for `lang/vendor`).

### Changed

- Package renamed from `elbanbydev/tahseel` to `elbanbydev/paykit`, repository renamed to `elbanbydev/paykit`, README, EN and AR docs, CI badge and issue templates updated. The Arabic docs no longer carry the Arabic product name.

## [0.4.0] - 2026-12-04

Thirteen more gateways since 0.3.0, taking the package from fourteen drivers to twenty-seven (twenty-six gateways plus manual transfers), every one of them verified against its published documentation and fixture-tested. The package is still experimental: only Kashier and Paymob have ever run against a real provider account, and the README says so driver by driver.

New in this release: Flutterwave, PayTabs, Klarna, Square, Xendit, Telr, Viva.com, PayU, Adyen, Mercado Pago, Mollie, Tabby and Tamara. The three gateway conventions that vary per provider - minor versus major units, refund-full semantics, and the webhook authentication scheme - are each handled the way that provider documents them rather than assumed, and every driver states in the README what it does not wrap.

### Added

- **Tamara driver** (`Tahseel::gateway('tamara')`), the eighteenth international driver and the second buy-now-pay-later one, for Saudi Arabia, the UAE, Bahrain, Kuwait and Oman: hosted checkout session via `POST /checkout` with major-unit `{amount, currency}` objects, consumer, items, risk assessment and the three merchant redirect urls; notifications authenticated the way Tamara documents it - an HS256 JWT signed with the merchant's notification token, arriving both as `Authorization: Bearer` and as the `tamaraToken` query parameter, verified in the driver with a constant-time compare, an expiry check and a refusal of any other algorithm; the documented event set mapped and an unknown event refused; `approved` reported pending and `authorised` paid, with the documented `authorise()` call exposed as `authorise()`; refunds through `/payments/simplified-refund/{orderId}` requiring their amount; config + `TAMARA_*` env vars, and 16 fixture tests. Capture is not wrapped, and the README says why. Fixture-tested only, no live account has run it yet.
- **Tabby driver** (`Tahseel::gateway('tabby')`), the seventeenth international driver and the first buy-now-pay-later one, for the UAE and Saudi Arabia: hosted checkout session via `POST /api/v2/checkout` with decimal-string amounts, buyer, shipping address and order items, redirecting to the hosted page url from `configuration.available_products`; a `rejected` pre-scoring answer reported as a refusal rather than a fake checkout page; webhooks authenticated the only way Tabby documents it - the custom header you register, compared in constant time, with no body signature claimed; lowercase webhook statuses and uppercase retrieve statuses both read, the documented status set closed; `AUTHORIZED` reported pending and only captured (`CLOSED`) payments paid, with capture implemented; refunds requiring their amount because Tabby has no amount-less full refund; region-pinned base URL, config + `TABBY_*` env vars, and 14 fixture tests. Fixture-tested only, no live account has run it yet.
- **PayU driver** (`Tahseel::gateway('payu')`), the sixteenth international driver, on the European PayU Global platform (secure.payu.com - explicitly not PayU India): OAuth2 client-credentials token as a form post to `/pl/standard/user/oauth/authorize`, `POST /api/v2_1/orders` with lowest-unit string amounts, the merchant reference as `extOrderId`, notify and continue urls, and the `redirectUri` returned as the checkout url; notifications verified as documented - MD5 of the raw body concatenated with the POS's second key, parsed out of `OpenPayu-Signature`, constant-time, a body without raw bytes refused, and an algorithm the docs do not show refused rather than approximated; the closed status set honoured (`COMPLETED` paid, `PENDING`/`WAITING_FOR_CONFIRMATION` pending, `CANCELED` failed, anything else refused); refunds through `POST /api/v2_1/orders/{orderId}/refunds` with the amount omitted for a full refund as documented, reporting pending unless PayU says the refund is final; config + `PAYU_*` env vars, and 15 fixture tests. Fixture-tested only, no live account has run it yet.
- **Viva.com driver** (`Tahseel::gateway('viva')`), the fifteenth international driver (a Greek acquirer with a wide European footprint), on Smart Checkout: OAuth2 client-credentials token from the accounts host, `POST /checkout/v2/orders` on the API host with MINOR-unit amounts and the 4-digit payment source, the 16-digit order code kept as a string and turned into the documented `?ref={OrderCode}` checkout url; webhooks verified over the raw body - hex HMAC-SHA-256 in `Viva-Signature-256` with the documented SHA-1 `Viva-Signature` as fallback, constant-time, a body without raw bytes refused - reading only the documented events (1796, 1797, 1798, 4865) and requiring the event and the transaction's own `StatusId` to agree, with the closed status set honoured (`F` paid, `A`/`C` pending, `R` refunded, `E`/`X` failed, anything else refused) and the ISO numeric currency code mapped before Money; config + `VIVA_*` env vars, and 13 fixture tests. Refunds are not wrapped and there is no transaction re-read; the docs say both. Fixture-tested only, no live account has run it yet.
- **Telr driver** (`Tahseel::gateway('telr')`), the fourteenth international driver and a Gulf acquirer (UAE, Saudi Arabia and the wider region), on the hosted payment page: `POST /gateway/order.json` with method `create`, store id and auth key in the body as documented, MAJOR-unit decimal-string amounts, the `order.ref` + `order.url` pair returned as the checkout url; transaction advice verified exactly as Telr documents it - SHA1 of the secret key followed by the fourteen transaction fields colon-joined in order, percent-encoded values decoded first, a missing field contributing an empty value, compared in constant time - with the documented status set honoured (`A` paid, `H` authorised-but-held pending, `D`/`C`/`E` failed, anything else refused); `fetchPaymentStatus()` through the documented `check` method with the status text matched and an unrecognised one refused; config + `TELR_*` env vars, and 16 fixture tests. Refunds are not wrapped and the docs say so. Fixture-tested only, no live account has run it yet.
- **Xendit driver** (`Tahseel::gateway('xendit')`), the thirteenth international driver and the South-East Asia specialist (Indonesia, the Philippines, Malaysia, Thailand, Vietnam, Singapore), on Payment Sessions in `PAYMENT_LINK` mode rather than the legacy Invoice API: `POST /sessions` with Basic auth (secret key as username, empty password) and the documented `api-version` header, smallest-unit amounts, the hosted `payment_link_url` returned as the checkout url; webhooks authenticated the way Xendit documents them - the dashboard's token echoed verbatim in `x-callback-token`, compared in constant time, no HMAC - and only the documented `payment_session.completed` / `payment_session.expired` events read, with a completed event re-checked against the session's own status so a session that is not `COMPLETED` comes through pending, and the closed status set honoured with anything else refused; refunds through `POST /refunds` keyed by Xendit's `payment_id`, amount required, reason mapped to the documented enum (`REQUESTED_BY_CUSTOMER` unless a documented code is passed), `SUCCEEDED`/`PENDING`/`FAILED` mapped and pending refunds left to their own webhook; config + `XENDIT_*` env vars, and 16 fixture tests. No fetch-on-callback, stated plainly. Fixture-tested only, no live account has run it yet.
- **Square driver** (`Tahseel::gateway('square')`), the twelfth international driver (US, Canada, UK, Ireland, Australia, Japan, France, Spain), on the hosted Checkout product: `POST /v2/online-checkout/payment-links` with a pinned `Square-Version` header, MINOR-unit amounts, the merchant reference carried back as the payment `note`; notifications verified exactly as Square documents them - HMAC-SHA-256 of the notification URL followed by the raw body under the subscription's signature key, base64, in `x-square-hmacsha256-signature`, constant-time, and the docs' own published example vector as a fixture test - then the authenticated `GET /v2/payments/{id}` read decides the status, a body without raw bytes is refused rather than reconstructed, and the documented `APPROVED`/`PENDING`/`COMPLETED`/`CANCELED`/`FAILED` set is honoured with `APPROVED` (authorised, not captured) coming through as pending; refund notifications parsed (`APPROVED` refunded, `PENDING` pending, `REJECTED`/`FAILED` failed); refunds through `POST /v2/refunds` with the required amount, addressed by the Square payment id, idempotency key kept inside Square's 45-character limit; `fetchPaymentStatus()`, config + `SQUARE_*` env vars, and 18 fixture tests. Fixture-tested only, no live account has run it yet.
- **Klarna driver** (`Tahseel::gateway('klarna')`), the eleventh international driver and the BNPL specialist (Sweden and the Nordics, most of Europe, the UK, the US), on the documented hosted payment page product: `POST /payments/v1/sessions` for the purchase session, then `POST /hpp/v1/sessions` for the page the customer pays on, MINOR-unit amounts, and the third step Klarna documents made explicit instead of hidden - `placeOrder($authorizationToken, $request)` creates the order that is actually paid, returns the Klarna `order_id`, and maps the fraud assessment (`REJECTED` fails, `PENDING` stays pending); callbacks carry no HMAC, so the documented one-time token in the `status_update` url is compared in constant time and the session is then re-read through the authenticated API, a post without the token is refused before any API call, and the session's closed status set is honoured with anything else refused rather than guessed; refunds with the required `refunded_amount` and the documented `Klarna-Idempotency-Key` header, addressed by Klarna's own order id; the `{{session_id}}` / `{{authorization_token}}` placeholders are sent literally as Klarna documents them rather than percent-encoded; config + `KLARNA_*` env vars, and 16 fixture tests. No `fetchPaymentStatus()`, and the callback carries no amount, so amounts are compared from `placeOrder()`. Fixture-tested only, no live account has run it yet.
- **PayTabs driver** (`Tahseel::gateway('paytabs')`), the Gulf's own processor (Saudi Arabia, UAE, Egypt, Oman, Jordan, Kuwait, Qatar, Morocco, Iraq), on the hosted payment page product: `POST /payment/request` page creation with the `redirect_url` hop, MAJOR-unit amounts, callbacks verified as documented (hex HMAC-SHA-256 of the whole raw body under the profile's Server Key, in the `Signature` header, constant-time), the browser return post's different documented recipe offered as `verifyReturnSignature()` and never trusted for money, the closed status set honoured - only `A` is paid, `H` (anti-fraud hold) and `P` (pending) come through as pending, `V`/`E`/`D`/`X` fail, and a code outside the set is refused instead of guessed; refunds with the required amount addressed by the original `tran_ref` (a `P` result is a manual refund still pending), `fetchPaymentStatus()` through `POST /payment/query`, the docs' own return-URL signature vector as a fixture test, config + `PAYTABS_*` env vars, and 26 fixture tests. Fixture-tested only, no live account has run it yet.
- **Flutterwave driver** (`Tahseel::gateway('flutterwave')`), the African specialist beyond Paystack's four countries (Nigeria, Ghana, Kenya, South Africa, Uganda, Rwanda, Tanzania, Francophone West Africa), on the hosted Checkout product: `POST /v3/payments` link creation with the `data.link` redirect, MAJOR-unit amounts (the third major-unit driver: whole amounts as integers, anything with kobo as a decimal string, so nothing is rounded through a float), webhooks that carry no HMAC - the dashboard's secret hash is echoed verbatim in `verif-hash`, compared in constant time, and then the documented `GET /v3/transactions/{id}/verify` decides the truth, so a forged call can never mark anything paid and a failed payment (which also arrives as `charge.completed`) is read from the data, never from the event name; refund notifications handled as their own flat PascalCase shape and settled through `GET /v3/refunds/{id}`; refunds with the documented status vocabulary where `completed` is initiated-not-finished and only `completed-*` is refunded; `fetchPaymentStatus()`, config + `FLUTTERWAVE_*` env vars, and 25 fixture tests. Fixture-tested only, no live account has run it yet.
- **Adyen driver** (`Tahseel::gateway('adyen')`), the global enterprise specialist, on Checkout API v71 sessions: hosted-checkout session creation with the documented `Idempotency-Key` header, MINOR-unit amounts (back to the usual convention after Mercado Pago and Mollie), Standard webhooks verified exactly as documented (base64 HMAC-SHA-256 of the colon-joined `pspReference:originalReference:merchantAccountCode:merchantReference:value:currency:eventCode:success` payload, keyed by the hex-decoded Customer-Area HMAC key, constant-time, every item verified before any is parsed - the official docs' worked example is a fixture test), async refunds that report pending until the `REFUND` webhook (amount required, no empty-body full refund), config + `ADYEN_*` env vars, and 17 fixture tests. No `fetchPaymentStatus()`: Adyen settles status by webhook. Fixture-tested only, no live account has run it yet.
- **Mercado Pago driver** (`Tahseel::gateway('mercadopago')`), the Latin America specialist, on hosted Checkout Pro: preference creation with `init_point` redirect (never `sandbox_init_point`, per the docs), MAJOR-unit decimal amounts (the first gateway that flips the minor-unit convention), notifications verified exactly as documented (`x-signature` manifest `id:{data.id};request-id:{x-request-id};ts:{ts};`, HMAC-SHA-256, constant-time, 300s tolerance) then the payment fetched as the source of truth, refunds with the documented `X-Idempotency-Key` header, `fetchPaymentStatus()`, config + `MERCADOPAGO_*` env vars, and 16 fixture tests. Fixture-tested only, no live account has run it yet.
- **Mollie driver** (`Tahseel::gateway('mollie')`), the Europe specialist (iDEAL, Bancontact, SEPA, Klarna, cards, PayPal and dozens more), on the hosted checkout page: payment creation with the `_links.checkout` redirect, MAJOR-unit 2-decimal string amounts (the second driver that flips the minor-unit convention), deliberately unsigned webhooks verified by the documented authenticated fetch (the POST carries only the payment id, so a fake call can never mark anything paid), refunds with the required amount object on full and partial alike (a full refund fetches the payment's own amount first), `fetchPaymentStatus()`, config + `MOLLIE_*` env vars, and 22 fixture tests. Fixture-tested only, no live account has run it yet.

### Fixed

- The Arabic README's driver count still said sixteen while seventeen drivers were listed, and the English one called seventeen drivers "seventeen" while naming sixteen plus `manual`; both now read the full count with Flutterwave in the list (and again with PayTabs).

## [0.3.0] - 2026-12-03 (experimental pre-release)

International expansion: the wording rebrand plus nine new gateways - MyFatoorah, Tap, HyperPay, Checkout.com, PayPal, Stripe, Paystack, Moyasar and Razorpay - taking the package from five drivers to fourteen, every one of them documented-signature-verified and fixture-tested.

### Added

- **MyFatoorah driver** (`Tahseel::gateway('myfatoorah')`), the first Gulf gateway: SendPayment invoice links, signed webhook v2 events (payment and refund status) verified against the `myfatoorah-signature` header, refund requests, config + `MYFATOORAH_*` env vars, and 16 fixture tests. Fixture-tested only, no live account has run it yet.
- **Tap driver** (`Tahseel::gateway('tap')`), the second Gulf gateway: hosted charges via the Charges API (`src_all`), `hashstring` webhook verification with the amount formatted to the currency's ISO scale (3 decimals for KWD/BHD/OMR/JOD, empty labels kept), refunds by charge id (amount required), config + `TAP_*` env vars, and 16 fixture tests with independently computed signatures. Fixture-tested only, no live account has run it yet.
- **HyperPay driver** (`Tahseel::gateway('hyperpay')`), the third Gulf gateway: server-to-server checkout preparation for the COPYandPAY widget (form-encoded, Bearer token, merchant reference as `merchantTransactionId`), AES-256-GCM webhook decryption where the GCM tag is the signature (raw hex and JSON-wrapper bodies; the webhook controller now hands unparseable bodies to the driver as `_raw`), documented result-code families mapped to statuses, refunds as backoffice calls, config + `HYPERPAY_*` env vars, and 14 fixture tests including the official docs' decryption vector. Fixture-tested only, no live account has run it yet.
- **Checkout.com driver** (`Tahseel::gateway('checkoutcom')`), the fourth Gulf/MENA gateway: Hosted Payments Page creation (minor-unit integer amounts), `Cko-Signature` webhook verification as HMAC-SHA-256 over the raw request body (the webhook controller now hands the raw body to drivers as `_raw`), documented event-type mapping with everything else refused, async refunds (202 + `payment_refunded` webhook), config + `CHECKOUTCOM_*` env vars, and 15 fixture tests with independently computed signatures. Fixture-tested only, no live account has run it yet.

- **PayPal driver** (`Tahseel::gateway('paypal')`), the first international driver: Orders v2 create/approve/capture, webhooks verified through PayPal's own `verify-webhook-signature` endpoint (no shared-secret scheme exists to implement), refunds by capture id, config + `PAYPAL_*` env vars, and fixture tests. No EGP support; fixture-tested only, no live account has run it yet.
- **Stripe driver** (`Tahseel::gateway('stripe')`): hosted Checkout Sessions, `Stripe-Signature` verification exactly as documented (HMAC-SHA-256 of `{t}.{raw body}` under the `whsec_` secret, constant-time, any-matching-v1 for rotation, 5-minute replay tolerance, v0 discarded as the documented test-only scheme), refunds by payment intent id, config + `STRIPE_*` env vars, and fixture tests. Fixture-tested only, no live account has run it yet.
- **Paystack driver** (`Tahseel::gateway('paystack')`), the first African specialist (Nigeria, Ghana, South Africa, Kenya): hosted checkout via transaction initialize, `verifyTransactionStatus()` for the post-redirect check, queued refunds that report pending until the `refund.processed` webhook, and both documented webhook schemes (current `Paystack-Signature` with `whsec_` + 300s tolerance, and legacy `x-paystack-signature` under the API secret key), config + `PAYSTACK_*` env vars, and 19 fixture tests. Fixture-tested only, no live account has run it yet.
- **Moyasar driver** (`Tahseel::gateway('moyasar')`), the Saudi specialist: one API for mada/cards/Apple Pay/Samsung Pay/STC Pay/SADAD, merchant-generated `given_id` as the documented idempotency, card source with the 3DS `transaction_url` as the checkout url, STC Pay as a documented source type (OTP on the customer's phone), synchronous refunds, `fetchPaymentStatus()`, and webhook verification exactly as documented (the shared secret token echoed in `secret_token`, compared in constant time), config + `MOYASAR_*` env vars, and 20 fixture tests. Fixture-tested only, no live account has run it yet.
- **Razorpay driver** (`Tahseel::gateway('razorpay')`), the India specialist, on the documented hosted product: Payment Links (`POST /v1/payment_links`, unique 40-char `reference_id`, `short_url` redirect), `X-Razorpay-Signature` webhook verification (HMAC-SHA-256 of the raw body under the webhook secret, constant-time), the documented browser-callback signature via `verifyCallbackSignature()`, `fetchPaymentStatus()`, refunds with the documented `X-Refund-Idempotency` header (pending until `refund.processed`), config + `RAZORPAY_*` env vars, and 17 fixture tests. Fixture-tested only, no live account has run it yet.
- The manual review panel now speaks Arabic: it follows the app's locale, and `TAHSEEL_MANUAL_PANEL_LOCALE=ar` forces an Arabic, right-to-left panel (headings, buttons, statuses and decision messages). Wording lives in publishable lang files (`tahseel-lang`).
- Issue templates (bug report, gateway-behaviour correction) and a pull-request template on GitHub.

### Fixed

- The panel cut the list off at 200 payments with no way to see older ones; it now paginates (50 per page, filter and search kept across pages).
- The README status line still named v0.2.1 after v0.2.2 shipped (English and Arabic).

### Added (continued)

- `tahseel:manual:prune-proofs {--days=30}` deletes stored receipts of decided (approved/rejected) manual payments older than the given age. A receipt is personal data; keeping it after the decision only widens the damage of a leak. Open payments are never touched.
- `Tahseel::fake()` for a merchant's own tests: swaps every driver for a recording stand-in (no credentials, no network), with `assertCreated` / `assertRefunded` / `assertVoided` / `assertCaptured` / `assertNothingCreated`. It refuses to parse webhooks on purpose: only a real driver can verify a signature.
- A troubleshooting guide ([docs/troubleshooting.md](docs/troubleshooting.md), and [docs/ar/troubleshooting.md](docs/ar/troubleshooting.md)) built from the problems this package has actually met: the v0.2.1 dedupe bug, declined Paymob sandbox cards, panel gating, expired-with-receipt payments, volatile idempotency stores and upgrade notes.
- `tahseel:check` now also warns (without failing) about: a gateway base/callback URL that is not HTTPS, `APP_URL` over plain HTTP in production (callbacks would arrive unencrypted), the idempotency store sitting on a volatile cache driver (`array`/`null`, so a retried request could open a second payment), and manual receipts configured onto the `public` disk.

### Changed

- Package wording is now general, never country-scoped: README, docs and metadata describe a payments package for any market rather than an Egypt-only one.
- Static analysis now runs at PHPStan level 8 (was 6): the service provider resolves config, cache and events through their contracts instead of array access on the container, the smoke command no longer blind-casts mixed option values, the webhook guard's clock parsing checks the parser's result before reading it, and the dedupe TTL tolerates a non-numeric config value by falling back to the default instead of casting it.

## [0.2.2] - 2026-12-01 (experimental pre-release)

Hardening from an offline security review of the v0.2.1 additions, plus a dedicated review of every payment state transition across all five drivers. **v0.2.1 had a real bug: the webhook dedupe key did not include the payment status, so the success callback was dropped as a "duplicate" for every gateway that reuses one transaction id (Fawry, and Paymob cash/wallet). Upgrade from v0.2.1.**

### Fixed (state-transition review)

- **A status change on the same transaction id is no longer dropped as a replay.** Paymob reports pending then success on one transaction id, Fawry keeps one `fawryRefNumber` from NEW to PAID, Geidea keeps the PAY transaction id throughout; in each case the success callback was answered `duplicate` and `PaymentSucceeded` never dispatched. The dedupe key now includes the normalised status.
- **Fawry out-of-order protection now runs**: `paymentTime` is epoch milliseconds and is read as such (a date parser cannot read it, so the stale check silently never applied).
- **Geidea out-of-order protection now runs**: events carry the signed per-callback `timeStamp` instead of the order's constant `createdDate`.
- **A Geidea refund callback now raises `PaymentRefunded`** instead of reading as a second success (Geidea keeps the signed status at `Success` and puts `Refunded` in `detailedStatus`, per its sample callbacks; `detailedStatus` is unsigned and trusted only in that direction).
- **Kashier refuses a signed status it does not know** with a 400 instead of dispatching it as pending, and maps documented refund/void status names.
- Manual driver: proof submission now holds the row lock and re-checks under it, so an expiry landing during the upload wins (previously the payment came back to `awaiting_review` after `PaymentFailed` was dispatched). A refused upload is deleted from the disk, and a resubmitted screenshot deletes the file it replaces.

### Added

- Manual driver: a rejected or expired payment can be **reopened** by a human (`ManualPayments::reopen`, panel Reopen button). One with proof goes back to review, one without starts a fresh window, the audit trail records it, and the application hears `PaymentPending` so it can un-fail the order. Approved payments stay final.

### Fixed (state-transition review, continued)

- The panel now shows Approve/Reject for an `awaiting_review` payment whose window closed (the backend has allowed that decision since the review pass; the view hid the buttons).

### Fixed (v0.2.1 additions review)

- Manual driver: a transfer reference is now normalised (trimmed, inner whitespace collapsed, uppercased) before the duplicate check and storage, so `TRX 12`, `trx12` and ` TRX12 ` count as the same reference.
- Manual driver: the duplicate-reference check now runs before the proof upload is stored, so a refused proof leaves no orphan file on the disk.
- Manual driver: a duplicate hit through the database unique index (two requests racing past the check) raises `DuplicateTransferReferenceException` like a normal duplicate, instead of a raw database error.
- Manual driver: `ManualPaymentAwaitingReview` now fires before the audit row is written, and an audit write that fails is reported and swallowed instead of breaking the payment flow.
- Panel search: `_` and `%` typed into the search box are now literal characters, not LIKE wildcards (the query uses an explicit `ESCAPE '!'`).

### Changed

- Manual driver: `tahseel:manual:expire` now expires only payments nobody answered (`pending`). A payment whose receipt already arrived (`awaiting_review`) is left for a human, and the panel can still approve or reject it after the window. This reverses the v0.1 note that an expired payment cannot be approved at all; the new `expire_awaiting_review` config (off by default) restores the old sweep if you want it.

## [0.2.1] - 2026-11-30 (experimental pre-release)

Automatic confirmation from SMS was moved out of the release (it is kept on the branch `feature/sms-ingest`) until it has been checked against texts received on a real phone. Everything that stays is optional and off by default.

### Removed from the release

- The signed `POST /tahseel/manual/incoming` endpoint, the matcher, the pattern parser, the optional Vodafone Cash / e& / Orange / InstaPay presets and unique-amount tagging. The columns and table they used (`payable_minor`, `matched_at`, `matched_via`, `receipt_number`, `tahseel_manual_incoming`) are gone with them, and so is the panel's "Approve all matched".

### Fixed

- v0.2.0 registered the panel CSV export and the audit history routes even when their switches were off (still behind the panel's Gate ability). They are now registered only when switched on.
- "One receipt per payment" now rests on the customer's transfer reference (a unique index on `transfer_reference`). The v0.2.0 migration `2026_12_01_000000` is replaced by one with the same timestamp and a new name; if you already ran the v0.2.0 one, roll it back first.

### Kept

- Manual driver: per-method `min_minor`/`max_minor`, `expired` status and `tahseel:manual:expire`, 409 on a reused transfer reference, several receiving accounts, append-only audit trail (`tahseel_manual_events`), `ManualPaymentAwaitingReview` event, customer status endpoint, panel search and formula-safe CSV export, `InstaPayLink` strict validator (format unverified).

## [0.2.0] - 2026-11-30 (experimental pre-release)

Manual driver (Vodafone Cash, InstaPay) upgrades. Everything new is optional and off by default. None of the transfer-text handling has been checked against a text received on a real phone.

### Added

- Manual driver: per-method `min_minor`/`max_minor`, opt-in unique-amount tagging, `expired` status and `tahseel:manual:expire`, one receipt number per payment (409 on reuse).
- (Moved to `feature/sms-ingest` in 0.2.1.) Signed `POST /tahseel/manual/incoming` for transfer texts forwarded from the merchant's phone, with a pattern parser and a matcher that only matches an exact single open amount, logs fingerprints only, and moves to review (auto-approve is off by default).
- Everything in this section is off by default and switched on by config. Optional transfer-text presets (`incoming.presets`, `tahseel:manual:patterns`) each carry a public source and a confidence level; none is verified on a real phone.
- Manual driver: append-only audit trail (`tahseel_manual_events`), `ManualPaymentAwaitingReview` event, customer status endpoint, panel search/filters/CSV export (formula-safe)/bulk approve of matched payments, and several receiving accounts per method.
- `InstaPayLink` strict validator (format unverified).

## [0.1.1] - 2026-11-30 (experimental pre-release)

### Changed

- Package description in `composer.json` now names every driver (it said Paymob only). No code changes.

## [0.1.0] - 2026-11-30 (experimental pre-release)

Experimental. Verified against a real provider test mode: Kashier (checkout, redirect signature, refund) and Paymob (session creation, redirect HMAC). Geidea, Fawry and the manual driver are fixture/test-suite verified only. See `docs/sandboxes.md`.

### Fixed after the first real provider runs

- Kashier: `merchantRedirect` is required by the real API, and the redirect signature is computed over raw (unencoded) values.
- Paymob: the customer-return redirect is now verifiable through `PaymobSignature::verifyRedirect()`.

### Added

- A `manual` driver for Vodafone Cash, InstaPay and any other transfer a customer makes directly: `Tahseel::createPayment($request, 'manual')` opens a payment and returns an unguessable reference plus the account to transfer to.
- The customer's proof endpoint, `POST {proof_path}/{reference}/proof`, taking a transfer reference and an optional receipt upload, stored on a private disk and rate limited.
- An approval panel for manual payments behind a Gate ability: the list, the receipt, and approve/reject, with the amount read from the stored row and one event per decision. The panel routes are not registered until an application names the ability.
- `ManualPayment` model, `ManualPaymentStatus`, and a publishable migration (`tahseel-migrations`) and views (`tahseel-views`).
- Kashier driver on the v3 payment sessions API: hosted checkout URL, HMAC-SHA256 webhook verification through `x-kashier-signature`, and redirect signature verification through `KashierSignature::verifyRedirect()`.
- `Money::toDecimalString()` for gateways that take decimal amounts.
- The `Gateway` contract takes request headers, because Kashier signs in a header while Paymob signs in the query string.
- `PaymentSession::$clientSecret` is nullable, since a hosted session has no client secret.
- Fawry driver for pay-at-outlet reference numbers: charge request with Fawry's plain SHA-256 signature, and Server To Server Notification V2 verification through `messageSignature`.
- `PaymentSession::$paymentReference` and `$expiresAt` for gateways that hand the payer a number instead of a URL.
- `PaymentRequest::$method` and `LineItem::$id`, plus `UnsupportedOperationException` for methods a driver deliberately does not implement.
- Geidea driver: create-session call with Geidea's HMAC-SHA256 request signature, hosted checkout URL, and callback verification over the returned `order` object.
- Refunds and voids behind two optional contracts, `SupportsRefunds` and `SupportsVoids`, with `Tahseel::refund()` and `Tahseel::void()` raising `UnsupportedOperationException` for a driver that does not implement them.
- Paymob refund and void on the acceptance API, with the optional API-key `auth_token`.
- Kashier refund and void through `PUT /v3/orders/{orderId}` on the FEP host, with `KASHIER_OPERATION_BASE_URL`.
- Fawry refund, and its Cancel Unpaid Order API behind `void()`.
- Geidea refund with Geidea's own refund signature order.
- `RefundRequest`, `VoidRequest` and `OperationResult`.
- Capture behind an optional `SupportsCapture` contract, with `CaptureRequest` and `Tahseel::capture()`. Paymob implements it on `POST /api/acceptance/capture`, full or partial, addressed by the authorization's transaction id. Every other driver raises `UnsupportedOperationException`.

- `php artisan tahseel:check` prints one row per driver (ok, missing with the env variable, or not configured) plus the webhook route, and exits non-zero when the default gateway or a half-configured driver is incomplete.
- A transport failure (timeout, dropped connection) now raises a `GatewayException` that says the outcome is unknown instead of leaking a cURL error, through a shared `HandlesTransportFailures` trait in every client.
- `WebhookGuard` drops a callback that is older than one already handled for the same order, returning `{"status":"stale"}`, so a retried `PENDING` never overwrites a `SUCCEEDED`. Callbacks with no readable timestamp are never treated as stale, and the check can be turned off with `tahseel.webhooks.ordering`.
- Duplicate detection keys on the transaction id, falling back to the payload hash for callbacks that carry no transaction id.
- `php artisan tahseel:smoke` starts one real payment through a driver and prints the endpoint, reference, session, checkout URL or reference number, and the callback URL, so a merchant can prove their own keys work. It charges nothing, warns when the endpoint is not obviously a test host, and exits non-zero with the gateway's own message when the keys are rejected.

### Changed

- `PaymentSession` puts `checkoutUrl` before `clientSecret`.
- Webhook deduplication, ordering and the cache store they use are now config keys under `tahseel.webhooks` (`deduplicate`, `ordering`, `store`, `dedupe_ttl`).

## Initial groundwork (folded into 0.1.0)

Paymob only, intentions only.

### Added

- `Tahseel\Data\Money`, `Customer`, `LineItem`, `PaymentRequest`, `PaymentSession`, `WebhookEvent` and the `PaymentStatus` enum.
- `Tahseel\Contracts\Gateway` plus a `TahseelManager` driver registry with `Tahseel::extend()` for custom drivers.
- Paymob driver on the Intention API: `POST /v1/intention/` with `Authorization: Token sk_...`, and a Unified Checkout URL built from the public key and client secret.
- HMAC-SHA512 verification of the transaction processed callback over Paymob's 20 signed fields, compared in constant time.
- Webhook endpoint at `tahseel/webhooks/{gateway}` with replay protection, `WebhookReceived` plus `PaymentSucceeded`, `PaymentPending`, `PaymentFailed`, `PaymentRefunded` and `PaymentVoided` events.
- Idempotent payment creation through a cache-backed store.
- Pest suite with recorded Paymob fixtures, Larastan level 6 and Pint.
