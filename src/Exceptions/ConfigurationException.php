<?php

declare(strict_types=1);

namespace Paykit\Exceptions;

/**
 * Thrown when a gateway is used without the configuration it needs.
 */
final class ConfigurationException extends PaykitException
{
    /**
     * @param  list<string>  $missing
     */
    public static function missing(string $gateway, array $missing): self
    {
        return new self(sprintf(
            'The [%s] gateway is missing configuration: %s.',
            $gateway,
            implode(', ', $missing),
        ));
    }
}
