<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Paystack;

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
 * Paystack driver: initialize a transaction, redirect the payer to the
 * hosted authorization url, and let webhooks settle the state.
 *
 * Amounts are integers in the currency's subunit (kobo for NGN). Webhooks
 * have two published schemes, both verified exactly as documented:
 * the current `Paystack-Signature` header (t= plus v1= entries; HMAC-SHA-512
 * of "{t}.{raw body}" keyed by the dashboard whsec_ secret, constant-time,
 * 300-second replay tolerance) and the legacy `x-paystack-signature` (plain
 * HMAC-SHA-512 of the raw body keyed by the API secret key).
 *
 * @see https://paystack.com/docs/api/transaction/
 * @see https://paystack.com/docs/payments/webhooks/
 * @see https://paystack.com/docs/api/refund/
 */
final class PaystackGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'paystack';

    /**
     * The documented webhook events this driver maps. Anything else
     * (transfers, disputes, subscriptions) is refused, never guessed.
     *
     * refund.* events describe the refund object, not the original payment.
     */
    private const EVENT_STATUSES = [
        'charge.success' => PaymentStatus::Succeeded,
        'charge.failed' => PaymentStatus::Failed,
        'refund.pending' => PaymentStatus::Pending,
        'refund.processing' => PaymentStatus::Pending,
        'refund.processed' => PaymentStatus::Refunded,
        'refund.failed' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?PaystackClient $client = null,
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
            fn (): PaymentSession => $this->toSession($this->client()->initializeTransaction($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented server-side status check after the customer returns to
     * the callback url: GET /transaction/verify/{reference}.
     */
    public function verifyTransactionStatus(string $reference): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if (trim($reference) === '') {
            throw new InvalidPaymentRequestException('Verifying a Paystack transaction needs its reference.');
        }

        $data = $this->client()->verifyTransaction(trim($reference));

        $status = strtolower((string) ($data['status'] ?? ''));
        $id = $data['id'] ?? null;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'verify',
            status: match ($status) {
                'success' => PaymentStatus::Succeeded,
                'failed', 'abandoned', 'reversed' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            transactionId: is_scalar($id) ? (string) $id : null,
            orderId: is_scalar($data['reference'] ?? null) ? (string) $data['reference'] : $reference,
            amount: $this->amountOf($data),
            raw: $data,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Paystack refund needs the transaction reference or id (transactionId) the gateway returned.');
        }

        $payload = ['transaction' => trim($request->transactionId)];

        // An omitted amount refunds the whole transaction; a given amount is
        // a partial refund, in subunits.
        if ($request->amount !== null) {
            $payload['amount'] = $request->amount->toMinor();
        }

        if ($request->reason !== null) {
            $payload['merchant_note'] = $request->reason;
        }

        $data = $this->client()->createRefund($payload);

        // Paystack queues every refund; the refund.processed webhook carries
        // the completion, so the honest answer here is pending.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Pending,
            transactionId: is_scalar($data['id'] ?? null) ? (string) $data['id'] : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        // Both published schemes sign the raw body, byte for byte; without it
        // there is nothing to verify.
        $raw = $payload['_raw'] ?? null;
        unset($payload['_raw']);

        if (! is_string($raw) || $raw === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        if (($signature = $this->header($headers, 'paystack-signature')) !== null) {
            $this->verifyCurrentScheme($raw, $signature);
        } elseif (($legacy = $this->header($headers, 'x-paystack-signature')) !== null) {
            $this->verifyLegacyScheme($raw, $legacy);
        } else {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtolower(trim((string) ($payload['event'] ?? '')));
        $data = $payload['data'] ?? null;

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        if (! is_array($data)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $data */
        $status = self::EVENT_STATUSES[$type];

        $isRefund = str_starts_with($type, 'refund.');
        $reference = $isRefund ? $this->refundReference($data) : ($data['reference'] ?? null);
        $id = $isRefund ? ($this->refundReference($data) ?? ($data['id'] ?? null)) : ($data['id'] ?? $data['reference'] ?? null);
        $createdAt = $data['paid_at'] ?? $data['created_at'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($id) ? (string) $id : '',
            orderId: is_scalar($reference) ? (string) $reference : null,
            reference: is_scalar($reference) ? (string) $reference : null,
            amount: $this->amountOf($data),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($createdAt) && $createdAt !== '' ? $createdAt : null,
            raw: $data,
        );
    }

    /**
     * The current scheme: `Paystack-Signature: t=<unix>,v1=<kid>:<hmac>[,v1=...]`.
     * HMAC-SHA-512 of "{t}.{raw body}" keyed by the whsec_ signing secret,
     * constant-time against every v1, with a 300-second replay tolerance.
     */
    private function verifyCurrentScheme(string $raw, string $header): void
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paystack.webhook_secret']);
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pieces = explode('=', trim($part), 2);

            if (count($pieces) !== 2) {
                continue;
            }

            if ($pieces[0] === 't') {
                $timestamp = $pieces[1];
            } elseif ($pieces[0] === 'v1') {
                // Each v1 is "<key id>:<signature>"; the key id only names
                // which dashboard secret signed, the signature is what counts.
                $kv = explode(':', $pieces[1], 2);
                $signatures[] = count($kv) === 2 ? $kv[1] : $pieces[1];
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || $signatures === []) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $expected = hash_hmac('sha512', $timestamp.'.'.$raw, $secret);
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

        // Documented tolerance: 300 seconds either way; retried events are
        // re-signed with a fresh t, so a stale t is a replay.
        if (abs(time() - (int) $timestamp) > $this->integer('webhook_tolerance', 300)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }
    }

    /**
     * The legacy scheme: `x-paystack-signature` is a plain HMAC-SHA-512 (hex)
     * of the raw body keyed by the API secret key. No timestamp, so replays
     * are caught by the package's webhook guard instead.
     */
    private function verifyLegacyScheme(string $raw, string $signature): void
    {
        $secret = $this->string('secret_key');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paystack.secret_key']);
        }

        if (! hash_equals(hash_hmac('sha512', $raw, $secret), strtolower(trim($signature)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }
    }

    /**
     * A refund event's link to the original transaction: the transaction
     * field arrives as an id or an object carrying the reference.
     *
     * @param  array<string, mixed>  $data
     */
    private function refundReference(array $data): ?string
    {
        $transaction = $data['transaction'] ?? null;

        if (is_scalar($transaction)) {
            return (string) $transaction;
        }

        if (is_array($transaction) && is_scalar($transaction['reference'] ?? null)) {
            return (string) $transaction['reference'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function amountOf(array $data): Money
    {
        $amount = $data['amount'] ?? 0;
        $currency = $data['currency'] ?? ($this->string('currency') ?? 'NGN');

        return Money::minor(is_numeric($amount) ? (int) $amount : 0, is_string($currency) && $currency !== '' ? $currency : 'NGN');
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        // The documented body requires the customer's email; without it the
        // initialize call fails, so ask for it instead of inventing one.
        if ($request->customer->email === null) {
            throw new InvalidPaymentRequestException('Paystack needs the customer email on the payment request.');
        }

        $payload = [
            'amount' => (string) $request->amount->toMinor(),
            'email' => $request->customer->email,
            'reference' => $request->reference,
            'currency' => $request->amount->currency,
        ];

        $callback = $request->redirectionUrl ?? $this->string('callback_url');

        if ($callback === null) {
            throw new InvalidPaymentRequestException('A Paystack transaction needs a callback url (request or PAYSTACK_CALLBACK_URL config).');
        }

        $payload['callback_url'] = $callback;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $url = $data['authorization_url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'initialize transaction');
        }

        $reference = $data['reference'] ?? null;

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: is_scalar($reference) && (string) $reference !== '' ? (string) $reference : $request->reference,
            orderId: is_scalar($reference) && (string) $reference !== '' ? (string) $reference : $request->reference,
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

    private function client(): PaystackClient
    {
        if ($this->client instanceof PaystackClient) {
            return $this->client;
        }

        return new PaystackClient(
            $this->string('base_url') ?? 'https://api.paystack.co',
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
                $missing[] = 'tahseel.drivers.paystack.'.$key;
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
