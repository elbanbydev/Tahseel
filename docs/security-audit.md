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

1. **Ordering is atomic only where the cache can lock.** The stale check now runs under a short lock on stores that support locks (Redis, database, file, array, Memcached). On a store that cannot lock, it stays read-then-write, so two callbacks in the same instant can both count as fresh. Both carry valid signatures, so the exposure is a rare double dispatch of an out-of-order pair, not a forgery.
2. **The package cannot police the amount.** It does not store orders. `matchesAmount()` makes the right check easy; it does not make it mandatory. An application that ignores it can still fulfil a callback for the wrong amount.
3. **CSRF depends on the middleware list.** The panel ships with `['web']`, which includes `ValidateCsrfToken`, and a test pins that. An application that replaces the middleware list with something without CSRF removes the protection, and the package will not stop it.
4. **The webhook route is not rate limited by default.** Each rejected request still costs a hash. The route takes middleware from config, and a `throttle` there is recommended in the README, but it is not forced: a throttle that is wrong for a busy merchant silently drops real callbacks, which is worse.
5. **Dedupe and ordering need a shared cache.** With the `array` or `file` cache on more than one server, each server keeps its own memory and the same callback can be dispatched once per server. The README says so.
6. **No antivirus on uploads.** A PDF that is also a malicious document passes the MIME check. Serve proofs with `Content-Disposition: attachment` (which the panel does) and do not render them in the panel's own origin.
7. **The panel's authority is the application's.** The package asks a Gate ability. Whether that ability is scoped tightly enough (a cashier versus an owner) is the application's decision.
8. **No live gateway was ever contacted.** Every driver's shape is verified against its own documentation and against a local mock, not against the provider's servers. See [sandboxes.md](sandboxes.md) for what is still unproven.
9. **Timing.** `hash_equals` is used everywhere, but Paymob and Kashier lower-case the incoming digest first, so the comparison leaks whether the length was right. That is not enough to forge a signature.

## v0.2.1 additions: second pass

A separate review of the v0.2.1 additions (audit trail, customer status endpoint, panel search and CSV export, transfer-reference uniqueness, limits, expiry) found six more problems. All six are fixed with tests.

| # | Severity | Finding | Fix |
| --- | --- | --- | --- |
| F-07 | Medium | **The duplicate-reference check ran after the proof upload.** A refused duplicate left its uploaded file on the disk, so repeated junk references filled storage. | The check now runs before any file is stored. |
| F-08 | Medium | **The duplicate check was case- and space-sensitive.** `TRX 12`, `trx12` and ` TRX12 ` passed the check as three different references even though the unique index on `transfer_reference` may see them as one, depending on the database collation. | References are normalised (trimmed, inner whitespace collapsed, uppercased) before the check and before storage. |
| F-09 | Medium | **A race past the duplicate check surfaced as a raw database error.** Two requests in the same instant both passed the check and the second hit the unique index. | The `QueryException` from the unique index is caught and re-thrown as `DuplicateTransferReferenceException`, the same answer a normal duplicate gets. |
| F-10 | Medium | **An expired payment with a receipt in hand could never be decided.** The window check refused every decision after `expires_at`, including a human approving a receipt that arrived in time. `tahseel:manual:expire` also swept `awaiting_review` rows, deleting payments a human was looking at. | The window refusal now applies only to payments nobody answered (`pending`). `expireOverdue()` expires only `pending` rows unless the new `expire_awaiting_review` config (off by default) is turned on. This reverses the v0.1 note that an expired payment can never be approved; it is deliberate, and the README says so. |
| F-11 | Low | **`_` and `%` in panel search were LIKE wildcards.** Searching for a transfer reference containing `_` matched everything one character wide. | Search terms are escaped with an explicit `ESCAPE '!'` clause. |
| F-12 | Low | **A failed audit write broke the payment flow.** The audit insert ran in-line, so a database hiccup on the log table could fail an approval. | Audit writes are wrapped in `try/catch` and reported through Laravel's exception handler instead. The `ManualPaymentAwaitingReview` event now fires before the audit row, so listeners hear about a payment even if the audit table is down. |

Residual risk specific to the v0.2.1 additions, stated plainly:

- **A rejected or expired reference stays used.** A customer who mistypes their transfer reference, gets rejected, and pays again with the same reference is refused. That is the safe direction (the reference is the anti-double-spend key) but support should know it.
- **First-submitter griefing on receipt numbers.** Anyone who learns a payment's unguessable reference can attach any transfer reference to it first. The rate limit on the proof route (`proof_middleware`, default `['web', 'throttle:30,1']`) is the only brake.
- **The status endpoint is unauthenticated.** Anyone holding the unguessable reference can read `status`, `amount` and `expires_at` — nothing else. It is rate limited the same way.
- **Limits are in minor units whatever the currency**, and are enforced at creation only. Changing them later does not touch open payments.
- **The CSV export carries PII** (names, phones, references) behind the panel ability. Formula injection is neutralised; who can open the file is still your Gate.
- **The unique index can fail to build on existing data.** If `transfer_reference` already has duplicates, the migration refuses until they are cleaned up.

## State-transition review (logic pass)

A dedicated review of every payment state transition across all five drivers ([state-transitions.md](state-transitions.md) is the full table) found seven more problems. All seven are fixed with tests in `tests/Feature/StateTransitionTest.php` and `tests/Feature/ManualRulesTest.php`.

