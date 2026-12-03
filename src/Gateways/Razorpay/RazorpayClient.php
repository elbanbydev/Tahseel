<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Razorpay;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Razorpay's API: JSON bodies, HTTP Basic with the
 * key id as the username and the key secret as the password. There is one
 * host, api.razorpay.com; test and live are separated by the key itself
 * (rzp_test_... / rzp_live_...).
 *
 * @see https://razorpay.com/docs/api/payments/payment-links/create-standard
 * @see https://razorpay.com/docs/api/payments/fetch-payment
 * @see https://razorpay.com/docs/api/refunds/create-normal
 */
final readonly class RazorpayClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $keyId,
        private string $keySecret,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v1/payment_links - create a Standard Payment Link. The
     * documented response carries the hosted page's short_url.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPaymentLink(array $payload): array
    {
        $response = $this->transport('razorpay', 'create payment link', fn (): Response => $this->request()
            ->post($this->url('v1/payment_links'), $payload));

        return $this->unwrap('create payment link', $response);
    }

    /**
     * GET /v1/payments/{id} - the documented server-side status check.
     *
     * @return array<string, mixed>
     */
    public function fetchPayment(string $id): array
    {
        $response = $this->transport('razorpay', 'fetch payment', fn (): Response => $this->request()
            ->get($this->url('v1/payments/'.rawurlencode($id))));

        return $this->unwrap('fetch payment', $response);
    }

    /**
     * POST /v1/payments/{id}/refund - an omitted amount refunds the whole
     * captured payment; an amount is a partial refund in the smallest
     * currency unit. The documented X-Refund-Idempotency header (key at
     * least 10 characters) makes a retried request safe.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $id, array $payload, ?string $idempotencyKey = null): array
    {
        $response = $this->transport('razorpay', 'refund', function () use ($id, $payload, $idempotencyKey): Response {
            $request = $this->request();

            if ($idempotencyKey !== null) {
                $request = $request->withHeader('X-Refund-Idempotency', $idempotencyKey);
            }

            return $request->post($this->url('v1/payments/'.rawurlencode($id).'/refund'), $payload);
        });

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth($this->keyId, $this->keySecret)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('razorpay', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('razorpay', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
