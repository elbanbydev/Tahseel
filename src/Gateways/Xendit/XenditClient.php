<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Xendit;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Xendit's Payments API: Payment Sessions and refunds.
 *
 * Authentication is Basic with the secret key as the username and an empty
 * password, and every call carries the documented `api-version` header.
 *
 * Amounts are the currency's smallest unit (10000 is PHP 100.00).
 *
 * @see https://docs.xendit.co/apidocs/create-session
 * @see https://docs.xendit.co/apidocs/create-a-refund
 */
final readonly class XenditClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private string $apiVersion,
        private int $timeout = 30,
    ) {}

    /**
     * POST /sessions - the hosted checkout page. With mode PAYMENT_LINK the
     * response carries payment_link_url, the page the customer is sent to.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createSession(array $payload): array
    {
        $response = $this->transport('xendit', 'create session', fn (): Response => $this->request()->post($this->url('sessions'), $payload));

        return $this->unwrap('create session', $response);
    }

    /**
     * POST /refunds - refunds are keyed by Xendit's payment id, not by the
     * session, and always carry an explicit amount.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(array $payload): array
    {
        $response = $this->transport('xendit', 'refund', fn (): Response => $this->request()->post($this->url('refunds'), $payload));

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth($this->secretKey, '')
            ->withHeader('api-version', $this->apiVersion)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('xendit', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('xendit', $operation);
        }

        return $body;
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
