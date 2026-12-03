<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tap;

use DateTimeImmutable;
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
 * Tap driver (Saudi Arabia, Kuwait, UAE and the rest of the Gulf), built on
 * the Charges API with a hosted page (source `src_all`) and the `hashstring`
 * signed webhook.
 *
 * Tap takes amounts in major units ("2.000" KWD) and signs each webhook with
 * HMAC-SHA-256 (hex) over a documented `x_`-labelled field list, keyed by the
 * same secret key used for Bearer auth.
 *
 * @see https://developers.tap.company/reference/create-a-charge
 * @see https://developers.tap.company/docs/webhook
 */
final class TapGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'tap';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?TapClient $client = null,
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
            fn (): PaymentSession => $this->toSession($this->client()->createCharge($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Tap refund needs the charge id (transactionId) the gateway returned.');
        }

        // Tap's refund API has no "refund whatever is left" call; the amount
        // is required, in the charge's currency.
        if ($request->amount === null) {
            throw new InvalidPaymentRequestException('A Tap refund needs the amount; Tap has no automatic full-refund call.');
        }

        $payload = [
            'charge_id' => trim($request->transactionId),
            'amount' => (float) $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
            'reason' => $this->refundReason($request->reason),
            'reference' => ['transaction' => $request->orderId ?? $request->transactionId],
        ];

        $webhook = $this->string('webhook_url');

        if ($webhook !== null) {
            $payload['post'] = ['url' => $webhook];
        }

        $data = $this->client()->createRefund($payload);

        $status = strtoupper((string) ($data['status'] ?? ''));

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: match ($status) {
                'REFUNDED' => PaymentStatus::Refunded,
                'DECLINED', 'FAILED', 'CANCELLED', 'CANCELED' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            transactionId: isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('secret_key');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.tap.secret_key']);
        }

        $object = strtolower((string) ($payload['object'] ?? ''));

        // Invoice webhooks sign a different field order; this driver handles
        // charges, authorizations and refunds only, and says so loudly.
        if (! in_array($object, ['charge', 'authorize', 'refund'], true)) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $object === '' ? 'unknown' : $object);
        }

        $signature = $this->header($headers, 'hashstring');

        if (! TapSignature::verify($payload, $signature, $secret)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $object === 'refund' ? $this->refundEvent($payload) : $this->chargeEvent($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $customer = [
            'first_name' => $request->customer->firstName,
            'last_name' => $request->customer->lastName,
        ];

        if ($request->customer->email !== null) {
            $customer['email'] = $request->customer->email;
        }

        if ($request->customer->phone !== '') {
            $customer['phone'] = $this->splitPhone($request->customer->phone);
        }

        $payload = [
            'amount' => (float) $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
            'customer' => $customer,
            // src_all: Tap's hosted page offers every method the account enables.
            'source' => ['id' => $this->string('source_id') ?? 'src_all'],
            'reference' => [
                'transaction' => $request->reference,
                'order' => $request->reference,
                // Tap deduplicates charges on reference.idempotent for 24 hours.
                'idempotent' => $request->idempotencyKey ?? $request->reference,
            ],
            'metadata' => ['udf1' => $request->reference],
        ];

        $redirect = $request->redirectionUrl ?? $this->string('redirect_url');

        if ($redirect === null) {
            throw new InvalidPaymentRequestException('A Tap charge needs a redirect url (request or TAHSEEL_TAP redirect_url config): the hosted page sends the payer back there.');
        }

        $payload['redirect'] = ['url' => $redirect];

        $webhook = $request->notificationUrl ?? $this->string('webhook_url');

        if ($webhook !== null) {
            $payload['post'] = ['url' => $webhook];
        }

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $transaction = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];
        $url = $transaction['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create charge');
        }

        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create charge');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: (string) $id,
            checkoutUrl: $url,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function chargeEvent(array $payload): WebhookEvent
    {
        $reference = is_array($payload['reference'] ?? null) ? $payload['reference'] : [];
        $transaction = is_array($payload['transaction'] ?? null) ? $payload['transaction'] : [];

        // The status is inside the signed field list, so a value we do not
        // recognise is genuinely new: refuse it, never guess.
        $raw = strtoupper((string) ($payload['status'] ?? ''));

        $status = match ($raw) {
            'CAPTURED' => PaymentStatus::Succeeded,
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentStatus::Refunded,
            'VOID' => PaymentStatus::Voided,
            'FAILED', 'DECLINED', 'ABANDONED', 'CANCELLED', 'CANCELED', 'RESTRICTED', 'TIMEDOUT', 'EXPIRED', 'NOT_FOUND' => PaymentStatus::Failed,
            'INITIATED', 'IN_PROGRESS', 'AUTHORIZED', 'PENDING' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $raw === '' ? 'empty status' : $raw),
        };

        $order = $reference['order'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($payload['id'] ?? null) ? (string) $payload['id'] : '',
            orderId: is_scalar($order) ? (string) $order : null,
            reference: is_scalar($reference['transaction'] ?? null) ? (string) $reference['transaction'] : null,
            amount: $this->eventAmount($payload),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            pan: $this->cardPan($payload),
            createdAt: $this->eventDate($transaction['created'] ?? null),
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function refundEvent(array $payload): WebhookEvent
    {
        $raw = strtoupper((string) ($payload['status'] ?? ''));

        $status = match ($raw) {
            'REFUNDED' => PaymentStatus::Refunded,
            'DECLINED', 'FAILED', 'CANCELLED', 'CANCELED' => PaymentStatus::Failed,
            'PENDING', 'INITIATED', 'IN_PROGRESS' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $raw === '' ? 'empty status' : $raw),
        };

        $chargeId = $payload['charge_id'] ?? $payload['charge']['id'] ?? null;
        $id = $payload['id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($id) ? 'refund-'.(string) $id : '',
            orderId: is_scalar($chargeId) ? (string) $chargeId : null,
            reference: null,
            amount: $this->eventAmount($payload),
            success: false,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: $this->eventDate($payload['created'] ?? null),
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventAmount(array $payload): Money
    {
        $currency = is_string($payload['currency'] ?? null) && $payload['currency'] !== '' ? strtoupper($payload['currency']) : 'KWD';
        $value = $payload['amount'] ?? 0;

        // Money holds two decimals; a three-decimal fils value is rounded to
        // hundredths here, since the package's amount type cannot hold it.
        $normalized = number_format((float) (is_numeric($value) ? $value : 0), 2, '.', '');

        return Money::of($normalized, $currency);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function cardPan(array $payload): ?string
    {
        $card = is_array($payload['card'] ?? null) ? $payload['card'] : [];
        $lastFour = $card['last_four'] ?? null;

        return is_scalar($lastFour) && (string) $lastFour !== '' ? '****'.(string) $lastFour : null;
    }

    private function eventDate(mixed $created): ?string
    {
        if (! is_scalar($created) || (string) $created === '') {
            return null;
        }

        $raw = (string) $created;

        // Tap sends Unix milliseconds as a string ("1698392202943").
        if (preg_match('/^\d{11,}$/', $raw) === 1) {
            return (new DateTimeImmutable('@'.intdiv((int) $raw, 1000)))->format('Y-m-d\TH:i:s\Z');
        }

        return $raw;
    }

    /**
     * Tap's documented reasons are an enum; a free-text reason maps onto the
     * customer-initiated one rather than being sent verbatim and rejected.
     */
    private function refundReason(?string $reason): string
    {
        return in_array($reason, ['duplicate', 'fraudulent', 'requested_by_customer'], true)
            ? $reason
            : 'requested_by_customer';
    }

    /**
     * @return array{country_code: string, number: string}
     */
    private function splitPhone(string $phone): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        // +9665xxxxxxxx style: treat the first three digits as the country
        // code. Good enough for the Gulf numbers Tap sells into.
        return [
            'country_code' => substr($digits, 0, 3),
            'number' => substr($digits, 3),
        ];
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

    private function client(): TapClient
    {
        if ($this->client instanceof TapClient) {
            return $this->client;
        }

        return new TapClient(
            $this->string('base_url') ?? 'https://api.tap.payments',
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
                $missing[] = 'tahseel.drivers.tap.'.$key;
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
