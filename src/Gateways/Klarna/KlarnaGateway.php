<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Klarna;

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
 * Klarna driver: a payment session, a hosted payment page built from it,
 * and - unlike every other driver - an explicit place-order call that
 * actually takes the money.
 *
 * The documented flow is three steps, and the driver follows it rather
 * than hiding it:
 *   1. POST /payments/v1/sessions with the cart (minor units).
 *   2. POST /hpp/v1/sessions pointing at that session: the answer carries
 *      redirect_url, the page the customer pays on.
 *   3. POST /payments/v1/authorizations/{token}/order once the customer
 *      has authorised - `placeOrder()`. Until that call the customer has
 *      authorised but nothing is captured, and refunds live on the Order
 *      Management API keyed by Klarna's order id.
 *
 * Klarna's status callbacks carry no HMAC. The documented way to
 * authenticate one is a one-time secret token embedded in the
 * status_update URL per session, which is required here and compared in
 * constant time; the session is then re-read through the authenticated
 * API, so a forged post can only make us look.
 *
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-hpp/api-documentation/create-session/
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-hpp/api-documentation/status-callbacks/
 * @see https://docs.klarna.com/acquirer/klarna/web-payments/integrate-with-klarna-payments/integrate-via-sdk/step-3-create-an-order/
 * @see https://docs.klarna.com/acquirer/klarna/after-payments/order-management/manage-orders-with-the-api/refund-orders-and-manage-authorizations/
 */
