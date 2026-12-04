<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Square;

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
 * Square driver: a Square-hosted payment link, notifications verified as
 * Square documents them, and refunds through the Refunds API.
 *
 * Three things are worth saying plainly rather than hiding:
 *   - The notification is signed over the notification URL followed by the
 *     raw body, so the URL registered on the subscription is part of the
 *     signature and has to be configured exactly.
 *   - An APPROVED payment is authorised, not captured: it comes through as
 *     pending. Only COMPLETED is money.
 *   - Refunds are their own resource keyed by the payment id, and Square
 *     requires an explicit amount on every one.
 *
 * @see https://developer.squareup.com/docs/checkout-api-overview
 * @see https://developer.squareup.com/docs/webhooks/step3validate
 * @see https://developer.squareup.com/reference/square/refunds-api/refund-payment
 */
final class SquareGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'square';

    /**
     * The documented Payment.status values. APPROVED is an authorization
     * that has not been captured yet, so it is not money.
     */
    private const PAYMENT_STATUSES = [
        'COMPLETED' => PaymentStatus::Succeeded,
        'APPROVED' => PaymentStatus::Pending,
        'PENDING' => PaymentStatus::Pending,
        'CANCELED' => PaymentStatus::Failed,
        'FAILED' => PaymentStatus::Failed,
    ];

    /**
     * The documented RefundStatus values.
     */
    private const REFUND_STATUSES = [
        'APPROVED' => PaymentStatus::Refunded,
        'PENDING' => PaymentStatus::Pending,
        'REJECTED' => PaymentStatus::Failed,
        'FAILED' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?SquareClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['access_token', 'location_id']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $payload = [
                    'idempotency_key' => $request->idempotencyKey ?? bin2hex(random_bytes(16)),
                    // Quick pay: one ad hoc line, no catalogue item needed.
                    'quick_pay' => [
                        'name' => mb_substr($request->description ?? $request->reference, 0, 255),
                        'price_money' => [
                            'amount' => $request->amount->toMinor(),
                            'currency' => $request->amount->currency,
                        ],
                        'location_id' => (string) $this->string('location_id'),
                    ],
                    // Square copies this onto the resulting payment, which is
                    // how the merchant reference survives the round trip.
                    'note' => mb_substr($request->reference, 0, 500),
                ];

                $redirect = $request->redirectionUrl ?? $this->string('return_url');

                if ($redirect !== null) {
                    $payload['checkout_options'] = ['redirect_url' => $redirect];
                }

                $body = $this->client()->createPaymentLink($payload);
                $link = is_array($body['payment_link'] ?? null) ? $body['payment_link'] : [];

                $url = $link['url'] ?? null;
                $id = $link['id'] ?? null;

                if (! is_string($url) || $url === '' || ! is_scalar($id) || (string) $id === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create payment link');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: (string) $id,
                    orderId: is_string($link['order_id'] ?? null) ? $link['order_id'] : null,
                    checkoutUrl: $url,
                    raw: $body,
                );
            },
        );
    }

    /**
     * GET /v2/payments/{id}: the payment id from a notification.
     */
    public function fetchPaymentStatus(string $paymentId): OperationResult
    {
        $this->assertConfigured(['access_token']);

        $paymentId = trim($paymentId);

        if ($paymentId === '') {
            throw new InvalidPaymentRequestException('A Square payment lookup needs the payment id.');
        }

        $body = $this->client()->getPayment($paymentId);
        $payment = is_array($body['payment'] ?? null) ? $body['payment'] : [];

        if (! is_scalar($payment['id'] ?? null)) {
            throw GatewayException::invalidResponse(self::NAME, 'get payment');
        }

        return new OperationResult(
            gateway: self::NAME,
            operation: 'status',
            status: $this->paymentStatus($payment['status'] ?? null),
            transactionId: (string) $payment['id'],
            orderId: is_string($payment['order_id'] ?? null) ? $payment['order_id'] : null,
            amount: $this->money($payment['total_money'] ?? $payment['amount_money'] ?? null),
            raw: $body,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['access_token']);

        // Refunds are addressed by the Square payment id, which the payment
        // notification carries and fetchPaymentStatus() returns.
        $paymentId = $request->transactionId ?? $request->orderId;

        if ($paymentId === null || trim($paymentId) === '') {
            throw new InvalidPaymentRequestException('A Square refund needs the Square payment id (transactionId) the payment carried.');
        }

        if ($request->amount === null) {
            // Square has no "refund whatever is left" call: amount_money is
            // required on every refund request.
            throw new InvalidPaymentRequestException('Square refunds need an explicit amount; amount_money is required on every request.');
        }

        $paymentId = trim($paymentId);

        $payload = [
            // Square caps the refund key at 45 characters.
            'idempotency_key' => 'ts-'.md5($paymentId.'-'.$request->amount->toMinor()),
            'payment_id' => $paymentId,
            'amount_money' => [
                'amount' => $request->amount->toMinor(),
                'currency' => $request->amount->currency,
            ],
        ];

        if ($request->reason !== null && trim($request->reason) !== '') {
            $payload['reason'] = mb_substr(trim($request->reason), 0, 192);
        }

        $body = $this->client()->refund($payload);
        $refund = is_array($body['refund'] ?? null) ? $body['refund'] : [];

        if (! is_scalar($refund['id'] ?? null)) {
            throw GatewayException::invalidResponse(self::NAME, 'refund');
        }

        $status = $this->refundStatus($refund['status'] ?? null);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status,
            transactionId: (string) $refund['id'],
            orderId: $paymentId,
            amount: $this->money($refund['amount_money'] ?? null) ?? $request->amount,
            raw: $body,
        );
    }

    /**
     * Square signs the notification URL followed by the raw body with
     * HMAC-SHA-256 under the subscription's signature key, base64, in
     * `x-square-hmacsha256-signature`. The URL is part of the signed
     * content, so the exact registered URL has to be configured.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $this->assertConfigured(['signature_key', 'notification_url']);

        $signature = $this->header($headers, 'x-square-hmacsha256-signature');
        $raw = $payload['_raw'] ?? null;

        if (! is_string($raw) || $raw === '') {
            // The signature covers the bytes Square sent, so the driver
            // refuses to verify anything reconstructed from a decoded array.
            throw InvalidWebhookException::unsupportedType(self::NAME, 'raw body');
        }

        $expected = base64_encode(hash_hmac(
            'sha256',
            (string) $this->string('notification_url').$raw,
            (string) $this->string('signature_key'),
            true,
        ));

        if (! is_string($signature) || $signature === '' || ! hash_equals($expected, $signature)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = is_string($payload['type'] ?? null) ? $payload['type'] : '';
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $object = is_array($data['object'] ?? null) ? $data['object'] : [];

        return match (true) {
            str_starts_with($type, 'payment.') => $this->paymentEvent($object),
            str_starts_with($type, 'refund.') => $this->refundEvent($object),
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown event' : $type),
        };
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function paymentEvent(array $object): WebhookEvent
    {
        $payment = is_array($object['payment'] ?? null) ? $object['payment'] : [];
        $paymentId = $payment['id'] ?? null;

        if (! is_scalar($paymentId) || (string) $paymentId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        // The notification is the signal; the authenticated read is the
        // truth, so a replayed or forged-status body cannot move money.
        $read = $this->client()->getPayment((string) $paymentId);
        $fresh = is_array($read['payment'] ?? null) ? $read['payment'] : [];
        $status = $this->paymentStatus($fresh['status'] ?? null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $paymentId,
            orderId: is_string($fresh['order_id'] ?? null) ? $fresh['order_id'] : null,
            reference: is_string($fresh['note'] ?? null) && trim($fresh['note']) !== '' ? trim($fresh['note']) : null,
            amount: $this->money($fresh['total_money'] ?? $fresh['amount_money'] ?? null) ?? Money::minor(0, (string) $this->string('currency')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: is_string($fresh['created_at'] ?? null) ? $fresh['created_at'] : null,
            raw: $read,
        );
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function refundEvent(array $object): WebhookEvent
    {
        $refund = is_array($object['refund'] ?? null) ? $object['refund'] : [];
        $refundId = $refund['id'] ?? null;

        if (! is_scalar($refundId) || (string) $refundId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $status = $this->refundStatus($refund['status'] ?? null);
        $paymentId = $refund['payment_id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($paymentId) ? (string) $paymentId : (string) $refundId,
            orderId: (string) $refundId,
            reference: null,
            amount: $this->money($refund['amount_money'] ?? null) ?? Money::minor(0, (string) $this->string('currency')),
            success: false,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($refund['created_at'] ?? null) ? $refund['created_at'] : null,
            raw: $refund,
        );
    }

    private function paymentStatus(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'payment status');
        }

        return self::PAYMENT_STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'payment status ['.$code.']');
    }

    private function refundStatus(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'refund status');
        }

        return self::REFUND_STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'refund status ['.$code.']');
    }

    /**
     * @param  array<string, mixed>|null  $money
     */
    private function money(mixed $money): ?Money
    {
        if (! is_array($money)) {
            return null;
        }

        $amount = $money['amount'] ?? null;
        $currency = $money['currency'] ?? null;

        if (! is_int($amount) && ! (is_string($amount) && ctype_digit($amount))) {
            return null;
        }

        if (! is_string($currency) || $currency === '') {
            return null;
        }

        return Money::minor((int) $amount, $currency);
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
                $value = $value[0] ?? null;
            }

            return is_scalar($value) ? (string) $value : null;
        }

        return null;
    }

    private function client(): SquareClient
    {
        if ($this->client instanceof SquareClient) {
            return $this->client;
        }

        return new SquareClient(
            $this->string('base_url') ?? 'https://connect.squareup.com',
            (string) $this->string('access_token'),
            $this->string('square_version') ?? '2026-11-18',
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
                $missing[] = 'tahseel.drivers.square.'.$key;
            }
        }

        if ($missing !== []) {
            throw ConfigurationException::missing(self::NAME, $missing);
        }
    }

    private function string(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function integer(string $key, int $default): int
    {
        $value = $this->config[$key] ?? null;

        return is_numeric($value) ? (int) $value : $default;
    }
}
