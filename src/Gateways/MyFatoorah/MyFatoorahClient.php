<?php

declare(strict_types=1);

namespace Tahseel\Gateways\MyFatoorah;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over MyFatoorah's v2 REST API.
 *
 * Every call is a POST with a Bearer token. MyFatoorah answers failures with
 * HTTP 200 and `IsSuccess: false`, so the body is checked, not only the code.
 *
 * @see https://docs.myfatoorah.com/docs/send-payment
 */
final readonly class MyFatoorahClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /v2/SendPayment - create an invoice and get its payment link.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function sendPayment(array $payload): array
    {
        return $this->call('SendPayment', $payload);
    }

    /**
     * POST /v2/GetPaymentStatus - the authoritative status of an invoice or payment.
     *
     * @return array<string, mixed>
     */
    public function getPaymentStatus(string $keyType, string $key): array
    {
        return $this->call('GetPaymentStatus', ['KeyType' => $keyType, 'Key' => $key]);
    }

    /**
     * POST /v2/MakeRefund - a refund request, reviewed by MyFatoorah's finance team.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function makeRefund(array $payload): array
    {
        return $this->call('MakeRefund', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed> the Data object of a successful envelope
     */
    private function call(string $operation, array $payload): array
    {
        $response = $this->transport('myfatoorah', $operation, fn (): Response => Http::withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->timeout($this->timeout)
            ->post($this->url('v2/'.$operation), $payload));

        $data = $response->json();

        if ($response->failed() || ! is_array($data)) {
            throw GatewayException::fromResponse('myfatoorah', $operation, $response->status(), is_array($data) ? $data : null);
        }

        // MyFatoorah reports its own failures inside a 200 envelope.
        if (($data['IsSuccess'] ?? false) !== true) {
            throw GatewayException::fromResponse('myfatoorah', $operation, $response->status(), $data);
        }

        $body = $data['Data'] ?? [];

        return is_array($body) ? $body : [];
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
