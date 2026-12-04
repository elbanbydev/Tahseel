<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Xendit;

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
 * Xendit driver: a Payment Session in PAYMENT_LINK mode, the session status
 * webhook, and refunds through the Payments API.
 *
 * Two things are worth saying plainly:
 *   - Webhooks are authenticated by the `x-callback-token` header, which is
 *     the token from the dashboard's webhook settings. There is no HMAC to
 *     compute, so the token is the whole authentication and is compared in
 *     constant time.
 *   - A refund is addressed by Xendit's `payment_id`, not by the session or
 *     your reference. The session webhook carries that id when the payment
 *     completes, which is where you take it from.
 *
 * @see https://docs.xendit.co/apidocs/create-session
 * @see https://docs.xendit.co/docs/handling-webhooks
 * @see https://docs.xendit.co/apidocs/create-a-refund
 */
final class XenditGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'xendit';

    /**
     * The documented Payment Session statuses. ACTIVE is a customer still
     * on the page, so it is not money.
     */
    private const SESSION_STATUSES = [
        'COMPLETED' => PaymentStatus::Succeeded,
        'ACTIVE' => PaymentStatus::Pending,
        'EXPIRED' => PaymentStatus::Failed,
        'CANCELED' => PaymentStatus::Failed,
    ];

    /**
     * The documented refund statuses.
     */
    private const REFUND_STATUSES = [
        'SUCCEEDED' => PaymentStatus::Refunded,
        'PENDING' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?XenditClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['secret_key', 'callback_token']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $payload = [
                    'reference_id' => $request->reference,
                    'mode' => 'PAYMENT_LINK',
                    'amount' => $request->amount->toMinor(),
                    'currency' => $request->amount->currency,
                    'country' => (string) ($this->string('country') ?? 'ID'),
                    'description' => $request->description ?? $request->reference,
                ];

                $success = $request->redirectionUrl ?? $this->string('return_url');
                $cancel = $this->string('cancel_url');

                if ($success !== null) {
                    $payload['success_return_url'] = $success;
                }

                if ($cancel !== null) {
                    $payload['cancel_return_url'] = $cancel;
                }

                $body = $this->client()->createSession($payload);

                $url = $body['payment_link_url'] ?? null;
                $sessionId = $body['payment_session_id'] ?? null;

                if (! is_string($url) || $url === '' || ! is_scalar($sessionId) || (string) $sessionId === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create session');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: (string) $sessionId,
                    orderId: $request->reference,
                    checkoutUrl: $url,
                    expiresAt: is_string($body['expires_at'] ?? null) ? $body['expires_at'] : null,
                    raw: $body,
                );
            },
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        // Refunds are addressed by Xendit's payment id, which the session
        // webhook carries once the payment completes.
        $paymentId = $request->transactionId ?? $request->orderId;

        if ($paymentId === null || trim($paymentId) === '') {
            throw new InvalidPaymentRequestException('A Xendit refund needs the Xendit payment id (transactionId) the session webhook carried.');
        }

        if ($request->amount === null) {
            throw new InvalidPaymentRequestException('Xendit refunds need an explicit amount; the API has no full-refund default.');
        }

        $paymentId = trim($paymentId);

        $payload = [
            'payment_id' => $paymentId,
            'amount' => $request->amount->toMinor(),
            // Xendit documents a fixed enum here, not free text.
            'reason' => $this->refundReason($request->reason),
        ];

        $body = $this->client()->refund($payload);

        $refundId = $body['refund_id'] ?? null;

        if (! is_scalar($refundId)) {
            throw GatewayException::invalidResponse(self::NAME, 'refund');
        }

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $this->refundStatus($body['status'] ?? null),
            transactionId: (string) $refundId,
            orderId: $paymentId,
            amount: $request->amount,
            raw: $body,
        );
    }

    /**
     * Xendit authenticates webhooks with the `x-callback-token` header and
     * documents no HMAC, so the token is the whole authentication.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        $token = $this->string('callback_token');

        if ($token === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.xendit.callback_token']);
        }

        $received = $this->header($headers, 'x-callback-token');

        if ($received === null || $received === '' || ! hash_equals($token, $received)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $event = is_string($payload['event'] ?? null) ? $payload['event'] : '';
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $status = match ($event) {
            'payment_session.completed' => PaymentStatus::Succeeded,
            'payment_session.expired' => PaymentStatus::Failed,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $event === '' ? 'unknown event' : $event),
        };

        // A completed session that says anything else is not a paid session.
        if ($status === PaymentStatus::Succeeded) {
            $status = $this->sessionStatus($data['status'] ?? null);
        }

        $sessionId = $data['payment_session_id'] ?? null;
        $paymentId = $data['payment_id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($paymentId) && (string) $paymentId !== ''
                ? (string) $paymentId
                : (is_scalar($sessionId) ? (string) $sessionId : ''),
            orderId: is_scalar($sessionId) ? (string) $sessionId : null,
            reference: is_string($data['reference_id'] ?? null) ? $data['reference_id'] : null,
            amount: $this->money($data['amount'] ?? null, $data['currency'] ?? null)
                ?? Money::minor(0, (string) ($this->string('currency') ?? 'IDR')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: is_string($data['updated'] ?? null) ? $data['updated'] : (is_string($data['created'] ?? null) ? $data['created'] : null),
            raw: $data,
        );
    }

    private function sessionStatus(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'session status');
        }

        return self::SESSION_STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'session status ['.$code.']');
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
     * Xendit documents a fixed reason enum. A caller that passes one of the
     * documented codes keeps it; anything else becomes the customer-request
     * default, because free text would be rejected by the API.
     */
    private function refundReason(?string $reason): string
    {
        $reason = strtoupper(trim((string) $reason));

        if ($reason !== '' && preg_match('/^[A-Z_]{3,64}$/', $reason) === 1) {
            return $reason;
        }

        return 'REQUESTED_BY_CUSTOMER';
    }

    private function money(mixed $amount, mixed $currency): ?Money
    {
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

    private function client(): XenditClient
    {
        if ($this->client instanceof XenditClient) {
            return $this->client;
        }

        return new XenditClient(
            $this->string('base_url') ?? 'https://api.xendit.co',
            (string) $this->string('secret_key'),
            $this->string('api_version') ?? '2024-11-11',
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
                $missing[] = 'tahseel.drivers.xendit.'.$key;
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
