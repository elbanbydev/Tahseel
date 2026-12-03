<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Moyasar;

use Illuminate\Support\Str;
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
 * Moyasar driver: create a payment over the API, redirect the payer to the
 * 3DS challenge url when one comes back, and let webhooks settle the state.
 *
 * Amounts are integers in the smallest currency unit (halalas for SAR).
 * Moyasar publishes no hosted checkout page and no webhook signature: the
 * documented webhook verification is a shared secret token the merchant
 * sets on registration, echoed back in the payload's secret_token field,
 * which this driver compares in constant time. That is weaker than an HMAC
 * over the body and the docs say so plainly.
 *
 * @see https://docs.moyasar.com/api/payments/01-create-payment
 * @see https://docs.moyasar.com/api/payments/02-fetch-payment
 * @see https://docs.moyasar.com/api/payments/05-refund-payment
 * @see https://docs.moyasar.com/api/other/webhooks/webhook-reference
 */
final class MoyasarGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'moyasar';

    /**
     * The documented webhook events this driver maps. card_auth_* events
     * describe a standalone 3DS authentication, not a payment, and are
     * refused rather than guessed.
     */
    private const EVENT_STATUSES = [
        'payment_paid' => PaymentStatus::Succeeded,
        'payment_captured' => PaymentStatus::Succeeded,
        'payment_authorized' => PaymentStatus::Pending,
        'payment_verified' => PaymentStatus::Pending,
        'payment_failed' => PaymentStatus::Failed,
        'payment_abandoned' => PaymentStatus::Failed,
        'payment_refunded' => PaymentStatus::Refunded,
        'payment_voided' => PaymentStatus::Voided,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?MoyasarClient $client = null,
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
            fn (): PaymentSession => $this->toSession($this->client()->createPayment($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented server-side status check: GET /v1/payments/{id}.
     */
    public function fetchPaymentStatus(string $id): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if (trim($id) === '') {
            throw new InvalidPaymentRequestException('Fetching a Moyasar payment needs its id (the UUID from createPayment).');
        }

        $payment = $this->client()->fetchPayment(trim($id));

        return new OperationResult(
            gateway: self::NAME,
            operation: 'verify',
            status: $this->mapStatus($payment['status'] ?? null),
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $id,
            orderId: $this->merchantReference($payment),
            amount: $this->amountOf($payment),
            raw: $payment,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Moyasar refund needs the payment id (transactionId) the gateway returned.');
        }

        // Moyasar refunds synchronously: an omitted amount refunds the whole
        // charge, an amount is a partial refund in the smallest unit, and a
        // successful response already says `refunded`.
        $payment = $this->client()->refund(
            trim($request->transactionId),
            $request->amount?->toMinor(),
        );

        $status = $this->mapStatus($payment['status'] ?? null);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status === PaymentStatus::Refunded ? PaymentStatus::Refunded : PaymentStatus::Pending,
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $request->transactionId,
            orderId: $this->merchantReference($payment) ?? $request->orderId,
            amount: $request->amount ?? $this->amountOf($payment),
            raw: $payment,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        // The documented verification: the secret token the merchant set on
        // the webhook registration is echoed in the payload. Constant-time
        // compare; there is no signature to check.
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.moyasar.webhook_secret']);
        }

        $token = $payload['secret_token'] ?? null;

        if (! is_string($token) || ! hash_equals($secret, $token)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtolower(trim((string) ($payload['type'] ?? '')));
        $payment = $payload['data'] ?? null;

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        if (! is_array($payment)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $payment */
        $status = self::EVENT_STATUSES[$type];
        $id = $payment['id'] ?? null;
        $reference = $this->merchantReference($payment);
        $createdAt = $payment['created_at'] ?? $payload['created_at'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($id) ? (string) $id : '',
            orderId: $reference,
            reference: $reference,
            amount: $this->amountOf($payment),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            createdAt: is_string($createdAt) && $createdAt !== '' ? $createdAt : null,
            raw: $payment,
        );
    }

    /**
     * The documented payment-status vocabulary mapped onto Tahseel's.
     * `authorized` is money reserved, not settled, so it stays pending.
     */
    private function mapStatus(mixed $status): PaymentStatus
    {
        return match (strtolower((string) $status)) {
            'paid', 'captured' => PaymentStatus::Succeeded,
            'refunded' => PaymentStatus::Refunded,
            'voided' => PaymentStatus::Voided,
            'failed', 'expired' => PaymentStatus::Failed,
            default => PaymentStatus::Pending, // initiated, authorized, verified
        };
    }

    /**
     * Moyasar has no merchant-reference field; the reference rides in
     * metadata, which every response and webhook echoes back.
     *
     * @param  array<string, mixed>  $payment
     */
    private function merchantReference(array $payment): ?string
    {
        $metadata = $payment['metadata'] ?? null;

        if (is_array($metadata) && is_scalar($metadata['reference'] ?? null)) {
            return (string) $metadata['reference'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function amountOf(array $payment): Money
    {
        $amount = $payment['amount'] ?? 0;
        $currency = $payment['currency'] ?? ($this->string('currency') ?? 'SAR');

        return Money::minor(is_numeric($amount) ? (int) $amount : 0, is_string($currency) && $currency !== '' ? $currency : 'SAR');
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $callback = $request->redirectionUrl ?? $this->string('callback_url');

        if ($callback === null) {
            throw new InvalidPaymentRequestException('A Moyasar payment needs a callback url (request or MOYASAR_CALLBACK_URL config).');
        }

        // The documented idempotency: the merchant generates given_id and
        // Moyasar adopts it as the payment id, so a retry reuses it safely.
        $givenId = $request->extras['given_id'] ?? null;

        $payload = [
            'given_id' => is_string($givenId) && $givenId !== '' ? $givenId : (string) Str::uuid(),
            'amount' => $request->amount->toMinor(),
            'currency' => $request->amount->currency,
            'callback_url' => $callback,
            'metadata' => ['reference' => $request->reference],
        ];

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        $payload['source'] = $this->toSource($request);

        return $payload;
    }

    /**
     * The documented source object. A card payment carries the card the
     * merchant collected (their PCI scope); an STC Pay payment carries the
     * customer's Saudi mobile and is completed by OTP on their phone.
     *
     * @return array<string, mixed>
     */
    private function toSource(PaymentRequest $request): array
    {
        if ($request->method === 'stcpay') {
            $mobile = $request->extras['mobile'] ?? null;

            if (! is_string($mobile) || preg_match('/^(0|(00|\+)?966)?(5\d{8})$/', $mobile) !== 1) {
                throw new InvalidPaymentRequestException('An STC Pay payment needs the customer\'s Saudi mobile in extras.mobile (05xxxxxxxx, +9665xxxxxxxx or 009665xxxxxxxx).');
            }

            $source = ['type' => 'stcpay', 'mobile' => $mobile];

            foreach (['cashier', 'branch'] as $optional) {
                if (is_string($request->extras[$optional] ?? null)) {
                    $source[$optional] = $request->extras[$optional];
                }
            }

            return $source;
        }

        $card = $request->extras['card'] ?? null;

        if (! is_array($card)) {
            throw new InvalidPaymentRequestException('A Moyasar card payment needs the card the customer entered in extras.card (name, number, month, year, cvc), or method "stcpay" with extras.mobile.');
        }

        foreach (['name', 'number', 'month', 'year', 'cvc'] as $field) {
            if (! is_scalar($card[$field] ?? null) || trim((string) $card[$field]) === '') {
                throw new InvalidPaymentRequestException('A Moyasar card payment needs extras.card.'.$field.'.');
            }
        }

        if (preg_match('/^\d{16,19}$/', (string) $card['number']) !== 1) {
            throw new InvalidPaymentRequestException('A Moyasar card number is 16-19 digits without separators.');
        }

        return [
            'type' => 'creditcard',
            'name' => (string) $card['name'],
            'number' => (string) $card['number'],
            'month' => (int) $card['month'],
            'year' => (int) $card['year'],
            'cvc' => (string) $card['cvc'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function toSession(array $payment, PaymentRequest $request): PaymentSession
    {
        $id = $payment['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create payment');
        }

        // When the payment is `initiated`, the documented source carries the
        // 3DS challenge url to redirect the payer to. STC Pay payments stay
        // without one: they complete by OTP on the customer's phone.
        $source = $payment['source'] ?? null;
        $transactionUrl = is_array($source) ? ($source['transaction_url'] ?? null) : null;

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: $request->reference,
            checkoutUrl: is_string($transactionUrl) && $transactionUrl !== '' ? $transactionUrl : null,
            raw: $payment,
        );
    }

    private function client(): MoyasarClient
    {
        if ($this->client instanceof MoyasarClient) {
            return $this->client;
        }

        return new MoyasarClient(
            $this->string('base_url') ?? 'https://api.moyasar.com',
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
                $missing[] = 'tahseel.drivers.moyasar.'.$key;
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
