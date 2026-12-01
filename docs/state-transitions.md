# Payment state transitions

Every state a payment can pass through in Tahseel, per driver, and what the package does at the edges: late, repeated, out-of-order and contradictory news about money. The normalised states are `pending`, `succeeded`, `failed`, `refunded`, `voided` (`Tahseel\Enums\PaymentStatus`).

Two guards run before any event reaches your code (`WebhookGuard`):

- **Replay.** The same transaction reporting the same state twice is answered `{"status":"duplicate"}` and dispatched once. The same transaction reporting a NEW state is not a replay: a pending-then-paid pair on one transaction id dispatches both.
- **Out of order.** A callback whose timestamp is older than one already handled for the same order is answered `{"status":"stale"}` and dropped. A callback with no readable timestamp is never treated as stale.

The timestamp each driver orders by:

| Driver | Orders by | Notes |
| --- | --- | --- |
| Paymob | `created_at` of the transaction | Per transaction; a refund is a separate, later transaction. |
| Kashier | `creationDate` of the transaction | Absent from some payloads; then ordering does not apply. |
| Fawry | `paymentTime` (epoch milliseconds) | Read as milliseconds; a date parser cannot read it. |
| Geidea | `timeStamp` of the callback | Signed per callback. `createdDate` is the order's creation, constant across its callbacks, so it is NOT used for ordering. |
| Manual | `decided_at`, set by the package | Events bypass the webhook guards; the row lock is the guard. |

## Paymob

States come from four boolean flags on the transaction object: `is_refunded` → refunded, else `is_voided` → voided, else `pending` → pending, else `success` → succeeded, else failed.

- A cash or wallet payment can report `pending: true` first and `success: true` later **on the same transaction id**. Both dispatch; the retry of either is a duplicate.
- A refund is a **new transaction** on the same order, later by `created_at`, so ordering keeps it after the success. If a refund callback ever carries no `merchant_order_id`, it is keyed by Paymob's order id for ordering while the success was keyed by the merchant reference — the two never compare, and a success that physically arrives after that refund is still dispatched. Treat `PaymentRefunded` as the final word when it comes from your own refund call.
- Two attempts on one order are two transactions. A failed attempt created before a successful one is dropped as stale whenever it arrives.
- Timestamp ties (two transactions created in the same second) both dispatch; Paymob does not give finer time.

## Kashier

`status` is one of the signed fields, so an unrecognised value is genuinely new, never forged: it is refused with a 400, not guessed at.

- `SUCCESS` → succeeded; `FAILURE`, `FAILED`, `DECLINED`, `CANCELLED`, `EXPIRED` → failed; `PENDING`, `AUTHORIZED` → pending; `REFUNDED`, `PARTIALLY_REFUNDED` → refunded; `VOIDED` → voided.
- The refund and void mappings follow Kashier's documentation and have NOT been seen on a live callback.

## Fawry

`orderStatus` is signed: `PAID` → succeeded; `REFUNDED`, `PARTIAL_REFUNDED` → refunded; `CANCELED`, `EXPIRED`, `FAILED` → failed; `NEW` → pending; anything else is refused.

- A PayAtFawry order is one `fawryRefNumber` from NEW to PAID. Both states dispatch; the PAID retry is a duplicate.
- `paymentTime` is epoch milliseconds and is ordered as such.

## Geidea

The signed `status` decides first: `Success` needs `responseCode` `000` or it is failed; `REFUNDED`/`PARTIALLY_REFUNDED` → refunded; `VOIDED` → voided; the failed and pending families map by name; anything unknown is refused.

- On a refund callback Geidea keeps the signed `status` at `Success` and puts `Refunded` in `detailedStatus` (per its sample callbacks, not verified live). `detailedStatus` is NOT a signed field, so Tahseel trusts it only to turn a success into a refund or void, never the other way, and this is a documented residual risk: someone holding a captured genuine callback could replay it with a flipped unsigned field. Ordering uses the signed per-callback `timeStamp`, so such a replay is at least ordered after the real success.

## Manual (Vodafone Cash, InstaPay)

`pending` → `awaiting_review` → `approved` / `rejected`; `pending` → `expired` (and `awaiting_review` → `expired` only when `expire_awaiting_review` is on). Approved raises `PaymentSucceeded`, rejected and expired raise `PaymentFailed`.

- The amount and currency are read from the row at decision time; nothing in a request can change them.
- A decision holds a row lock, so two clicks cannot both settle, and a settled payment refuses every later decision. A second identical decision is a no-op with no second event.
- Proof submission locks the row too: an expiry or a human decision that lands while the screenshot uploads wins, and the refused upload is deleted from the disk.
- A payment whose proof already arrived can be decided after its window; one nobody answered is closed by `tahseel:manual:expire`.
- A resubmitted screenshot replaces the old file, which is deleted.
- A partial or wrong transfer amount is a human decision: the package never compares the transferred amount, because it cannot see the transfer. The panel shows the expected amount next to the receipt.
- **Reopen is the recovery path.** A rejected or expired payment can be reopened by a human (`ManualPayments::reopen`, or the panel's Reopen button): one with proof goes back to `awaiting_review`, one without starts a fresh window, the trail records it (`reopened`), and the application hears `PaymentPending` so it can un-fail the order. **Approved is final**: the money was confirmed, and reversing that is a refund, which the manual driver does not do.
