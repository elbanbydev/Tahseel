<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * No manual payment carries that reference.
 */
final class ManualPaymentNotFoundException extends TahseelException
{
    public static function forReference(string $reference): self
    {
        return new self(sprintf('No manual payment matches the reference [%s].', $reference));
    }
}
