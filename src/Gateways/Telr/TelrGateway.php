<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Telr;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\Money;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidPaymentRequestException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Idempotency\IdempotentCreation;

/**
 * Telr driver: the hosted payment page, the transaction advice webhook and
 * the documented status read.
 *
 * Three things are worth saying plainly:
 *   - Telr authenticates its advice messages with a SHA1 hash of the secret
 *     key followed by a fixed list of message fields, colon-joined, in the
 *     order Telr documents. Percent-encoded values are decoded first and a
 *     missing field contributes an empty value, exactly as the docs say.
 *   - `H` is an authorised transaction placed on hold for manual
 *     inspection, so it comes through as pending, never as paid.
 *   - Amounts are MAJOR units as decimal strings.
 *
 * Refunds are not wrapped: Telr documents them through a different product
 * surface that this driver does not claim.
 *
 * @see https://telr-api.readme.io/reference/payment-page
 * @see https://telr-api.readme.io/reference/webhook
 * @see https://telr-api.readme.io/reference/authorisation-response-codes
 */
final class TelrGateway implements Gateway
{
    public const NAME = 'telr';

    /**
     * The documented transaction statuses.
     */
    private const TRANSACTION_STATUSES = [
        'A' => PaymentStatus::Succeeded,
        'H' => PaymentStatus::Pending,
        'D' => PaymentStatus::Failed,
        'C' => PaymentStatus::Failed,
        'E' => PaymentStatus::Failed,
    ];

    /**
     * The transaction fields Telr documents for the advice hash, in order.
     */
    private const SIGNED_FIELDS = [
        'tran_store',
        'tran_type',
        'tran_class',
        'tran_test',
        'tran_ref',
        'tran_prevref',
        'tran_firstref',
        'tran_currency',
        'tran_amount',
        'tran_cartid',
        'tran_desc',
        'tran_status',
        'tran_authcode',
        'tran_authmessage',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?TelrClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['store', 'auth_key', 'authorised_url', 'declined_url', 'cancelled_url']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $authorised = $request->redirectionUrl ?? (string) $this->string('authorised_url');

                $payload = [
                    'method' => 'create',
                    'store' => $this->integer('store', 0),
                    'authkey' => (string) $this->string('auth_key'),
                    'framed' => $this->integer('framed', 0),
                    'order' => [
                        // Telr caps the cart id at 63 characters.
                        'cartid' => mb_substr($request->reference, 0, 63),
                        'test' => (string) $this->integer('test_mode', 0),
                        'amount' => $request->amount->toDecimalString(),
                        'currency' => $request->amount->currency,
                        'description' => mb_substr($request->description ?? $request->reference, 0, 63),
                        'trantype' => (string) ($this->string('transaction_type') ?? 'sale'),
                    ],
                    'return' => [
                        'authorised' => $authorised,
                        'declined' => (string) $this->string('declined_url'),
                        'cancelled' => (string) $this->string('cancelled_url'),
                    ],
                ];

                $body = $this->client()->createOrder($payload);
                $order = is_array($body['order'] ?? null) ? $body['order'] : [];

                $ref = $order['ref'] ?? null;
                $url = $order['url'] ?? null;

                if (! is_scalar($ref) || (string) $ref === '' || ! is_string($url) || $url === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create order');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: (string) $ref,
                    orderId: $request->reference,
                    checkoutUrl: $url,
                    raw: $body,
                );
            },
        );
    }

    /**
     * POST /gateway/order.json {method: check}: the documented status read.
     */
    public function fetchPaymentStatus(string $orderRef): OperationResult
    {
        $this->assertConfigured(['store', 'auth_key']);

        $orderRef = trim($orderRef);

        if ($orderRef === '') {
            throw new InvalidPaymentRequestException('A Telr status read needs the order reference Telr returned.');
        }

        $body = $this->client()->checkOrder($orderRef);
        $order = is_array($body['order'] ?? null) ? $body['order'] : [];
        $status = is_array($order['status'] ?? null) ? $order['status'] : [];

        return new OperationResult(
            gateway: self::NAME,
            operation: 'status',
            status: $this->statusText($status['text'] ?? null),
            transactionId: is_scalar($order['ref'] ?? null) ? (string) $order['ref'] : $orderRef,
            orderId: is_string($order['cartid'] ?? null) ? $order['cartid'] : null,
            amount: $this->money($order['amount'] ?? null, $order['currency'] ?? null),
            raw: $body,
        );
    }

    /**
     * Telr's transaction advice: form fields, authenticated with a SHA1 hash
     * of the secret key and the documented field list, colon-joined.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        $secret = $this->string('secret_key');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.telr.secret_key']);
        }

        $received = $payload['tran_check'] ?? null;

        if (! is_string($received) || $received === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $string = $secret;

        foreach (self::SIGNED_FIELDS as $field) {
            $string .= ':'.$this->field($payload, $field);
        }

        if (! hash_equals(sha1($string), strtolower(trim($received)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $status = $this->transactionStatus($payload['tran_status'] ?? null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: $this->field($payload, 'tran_ref'),
            orderId: $this->field($payload, 'tran_order') ?: null,
            reference: $this->field($payload, 'tran_cartid') ?: null,
            amount: $this->money($payload['tran_amount'] ?? null, $payload['tran_currency'] ?? null)
                ?? Money::minor(0, (string) ($this->string('currency') ?? 'AED')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: $this->field($payload, 'actual_payment_date') ?: null,
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function field(array $payload, string $name): string
    {
        $value = $payload[$name] ?? null;

        if (! is_scalar($value)) {
            return '';
        }

        // The docs are explicit: percent-encoded characters are decoded
        // before the hash is computed.
        return trim(rawurldecode((string) $value));
    }

    private function transactionStatus(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return self::TRANSACTION_STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'transaction status ['.$code.']');
    }

    /**
     * The check endpoint answers with a human-readable status. The documented
     * messages are matched here, and anything unrecognised is refused.
     */
    private function statusText(mixed $text): PaymentStatus
    {
        $text = strtolower(trim((string) $text));

        return match (true) {
            $text === '' => throw GatewayException::invalidResponse(self::NAME, 'check order'),
            $text === 'authorised' => PaymentStatus::Succeeded,
            $text === 'pending' => PaymentStatus::Pending,
            str_contains($text, 'on hold') => PaymentStatus::Pending,
            str_contains($text, 'declin'), str_contains($text, 'cancel'), str_contains($text, 'not authorised') => PaymentStatus::Failed,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, 'order status ['.$text.']'),
        };
    }

    private function money(mixed $amount, mixed $currency): ?Money
    {
        if (! is_string($amount) || trim($amount) === '' || ! is_numeric($amount)) {
            return null;
        }

        if (! is_string($currency) || $currency === '') {
            return null;
        }

        return Money::of($amount, strtoupper($currency));
    }

    private function client(): TelrClient
    {
        if ($this->client instanceof TelrClient) {
            return $this->client;
        }

        return new TelrClient(
            $this->string('base_url') ?? 'https://secure.telr.com/gateway',
            $this->integer('store', 0),
            (string) $this->string('auth_key'),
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
            if (! $this->present($key)) {
                $missing[] = 'tahseel.drivers.telr.'.$key;
            }
        }

        if ($missing !== []) {
            throw ConfigurationException::missing(self::NAME, $missing);
        }
    }

    /**
     * A key counts as configured when it holds anything but an empty value:
     * the store id is a number, not a string.
     */
    private function present(string $key): bool
    {
        $value = $this->config[$key] ?? null;

        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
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
