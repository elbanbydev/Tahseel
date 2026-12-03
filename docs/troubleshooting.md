# Troubleshooting

Real problems this package has met, and what to do about each. If yours is not here, open an issue (no secrets in it, please).

## Webhooks

**The gateway says it delivered, but my order never became paid.**

- On v0.2.1 or earlier, upgrade: those versions dropped a *status change* on an already-seen transaction id as a "duplicate", so the success callback for Fawry, Geidea and Paymob cash/wallet payments was swallowed. Fixed in v0.2.2.
- Check that `tahseel.webhooks.enabled` is on and the gateway's dashboard points at `https://your-domain/tahseel/webhooks/{gateway}` (or your configured path).
- Check your logs for a 401 from the webhook route: that means the signature failed, which almost always means a wrong secret (`PAYMOB_HMAC_SECRET`, `KASHIER_SECRET_KEY`, `FAWRY_SECURE_KEY`, `GEIDEA_API_PASSWORD`), not a wrong payload.
- A 400 with "unknown status" from Kashier means Kashier sent a signed status the package does not know; open an issue with the status name (not the whole payload).

**Webhooks arrive out of order (refund before success, success before pending).**

Handled since v0.2.2 per gateway: Paymob is ordered by its signed timestamps, Fawry by `paymentTime` (epoch milliseconds), Geidea by the signed per-callback `timeStamp`. If you still see a state going backwards, that is a bug; open an issue.

## Paymob

**Every test card is declined in the Paymob sandbox.**

Fresh Paymob test merchants sometimes have no acquiring bank behind them; the payment is declined before it reaches any Tahseel code. Confirm with Paymob support that your test merchant can take payments. Tahseel's own live run hit exactly this (docs/sandboxes.md).

**The HMAC check fails on the real redirect but works on fixtures.**

The HMAC secret must be the one from the *same* Paymob account section as the integration IDs, concatenated over Paymob's 20 signed fields in Paymob's order. `docs/sandboxes.md` shows the exact field list.

## Kashier

**The redirect signature fails.**

Kashier signs the redirect query, not the body. Make sure your return URL went through no proxy that re-orders or re-encodes query parameters.

## Fawry

**Fawry card or wallet payments are rejected by the driver.**

On purpose: the driver implements pay-at-outlet reference numbers only. Card and wallet were refused because their flow was not verified against Fawry's current docs; see README, "What is not supported yet".

## Manual payments (Vodafone Cash, InstaPay)

**The panel answers 404 or the routes do not exist.**

The panel registers nothing until `TAHSEEL_MANUAL_PANEL_ABILITY` names a Gate ability, and the Gate must define that ability. This is deliberate: an unguarded panel could move money.

**A customer paid but the payment expired before anyone reviewed it.**

Since v0.2.1 a payment with a receipt in hand (`awaiting_review`) no longer expires with the unattended ones, and can be approved or rejected from the panel however late. On older versions, reopen it (`ManualPayments::reopen`, v0.2.2+) or accept the transfer outside the flow.

**409 "transfer reference already used".**

A second payment quotes a reference already attached to another one. References are normalised (case, whitespace) before comparing. A stranger who attaches someone else's receipt number first does not lock the real customer out: reject the wrong payment and reopen the real one.

**Receipts must not be publicly reachable.**

Keep `TAHSEEL_MANUAL_PROOF_DISK` on a private disk (default `local`). `tahseel:check` warns if it is set to `public`.

## Idempotency

**A retried request created a second payment at the gateway.**

The idempotency store is a cache store; on the `array` or `null` driver it forgets keys between requests. Point `TAHSEEL_IDEMPOTENCY_STORE` at a persistent store (redis, database, file). `tahseel:check` warns about this.

## Upgrading

**v0.2.0 → v0.2.1+:** the migration `2026_12_01_000000` was replaced by one with a unique index on `transfer_reference`. If you ran the v0.2.0 one, roll it back first. Clean up duplicate transfer references before migrating.

**Any version:** read CHANGELOG.md first. Behaviour reversals (like expired-with-receipt handling) are always written there.
