# Threat model

Written before the attack pass, so the tests that follow have something to be measured against. It names what this package protects, who attacks it, where the trust boundaries are, and every attack the audit will try. The findings and the residual risk are in [security-audit.md](security-audit.md).

## What the package is

A Laravel package that starts payments on gateways across Egypt, the Gulf and international providers, receives their callbacks, and runs a manual transfer flow with a human approval panel. It is a library: the application that installs it owns the order, the customer and the money. That split decides most of what follows.

## Assets, in the order an attacker wants them

1. **The merchant's gateway credentials.** A secret key, an API key, an HMAC secret, a Fawry secure key, a Geidea API password. Leaked, they let someone create payments, refund to themselves, or forge callbacks.
2. **The decision that money arrived.** Whatever makes the application mark an order paid. Forged, it is free goods.
3. **The money itself.** A payment created for the wrong amount, a refund issued twice, a capture of more than was authorised.
4. **Customer data.** Name, phone, email, and the transfer screenshots a customer uploads.
5. **Availability.** A callback endpoint that can be made to burn CPU or throw 500s is a denial of service on checkout.

## Actors

| Actor | Capability |
| --- | --- |
| Anonymous internet | Can POST to the webhook route and the manual proof route. Can guess references. Cannot read the merchant's keys. |
| A customer with a valid payment reference | Can submit proof, re-submit proof, upload files. |
| A signed-in user of the host application without the panel ability | Can reach the panel route. Must not be able to decide. |
| A signed-in user with the panel ability | Trusted to decide payments. Still must not be able to change amounts, replay a decision, or reach a file outside the proof directory. |
| The gateway itself | Trusted for the truth of a callback only after its signature verifies. Not trusted for field types, field presence, or size. |
| A compromised or malicious gateway response | Can return huge bodies, wrong types, or echo request data back. |
| The application developer | Trusted, but a plausible-looking misuse (float arithmetic, passing a user-controlled redirect URL) must not silently become a vulnerability. |

## Trust boundaries

1. **Network → webhook route.** Everything here is untrusted until a signature verifies against a configured secret. After verification the payload is trusted for *content*, not for *shape*: types, missing keys and sizes are still hostile.
2. **Network → manual proof route.** The reference in the URL is the only credential. It must be unguessable, rate limited, and unable to change amount, status or destination.
3. **Request → panel.** Authorization by ability, CSRF on every write, and no request field that reaches an amount or a status.
4. **Package → gateway.** The package sends secrets to a configured host. A misconfigured host, or a URL that came from a request, must not become an exfiltration channel or a way to send the customer somewhere hostile.
5. **Package → application.** Events and exceptions are the only outputs. Neither may carry a secret, and both must be shaped so a correct application cannot accidentally trust a wrong value.
6. **Cache and database.** Shared state used for dedupe, ordering and idempotency. Concurrent writers are expected.

## Attacks to try, and what each would break

### A. Signature and verification

| # | Attack | Breaks |
| --- | --- | --- |
| A1 | Post a callback with no signature at all | Forged payment |
| A2 | Post with an empty or whitespace signature | Forged payment |
| A3 | Sign with the wrong secret | Forged payment |
| A4 | Take a valid callback and change the amount, then re-post | Amount tampering |
| A5 | Truncate, upper-case, or pad a valid signature | Signature parsing |
| A6 | Send a callback for gateway X to gateway Y's route, with X's signature | Cross-gateway confusion |
| A7 | Compare signature with `==` somewhere and exploit a timing or type-juggling difference | Signature bypass |
| A8 | Send the signature in the body where the driver reads the query (and vice versa) | Signature source confusion |

### B. Replay, duplication, ordering

| # | Attack | Breaks |
| --- | --- | --- |
| B1 | Replay the exact same valid callback twice | Double fulfilment |
| B2 | Replay it with one field changed but the same transaction id | Double fulfilment |
| B3 | Send an older callback after a newer one | Status regression |
| B4 | Send a callback with no timestamp, or an unparseable one | Ordering bypass |
| B5 | Send two callbacks concurrently | Dedupe race |

