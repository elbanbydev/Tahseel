<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tamara;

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
 * Tamara driver: buy-now-pay-later checkout across Saudi Arabia, the UAE,
 * Bahrain, Kuwait and Oman.
 *
 * Five things are worth saying plainly:
 *   - Notifications are authenticated by a JWT, not by a body signature.
 *     Tamara sends `tamaraToken` both as `Authorization: Bearer` and as a
 *     query parameter, and it is an HS256 JWT signed with the merchant's
 *     notification token. The driver verifies that signature itself, checks
 *     the expiry, and refuses anything it cannot verify.
 *   - An `approved` order is not paid. Tamara's docs say the order becomes
 *     paid at `authorised`, and that the merchant has to call
 *     `POST /orders/{order_id}/authorise` after the approved notification
 *     (unless Tamara's auto-authorisation is enabled for the account). This
 *     driver exposes that as `authorise()` and reports `approved` as pending
 *     rather than paid, so nothing is fulfilled before the call is made.
 *   - Amounts are MAJOR units in an `{amount, currency}` object, not minor
 *     units, with 2 decimals by default and 3 for BHD, KWD and OMR.
 *   - `new` orders carry no money: only `authorised`, `partially_captured`
 *     and `fully_captured` are paid, and only refunds are refunded.
 *   - Capture is a documented call of its own that wants the order's items
 *     back, so it is not wrapped here; the README says so rather than
 *     pretending this driver captures.
 *
 * @see https://docs.tamara.co/docs/direct-quick-start-guide
 * @see https://docs.tamara.co/reference/createcheckoutsession
 * @see https://docs.tamara.co/reference/getting-started-with-webhooks
 */
final class TamaraGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'tamara';

    /**
     * The documented order statuses.
     */
    private const STATUSES = [
        'new' => PaymentStatus::Pending,
        'approved' => PaymentStatus::Pending,
        'authorised' => PaymentStatus::Succeeded,
        'authorized' => PaymentStatus::Succeeded,
        'partially_captured' => PaymentStatus::Succeeded,
        'fully_captured' => PaymentStatus::Succeeded,
        'partially_refunded' => PaymentStatus::Refunded,
        'fully_refunded' => PaymentStatus::Refunded,
        'canceled' => PaymentStatus::Failed,
        'cancelled' => PaymentStatus::Failed,
        'declined' => PaymentStatus::Failed,
        'expired' => PaymentStatus::Failed,
    ];

    /**
     * The documented webhook event types, and the status each one reports.
     */
    private const EVENTS = [
        'order_approved' => PaymentStatus::Pending,
        'order_authorised' => PaymentStatus::Succeeded,
        'order_captured' => PaymentStatus::Succeeded,
        'order_refunded' => PaymentStatus::Refunded,
        'order_canceled' => PaymentStatus::Failed,
        'order_declined' => PaymentStatus::Failed,
        'order_expired' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?TamaraClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['api_token', 'notification_token', 'country_code']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $body = $this->client()->createCheckout($this->payload($request));

                $orderId = $body['order_id'] ?? null;
                $checkoutUrl = $body['checkout_url'] ?? null;

                if (! is_scalar($orderId) || (string) $orderId === '' || ! is_string($checkoutUrl) || $checkoutUrl === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create checkout');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: (string) $orderId,
                    orderId: (string) $orderId,
                    checkoutUrl: $checkoutUrl,
                    raw: $body,
                );
            },
        );
    }

    /**
     * Tamara authenticates a notification with an HS256 JWT signed with the
     * merchant's notification token. The token arrives both as
     * `Authorization: Bearer <jwt>` and as the `tamaraToken` query parameter.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('notification_token');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.tamara.notification_token']);
        }

        $token = $this->bearer($headers) ?? (is_scalar($query['tamaraToken'] ?? null) ? (string) $query['tamaraToken'] : null);

        if ($token === null || $token === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $this->assertToken($token, $secret);

        $eventType = $payload['event_type'] ?? null;

        if (! is_string($eventType) || $eventType === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $status = self::EVENTS[$eventType] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'event ['.$eventType.']');

        $orderId = $payload['order_id'] ?? null;

        if (! is_scalar($orderId) || (string) $orderId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $amount = null;

        foreach (['captured_amount', 'refunded_amount', 'canceled_amount', 'authorised_amount'] as $key) {
            $candidate = $data[$key] ?? null;

            if (is_array($candidate)) {
                $amount = $this->money($candidate);

                if ($amount instanceof Money) {
                    break;
                }
            }
        }

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $orderId,
            orderId: (string) $orderId,
            reference: is_scalar($payload['order_reference_id'] ?? null) ? (string) $payload['order_reference_id'] : null,
            amount: $amount ?? Money::minor(0, (string) ($this->string('currency') ?? 'SAR')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            raw: $payload,
        );
    }

    /**
     * POST /orders/{orderId}/authorise - Tamara's documented step after the
     * approved notification. Until this succeeds the order is not paid.
     */
    public function authorise(string $orderId): OperationResult
    {
        $this->assertConfigured(['api_token']);

        if (trim($orderId) === '') {
            throw new InvalidPaymentRequestException('Authorising a Tamara order needs the order id Tamara returned.');
        }

        $body = $this->client()->authorise($orderId);
        $status = $this->status($body['status'] ?? 'authorised');

        return new OperationResult(
            gateway: self::NAME,
            operation: 'authorise',
            status: $status,
            transactionId: $orderId,
            orderId: $orderId,
            raw: $body,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['api_token']);

        $orderId = $request->orderId ?? $request->transactionId;

        if (! is_string($orderId) || trim($orderId) === '') {
            throw new InvalidPaymentRequestException('A Tamara refund needs the order id Tamara returned.');
        }

        $amount = $request->amount;

        // Tamara's refund request always names the amount it refunds, so a
        // refund without one cannot be built from what the docs describe.
        if (! $amount instanceof Money) {
            throw new InvalidPaymentRequestException('A Tamara refund needs the amount to refund; Tamara has no amount-less full refund.');
        }

        $body = $this->client()->refund($orderId, [
            'total_amount' => $this->amount($amount),
            'merchant_refund_id' => 'refund-'.$orderId,
            'comment' => mb_substr($request->reason ?? 'Refund for order '.$orderId, 0, 255),
        ]);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Refunded,
            transactionId: $orderId,
            orderId: $orderId,
            amount: $amount,
            raw: $body,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(PaymentRequest $request): array
    {
        $customer = $request->customer;
        $firstName = trim($customer->firstName);
        $lastName = trim($customer->lastName);
        $email = $customer->email;
        $phone = trim($customer->phone);

        if ($firstName === '' || $lastName === '') {
            throw new InvalidPaymentRequestException('Tamara needs the customer\'s first and last name.');
        }

        if ($phone === '') {
            throw new InvalidPaymentRequestException('Tamara needs the customer\'s phone number.');
        }

        $success = $request->redirectionUrl ?? $this->string('success_url');
        $failure = $this->string('failure_url');
        $cancel = $this->string('cancel_url');

        if (! is_string($success) || $success === '' || $failure === null || $cancel === null) {
            throw ConfigurationException::missing(self::NAME, [
                'tahseel.drivers.tamara.success_url',
                'tahseel.drivers.tamara.failure_url',
                'tahseel.drivers.tamara.cancel_url',
            ]);
        }

        $currency = $request->amount->currency;
        $items = [];

        foreach ($request->items as $item) {
            $items[] = [
                'reference_id' => $item->id ?? mb_substr((string) $item->name, 0, 64),
                'type' => $this->string('item_type') ?? 'Physical',
                'name' => mb_substr($item->name, 0, 255),
                'sku' => mb_substr($item->id ?? $item->name, 0, 128),
                'quantity' => $item->quantity,
                'unit_price' => $this->amount($item->amount),
                'total_amount' => $this->amount($item->amount),
            ];
        }

        if ($items === []) {
            $items[] = [
                'reference_id' => $request->reference,
                'type' => $this->string('item_type') ?? 'Physical',
                'name' => mb_substr($request->description ?? $request->reference, 0, 255),
                'sku' => mb_substr($request->reference, 0, 128),
                'quantity' => 1,
                'unit_price' => $this->amount($request->amount),
                'total_amount' => $this->amount($request->amount),
            ];
        }

        return [
            'order_reference_id' => $request->reference,
            'order_number' => $request->reference,
            'description' => mb_substr($request->description ?? 'Order '.$request->reference, 0, 255),
            'country_code' => (string) $this->string('country_code'),
            'locale' => $this->string('locale') ?? 'en_US',
            'platform' => $this->string('platform') ?? 'web',
            'is_mobile' => false,
            'total_amount' => $this->amount($request->amount),
            'shipping_amount' => ['amount' => 0, 'currency' => $currency],
            'tax_amount' => ['amount' => 0, 'currency' => $currency],
            'risk_assessment' => [
                'is_premium_customer' => false,
                'account_creation_date' => $this->string('account_creation_date') ?? '01-01-2020',
                'total_order_count' => $this->integer('total_order_count', 0),
                'date_first_paid' => null,
                'date_last_paid' => null,
            ],
            'consumer' => array_filter([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'phone_number' => mb_substr($phone, 0, 32),
                'email' => is_string($email) && trim($email) !== '' ? mb_substr(trim($email), 0, 128) : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            'items' => $items,
            'merchant_url' => [
                'success' => $success,
                'failure' => $failure,
                'cancel' => $cancel,
            ],
            'shipping_address' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'line1' => $this->string('shipping_line1') ?? 'NA',
                'region' => $this->string('shipping_region') ?? 'NA',
                'city' => $this->string('shipping_city') ?? 'NA',
                'country_code' => (string) $this->string('country_code'),
                'phone_number' => mb_substr($phone, 0, 32),
            ],
        ];
    }

    /**
     * @return array{amount: float, currency: string}
     */
    private function amount(Money $money): array
    {
        return [
            'amount' => $money->toMajor(),
            'currency' => $money->currency,
        ];
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function money(array $candidate): ?Money
    {
        $amount = $candidate['amount'] ?? null;
        $currency = $candidate['currency'] ?? null;

        if (! is_numeric($amount) || ! is_scalar($currency)) {
            return null;
        }

        $code = strtoupper(trim((string) $currency));

        if ($code === '') {
            return null;
        }

        $scale = in_array($code, ['BHD', 'KWD', 'OMR'], true) ? 3 : 2;

        return Money::minor((int) round(((float) $amount) * (10 ** $scale)), $code);
    }

    /**
     * Verify the HS256 JWT against the merchant's notification token.
     */
    private function assertToken(string $token, string $secret): void
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            throw new InvalidSignatureException(self::NAME.': the notification token is not a signed JWT');
        }

        [$header, $payload, $signature] = $parts;

        $decodedHeader = json_decode($this->base64UrlDecode($header), true);

        if (! is_array($decodedHeader) || strtoupper((string) ($decodedHeader['alg'] ?? '')) !== 'HS256') {
            throw new InvalidWebhookException(self::NAME.': the notification token is not signed with HS256, which is the only algorithm Tamara documents');
        }

        $expected = hash_hmac('sha256', $header.'.'.$payload, $secret, true);

        if (! hash_equals($expected, $this->base64UrlDecode($signature))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $claims = json_decode($this->base64UrlDecode($payload), true);

        if (! is_array($claims)) {
            throw new InvalidWebhookException(self::NAME.': the notification token has no readable claims');
        }

        $expires = $claims['exp'] ?? null;

        if (is_numeric($expires) && (int) $expires < time() - $this->integer('webhook_tolerance', 300)) {
            throw new InvalidSignatureException(self::NAME.': the notification token has expired');
        }
    }

    private function base64UrlDecode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        if ($decoded === false) {
            throw new InvalidSignatureException(self::NAME.': the notification token is not valid base64url');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function bearer(array $headers): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== 'authorization') {
                continue;
            }

            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            if (! is_scalar($value)) {
                return null;
            }

            $header = trim((string) $value);

            if (stripos($header, 'bearer ') === 0) {
                return trim(substr($header, 7));
            }

            return null;
        }

        return null;
    }

    private function status(mixed $status): PaymentStatus
    {
        $code = strtolower(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'order');
        }

        return self::STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'status ['.$code.']');
    }

    private function client(): TamaraClient
    {
        if ($this->client instanceof TamaraClient) {
            return $this->client;
        }

        return new TamaraClient(
            $this->string('base_url') ?? 'https://api.tamara.co',
            (string) $this->string('api_token'),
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
                $missing[] = 'tahseel.drivers.tamara.'.$key;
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
