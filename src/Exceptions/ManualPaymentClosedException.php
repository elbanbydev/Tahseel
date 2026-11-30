<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

use Tahseel\Enums\ManualPaymentStatus;

/**
 * The manual payment is past the point where that decision can be made: it
 * expired, it was already rejected, or it was already approved.
 */
final class ManualPaymentClosedException extends TahseelException
{
    public static function forStatus(string $reference, ManualPaymentStatus $status): self
    {
        return new self(sprintf('The manual payment [%s] is already %s and cannot be decided again.', $reference, $status->value));
    }

    public static function expired(string $reference): self
    {
        return new self(sprintf('The manual payment [%s] expired before it was confirmed.', $reference));
    }
}
