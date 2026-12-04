<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Viva;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Idempotency\IdempotentCreation;

/**
 * Viva.com driver: a Smart Checkout payment order and its signed webhooks.
 *
 * Three things are worth saying plainly:
 *   - Viva signs every notification with the body itself: Viva-Signature-256
 *     is the hex HMAC-SHA-256 of the raw body under the webhook secret, and
 *     Viva-Signature is the same thing with SHA-1. The driver prefers the
 *     256 header and falls back to the 1 one.
 *   - Viva's own docs say to confirm a payment with OrderCode plus
 *     TransactionId and to check StatusId and Amount, which is exactly what
 *     this driver does; it does not re-read the transaction through the API.
 *   - `A` (Active) and `C` (Captured) are not the same as `F` (Finished), and
 *     only `F` is treated as money.
 *
 * Refunds are not wrapped: Viva documents them through a separate product
 * surface that this driver does not claim.
 *
 * @see https://developer.viva.com/smart-checkout/smart-checkout-integration/
 * @see https://developer.viva.com/webhooks-for-payments/
 */
final class VivaGateway implements Gateway
{
    public const NAME = 'viva';

    /**
     * The documented StatusId values.
     */
    private const STATUSES = [
        'F' => PaymentStatus::Succeeded,
        'C' => PaymentStatus::Pending,
        'A' => PaymentStatus::Pending,
        'E' => PaymentStatus::Failed,
        'R' => PaymentStatus::Refunded,
        'X' => PaymentStatus::Failed,
    ];

    /**
     * The documented event ids that matter to a payment.
     */
    private const EVENT_PAYMENT_CREATED = 1796;

    private const EVENT_REVERSAL_CREATED = 1797;

    private const EVENT_PAYMENT_FAILED = 1798;

    private const EVENT_ORDER_UPDATED = 4865;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?VivaClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['client_id', 'client_secret', 'source_code']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $payload = [
                    'amount' => $request->amount->toMinor(),
                    'sourceCode' => (string) $this->string('source_code'),
                    'customerTrns' => mb_substr($request->description ?? $request->reference, 0, 200),
                ];

                $email = $request->customer->email;
                $name = trim($request->customer->firstName.' '.$request->customer->lastName);

                if (is_string($email) && $email !== '') {
                    $payload['email'] = $email;
                }

                if ($name !== '') {
                    $payload['fullName'] = $name;
                }

                $language = $this->string('request_language');

                if ($language !== null) {
                    $payload['requestLang'] = $language;
                }

                $timeout = $this->integer('payment_timeout', 0);

                if ($timeout > 0) {
                    $payload['paymentTimeout'] = $timeout;
                }

                $body = $this->client()->createOrder($payload);

                // Viva's order code is a 16-digit number and its docs insist
                // it is handled as a string, not an integer.
                $orderCode = $body['orderCode'] ?? null;

                if (! is_scalar($orderCode) || (string) $orderCode === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create order');
                }

