# Changelog

All notable changes to Tahseel are documented here. This project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-11-30

First release. Paymob only, intentions only.

### Added

- `Tahseel\Data\Money`, `Customer`, `LineItem`, `PaymentRequest`, `PaymentSession`, `WebhookEvent` and the `PaymentStatus` enum.
- `Tahseel\Contracts\Gateway` plus a `TahseelManager` driver registry with `Tahseel::extend()` for custom drivers.
- Paymob driver on the Intention API: `POST /v1/intention/` with `Authorization: Token sk_...`, and a Unified Checkout URL built from the public key and client secret.
- HMAC-SHA512 verification of the transaction processed callback over Paymob's 20 signed fields, compared in constant time.
- Webhook endpoint at `tahseel/webhooks/{gateway}` with replay protection, `WebhookReceived` plus `PaymentSucceeded`, `PaymentPending`, `PaymentFailed`, `PaymentRefunded` and `PaymentVoided` events.
- Idempotent payment creation through a cache-backed store.
- Pest suite with recorded Paymob fixtures, Larastan level 6 and Pint.
