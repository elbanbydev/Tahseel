<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Stripe;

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
 * Stripe driver on hosted Checkout Sessions: create a session, redirect the
 * payer to Stripe's page, and let webhooks settle the state.
 *
 * Amounts are integers in the currency's minor unit. The webhook signature
 * is fully local and documented: `Stripe-Signature` carries `t=` plus one or
 * more `v1=` signatures; the expected signature is HMAC-SHA-256 of
 * "{timestamp}.{raw body}" keyed by the endpoint's whsec_ secret, compared
 * in constant time, with a replay tolerance (Stripe's libraries default to
 * five minutes; a tolerance of 0 is documented as disabling the check, so it
 * is rejected here).
 *
 * @see https://docs.stripe.com/api/checkout/sessions/create
 * @see https://docs.stripe.com/webhooks
 */
final class StripeGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'stripe';

    /**
     * The documented webhook event types this driver maps. Anything else
     * (invoices, disputes, payouts, subscriptions) is refused, never guessed.
     */
    private const EVENT_STATUSES = [
        'checkout.session.async_payment_failed' => PaymentStatus::Failed,
        'checkout.session.async_payment_succeeded' => PaymentStatus::Succeeded,
        'checkout.session.expired' => PaymentStatus::Failed,
        'charge.refunded' => PaymentStatus::Refunded,
        'payment_intent.payment_failed' => PaymentStatus::Failed,
        'payment_intent.processing' => PaymentStatus::Pending,
        'payment_intent.requires_action' => PaymentStatus::Pending,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?StripeClient $client = null,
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
            fn (): PaymentSession => $this->toSession($this->client()->createCheckoutSession($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Stripe refund needs the payment intent id (transactionId) the gateway returned.');
        }

        $payload = ['payment_intent' => trim($request->transactionId)];

        // An omitted amount refunds whatever is left; a given amount is a
        // partial refund, in minor units.
        if ($request->amount !== null) {
            $payload['amount'] = $request->amount->toMinor();
        }

        $data = $this->client()->createRefund($payload);

        $status = strtolower((string) ($data['status'] ?? ''));
        $refundId = $data['id'] ?? null;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: match ($status) {
                'succeeded' => PaymentStatus::Refunded,
                'pending', 'requires_action' => PaymentStatus::Pending,
                default => PaymentStatus::Failed,
            },
            transactionId: is_scalar($refundId) && (string) $refundId !== '' ? (string) $refundId : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.stripe.webhook_secret']);
        }

        // The signature covers "{timestamp}.{raw body}", so the exact bytes
        // are required; the controller hands them over as _raw.
        $raw = $payload['_raw'] ?? null;
        unset($payload['_raw']);

        if (! is_string($raw) || $raw === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $header = $this->header($headers, 'stripe-signature');

        if ($header === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pieces = explode('=', trim($part), 2);

            if (count($pieces) !== 2) {
                continue;
            }

            // Only t and v1 matter; every other scheme is discarded so a
            // downgrade (v0 is the documented test-only scheme) cannot pass.
            if ($pieces[0] === 't') {
                $timestamp = $pieces[1];
            } elseif ($pieces[0] === 'v1') {
                $signatures[] = $pieces[1];
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || $signatures === []) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$raw, $secret);
        $matched = false;

        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower(trim($signature)))) {
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        // The timestamp is part of the signed payload, so an attacker cannot
        // refresh it; a delivery older than the tolerance is a replay.
        $tolerance = $this->integer('webhook_tolerance', 300);

        if ($tolerance <= 0 || abs(time() - (int) $timestamp) > $tolerance) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtolower(trim((string) ($payload['type'] ?? '')));
        $object = $payload['data']['object'] ?? null;

        if ($type === 'checkout.session.completed') {
            // "completed" fires for async methods before the money moves; the
            // documented payment_status decides.
            $object = is_array($object) ? $object : [];
            $paid = strtolower((string) ($object['payment_status'] ?? '')) === 'paid';

            return $this->toEvent($payload, $object, $paid ? PaymentStatus::Succeeded : PaymentStatus::Pending);
        }

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        if (! is_array($object)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return $this->toEvent($payload, $object, self::EVENT_STATUSES[$type]);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $object
     */
    private function toEvent(array $event, array $object, PaymentStatus $status): WebhookEvent
    {
        $isSession = str_starts_with((string) ($object['object'] ?? ''), 'checkout') || isset($object['client_reference_id']);
        $reference = $object['client_reference_id'] ?? null;

        // A refund addresses the payment intent, so a session's transaction
        // id is the payment intent when Stripe has already created it.
        $transactionId = $object['payment_intent'] ?? $object['id'] ?? null;
        $amountMinor = $isSession
            ? ($object['amount_total'] ?? 0)
            : ($object['amount_refunded'] ?? $object['amount'] ?? 0);
        $currency = $object['currency'] ?? 'usd';
        $created = $event['created'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($transactionId) ? (string) $transactionId : '',
            orderId: is_scalar($reference) ? (string) $reference : null,
            reference: is_scalar($reference) ? (string) $reference : null,
            amount: Money::minor(is_numeric($amountMinor) ? (int) $amountMinor : 0, is_string($currency) && $currency !== '' ? strtoupper($currency) : 'USD'),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_numeric($created) ? date('c', (int) $created) : null,
            raw: $object,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $successUrl = $request->redirectionUrl ?? $this->string('success_url');

        if ($successUrl === null) {
            throw new InvalidPaymentRequestException('A Stripe Checkout Session needs a success url (request or STRIPE_SUCCESS_URL config).');
        }

        $payload = [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $this->string('cancel_url') ?? $successUrl,
            'client_reference_id' => $request->reference,
            'line_items' => [
                [
                    'price_data' => [
                        'currency' => strtolower($request->amount->currency),
                        'unit_amount' => $request->amount->toMinor(),
                        'product_data' => [
                            'name' => $request->description ?? $request->reference,
                        ],
                    ],
                    'quantity' => 1,
                ],
            ],
        ];

        if ($request->customer->email !== null) {
            $payload['customer_email'] = $request->customer->email;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $url = $data['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create checkout session');
        }

        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create checkout session');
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

    private function client(): StripeClient
    {
        if ($this->client instanceof StripeClient) {
            return $this->client;
        }

        return new StripeClient(
            $this->string('base_url') ?? 'https://api.stripe.com',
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
                $missing[] = 'tahseel.drivers.stripe.'.$key;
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
