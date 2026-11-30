<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * A receipt number can settle one payment. This one is already attached to another.
 */
final class DuplicateTransferReferenceException extends TahseelException
{
    public static function forReceipt(): self
    {
        return new self('That transfer reference is already attached to another payment.');
    }
}
