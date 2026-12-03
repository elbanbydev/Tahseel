<?php

declare(strict_types=1);

namespace Tahseel\Gateways\CheckoutCom;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Data\Money;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Idempotency\IdempotentCreation;

/**
 * Checkout.com driver (used across MENA from its Dubai hub), built on the
 * Hosted Payments Page and the `Cko-Signature` webhook.
 *
 * Amounts are integers in the currency's minor unit. Webhooks sign the RAW
 * body: HMAC-SHA-256 (hex) keyed by the webhook signature key, compared
 * against `Cko-Signature` in constant time.
 *
 * @see https://www.checkout.com/docs/payments/accept-payments/accept-a-payment-on-a-hosted-page
 * @see https://www.checkout.com/docs/developer-resources/event-notifications/receive-webhooks/configure-your-webhook-server
 */
final class CheckoutComGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'checkoutcom';

    /**
     * The documented gateway event types this driver maps. Anything else
     * (disputes, card verification, increments) is refused, never guessed.
     */
    private const EVENT_STATUSES = [
        'payment_approved' => PaymentStatus::Succeeded,
        'payment_captured' => PaymentStatus::Succeeded,
        'payment_pending' => PaymentStatus::Pending,
        'payment_declined' => PaymentStatus::Failed,
        'payment_expired' => PaymentStatus::Failed,
        'payment_canceled' => PaymentStatus::Failed,
        'payment_capture_declined' => PaymentStatus::Failed,
        'payment_refunded' => PaymentStatus::Refunded,
        'payment_refund_declined' => PaymentStatus::Failed,
        'payment_refund_pending' => PaymentStatus::Pending,
        'payment_voided' => PaymentStatus::Voided,
        'payment_void_declined' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?CheckoutComClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['secret_key']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createHostedPayment($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Checkout.com refund needs the payment id (transactionId) the gateway returned.');
        }

        $payload = [];

        // An omitted amount refunds whatever is left; a given amount is a
        // partial refund, in minor units.
        if ($request->amount !== null) {
            $payload['amount'] = $request->amount->toMinor();
        }

        if ($request->orderId !== null) {
            $payload['reference'] = $request->orderId;
        }

        $data = $this->client()->refundPayment(trim($request->transactionId), $payload);

        // The API accepts the refund (202) and the payment_refunded webhook
        // carries the completion, so the result is pending here.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Pending,
            transactionId: isset($data['action_id']) && is_scalar($data['action_id']) ? (string) $data['action_id'] : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.checkoutcom.webhook_secret']);
        }

        // The signature covers the raw body, byte for byte; the controller
        // hands it to us as _raw. Without it there is nothing to verify.
        $raw = $payload['_raw'] ?? null;
        unset($payload['_raw']);

        if (! is_string($raw) || $raw === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $signature = $this->header($headers, 'cko-signature');

        if ($signature === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $expected = hash_hmac('sha256', $raw, $secret);

        if (! hash_equals($expected, strtolower(trim($signature)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtolower((string) ($payload['type'] ?? ''));
        $data = $payload['data'] ?? null;

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        if (! is_array($data)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $data */
        $status = self::EVENT_STATUSES[$type];

        $amount = $data['amount'] ?? 0;
        $currency = $data['currency'] ?? ($this->string('currency') ?? 'SAR');
        $id = $data['id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($id) ? (string) $id : '',
            orderId: is_scalar($data['reference'] ?? null) ? (string) $data['reference'] : null,
            reference: is_scalar($data['reference'] ?? null) ? (string) $data['reference'] : null,
            amount: Money::minor(is_numeric($amount) ? (int) $amount : 0, is_string($currency) && $currency !== '' ? $currency : 'SAR'),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            createdAt: is_string($payload['created_on'] ?? null) && $payload['created_on'] !== '' ? $payload['created_on'] : null,
            raw: $data,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $payload = [
            'amount' => $request->amount->toMinor(),
            'currency' => $request->amount->currency,
            'reference' => $request->reference,
            'customer' => ['name' => trim($request->customer->firstName.' '.$request->customer->lastName)],
        ];

        if ($request->customer->email !== null) {
            $payload['customer']['email'] = $request->customer->email;
        }

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        $success = $request->redirectionUrl ?? $this->string('success_url');

        if ($success === null) {
            throw new InvalidPaymentRequestException('A Checkout.com hosted payment needs a success url (request or CHECKOUTCOM_SUCCESS_URL config).');
        }

        $payload['success_url'] = $success;
        $payload['failure_url'] = $this->string('failure_url') ?? $success;

        if (($channel = $this->string('processing_channel_id')) !== null) {
            $payload['processing_channel_id'] = $channel;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $links = is_array($data['_links'] ?? null) ? $data['_links'] : [];
        $redirect = is_array($links['redirect'] ?? null) ? $links['redirect'] : [];
        $url = $redirect['href'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create hosted payment');
        }

        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create hosted payment');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: (string) $id,
            checkoutUrl: $url,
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

    private function client(): CheckoutComClient
    {
        if ($this->client instanceof CheckoutComClient) {
            return $this->client;
        }

        return new CheckoutComClient(
            $this->string('base_url') ?? 'https://api.checkout.com',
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
            if ($this->string($key) === null) {
                $missing[] = 'tahseel.drivers.checkoutcom.'.$key;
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
