<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Flutterwave;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over Flutterwave's v3 API: JSON bodies and a Bearer
 * secret key. One host serves test and live traffic - the key prefix
 * (FLWSECK_TEST- / FLWSECK-) decides which side you are on.
 *
 * Amounts are MAJOR units on the wire (7500 is 7,500 naira), the opposite
 * of Paystack and most of the other drivers.
 *
 * @see https://developer.flutterwave.com/api/charge/standard
 * @see https://developer.flutterwave.com/api/transactions/verify-transaction
 * @see https://developer.flutterwave.com/api/transactions/transaction-refund
 * @see https://developer.flutterwave.com/api/transactions/get-transaction-refunds
 */
final readonly class FlutterwaveClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /payments - create a hosted checkout link. The documented
     * response carries data.link, the page the customer is sent to.
     * Flutterwave documents no idempotency header, so a retried call is
     * kept single by the driver's own idempotency store instead of a
     * header invented here.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPayment(array $payload): array
    {
        $response = $this->transport('flutterwave', 'create payment', fn (): Response => $this->request()->post($this->url('payments'), $payload));

        return $this->unwrap('create payment', $response);
    }

    /**
     * GET /transactions/{id}/verify - the documented server-side check,
     * and the truth behind every charge notification.
     *
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $id): array
    {
        $response = $this->transport('flutterwave', 'verify transaction', fn (): Response => $this->request()->get($this->url('transactions/'.rawurlencode($id).'/verify')));

        return $this->unwrap('verify transaction', $response);
    }

    /**
     * POST /transactions/{id}/refund - an omitted amount refunds the whole
     * payment; an amount is a partial refund, in MAJOR units.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function refund(string $transactionId, array $payload): array
    {
        $response = $this->transport('flutterwave', 'refund', fn (): Response => $this->request()->post(
            $this->url('transactions/'.rawurlencode($transactionId).'/refund'),
            // An empty array would be encoded as [], so a refund with no
            // amount and no comment goes as an explicit empty object.
            $payload === [] ? (object) [] : $payload,
        ));

        return $this->unwrap('refund', $response);
    }

    /**
     * GET /refunds/{id} - the documented way to read a refund's own state.
     *
     * @return array<string, mixed>
     */
    public function fetchRefund(string $refundId): array
    {
        $response = $this->transport('flutterwave', 'fetch refund', fn (): Response => $this->request()->get($this->url('refunds/'.rawurlencode($refundId))));

        return $this->unwrap('fetch refund', $response);
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->secretKey)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * Flutterwave answers HTTP 200 with {"status": "error"} as well as with
     * real 4xx codes, so both are failures here.
     *
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        $body = $response->json();

        if ($response->failed()) {
            throw GatewayException::fromResponse('flutterwave', $operation, $response->status(), $body);
        }

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('flutterwave', $operation);
        }

        if (($body['status'] ?? null) === 'error') {
            throw GatewayException::fromResponse('flutterwave', $operation, $response->status(), $body);
        }

        return $body;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
