<?php

declare(strict_types=1);

namespace Tahseel\Enums;

/**
 * The normalised state of a payment, independent of the gateway that reported it.
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case Voided = 'voided';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