### C. Amount, currency and rounding

| # | Attack | Breaks |
| --- | --- | --- |
| C1 | A signed callback whose amount differs from the order | Free goods, if the application has no way to compare |
| C2 | Amounts with three decimals, exponents, negatives, or signs | Silent rounding |
| C3 | An amount so large it overflows an integer | Crash or wrong amount |
| C4 | Currency that is not three letters, or a lowercase code | Wrong-currency settlement |
| C5 | A float amount computed by the application (0.1 + 0.2) | Off-by-one piastre |

### D. Identity and correlation

| # | Attack | Breaks |
| --- | --- | --- |
| D1 | Use reference A's callback to settle order B | Order confusion |
| D2 | Use a Paymob order id as a Kashier order id | Refund to the wrong payment |
| D3 | Reference containing control characters, or 10 KB long | Log injection, crashes |
| D4 | Callback with a missing reference or transaction id | Mis-correlation |

### E. Idempotency and concurrency

| # | Attack | Breaks |
| --- | --- | --- |
| E1 | Two identical createPayment calls with the same idempotency key, concurrently | Double charge |
| E2 | A second call while the first is still in flight | Double charge |
| E3 | An idempotency key that collides across gateways | Wrong session returned |

### F. Hostile responses and hostile input to the gateway

| # | Attack | Breaks |
| --- | --- | --- |
| F1 | Gateway returns a huge body, invalid JSON, or a 500 | Crash, memory |
| F2 | Gateway returns the request echoed back | Secret echo |
| F3 | A redirect or callback URL from the request is `javascript:` or `file:` | Customer sent to a hostile URL |
| F4 | A redirect URL points at an internal host | SSRF (only if the package follows it; it must not) |

### G. Secrets

| # | Attack | Breaks |
| --- | --- | --- |
| G1 | Trigger an exception and read the message | Key disclosure |
| G2 | Run the diagnostic commands and read their output | Key disclosure |
| G3 | Cause the package to log the request or response | Key disclosure |

### H. The manual panel and the proof upload

| # | Attack | Breaks |
| --- | --- | --- |
| H1 | Reach the panel with no signed-in user | Unauthorised decision |
| H2 | Reach it signed in without the ability | Unauthorised decision |
| H3 | Approve without a CSRF token | Cross-site approval |
| H4 | Approve a reference that does not exist | Enumeration |
| H5 | Approve the same payment twice | Double fulfilment |
| H6 | Approve an expired payment | Paying outside the window |
| H7 | Put `amount` or `status` in the decision form | Mass assignment |
| H8 | Upload a PHP file as proof | Remote code execution |
| H9 | Upload a 50 MB file | Disk exhaustion |
| H10 | Read a proof file without the ability, or walk out of the proof directory | Data disclosure |
| H11 | Submit proof to a reference that is not yours | Fraudulent claim (limited by reference secrecy) |
| H12 | Brute-force references | Fraudulent claim |

### I. Supply chain and language-level

| # | Attack | Breaks |
| --- | --- | --- |
| I1 | A dependency advisory against a pinned version | Known CVE |
| I2 | `unserialize` on request data | Object injection |
| I3 | `eval`, shell execution, or dynamic include on request data | RCE |

## What this threat model deliberately excludes

- The host application's own logic: whether it marks the order paid, whether it checks the amount, whether it stores its keys safely. The package can only make the right thing easy and the wrong thing visible.
- The gateways' own security. A gateway that signs callbacks with a weak secret, or accepts a forged one, is out of reach.
- Physical access, a compromised server, or a compromised developer machine.
- PCI DSS scope. Card data never reaches this package; it stays on the gateway's hosted page.

Arabic version: [ar/threat-model.md](ar/threat-model.md)
