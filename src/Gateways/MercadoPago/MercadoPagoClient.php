<?php

declare(strict_types=1);

namespace Tahseel\Gateways\MercadoPago;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Mercado Pago's API: JSON bodies, Bearer access
 * token. There is one host, api.mercadopago.com; the token prefix
 * (TEST-... / APP_USR-...) decides which side you are on.
 *
 * Unlike most gateways, amounts here are MAJOR units with decimals.
 *
 * @see https://www.mercadopago.com/developers/en/reference/online-payments/checkout-pro/preferences/create-preference/post
 * @see https://www.mercadopago.com/developers/en/reference/online-payments/checkout-api-payments/create-refund/post
 */
final readonly class MercadoPagoClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $accessToken,
        private int $timeout = 30,
    ) {}

    /**
     * POST /checkout/preferences - create a Checkout Pro preference. The
     * documented response carries init_point, the hosted page to redirect
     * the payer to (never sandbox_init_point).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPreference(array $payload): array
    {
        $response = $this->transport('mercadopago', 'create preference', fn (): Response => $this->request()
            ->post($this->url('checkout/preferences'), $payload));

        return $this->unwrap('create preference', $response);
    }

    /**
     * GET /v1/payments/{id} - the documented source of truth after a
     * webhook signal or a browser return.
     *
     * @return array<string, mixed>
     */
    public function fetchPayment(string $id): array
    {
        $response = $this->transport('mercadopago', 'fetch payment', fn (): Response => $this->request()
            ->get($this->url('v1/payments/'.rawurlencode($id))));

        return $this->unwrap('fetch payment', $response);
    }

    /**
     * POST /v1/payments/{id}/refunds - an empty body refunds the whole
     * approved payment; {"amount": x} is a partial refund in MAJOR units.
     * The documented X-Idempotency-Key header makes a retried refund safe.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $id, array $payload, ?string $idempotencyKey = null): array
    {
        $response = $this->transport('mercadopago', 'refund', function () use ($id, $payload, $idempotencyKey): Response {
            $request = $this->request();

            if ($idempotencyKey !== null) {
                $request = $request->withHeader('X-Idempotency-Key', $idempotencyKey);
            }

            return $request->post($this->url('v1/payments/'.rawurlencode($id).'/refunds'), $payload);
        });

        return $this->unwrap('refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->accessToken)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('mercadopago', $operation, $response->status(), $response->json());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw GatewayException::invalidResponse('mercadopago', $operation);
        }

        return $data;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
