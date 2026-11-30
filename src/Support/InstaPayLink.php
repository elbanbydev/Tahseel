<?php

declare(strict_types=1);

namespace Tahseel\Support;

/**
 * Checks an InstaPay payment link before a page shows it to a customer.
 *
 * The format (`https://ipn.eg/S/{handle}`) comes from third-party descriptions
 * of the InstaPay app's share sheet, not from an InstaPay publication, so treat
 * it as unverified until you have compared it with a link your own app makes.
 * The check is deliberately strict: https only, the exact host, no user info,
 * no port, so a lookalike domain or `ipn.eg@evil.example` never passes.
 */
final class InstaPayLink
{
    private const HOST = 'ipn.eg';

    /**
     * @return string|null the canonical link, or null when it is not an InstaPay link
     */
    public static function canonical(string $link): ?string
    {
        $link = trim($link);

        $parts = parse_url($link);

        if (! is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== self::HOST
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        if (preg_match('#^/S/([A-Za-z0-9._\-]{1,64})/?$#', (string) ($parts['path'] ?? ''), $found) !== 1) {
            return null;
        }

        return 'https://'.self::HOST.'/S/'.$found[1];
    }

    public static function isValid(string $link): bool
    {
        return self::canonical($link) !== null;
    }
}
