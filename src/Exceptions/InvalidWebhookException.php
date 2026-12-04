<?php

declare(strict_types=1);

namespace Paykit\Exceptions;

/**
 * Thrown when a correctly signed webhook is of a kind Paykit does not understand.
 */
final class InvalidWebhookException extends PaykitException
{
    public static function unsupportedType(string $gateway, string $type): self
    {
        return new self(sprintf('The [%s] webhook type [%s] is not supported.', $gateway, $type));
    }
}
