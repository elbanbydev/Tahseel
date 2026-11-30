<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * Thrown when a driver is asked for something it deliberately does not do.
 */
final class UnsupportedOperationException extends TahseelException
{
    public static function forGateway(string $gateway, string $operation): self
    {
        return new self(sprintf('The [%s] driver does not support %s.', $gateway, $operation));
    }
}
