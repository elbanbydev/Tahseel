<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * Two requests used the same idempotency key at the same time. One of them is
 * already talking to the gateway; the other must not create a second payment.
 */
final class ConcurrentPaymentException extends TahseelException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf(
            'Another request is already creating a payment for idempotency key [%s]. Retry once it finishes; nothing was charged twice.',
            mb_substr($key, 0, 100),
        ));
    }
}
