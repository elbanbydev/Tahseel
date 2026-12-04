<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayTabs;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Support\HandlesTransportFailures;

/**
 * Thin HTTP layer over the PayTabs PT2 API: JSON bodies, the profile's
 * Server Key in an Authorization header.
 *
 * PayTabs runs one endpoint per region and using another region's host
 * fails authentication even with a correct key, so the base url is
 * configuration, not a constant.
 *
 * Amounts are MAJOR units with decimals (500 or 1.3).
 *
 * @see https://support.paytabs.com/en/support/solutions/articles/60000992876-3-2-1-hosted-payment-page-apis-initiating-the-payment
 * @see https://support.paytabs.com/en/support/solutions/articles/60000807026-7-4-hosted-payment-page-apis-refund-transaction
 */
final readonly class PayTabsClient
{
    use HandlesTransportFailures;

    public function __construct(
        private string $baseUrl,
        private string $serverKey,
        private int $timeout = 30,
    ) {}

    /**
     * POST /payment/request - one endpoint for sales, auths, captures,
     * voids and refunds; the tran_type in the body decides which.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function request(array $payload): array
    {
        $response = $this->transport('paytabs', 'request', fn (): Response => $this->requestBuilder()->post($this->url('payment/request'), $payload));

        return $this->unwrap('request', $response);
    }

    /**
     * POST /payment/query - the documented way to read one transaction by
     * its tran_ref.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function query(array $payload): array
    {
        $response = $this->transport('paytabs', 'query', fn (): Response => $this->requestBuilder()->post($this->url('payment/query'), $payload));

        return $this->unwrap('query', $response);
    }

    private function requestBuilder(): PendingRequest
    {
        return Http::withHeader('Authorization', $this->serverKey)
            ->acceptJson()
            ->timeout($this->timeout);
    }

    /**
     * PayTabs reports a refused transaction as HTTP 200 with a
     * payment_result inside, so only a transport failure or a body that is
     * not an object is treated as an error here; the status is the
     * caller's business.
     *
     * @return array<string, mixed>
     */
    private function unwrap(string $operation, Response $response): array
    {
        if ($response->failed()) {
            throw GatewayException::fromResponse('paytabs', $operation, $response->status(), $response->json());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw GatewayException::invalidResponse('paytabs', $operation);
        }

        return $body;
    }

    public function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
