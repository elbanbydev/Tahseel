<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Kashier;

use DateTimeImmutable;
use DateTimeZone;
use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Contracts\SupportsVoids;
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
use Tahseel\Idempotency\IdempotentCreation;

/**
 * Kashier driver, built on the v3 payment sessions API and its signed webhooks.
 *
 * Kashier takes amounts in major units ("250.00") and signs webhooks with the
 * Payment API Key over a field list it declares in the payload itself.
 *
 * @see https://developers.kashier.io/docs/accept-payments/payment-sessions
 */
final class KashierGateway implements Gateway, SupportsRefunds, SupportsVoids
{
    public const NAME = 'kashier';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?KashierClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['merchant_id', 'secret_key', 'api_key']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createSession($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $data = $this->client()->operate($this->orderId($request->orderId), $this->operation('REFUND', $request, $request->transactionId));

        return $this->toOperationResult('refund', $data, $request);
    }

    public function void(VoidRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $data = $this->client()->operate($this->orderId($request->orderId), $this->operation('VOID', $request, $request->transactionId));

        return $this->toOperationResult('void', $data, $request);
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $apiKey = $this->string('api_key');

        if ($apiKey === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.kashier.api_key']);
        }

        $event = $payload['event'] ?? null;

        if (! is_string($event) || $event !== 'pay') {
            throw InvalidWebhookException::unsupportedType(self::NAME, is_string($event) ? $event : 'unknown');
        }

        $data = $payload['data'] ?? null;

        if (! is_array($data) || ! isset($data['transactionId'])) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $data */
        if (! KashierSignature::verifyWebhook($data, $this->header($headers, 'x-kashier-signature'), $apiKey)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $this->toEvent($data);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $payload = [
            'merchantId' => $this->string('merchant_id'),
            'amount' => $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
            'order' => $request->reference,
            'type' => 'one-time',
            'allowedMethods' => $this->string('allowed_methods') ?? 'card,wallet',
            'enable3DS' => true,
            'manualCapture' => false,
        ];

        $redirect = $request->redirectionUrl ?? $this->string('redirection_url');

        // Kashier's sandbox rejects a session without merchantRedirect
        // ("merchantRedirect" is required), so fail here with a clear message.
        if ($redirect === null) {
            throw ConfigurationException::missing(self::NAME, [
                'a redirection URL (PaymentRequest redirectionUrl or tahseel.drivers.kashier.redirection_url), which Kashier requires',
            ]);
        }

        $payload['merchantRedirect'] = $redirect;

        $webhook = $request->notificationUrl ?? $this->string('notification_url');

        if ($webhook !== null) {
            $payload['serverWebhook'] = $webhook;
        }

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        $customer = ['reference' => $request->reference];

        if ($request->customer->email !== null) {
            $customer['email'] = $request->customer->email;
        }

        $payload['customer'] = $customer;

        if ($request->extras !== []) {
            $payload['metaData'] = $request->extras;
        }

        if ($request->expirationSeconds !== null) {
            $payload['expireAt'] = (new DateTimeImmutable('+'.$request->expirationSeconds.' seconds', new DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s.v\Z');
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $url = $data['sessionUrl'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create session');
        }

        $sessionId = $data['sessionId'] ?? $data['_id'] ?? null;

        if (! is_string($sessionId) || $sessionId === '') {
            $sessionId = $this->sessionIdFromUrl($url);
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: $sessionId,
            orderId: null,
            checkoutUrl: $url,
            raw: $data,
        );
    }

    private function sessionIdFromUrl(string $url): string
    {
        if (preg_match('#/session/([^/?]+)#', $url, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toEvent(array $data): WebhookEvent
    {
        // Kashier signs `status` (it is in its signatureKeys), so a value we do
        // not recognise is genuinely unknown, never tampered: refuse it rather
        // than dispatch an event that lies about the money.
        $raw = strtoupper((string) ($data['status'] ?? ''));

        $status = match ($raw) {
            'SUCCESS' => PaymentStatus::Succeeded,
            'FAILURE', 'FAILED', 'DECLINED', 'CANCELLED', 'CANCELED', 'EXPIRED' => PaymentStatus::Failed,
            'PENDING', 'AUTHORIZED', 'AUTHORISED' => PaymentStatus::Pending,
            // Refund and void statuses are inferred from Kashier's docs, not
            // verified against a live callback.
            'REFUNDED', 'PARTIALLY_REFUNDED', 'REFUND' => PaymentStatus::Refunded,
            'VOIDED', 'VOID' => PaymentStatus::Voided,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $raw !== '' ? $raw : 'unknown'),
        };

        $currency = is_string($data['currency'] ?? null) ? $data['currency'] : ($this->string('currency') ?? 'EGP');

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $data['transactionId'],
            orderId: isset($data['kashierOrderId']) ? (string) $data['kashierOrderId'] : null,
            reference: isset($data['merchantOrderId']) ? (string) $data['merchantOrderId'] : null,
            amount: Money::of((string) ($data['amount'] ?? '0'), $currency),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            pan: null,
            createdAt: is_string($data['creationDate'] ?? null) ? $data['creationDate'] : null,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }

            if (is_array($value)) {
                $value = reset($value);
            }

            return is_string($value) && $value !== '' ? $value : null;
        }

        return null;
    }

    private function orderId(?string $id): string
    {
        if ($id === null || trim($id) === '') {
            throw new InvalidPaymentRequestException('Kashier refunds and voids are addressed by the Kashier order id from the webhook.');
        }

        return trim($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function operation(string $name, RefundRequest|VoidRequest $request, ?string $transactionId): array
    {
        $body = ['apiOperation' => $name];

        if ($request->reason !== null) {
            $body['reason'] = $request->reason;
        }

        $transaction = [];

        if ($transactionId !== null && trim($transactionId) !== '') {
            $transaction['targetTransactionId'] = trim($transactionId);
        }

        if ($request->amount !== null) {
            $transaction['amount'] = $request->amount->toMajor();
        }

        if ($transaction !== []) {
            $body['transaction'] = $transaction;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toOperationResult(string $operation, array $data, RefundRequest|VoidRequest $request): OperationResult
    {
        $status = $this->operationStatus($data);
        $amount = $request->amount;

        return new OperationResult(
            gateway: self::NAME,
            operation: $operation,
            status: $status,
            transactionId: $this->transactionId($data),
            orderId: isset($data['orderId']) && is_scalar($data['orderId']) ? (string) $data['orderId'] : $request->orderId,
            amount: $amount,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function transactionId(array $data): ?string
    {
        foreach ([$data['transactionId'] ?? null, $data['transaction']['transactionId'] ?? null] as $candidate) {
            if (is_scalar($candidate) && (string) $candidate !== '') {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * Kashier reports SUCCESS, FAILURE or PENDING. The status sits on the order
     * object it returns, so the shapes it can take are all checked before the
     * call is called anything but pending.
     *
     * @param  array<string, mixed>  $data
     */
    private function operationStatus(array $data): PaymentStatus
    {
        $candidates = [
            $data['status'] ?? null,
            $data['data']['status'] ?? null,
            $data['order']['status'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            return match (strtoupper($candidate)) {
                'SUCCESS' => PaymentStatus::Succeeded,
                'FAILURE', 'FAILED', 'DECLINED' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            };
        }

        return PaymentStatus::Pending;
    }

    private function client(): KashierClient
    {
        if ($this->client instanceof KashierClient) {
            return $this->client;
        }

        return new KashierClient(
            $this->string('base_url') ?? 'https://api.kashier.io',
            (string) $this->string('secret_key'),
            (string) $this->string('api_key'),
            $this->integer('timeout', 30),
            $this->string('operation_base_url') ?? 'https://fep.kashier.io',
        );
    }

    /**
     * @param  list<string>  $required
     */
    private function assertConfigured(array $required): void
    {
        $missing = [];

        foreach ($required as $key) {
            if ($this->string($key) === null) {
                $missing[] = 'tahseel.drivers.kashier.'.$key;
            }
        }

        if ($missing !== []) {
            throw ConfigurationException::missing(self::NAME, $missing);
        }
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
