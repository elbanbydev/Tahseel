<?php

declare(strict_types=1);

namespace Paykit\Contracts;

use Paykit\Data\PaymentRequest;
use Paykit\Data\PaymentSession;
use Paykit\Data\WebhookEvent;
use Paykit\Exceptions\GatewayException;
use Paykit\Exceptions\InvalidSignatureException;
use Paykit\Exceptions\InvalidWebhookException;

/**
 * The contract every Paykit driver implements.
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