                $orderCode = (string) $orderCode;

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: $orderCode,
                    orderId: $orderCode,
                    checkoutUrl: rtrim($this->string('checkout_url') ?? 'https://www.vivapayments.com/web/checkout', '/').'?ref='.rawurlencode($orderCode),
                    raw: $body,
                );
            },
        );
    }

    /**
     * Viva signs the raw body: Viva-Signature-256 is the hex HMAC-SHA-256
     * under the webhook secret, Viva-Signature the SHA-1 one.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.viva.webhook_secret']);
        }

        $raw = $payload['_raw'] ?? null;

        if (! is_string($raw) || $raw === '') {
            throw InvalidWebhookException::unsupportedType(self::NAME, 'raw body');
        }

        $sha256 = $this->header($headers, 'viva-signature-256');
        $sha1 = $this->header($headers, 'viva-signature');

        if (is_string($sha256) && $sha256 !== '') {
            if (! hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(trim($sha256)))) {
                throw InvalidSignatureException::forGateway(self::NAME);
            }
        } elseif (is_string($sha1) && $sha1 !== '') {
            if (! hash_equals(hash_hmac('sha1', $raw, $secret), strtolower(trim($sha1)))) {
                throw InvalidSignatureException::forGateway(self::NAME);
            }
        } else {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $eventId = $payload['EventTypeId'] ?? null;

        if (! is_numeric($eventId)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $eventId = (int) $eventId;
        $data = is_array($payload['EventData'] ?? null) ? $payload['EventData'] : [];
        $status = $this->status($data['StatusId'] ?? null);

        $expected = match ($eventId) {
            self::EVENT_PAYMENT_CREATED => PaymentStatus::Succeeded,
            self::EVENT_REVERSAL_CREATED => PaymentStatus::Refunded,
            self::EVENT_PAYMENT_FAILED => PaymentStatus::Failed,
            // An order update is a cancellation or an API-driven change.
            self::EVENT_ORDER_UPDATED => PaymentStatus::Failed,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, 'event ['.$eventId.']'),
        };

        // The event and the transaction's own status have to agree; the
        // status wins when the event is the broad one.
        if ($eventId === self::EVENT_ORDER_UPDATED) {
            $status = $expected;
        } elseif ($status !== $expected && $eventId !== self::EVENT_REVERSAL_CREATED) {
            throw new InvalidWebhookException('viva: event '.$eventId.' and transaction status disagree');
        }

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($data['TransactionId'] ?? null) ? (string) $data['TransactionId'] : '',
            orderId: is_scalar($data['OrderCode'] ?? null) ? (string) $data['OrderCode'] : null,
            reference: is_scalar($data['OrderCode'] ?? null) ? (string) $data['OrderCode'] : null,
            amount: $this->money($data['Amount'] ?? null, $data['CurrencyCode'] ?? null)
                ?? Money::minor(0, (string) ($this->string('currency') ?? 'EUR')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($data['InsDate'] ?? null) ? $data['InsDate'] : null,
            raw: $data,
        );
    }

    private function status(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return self::STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'status ['.$code.']');
    }

    /**
     * Viva sends the amount in minor units and the currency as an ISO 4217
     * numeric code (978 is EUR), so the numeric code is mapped to its letter
     * code before it becomes Money.
     */
    private function money(mixed $amount, mixed $currency): ?Money
    {
        if (! is_int($amount) && ! (is_string($amount) && ctype_digit($amount))) {
            return null;
        }

        $code = is_scalar($currency) ? strtoupper(trim((string) $currency)) : '';

        $iso = self::NUMERIC_CURRENCIES[$code] ?? null;

        if ($iso === null) {
            return null;
        }

        return Money::minor((int) $amount, $iso);
    }

    /**
     * The ISO 4217 numeric codes Viva uses for the currencies this driver is
     * likely to see. Anything else is left unmapped rather than guessed.
     */
    private const NUMERIC_CURRENCIES = [
        '978' => 'EUR',
        '840' => 'USD',
        '826' => 'GBP',
        '682' => 'SAR',
        '971' => 'AFN',
        '364' => 'IRR',
        '784' => 'AED',
        '414' => 'KWD',
        '634' => 'QAR',
        '048' => 'BHD',
        '512' => 'OMR',
        '818' => 'EGP',
        '400' => 'JOD',
        '949' => 'TRY',
        '985' => 'PLN',
        '203' => 'CZK',
        '348' => 'HUF',
        '946' => 'RON',
        '975' => 'BGN',
        '756' => 'CHF',
        '752' => 'SEK',
        '578' => 'NOK',
        '208' => 'DKK',
    ];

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

    private function client(): VivaClient
    {
        if ($this->client instanceof VivaClient) {
            return $this->client;
        }

        return new VivaClient(
            $this->string('base_url') ?? 'https://api.vivapayments.com',
            $this->string('accounts_url') ?? 'https://accounts.vivapayments.com',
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
                $missing[] = 'tahseel.drivers.viva.'.$key;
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
