<?php

declare(strict_types=1);

namespace Paykit\Exceptions;

/**
 * No manual payment carries that reference.
 */
final class ManualPaymentNotFoundException extends PaykitException
{
    public static function forReference(string $reference): self
    {
        return new self(sprintf('No manual payment matches the reference [%s].', $reference));
    }
}
