<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * Thrown when a webhook cannot be proven to come from the gateway.
 */
final class InvalidSignatureException extends TahseelException
{
    public static function forGateway(string $gateway): self
    {
        return new self(sprintf('The [%s] webhook signature is missing or does not match.', $gateway));
    }

    public static function incomplete(string $gateway, string $field): self
    {
        return new self(sprintf('The [%s] webhook payload is missing the signed field [%s].', $gateway, $field));
    }
}