final class KlarnaGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'klarna';

    /**
     * The documented HPP session statuses. WAITING and IN_PROGRESS are a
     * customer still on the page; COMPLETED carries the authorization
     * token; the rest are failures, DISABLED included.
     */
    private const SESSION_STATUSES = [
        'COMPLETED' => PaymentStatus::Succeeded,
        'WAITING' => PaymentStatus::Pending,
        'IN_PROGRESS' => PaymentStatus::Pending,
        'FAILED' => PaymentStatus::Failed,
        'CANCELLED' => PaymentStatus::Failed,
        'ERROR' => PaymentStatus::Failed,
        'DISABLED' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?KlarnaClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['username', 'password', 'callback_token']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                // Step 1: the purchase session.
                $session = $this->client()->createPaymentSession($this->sessionPayload($request));
                $sessionId = $session['session_id'] ?? null;

                if (! is_string($sessionId) || $sessionId === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create payment session');
                }

                // Step 2: the hosted page built on it.
                $hpp = $this->client()->createHppSession($this->hppPayload($sessionId));

                return $this->toSession($hpp, $session, $request);
            },
        );
    }

    /**
     * Step 3: place the order against the authorization token. This is the
     * call that charges the customer; an authorization alone is not money.
     */
    public function placeOrder(string $authorizationToken, PaymentRequest $request): OperationResult
    {
        $this->assertConfigured(['username', 'password']);

        $authorizationToken = trim($authorizationToken);

        if ($authorizationToken === '') {
            throw new InvalidPaymentRequestException('Placing a Klarna order needs the authorization token from the session.');
        }

        $payload = $this->sessionPayload($request);

        // A created order closes the session, so the session-only fields go.
        unset($payload['intent']);

        $confirmation = $request->redirectionUrl ?? $this->string('return_url');
        $notification = $request->notificationUrl ?? $this->string('notification_url');
        $merchantUrls = [];

        if ($confirmation !== null) {
            $merchantUrls['confirmation'] = $confirmation;
        }

        if ($notification !== null) {
            $merchantUrls['notification'] = $notification;
        }

        if ($merchantUrls !== []) {
            $payload['merchant_urls'] = $merchantUrls;
        }

        $order = $this->client()->placeOrder($authorizationToken, $payload);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'place_order',
            status: $this->orderStatus($order),
            transactionId: is_scalar($order['order_id'] ?? null) ? (string) $order['order_id'] : null,
            orderId: $request->reference,
            amount: $request->amount,
            raw: $order,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['username', 'password']);

        // Refunds are addressed by Klarna's own order id, which placeOrder()
        // returns - not by the merchant reference.
        $orderId = $request->orderId ?? $request->transactionId;

        if ($orderId === null || trim($orderId) === '') {
            throw new InvalidPaymentRequestException('A Klarna refund needs the Klarna order id (orderId) that placeOrder() returned.');
        }

        if ($request->amount === null) {
            // refunded_amount is required on every refund; there is no
            // "refund whatever was captured" call.
            throw new InvalidPaymentRequestException('Klarna refunds need an explicit amount; the API has no full-refund default.');
        }

        $orderId = trim($orderId);

        $payload = [
            'refunded_amount' => $request->amount->toMinor(),
            'description' => $request->reason !== null && trim($request->reason) !== ''
                ? mb_substr(trim($request->reason), 0, 255)
                : 'Refund '.$orderId,
        ];

        // The documented Klarna-Idempotency-Key keeps a retried refund single.
        $idempotencyKey = 'tahseel-klarna-refund-'.md5($orderId.'-'.$request->amount->toMinor());

        $refund = $this->client()->refund($orderId, $payload, $idempotencyKey);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            // The refund is accepted synchronously against a captured order.
            status: PaymentStatus::Refunded,
            transactionId: is_scalar($refund['refund_id'] ?? null) ? (string) $refund['refund_id'] : $orderId,
            orderId: $orderId,
            amount: $request->amount,
            raw: $refund,
        );
    }

    /**
     * The documented status_update callback: {event_id, session}. There is
     * no signature; the one-time token in the URL is the authentication,
     * and the authenticated read of the session is the truth.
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
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.klarna.callback_token']);
        }

        $received = $query['secret'] ?? null;

        if (! is_string($received) || $received === '' || ! hash_equals($token, $received)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $session = is_array($payload['session'] ?? null) ? $payload['session'] : [];
        $sessionId = $session['session_id'] ?? null;

        if (! is_scalar($sessionId) || (string) $sessionId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $read = $this->client()->readHppSession((string) $sessionId);
        $status = $this->mapStatus($read['status'] ?? null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $sessionId,
            orderId: null,
            reference: is_string($read['merchant_reference1'] ?? null) ? $read['merchant_reference1'] : null,
            // The HPP session carries no amount. The placed order does, so
            // this reports zero rather than inventing one: compare amounts
            // from placeOrder(), never from this callback.
            amount: Money::minor(0, $this->string('currency') ?? 'SEK'),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: is_string($read['updated_at'] ?? null) ? $read['updated_at'] : null,
            raw: $read,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionPayload(PaymentRequest $request): array
    {
        return [
            'purchase_country' => (string) ($this->string('purchase_country') ?? 'SE'),
            'purchase_currency' => $request->amount->currency,
            'locale' => (string) ($this->string('locale') ?? 'en-SE'),
            'order_amount' => $request->amount->toMinor(),
            'order_tax_amount' => 0,
            'order_lines' => [$this->orderLine($request)],
            'intent' => 'buy',
            'merchant_reference1' => $request->reference,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function orderLine(PaymentRequest $request): array
    {
        $amount = $request->amount->toMinor();

        return [
            'type' => 'physical',
            'name' => $request->description ?? $request->reference,
            'quantity' => 1,
            'unit_price' => $amount,
            'tax_rate' => 0,
            'total_amount' => $amount,
            'total_tax_amount' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function hppPayload(string $sessionId): array
    {
        $returnUrl = $this->string('return_url');
        $callbackUrl = $this->string('callback_url');
        $token = (string) $this->string('callback_token');

        if ($returnUrl === null) {
            throw new InvalidPaymentRequestException('A Klarna hosted page needs a return url (KLARNA_RETURN_URL).');
        }

        if ($callbackUrl === null) {
            throw new InvalidPaymentRequestException('A Klarna hosted page needs a callback url (KLARNA_CALLBACK_URL).');
        }

        $baseUrl = $this->string('base_url') ?? 'https://api.playground.klarna.com';

        return [
            'payment_session_url' => rtrim($baseUrl, '/').'/payments/v1/sessions/'.rawurlencode($sessionId),
            'merchant_urls' => [
                // The documented placeholders; success carries the
                // authorization token the place-order call needs.
                'success' => $this->withQuery($returnUrl, ['session' => '{{session_id}}', 'authorization_token' => '{{authorization_token}}']),
                'cancel' => $this->withQuery($returnUrl, ['status' => 'cancelled', 'session' => '{{session_id}}']),
                'failure' => $this->withQuery($returnUrl, ['status' => 'failed', 'session' => '{{session_id}}']),
                'error' => $this->withQuery($returnUrl, ['status' => 'error', 'session' => '{{session_id}}']),
                // The documented authentication: a one-time token, only for
                // this session, echoed back on every status callback.
                'status_update' => $this->withQuery($callbackUrl, ['secret' => $token]),
            ],
        ];
    }

    /**
     * Klarna replaces the documented {{placeholder}} tokens itself, so they
     * have to reach the API literally: only the values around them are
     * encoded.
     *
     * @param  array<string, string>  $params
     */
    private function withQuery(string $url, array $params): string
    {
        $pairs = [];

        foreach ($params as $key => $value) {
            $pairs[] = rawurlencode((string) $key).'='.(preg_match('/^\{\{[a-z_]+\}\}$/', $value) === 1
                ? $value
                : rawurlencode($value));
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.implode('&', $pairs);
    }

    /**
     * @param  array<string, mixed>  $hpp
     * @param  array<string, mixed>  $session
     */
    private function toSession(array $hpp, array $session, PaymentRequest $request): PaymentSession
    {
        $url = $hpp['redirect_url'] ?? null;
        $hppId = $hpp['session_id'] ?? null;

        if (! is_string($url) || $url === '' || ! is_scalar($hppId) || (string) $hppId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create hosted page');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $hppId,
            orderId: $request->reference,
            checkoutUrl: $url,
            clientSecret: is_string($session['client_token'] ?? null) ? $session['client_token'] : null,
            expiresAt: is_string($hpp['expires_at'] ?? null) ? $hpp['expires_at'] : null,
            raw: ['session' => $session, 'hpp' => $hpp],
        );
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function orderStatus(array $order): PaymentStatus
    {
        $orderId = $order['order_id'] ?? null;

        if (! is_scalar($orderId) || (string) $orderId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'place order');
        }

        return match (strtoupper((string) ($order['fraud_status'] ?? ''))) {
            'REJECTED' => PaymentStatus::Failed,
            'PENDING' => PaymentStatus::Pending,
            default => PaymentStatus::Succeeded,
        };
    }

    private function mapStatus(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'read hosted page');
        }

        return self::SESSION_STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'session status ['.$code.']');
    }

    private function client(): KlarnaClient
    {
        if ($this->client instanceof KlarnaClient) {
            return $this->client;
        }

        $baseUrl = $this->string('base_url') ?? 'https://api.playground.klarna.com';

        return new KlarnaClient(
            $baseUrl,
            $this->string('order_management_url') ?? $baseUrl,
            (string) $this->string('username'),
            (string) $this->string('password'),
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
                $missing[] = 'tahseel.drivers.klarna.'.$key;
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
