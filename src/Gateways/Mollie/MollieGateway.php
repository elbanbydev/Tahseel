<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Mollie;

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
use Tahseel\Idempotency\IdempotentCreation;

/**
 * Mollie driver: create a payment, redirect the customer to its hosted
 * checkout link, and let fetch-verified webhooks settle the state.
 *
 * Amounts are MAJOR units carried as a 2-decimal string
 * ({currency: "EUR", value: "1000.00"}), on payments and refunds alike.
 *
 * Mollie's webhooks are deliberately UNSIGNED: the POST carries only a
 * form-encoded id (tr_...), and the documented security model is to
 * fetch the payment over the authenticated API - a fake webhook call can
 * never mark anything paid, because the status never rides in the
 * webhook. That fetch is exactly what the webhook parser does.
 *
 * @see https://docs.mollie.com/reference/create-payment
 * @see https://docs.mollie.com/overview/webhooks
 * @see https://docs.mollie.com/docs/handling-payment-status
 * @see https://docs.mollie.com/docs/refunds
 */
final class MollieGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'mollie';

    /**
     * The documented payment-status vocabulary mapped onto Tahseel's.
     * open/pending/authorized are money not settled yet; canceled/expired
     * are the customer or the clock giving up, so they are failures.
     */
    private const PAYMENT_STATUSES = [
        'paid' => PaymentStatus::Succeeded,
        'open' => PaymentStatus::Pending,
        'pending' => PaymentStatus::Pending,
        'authorized' => PaymentStatus::Pending,
        'canceled' => PaymentStatus::Failed,
        'expired' => PaymentStatus::Failed,
        'failed' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?MollieClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['api_key']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createPayment($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented server-side status check: GET /v2/payments/{id}.
     */
    public function fetchPaymentStatus(string $id): OperationResult
    {
        $this->assertConfigured(['api_key']);

        if (trim($id) === '') {
            throw new InvalidPaymentRequestException('Fetching a Mollie payment needs its id (tr_...).');
        }

        $payment = $this->client()->fetchPayment(trim($id));

        return $this->toResult('verify', $payment, $id);
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['api_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Mollie refund needs the payment id (transactionId) the gateway returned.');
        }

        $transactionId = trim($request->transactionId);

        // The amount object is REQUIRED on every refund, full or partial
        // (unlike Mercado Pago's empty-body full refund). For a full
        // refund the payment's own amount is fetched and sent back.
        $amount = $request->amount;

        if ($amount === null) {
            $payment = $this->client()->fetchPayment($transactionId);
            $amount = $this->amountOf($payment);
        }

        $payload = [
            'amount' => [
                'currency' => $amount->currency,
                'value' => sprintf('%.2f', $amount->toMajor()),
            ],
        ];

        $refund = $this->client()->refund($transactionId, $payload);

        // refunded is money gone; failed is a failed refund; queued,
        // pending, canceled and processing are honestly pending.
        $status = match (strtolower((string) ($refund['status'] ?? ''))) {
            'refunded' => PaymentStatus::Refunded,
            'failed' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status,
            transactionId: is_scalar($refund['id'] ?? null) ? (string) $refund['id'] : $transactionId,
            orderId: $request->orderId,
            amount: $amount,
            raw: $refund,
        );
    }

    /**
     * The webhook POST is form-encoded and carries only "id=tr_..." -
     * deliberately no signature. The documented verification IS the
     * authenticated fetch that follows, so an unsigned fake call can
     * never move money: it can only make us look, and the look is
     * authenticated.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        $id = $payload['id'] ?? null;

        if (! is_string($id) || $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        // The documented id shape; anything else is refused, never sent
        // to the API.
        if (! str_starts_with($id, 'tr_')) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $payment = $this->client()->fetchPayment($id);
        $status = $this->mapPaymentStatus($payment['status'] ?? null);
        $reference = $this->referenceOf($payment);
        $createdAt = $payment['paidAt'] ?? $payment['createdAt'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $id,
            orderId: $reference,
            reference: $reference,
            amount: $this->amountOf($payment),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($createdAt) && $createdAt !== '' ? $createdAt : null,
            raw: $payment,
        );
    }

    private function mapPaymentStatus(mixed $status): PaymentStatus
    {
        return self::PAYMENT_STATUSES[strtolower((string) $status)] ?? PaymentStatus::Pending;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function toResult(string $operation, array $payment, string $fallbackId): OperationResult
    {
        return new OperationResult(
            gateway: self::NAME,
            operation: $operation,
            status: $this->mapPaymentStatus($payment['status'] ?? null),
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $fallbackId,
            orderId: $this->referenceOf($payment),
            amount: $this->amountOf($payment),
            raw: $payment,
        );
    }

    /**
     * Amounts are documented as MAJOR-unit strings inside an object:
     * {currency: "EUR", value: "1000.00"}.
     *
     * @param  array<string, mixed>  $payment
     */
    private function amountOf(array $payment): Money
    {
        $amount = is_array($payment['amount'] ?? null) ? $payment['amount'] : [];
        $value = $amount['value'] ?? '0.00';
        $currency = $amount['currency'] ?? ($this->string('currency') ?? 'EUR');

        $currency = is_string($currency) && $currency !== '' ? $currency : 'EUR';

        return Money::of(is_scalar($value) ? (string) $value : '0.00', $currency);
    }

    /**
     * The merchant reference rides in the payment's metadata, which the
     * creation call sets.
     *
     * @param  array<string, mixed>  $payment
     */
    private function referenceOf(array $payment): ?string
    {
        $metadata = $payment['metadata'] ?? null;

        if (is_array($metadata) && is_scalar($metadata['reference'] ?? null)) {
            return (string) $metadata['reference'];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $redirectUrl = $request->redirectionUrl ?? $this->string('redirect_url');

        if ($redirectUrl === null) {
            throw new InvalidPaymentRequestException('A Mollie payment needs a redirect url (request or MOLLIE_REDIRECT_URL config).');
        }

        $payload = [
            'amount' => [
                'currency' => $request->amount->currency,
                'value' => sprintf('%.2f', $request->amount->toMajor()),
            ],
            'description' => $request->description ?? $request->reference,
            'redirectUrl' => $redirectUrl,
            'metadata' => [
                'reference' => $request->reference,
            ],
        ];

        $webhookUrl = $this->string('webhook_url');

        if ($webhookUrl !== null) {
            $payload['webhookUrl'] = $webhookUrl;
        }

        $cancelUrl = $this->string('cancel_url');

        if ($cancelUrl !== null) {
            $payload['cancelUrl'] = $cancelUrl;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function toSession(array $payment, PaymentRequest $request): PaymentSession
    {
        // The docs: redirect the customer to the URL in _links.checkout.
        $links = is_array($payment['_links'] ?? null) ? $payment['_links'] : [];
        $checkout = is_array($links['checkout'] ?? null) ? $links['checkout'] : [];
        $url = $checkout['href'] ?? null;
        $id = $payment['id'] ?? null;

        if (! is_string($url) || $url === '' || ! is_string($id) || $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create payment');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: $id,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $payment,
        );
    }

    private function client(): MollieClient
    {
        if ($this->client instanceof MollieClient) {
            return $this->client;
        }

        return new MollieClient(
            $this->string('base_url') ?? 'https://api.mollie.com/v2',
            (string) $this->string('api_key'),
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
                $missing[] = 'tahseel.drivers.mollie.'.$key;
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
