<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Adyen;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Adyen's Checkout API v71: JSON bodies, X-API-Key
 * header. The test host is checkout-test.adyen.com; live traffic goes to
 * a per-merchant host ({prefix}-checkout-live.adyenpayments.com), so the
 * base url is configuration, not a constant.
 *
 * Amounts are MINOR units (1130 is 11.30 EUR).
 *
 * @see https://docs.adyen.com/api-explorer/Checkout/71/post/sessions
 * @see https://docs.adyen.com/api-explorer/Checkout/71/post/payments/(paymentPspReference)/refunds
 */
final readonly class AdyenClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v71/sessions - create a payment session. The documented
     * response carries a hosted-checkout url to redirect the shopper to.
     * The documented Idempotency-Key header keeps a retried call single.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createSession(array $payload, string $idempotencyKey): array
    {
        $response = $this->transport('adyen', 'create session', fn (): Response => $this->request()
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post($this->url('sessions'), $payload));

        return $this->unwrap('create session', $response);
    }

    /**
     * POST /v71/payments/{paymentPspReference}/refunds - the amount is
     * required, in MINOR units. The API acknowledges the request; the
     * outcome arrives asynchronously in a REFUND webhook.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $paymentPspReference, array $payload, string $idempotencyKey): array
    {
        $response = $this->transport('adyen', 'refund', fn (): Response => $this->request()
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post($this->url('payments/'.rawurlencode($paymentPspReference).'/refunds'), $payload));

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withHeader('X-API-Key', $this->apiKey)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('adyen', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('adyen', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
