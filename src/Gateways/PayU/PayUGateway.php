<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayU;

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
 * PayU driver (PayU Global, the European platform at secure.payu.com - not
 * PayU India, which is a different product with a different API).
 *
 * Three things are worth saying plainly:
 *   - Notifications are signed as MD5 of the raw body concatenated with the
 *     POS's second key, carried in the `OpenPayu-Signature` header. An
 *     algorithm the driver has not been grounded in is refused rather than
 *     approximated.
 *   - The documented statuses are PENDING, WAITING_FOR_CONFIRMATION,
 *     COMPLETED and CANCELED; only COMPLETED is money.
 *   - Amounts are the lowest currency unit as strings.
 *
 * @see https://developers.payu.com/europe/docs/payment-flows/auth-and-order/
 * @see https://developers.payu.com/europe/docs/payment-flows/lifecycle/
 * @see https://developers.payu.com/europe/docs/payment-flows/refunds/
 */
final class PayUGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'payu';

    private const STATUSES = [
        'COMPLETED' => PaymentStatus::Succeeded,
        'PENDING' => PaymentStatus::Pending,
        'WAITING_FOR_CONFIRMATION' => PaymentStatus::Pending,
        'CANCELED' => PaymentStatus::Failed,
    ];

    /**
     * The refund states PayU answers with, when it answers with one.
     */
    private const REFUND_STATES = [
        'SUCCESS' => PaymentStatus::Refunded,
        'FINAL' => PaymentStatus::Refunded,
        'COMPLETED' => PaymentStatus::Refunded,
        'PENDING' => PaymentStatus::Pending,
        'NEW' => PaymentStatus::Pending,
        'IN_PROGRESS' => PaymentStatus::Pending,
        'CANCELED' => PaymentStatus::Failed,
        'REJECTED' => PaymentStatus::Failed,
        'DECLINED' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?PayUClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['client_id', 'client_secret', 'pos_id']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $amount = (string) $request->amount->toMinor();

                $payload = [
                    'customerIp' => (string) ($this->string('customer_ip') ?? '127.0.0.1'),
                    'merchantPosId' => (string) $this->string('pos_id'),
                    'description' => mb_substr($request->description ?? $request->reference, 0, 255),
                    'currencyCode' => $request->amount->currency,
                    'totalAmount' => $amount,
                    // PayU's own field for the merchant's reference.
                    'extOrderId' => $request->reference,
                    'products' => [[
                        'name' => mb_substr($request->description ?? $request->reference, 0, 255),
                        'unitPrice' => $amount,
                        'quantity' => '1',
                    ]],
                    'buyer' => [
                        'email' => (string) ($request->customer->email ?? ''),
                        'firstName' => $request->customer->firstName,
                        'lastName' => $request->customer->lastName,
                        'phone' => $request->customer->phone,
                        'language' => (string) ($this->string('language') ?? 'en'),
                    ],
                ];

                $notify = $request->notificationUrl ?? $this->string('notify_url');

                if ($notify !== null) {
                    $payload['notifyUrl'] = $notify;
                }

                $continue = $request->redirectionUrl ?? $this->string('continue_url');

                if ($continue !== null) {
                    $payload['continueUrl'] = $continue;
                }

                $body = $this->client()->createOrder($payload);

                $redirect = $body['redirectUri'] ?? null;
                $orderId = $body['orderId'] ?? null;

                if (! is_string($redirect) || $redirect === '' || ! is_scalar($orderId) || (string) $orderId === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create order');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: (string) $orderId,
                    orderId: $request->reference,
                    checkoutUrl: $redirect,
                    raw: $body,
                );
            },
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['client_id', 'client_secret']);

        // PayU addresses a refund by its own order id, which createPayment()
        // returns as the intention id and the notification carries.
        $orderId = $request->orderId ?? $request->transactionId;

        if ($orderId === null || trim($orderId) === '') {
            throw new InvalidPaymentRequestException('A PayU refund needs the PayU order id the order carried.');
        }

        $refund = ['description' => $request->reason !== null && trim($request->reason) !== ''
            ? mb_substr(trim($request->reason), 0, 255)
            : 'Refund'];

        // An omitted amount is a full refund, as PayU documents.
        if ($request->amount !== null) {
            $refund['amount'] = (string) $request->amount->toMinor();
        }

        $body = $this->client()->refund(trim($orderId), ['refund' => $refund]);
        $state = is_array($body['refund'] ?? null) ? ($body['refund']['status'] ?? null) : null;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            // PayU does not promise the refund is final when it answers, so
            // anything it does not spell out stays pending rather than
            // claiming money has moved.
            status: is_string($state) ? (self::REFUND_STATES[strtoupper(trim($state))] ?? PaymentStatus::Pending) : PaymentStatus::Pending,
            transactionId: is_scalar($body['refund']['refundId'] ?? null) ? (string) $body['refund']['refundId'] : trim($orderId),
            orderId: trim($orderId),
            amount: $request->amount,
            raw: $body,
        );
    }

    /**
     * PayU signs a notification as MD5 of the raw body plus the POS's second
     * key, in `OpenPayu-Signature: sender=...;signature=...;algorithm=MD5;
     * content=DOCUMENT`.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secondKey = $this->string('second_key');

        if ($secondKey === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.payu.second_key']);
        }

        $raw = $payload['_raw'] ?? null;

        if (! is_string($raw) || $raw === '') {
            throw InvalidWebhookException::unsupportedType(self::NAME, 'raw body');
        }

        $header = $this->header($headers, 'openpayu-signature');

        if ($header === null || $header === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $parts = [];

        foreach (explode(';', $header) as $pair) {
            $bits = explode('=', $pair, 2);

            if (count($bits) === 2) {
                $parts[strtolower(trim($bits[0]))] = trim($bits[1]);
            }
        }

        $signature = $parts['signature'] ?? null;
        $algorithm = strtoupper($parts['algorithm'] ?? 'MD5');

        if ($signature === null || $signature === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        if ($algorithm !== 'MD5') {
            // Only the documented MD5 scheme is implemented; guessing at a
            // hash the docs do not show would be worse than refusing.
            throw InvalidWebhookException::unsupportedType(self::NAME, 'signature algorithm ['.$algorithm.']');
        }

        if (! hash_equals(md5($raw.$secondKey), strtolower($signature))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $order = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $status = $this->status($order['status'] ?? null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($order['orderId'] ?? null) ? (string) $order['orderId'] : '',
            orderId: is_string($order['extOrderId'] ?? null) ? $order['extOrderId'] : null,
            reference: is_string($order['extOrderId'] ?? null) ? $order['extOrderId'] : null,
            amount: $this->money($order['totalAmount'] ?? null, $order['currencyCode'] ?? null)
                ?? Money::minor(0, (string) ($this->string('currency') ?? 'PLN')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: is_string($order['orderCreateDate'] ?? null) ? $order['orderCreateDate'] : null,
            raw: $order,
        );
    }

    private function status(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return self::STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'order status ['.$code.']');
    }

    private function money(mixed $amount, mixed $currency): ?Money
    {
        if (! is_int($amount) && ! (is_string($amount) && ctype_digit($amount))) {
            return null;
        }

        if (! is_string($currency) || $currency === '') {
            return null;
        }

        return Money::minor((int) $amount, strtoupper($currency));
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

    private function client(): PayUClient
    {
        if ($this->client instanceof PayUClient) {
            return $this->client;
        }

        return new PayUClient(
            $this->string('base_url') ?? 'https://secure.payu.com',
            (string) $this->string('client_id'),
            (string) $this->string('client_secret'),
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
                $missing[] = 'tahseel.drivers.payu.'.$key;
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
