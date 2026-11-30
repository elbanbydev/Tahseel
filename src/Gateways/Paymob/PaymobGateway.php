<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paymob;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsCapture;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Contracts\SupportsVoids;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\LineItem;
use Tahseel\Data\Money;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;

/**
 * Paymob driver, built on the Intention API and the Unified Checkout redirect.
 *
 * @see https://developers.paymob.com/paymob-docs/developers/intention-apis/create-intention
 */
final class PaymobGateway implements Gateway, SupportsCapture, SupportsRefunds, SupportsVoids
{
    public const NAME = 'paymob';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?PaymobClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['secret_key', 'public_key', 'integration_ids']);

        $key = $request->idempotencyKey;

        if ($key !== null && $this->idempotency !== null) {
            $cached = $this->idempotency->get($key);

            if ($cached instanceof PaymentSession) {
                return $cached;
            }
        }

        $session = $this->toSession($this->client()->createIntention($this->toPayload($request)), $request);

        if ($key !== null && $this->idempotency !== null) {
            $this->idempotency->put($key, $session, $this->idempotencyTtl());
        }

        return $session;
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $data = $this->client()->refund($this->transactionId($request->transactionId), $request->amount?->toMinor(), $this->authToken());

        return $this->toOperationResult('refund', $data, $request->amount);
    }

    public function void(VoidRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $data = $this->client()->void($this->transactionId($request->transactionId), $this->authToken());

        return $this->toOperationResult('void', $data, $request->amount);
    }

    public function capture(CaptureRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $data = $this->client()->capture($this->transactionId($request->transactionId), $request->amount?->toMinor(), $this->authToken());

        return $this->toOperationResult('capture', $data, $request->amount);
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('hmac_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paymob.hmac_secret']);
        }

        $transaction = $this->transactionFrom($payload);
        $hmac = isset($query['hmac']) && is_string($query['hmac']) ? $query['hmac'] : null;

        if (! PaymobSignature::verify($transaction, $hmac, $secret)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $this->toEvent($transaction);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $payload = [
            'amount' => $request->amount->minor,
            'currency' => $request->amount->currency,
            'payment_methods' => $this->integrationIds(),
            'items' => $this->items($request),
            'billing_data' => $request->customer->toBillingData(),
            'special_reference' => $request->reference,
        ];

        if ($request->extras !== []) {
            $payload['extras'] = $request->extras;
        }

        $notificationUrl = $request->notificationUrl ?? $this->string('notification_url');

        if ($notificationUrl !== null) {
            $payload['notification_url'] = $notificationUrl;
        }

        $redirectionUrl = $request->redirectionUrl ?? $this->string('redirection_url');

        if ($redirectionUrl !== null) {
            $payload['redirection_url'] = $redirectionUrl;
        }

        if ($request->expirationSeconds !== null) {
            $payload['expiration'] = $request->expirationSeconds;
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(PaymentRequest $request): array
    {
        if ($request->items !== []) {
            return array_map(
                static fn (LineItem $item): array => $item->toArray(),
                $request->items,
            );
        }

        return [[
            'name' => $request->description ?? $request->reference,
            'amount' => $request->amount->minor,
            'quantity' => 1,
        ]];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $clientSecret = $data['client_secret'] ?? null;

        if (! is_string($clientSecret) || $clientSecret === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create intention');
        }

        $publicKey = $this->string('public_key') ?? '';

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) ($data['id'] ?? ''),
            orderId: isset($data['intention_order_id']) ? (string) $data['intention_order_id'] : null,
            checkoutUrl: $this->checkoutUrl($publicKey, $clientSecret),
            clientSecret: $clientSecret,
            raw: $data,
        );
    }

    private function checkoutUrl(string $publicKey, string $clientSecret): string
    {
        $base = $this->string('checkout_url') ?? 'https://eg.checkout.paymob.com/';

        return rtrim($base, '/').'/?'.http_build_query([
            'publicKey' => $publicKey,
            'clientSecret' => $clientSecret,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function transactionFrom(array $payload): array
    {
        if (isset($payload['type']) && is_string($payload['type']) && $payload['type'] !== 'TRANSACTION') {
            throw InvalidWebhookException::unsupportedType(self::NAME, $payload['type']);
        }

        $transaction = $payload['obj'] ?? $payload;

        if (! is_array($transaction) || ! isset($transaction['id'])) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $transaction */
        return $transaction;
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function toEvent(array $transaction): WebhookEvent
    {
        $success = (bool) ($transaction['success'] ?? false);
        $pending = (bool) ($transaction['pending'] ?? false);
        $refunded = (bool) ($transaction['is_refunded'] ?? false);
        $voided = (bool) ($transaction['is_voided'] ?? false);

        $status = match (true) {
            $refunded => PaymentStatus::Refunded,
            $voided => PaymentStatus::Voided,
            $pending => PaymentStatus::Pending,
            $success => PaymentStatus::Succeeded,
            default => PaymentStatus::Failed,
        };

        $order = is_array($transaction['order'] ?? null) ? $transaction['order'] : [];
        $source = is_array($transaction['source_data'] ?? null) ? $transaction['source_data'] : [];
        $currency = is_string($transaction['currency'] ?? null) ? $transaction['currency'] : ($this->string('currency') ?? 'EGP');

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $transaction['id'],
            orderId: isset($order['id']) ? (string) $order['id'] : null,
            reference: $this->referenceFrom($transaction, $order),
            amount: Money::minor((int) ($transaction['amount_cents'] ?? 0), $currency),
            success: $success,
            pending: $pending,
            refunded: $refunded,
            voided: $voided,
            pan: isset($source['pan']) ? (string) $source['pan'] : null,
            createdAt: is_string($transaction['created_at'] ?? null) ? $transaction['created_at'] : null,
            raw: $transaction,
        );
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @param  array<string, mixed>  $order
     */
    private function referenceFrom(array $transaction, array $order): ?string
    {
        foreach ([$transaction['merchant_order_id'] ?? null, $order['merchant_order_id'] ?? null, $order['special_reference'] ?? null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Paymob's acceptance endpoints also accept a short-lived token in the body,
     * so one is minted when an API key is configured. The secret key header is
     * sent either way.
     */
    private function authToken(): ?string
    {
        $apiKey = $this->string('api_key');

        return $apiKey === null ? null : $this->client()->authToken($apiKey);
    }

    private function transactionId(?string $id): int
    {
        if ($id === null || preg_match('/^\d+$/', trim($id)) !== 1) {
            throw new InvalidPaymentRequestException('Paymob refunds, voids and captures are addressed by the numeric transaction id from the callback.');
        }

        return (int) trim($id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toOperationResult(string $operation, array $data, ?Money $amount): OperationResult
    {
        $pending = ($data['pending'] ?? false) === true;
        $success = ($data['success'] ?? false) === true;

        $status = match (true) {
            $success && ! $pending => PaymentStatus::Succeeded,
            $pending => PaymentStatus::Pending,
            default => PaymentStatus::Failed,
        };

        $minor = $data['amount_cents'] ?? null;
        $currency = is_string($data['currency'] ?? null)
            ? $data['currency']
            : ($amount instanceof Money ? $amount->currency : 'EGP');

        return new OperationResult(
            gateway: self::NAME,
            operation: $operation,
            status: $status,
            transactionId: isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            orderId: isset($data['order']['id']) && is_scalar($data['order']['id']) ? (string) $data['order']['id'] : null,
            amount: is_numeric($minor) ? new Money((int) $minor, $currency) : $amount,
            raw: $data,
        );
    }

    private function client(): PaymobClient
    {
        if ($this->client instanceof PaymobClient) {
            return $this->client;
        }

        return new PaymobClient(
            $this->string('base_url') ?? 'https://accept.paymob.com',
            (string) $this->string('secret_key'),
            $this->integer('timeout', 30),
        );
    }

    /**
     * @param  list<string>  $required
     */
    private function assertConfigured(array $required): void
    {
        $missing = [];

        foreach ($required as $key) {
            if ($key === 'integration_ids') {
                if ($this->integrationIds() === []) {
                    $missing[] = 'tahseel.drivers.paymob.integration_ids';
                }

                continue;
            }

            if ($this->string($key) === null) {
                $missing[] = 'tahseel.drivers.paymob.'.$key;
            }
        }

        if ($missing !== []) {
            throw ConfigurationException::missing(self::NAME, $missing);
        }
    }

    /**
     * @return list<int>
     */
    private function integrationIds(): array
    {
        $ids = $this->config['integration_ids'] ?? [];

        if (is_string($ids)) {
            $ids = array_map('trim', explode(',', $ids));
        }

        if (! is_array($ids)) {
            return [];
        }

        $normalised = [];

        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $normalised[] = (int) $id;
            }
        }

        return $normalised;
    }

    private function idempotencyTtl(): int
    {
        return $this->integer('idempotency_ttl', 86400);
    }

    private function string(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function integer(string $key, int $default): int
    {
        $value = $this->config[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }
}
