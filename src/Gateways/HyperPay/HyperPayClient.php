<?php

declare(strict_types=1);

namespace Tahseel\Gateways\HyperPay;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over HyperPay's OPPWA-style API: form-encoded bodies with a
 * Bearer access token. Test host eu-test.oppwa.com, live eu-prod.oppwa.com.
 *
 * @see https://hyperpay.docs.oppwa.com/integrations/widget
 */
final readonly class HyperPayClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $accessToken,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v1/checkouts - prepare a checkout; the id drives the payment widget.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function prepareCheckout(array $payload): array
    {
        return $this->call('prepare checkout', 'v1/checkouts', $payload);
    }

    /**
     * POST /v1/payments/{id} - backoffice operation (refund) on a payment.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function backoffice(string $paymentId, array $payload): array
    {
        return $this->call('backoffice operation', 'v1/payments/'.rawurlencode($paymentId), $payload);
    }

    /**
     * GET /v1/checkouts/{id}/payment - the status after the shopper returns.
     *
     * @return array<string, mixed>
     */
    public function paymentStatus(string $checkoutId, string $entityId): array
    {
        $response = $this->transport('hyperpay', 'payment status', fn (): Response => Http::withToken($this->accessToken)
            ->acceptJson()
            ->timeout($this->timeout)
            ->get($this->url('v1/checkouts/'.rawurlencode($checkoutId).'/payment'), ['entityId' => $entityId]));

        if ($response->failed()) {
            throw GatewayException::fromResponse('hyperpay', 'payment status', $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('hyperpay', 'payment status');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function call(string $operation, string $path, array $payload): array
    {
        $response = $this->transport('hyperpay', $operation, fn (): Response => Http::withToken($this->accessToken)
            ->acceptJson()
            ->asForm()
            ->timeout($this->timeout)
            ->post($this->url($path), $payload));

        $data = $response->json();

        if ($response->failed() || ! is_array($data)) {
            throw GatewayException::fromResponse('hyperpay', $operation, $response->status(), is_array($data) ? $data : null);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
