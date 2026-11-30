<?php

declare(strict_types=1);

namespace Tahseel\Contracts;

use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;

/**
 * The contract every Tahseel driver implements.
 */
interface Gateway
{
    /**
     * The driver name used in configuration and in webhook URLs.
     */
    public function name(): string;

    /**
     * Start one payment attempt and return where to send the payer.
     *
     * @throws GatewayException
     */
    public function createPayment(PaymentRequest $request): PaymentSession;

    /**
     * Verify a callback and turn it into a WebhookEvent.
     *
     * @param  array<string, mixed>  $payload  The decoded request body.
     * @param  array<string, mixed>  $query  The request query string (Paymob sends its HMAC there).
     * @param  array<string, mixed>  $headers  The request headers (Kashier signs in a header). Values may be a string or a list of strings.
     *
     * @throws InvalidSignatureException
     * @throws InvalidWebhookException
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent;
}