| # | Severity | Finding | Fix |
| --- | --- | --- | --- |
| L-01 | Critical | **A status change on the same transaction id was dropped as a replay.** The dedupe key was the transaction id alone. Paymob cash/wallet payments report pending then success on ONE transaction id; Fawry keeps one `fawryRefNumber` from NEW to PAID; Geidea keeps the PAY transaction id from initiated to success. In every case the success callback was answered `duplicate` and `PaymentSucceeded` never dispatched: money arrived and the application was never told. | The dedupe key now includes the normalised status: same transaction, same state, twice, is a replay; a new state is not. |
| L-02 | High | **Fawry ordering never ran.** `paymentTime` is epoch milliseconds, which no date parser reads, so the stale check silently never applied to Fawry. | Epoch numbers are handled directly: 13 digits as milliseconds, 10-11 as seconds. |
| L-03 | High | **Geidea ordering never ran.** Ordering used the order's `createdDate`, constant across its callbacks, so no Geidea callback could ever be older than another. | Geidea events now carry the signed per-callback `timeStamp` (day-first format, parsed as such). |
| L-04 | High | **A Geidea refund callback read as a second success.** Geidea keeps the signed `status` at `Success` on a refund and puts `Refunded` in the unsigned `detailedStatus`, which the parser ignored, so `PaymentRefunded` never fired. | When the signed status is `Success`, a `detailedStatus` of refunded/voided now maps to refunded/voided. detailedStatus is unsigned, so it is trusted only in that direction; this is a documented residual risk below. |
| L-05 | Medium | **Kashier called every unknown status `pending` and dispatched it.** `status` is a signed field, so an unknown value is genuinely new (a refund, a new Kashier state), and labelling it pending misstates the money. | Unknown signed statuses are refused with a 400, like Fawry and Geidea already did; refund/void status names are mapped per Kashier's docs (unverified live). |
| L-06 | Medium | **A proof upload could resurrect an expired manual payment.** `submitProof` read and wrote the row without a lock, so an expiry landing while the screenshot uploaded was overwritten back to `awaiting_review` after `PaymentFailed` had already been dispatched. | Submission now holds the row lock and re-checks decidability under it; a refused upload is deleted from the disk. |
| L-07 | Low | **A resubmitted screenshot orphaned the previous file.** | The replaced file is deleted after the new one saves. |
| L-08 | Medium | **The panel hid the decision buttons for an expired payment with a receipt in hand**, contradicting the rule the backend enforces since the review pass (a receipt-holding payment can be decided however late). The only way to decide one was the API. | The panel now shows Approve/Reject for every `awaiting_review` payment, expired or not. |
| L-09 | Medium | **A rejected or expired manual payment had no way back.** A stranger who attached a receipt number first, or a mistyped reference the human already rejected, locked the real customer out for good. | A human can now reopen a rejected or expired payment (panel button and `ManualPayments::reopen`): proof goes back to review, a fresh window otherwise, the trail records it, and the application hears `PaymentPending`. Approved stays final. |

Residual risk this pass added or restated, plainly:

- **An approved manual payment is final by design**: reversing it is a refund, which the manual driver does not model. A mistaken approval is settled outside the package.
- **Geidea's `detailedStatus` is not signed.** Someone holding a captured genuine callback can replay it with the field flipped to `Refunded`. The signed per-callback timestamp keeps such a replay ordered after the real success, and dedupe keys differ by status so it dispatches once. It cannot turn a refund into a success. Applications that act on refunds should confirm through the Geidea API, which the package's refund call already does.
- **A Paymob refund callback without `merchant_order_id`** orders by Paymob's order id while the success ordered by the merchant reference; the two never compare, so a late success after such a refund still dispatches.
- **Timestamp ties** (two Paymob transactions created in the same second) both dispatch; Paymob gives no finer time.
- **Kashier refund/void status names** come from Kashier's documentation, not a live callback.

## Post-v0.2.2 additions review (Dec 3, 2026)

A short pass over everything added after v0.2.2 (the open pull requests): the Arabic/RTL panel localization, panel pagination, `tahseel:check` warnings, `Tahseel::fake()`, `tahseel:manual:prune-proofs`, the CI changes and the new docs.

Findings, plainly:

- **No new trust boundary was added.** The localization reads a server-side config value; statuses render through the enum; pagination parameters pass through Laravel's paginator and Blade escaping.
- **`tahseel:manual:prune-proofs` deletes files named by `proof_path`.** Those paths are generated by the package itself on upload (`Storage::putFile` style server-side names), never taken from a request, so a path like `../../` cannot arrive through the proof route. Only console users can run the command, and only rows whose status is approved or rejected are touched.
- **`Tahseel::fake()` is a loaded foot-gun only if called outside tests**: after it runs, `createPayment` returns sessions no gateway ever saw. It swaps nothing on its own; a merchant has to call it. Documented as test-only.
- **The `tahseel:check` warnings read config and print**; they change nothing and keep failing only on missing keys, as before.
- The new GitHub issue/PR templates warn against pasting secrets, but templates cannot enforce that.

Residual risk unchanged from the sections above.

## What this audit did not cover

- The host application: whether it marks the order paid, whether it calls `matchesAmount()`, whether it stores keys outside `.env`, whether its own routes leak.
- The gateways' servers and their key handling.
- MySQL and PostgreSQL row-locking differences: the manual decision uses `lockForUpdate()` and the tests run on SQLite, where the lock is a no-op. The unique index on `reference` is the guarantee that does not depend on the engine.
- Denial of service at the network layer: request size limits, HTTP/2 floods, TLS.
- PCI DSS scope. Card data never reaches this package.
