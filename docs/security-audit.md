# Security and logic audit

An attack pass against this package, run the way an outside attacker would: a threat model first ([threat-model.md](threat-model.md)), then tests that try each attack, then a fix and a regression test for everything that broke.

Every attack below is a test in `tests/Feature/SecurityAttackTest.php`. Run them with:

```bash
vendor/bin/pest --filter=SecurityAttackTest
```

## Findings

Six things were wrong. All six are fixed, each with a test that fails if the fix is removed.

| # | Severity | Finding | Fix |
| --- | --- | --- | --- |
| F-01 | High | **Idempotency race.** `createPayment()` read the idempotency key, called the gateway, then wrote the key. Two requests carrying the same key that arrived together both read nothing and both created a payment: a double charge. | The store now hands out an atomic claim before the gateway is called. The loser waits for the winner's session and, if it never appears, throws `ConcurrentPaymentException` instead of charging again. The claim is released when the call fails, so a retry still works. |
| F-02 | Medium | **URL injection through redirect and callback URLs.** `notificationUrl` and `redirectionUrl` were passed to the gateway unvalidated, so a `javascript:`, `file:` or `data:` URL could be handed to the gateway and then to the customer's browser wearing the gateway's name. | Only absolute `http` and `https` URLs are accepted now; anything else throws `InvalidPaymentRequestException`. |
| F-03 | Medium | **Integer overflow on absurd amounts.** `Money::of()` accepted a numeric string of any length, so 30 nines overflowed the minor-unit integer and the amount became a float (or a `TypeError`), not a rejection. | More than 12 digits of major units is refused. 999,999,999,999.99 is far past any real Egyptian payment and still fits in 64 bits. |
| F-04 | Low | **Control characters in a payment reference.** A reference with a newline was accepted and went into gateway payloads, signatures and logs. | References containing control characters are refused. |
| F-05 | Low | **Unknown gateway name returned 500.** `POST /tahseel/webhooks/not-a-gateway` let Laravel's `InvalidArgumentException` escape, producing a 500 and a stack trace in the log. | It answers 404 with a short JSON body. |
| F-06 | Low | **The idempotency store could not be replaced.** The manager built it privately, so an application with a Redis-backed queue or a custom store had no way in. | `Tahseel\Contracts\IdempotencyStore` is bound in the container as a singleton and can be swapped. |

One improvement came out of the amount-tampering attack rather than a bug: the package cannot compare a callback's amount with the order, because it does not store orders. What it can do is make the check one line, so `WebhookEvent::matchesAmount(Money $expected)` now exists and the README says to call it before fulfilling anything.

## What was attacked and held

Each line is a test that would fail if the protection disappeared.

**Signature verification.** No signature, an empty signature, a signature made with another secret, a signature from another gateway, a truncated signature, a padded signature and an upper-case Paymob HMAC were all tried. Paymob is read from the `hmac` query parameter only, Kashier from the `x-kashier-signature` header only, Fawry from `messageSignature` in the body, Geidea from `signature` in the body. Putting the signature where the driver does not look is rejected. Every comparison goes through `hash_equals`, so a byte-by-byte timing attack against a correct signature is not available.

**Tampering after signing.** A valid Paymob, Kashier, Fawry and Geidea callback was each modified after signing (the amount changed to 1) and re-posted. All four are rejected, because the signature covers the amount.

**Replay and ordering.** The same callback twice dispatches once. A re-signed payload with the same transaction id but a different body is dropped as a duplicate. An older callback that arrives after a newer one is dropped as stale. A callback with no timestamp is never called stale, which is the honest choice: without a timestamp there is nothing to order by.

**Mass assignment and the panel.** `ManualPayment` is guarded with `['*']`, so nothing from a request can be filled. Posting `amount_minor`, `currency` and `status` alongside an approval changes none of them. The panel answers 403 with no signed-in user and 403 without the Gate ability; both write routes carry the `web` middleware, which carries CSRF; an unknown reference is a 404; approving twice dispatches one event; an expired payment cannot be approved; the decision is taken under a row lock so two clicks cannot both settle.

**Uploads.** A PHP file renamed to look like a receipt is rejected by the MIME rule, an oversized file is rejected by the size rule, the stored name is a UUID with the guessed extension, the directory is the payment's own reference, and the disk is private. Proofs are streamed only through the panel route, behind the same ability, and a traversal reference is a 404.

**Hostile gateway responses.** A response that is not JSON becomes a `GatewayException` rather than a crash. A 500 from the gateway becomes a `GatewayException` and releases the idempotency claim.

**Secrets.** No exception message contains a secret key, an API password or the expected signature. `tahseel:check` prints configuration state, never values.

**Language level.** No `unserialize`, `eval`, `shell_exec`, `passthru`, `proc_open` or `popen` anywhere in `src/`, asserted by a test that scans the tree.

**Dependencies.** `composer audit --locked` reports no advisories against the pinned set.

## Residual risk

Stated plainly, because a clean audit report is a lie.

1. **Ordering is not atomic.** Dedupe uses `add()`, which is atomic. The stale check reads the last timestamp and then writes it, so two callbacks arriving in the same instant can both be treated as fresh. The window is microseconds and both callbacks carry valid signatures, so the exposure is a rare double dispatch of an out-of-order pair, not a forgery. A lock would close it at the cost of a lock per callback.
2. **The package cannot police the amount.** It does not store orders. `matchesAmount()` makes the right check easy; it does not make it mandatory. An application that ignores it can still fulfil a callback for the wrong amount.
3. **CSRF depends on the middleware list.** The panel ships with `['web']`, which includes `ValidateCsrfToken`, and a test pins that. An application that replaces the middleware list with something without CSRF removes the protection, and the package will not stop it.
4. **The webhook route is not rate limited by default.** Each rejected request still costs a hash. The route takes middleware from config, and a `throttle` there is recommended in the README, but it is not forced: a throttle that is wrong for a busy merchant silently drops real callbacks, which is worse.
5. **Dedupe and ordering need a shared cache.** With the `array` or `file` cache on more than one server, each server keeps its own memory and the same callback can be dispatched once per server. The README says so.
6. **No antivirus on uploads.** A PDF that is also a malicious document passes the MIME check. Serve proofs with `Content-Disposition: attachment` (which the panel does) and do not render them in the panel's own origin.
7. **The panel's authority is the application's.** The package asks a Gate ability. Whether that ability is scoped tightly enough (a cashier versus an owner) is the application's decision.
8. **No live gateway was ever contacted.** Every driver's shape is verified against its own documentation and against a local mock, not against the provider's servers. See [sandboxes.md](sandboxes.md) for what is still unproven.
9. **Timing.** `hash_equals` is used everywhere, but Paymob and Kashier lower-case the incoming digest first, so the comparison leaks whether the length was right. That is not enough to forge a signature.

## What this audit did not cover

- The host application: whether it marks the order paid, whether it calls `matchesAmount()`, whether it stores keys outside `.env`, whether its own routes leak.
- The gateways' servers and their key handling.
- MySQL and PostgreSQL row-locking differences: the manual decision uses `lockForUpdate()` and the tests run on SQLite, where the lock is a no-op. The unique index on `reference` is the guarantee that does not depend on the engine.
- Denial of service at the network layer: request size limits, HTTP/2 floods, TLS.
- PCI DSS scope. Card data never reaches this package.
