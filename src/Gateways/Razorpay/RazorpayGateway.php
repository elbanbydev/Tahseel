<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Razorpay;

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
 * Razorpay driver: create a Standard Payment Link, redirect the payer to
 * its hosted short url, and let webhooks settle the state.
 *
 * Amounts are integers in the smallest currency unit (paise for INR). The
 * documented signatures are all HMAC-SHA-256, all compared in constant
 * time: webhooks sign the raw body with the webhook secret
 * (X-Razorpay-Signature), and the browser callback signs
 * "payment_link_id|reference_id|status|payment_id" with the API key
 * secret. Standard Checkout's order flow is a browser JS modal with no
 * hosted url, so it is not the flow this driver implements.
 *
 * @see https://razorpay.com/docs/api/payments/payment-links/create-standard
 * @see https://razorpay.com/docs/webhooks/validate-test
 * @see https://razorpay.com/docs/payments/payment-links/apis
 * @see https://razorpay.com/docs/api/refunds/create-normal
 */
final class RazorpayGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'razorpay';

    /**
     * The documented webhook events this driver maps. Anything else
     * (disputes, settlements, subscriptions) is refused, never guessed.
     *
     * payment.authorized is money held, not settled, so it stays pending;
     * payment.captured / order.paid / payment_link.paid are the documented
     * "safe to deliver" signals.
     */
    private const EVENT_STATUSES = [
        'payment.captured' => PaymentStatus::Succeeded,
        'order.paid' => PaymentStatus::Succeeded,
        'payment_link.paid' => PaymentStatus::Succeeded,
        'payment.authorized' => PaymentStatus::Pending,
        'payment.failed' => PaymentStatus::Failed,
        'refund.created' => PaymentStatus::Pending,
        'refund.processed' => PaymentStatus::Refunded,
        'refund.failed' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?RazorpayClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['key_id', 'key_secret']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createPaymentLink($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented server-side status check: GET /v1/payments/{id}.
     */
    public function fetchPaymentStatus(string $id): OperationResult
    {
        $this->assertConfigured(['key_id', 'key_secret']);

        if (trim($id) === '') {
            throw new InvalidPaymentRequestException('Fetching a Razorpay payment needs its id (pay_...).');
        }

        $payment = $this->client()->fetchPayment(trim($id));

        return new OperationResult(
            gateway: self::NAME,
            operation: 'verify',
            status: $this->mapPaymentStatus($payment['status'] ?? null),
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $id,
            orderId: $this->noteReference($payment),
            amount: $this->amountOf($payment),
            raw: $payment,
        );
    }

    /**
     * The documented browser-callback check: razorpay_signature is
     * HMAC-SHA-256 of "payment_link_id|reference_id|status|payment_id"
     * keyed by the API key secret, compared in constant time.
     *
     * @param  array<string, mixed>  $params  the query parameters Razorpay appended to the callback url
     */
    public function verifyCallbackSignature(array $params): bool
    {
        $secret = $this->string('key_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.razorpay.key_secret']);
        }

        $signature = $params['razorpay_signature'] ?? null;
        $linkId = $params['razorpay_payment_link_id'] ?? null;
        $referenceId = $params['razorpay_payment_link_reference_id'] ?? null;
        $status = $params['razorpay_payment_link_status'] ?? null;
        $paymentId = $params['razorpay_payment_id'] ?? null;

        if (! is_string($signature) || ! is_string($linkId) || ! is_string($referenceId) || ! is_string($status) || ! is_string($paymentId)) {
            return false;
        }

        $expected = hash_hmac('sha256', implode('|', [$linkId, $referenceId, $status, $paymentId]), $secret);

        return hash_equals($expected, strtolower(trim($signature)));
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['key_id', 'key_secret']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Razorpay refund needs the payment id (pay_...) as transactionId.');
        }

        $payload = [];

        // An omitted amount refunds the whole captured payment; a given
        // amount is a partial refund in the smallest currency unit.
        if ($request->amount !== null) {
            $payload['amount'] = $request->amount->toMinor();
        }

        // The documented idempotency header wants a key of at least 10
        // characters; a deterministic one keeps a retried refund single.
        $idempotencyKey = 'tahseel-refund-'.trim($request->transactionId).'-'.($request->amount?->toMinor() ?? 'full');

        $refund = $this->client()->refund(trim($request->transactionId), $payload, $idempotencyKey);

        // A refund moves pending -> processed | failed; only `processed`
        // is money gone, anything else is honestly pending.
        $status = strtolower((string) ($refund['status'] ?? '')) === 'processed'
            ? PaymentStatus::Refunded
            : PaymentStatus::Pending;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status,
            transactionId: is_scalar($refund['id'] ?? null) ? (string) $refund['id'] : $request->transactionId,
            orderId: $request->orderId,
            amount: $request->amount ?? $this->amountOf($refund),
            raw: $refund,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        // The documented scheme signs the raw body, byte for byte; without
        // it there is nothing to verify.
        $raw = $payload['_raw'] ?? null;
        unset($payload['_raw']);

        if (! is_string($raw) || $raw === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.razorpay.webhook_secret']);
        }

        $signature = $this->header($headers, 'x-razorpay-signature');

        if ($signature === null || ! hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(trim($signature)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtolower(trim((string) ($payload['event'] ?? '')));

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        $status = self::EVENT_STATUSES[$type];
        $entity = $this->payloadEntity($payload, $type);
        $reference = $this->eventReference($payload, $entity);
        $createdAt = $payload['created_at'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($entity['id'] ?? null) ? (string) $entity['id'] : '',
            orderId: $reference,
            reference: $reference,
            amount: $this->amountOf($entity),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_numeric($createdAt) ? date('c', (int) $createdAt) : null,
            raw: $entity,
        );
    }

    /**
     * The documented payment-status vocabulary mapped onto Tahseel's.
     * `authorized` is money reserved, not settled, so it stays pending.
     */
    private function mapPaymentStatus(mixed $status): PaymentStatus
    {
        return match (strtolower((string) $status)) {
            'captured' => PaymentStatus::Succeeded,
            'refunded' => PaymentStatus::Refunded,
            'failed' => PaymentStatus::Failed,
            default => PaymentStatus::Pending, // created, authorized
        };
    }

    /**
     * Webhook payloads nest the entity under payload.<kind>.entity; for
     * refund events the refund object is the subject, for everything else
     * the payment is.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadEntity(array $payload, string $type): array
    {
        $container = $payload['payload'] ?? null;

        if (! is_array($container)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $kind = str_starts_with($type, 'refund.') ? 'refund'
            : ($type === 'order.paid' ? 'order' : 'payment');

        $entity = $container[$kind]['entity'] ?? $container['payment']['entity'] ?? null;

        if (! is_array($entity)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return $entity;
    }

    /**
     * The merchant reference: the payment link's documented reference_id
     * when the payload carries the link, else a reference note on the
     * payment.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $entity
     */
    private function eventReference(array $payload, array $entity): ?string
    {
        $link = $payload['payload']['payment_link']['entity']['reference_id'] ?? null;

        if (is_scalar($link) && (string) $link !== '') {
            return (string) $link;
        }

        // A refund event's subject has no notes; the payment it refunds
        // may still carry the reference note.
        $payment = $payload['payload']['payment']['entity'] ?? null;

        if (is_array($payment) && ($reference = $this->noteReference($payment)) !== null) {
            return $reference;
        }

        return $this->noteReference($entity);
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function noteReference(array $entity): ?string
    {
        $notes = $entity['notes'] ?? null;

        if (is_array($notes) && is_scalar($notes['reference'] ?? null)) {
            return (string) $notes['reference'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function amountOf(array $data): Money
    {
        $amount = $data['amount'] ?? 0;
        $currency = $data['currency'] ?? ($this->string('currency') ?? 'INR');

        return Money::minor(is_numeric($amount) ? (int) $amount : 0, is_string($currency) && $currency !== '' ? $currency : 'INR');
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        // reference_id is documented as unique and at most 40 characters.
        if (mb_strlen($request->reference) > 40) {
            throw new InvalidPaymentRequestException('Razorpay references are limited to 40 characters; this one is '.mb_strlen($request->reference).'.');
        }

        $callback = $request->redirectionUrl ?? $this->string('callback_url');

        if ($callback === null) {
            throw new InvalidPaymentRequestException('A Razorpay payment link needs a callback url (request or RAZORPAY_CALLBACK_URL config).');
        }

        $payload = [
            'amount' => $request->amount->toMinor(),
            'currency' => $request->amount->currency,
            'reference_id' => $request->reference,
            'callback_url' => $callback,
            'callback_method' => 'get',
            // Razorpay's own SMS/email nudges stay off; the app owns its
            // customer communication.
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'notes' => ['reference' => $request->reference],
        ];

        if ($request->description !== null) {
            // Documented limit: 2048 characters.
            $payload['description'] = mb_substr($request->description, 0, 2048);
        }

        $customer = [];

        $fullName = trim($request->customer->firstName.' '.$request->customer->lastName);

        if ($fullName !== '') {
            $customer['name'] = $fullName;
        }

        if ($request->customer->email !== null) {
            $customer['email'] = $request->customer->email;
        }

        if (trim($request->customer->phone) !== '') {
            $customer['contact'] = $request->customer->phone;
        }

        if ($customer !== []) {
            $payload['customer'] = $customer;
        }

        if ($request->expirationSeconds !== null) {
            $payload['expire_by'] = time() + $request->expirationSeconds;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $link
     */
    private function toSession(array $link, PaymentRequest $request): PaymentSession
    {
        $url = $link['short_url'] ?? null;
        $id = $link['id'] ?? null;

        if (! is_string($url) || $url === '' || ! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create payment link');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $link,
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

    private function client(): RazorpayClient
    {
        if ($this->client instanceof RazorpayClient) {
            return $this->client;
        }

        return new RazorpayClient(
            $this->string('base_url') ?? 'https://api.razorpay.com',
            (string) $this->string('key_id'),
            (string) $this->string('key_secret'),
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
                $missing[] = 'tahseel.drivers.razorpay.'.$key;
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
