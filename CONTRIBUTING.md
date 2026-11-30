# Contributing

Thanks for taking a look. A few rules keep this package boring in the good way.

## Getting set up

```bash
composer install
composer check     # Pint, Larastan and Pest
```

## Ground rules

- **Every payment path needs a test.** HTTP is faked; callbacks are recorded fixtures under `tests/Fixtures`. Do not add a test that talks to a real gateway.
- **Signature verification stays mandatory.** A driver that cannot verify a callback must refuse it, not parse it.
- **Amounts stay integers.** No floats in anything that reaches a gateway.
- **`composer check` must pass.** Pint fixes formatting, Larastan runs at level 6 over `src`, Pest must be green.
- **Keep the README honest.** If something is not supported, say so in "What v0.1 does not do" rather than implying it works.

## Adding a gateway

1. Implement `Tahseel\Contracts\Gateway`.
2. Add a `create{Name}Driver()` method to `TahseelManager`.
3. Add the driver block to `config/tahseel.php`.
4. Add fixtures and tests, including a signature test that pins the exact signed string.
5. Document the credentials and the limitations.

## Reporting a security issue

Please do not open a public issue. See [SECURITY.md](SECURITY.md).
