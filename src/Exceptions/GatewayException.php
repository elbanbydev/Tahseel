<?php

declare(strict_types=1);

namespace Tahseel\Exceptions;

/**
 * Thrown when a gateway rejects a request or answers with something unusable.
 */
final class GatewayException extends TahseelException
{
    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(
        string $message,
        public readonly ?string $gateway = null,
        public readonly ?string $operation = null,
        public readonly ?int $statusCode = null,
        public readonly array $response = [],
    ) {
        parent::__construct($message, $statusCode ?? 0);
    }

    public static function fromResponse(string $gateway, string $operation, int $statusCode, mixed $body): self
    {
        return new self(
            sprintf('%s %s failed with HTTP %d: %s', $gateway, $operation, $statusCode, self::describe($body)),
            $gateway,
            $operation,
            $statusCode,
            is_array($body) ? $body : [],
        );
    }

    /**
     * The gateway never answered. The outcome is unknown, not failed.
     */
    public static function unreachable(string $gateway, string $operation, string $reason): self
    {
        return new self(
            sprintf(
                '%s %s did not get an answer from the gateway (%s). The request may or may not have been processed: check the gateway dashboard before retrying.',
                $gateway,
                $operation,
                $reason,
            ),
            $gateway,
            $operation,
        );
    }

    public static function invalidResponse(string $gateway, string $operation): self
    {
        return new self(
            sprintf('%s %s returned a response without the fields Tahseel needs.', $gateway, $operation),
            $gateway,
            $operation,
        );
    }

    private static function describe(mixed $body): string
    {
        if (is_array($body)) {
            if (isset($body['detail']) && is_scalar($body['detail'])) {
                return (string) $body['detail'];
            }

            if (isset($body['message']) && is_scalar($body['message'])) {
                return (string) $body['message'];
            }

            $parts = [];

            foreach ($body as $field => $messages) {
                if (is_array($messages)) {
                    $messages = array_map(static fn (mixed $message): string => is_scalar($message) ? (string) $message : (json_encode($message) ?: ''), $messages);
                }

                $parts[] = $field.': '.(is_array($messages) ? implode(' ', $messages) : (is_scalar($messages) ? (string) $messages : 'invalid'));
            }

            if ($parts !== []) {
                return implode(' | ', $parts);
            }
        }

        if (is_string($body) && $body !== '') {
            return mb_substr($body, 0, 500);
        }

        return 'no response body';
    }
}
