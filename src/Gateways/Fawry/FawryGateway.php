<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Fawry;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Data\LineItem;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Enums\PaymentStatus;
use Tahseel\Exceptions\ConfigurationException;
use Tahseel\Exceptions\GatewayException;
use Tahseel\Exceptions\InvalidSignatureException;
use Tahseel\Exceptions\InvalidWebhookException;
use Tahseel\Exceptions\UnsupportedOperationException;

/**
 * Fawry driver, pay-at-outlet reference numbers only.
 *
 * Fawry's card flow needs either raw card data (which belongs nowhere near a
 * server package) or its hosted checkout init endpoint, whose signature recipe
 * is not published. So this driver does what is documented end to end: it
 * creates a reference number the customer pays with at any Fawry outlet, and
 * verifies the Notification V2 callback.
 *
 * @see https://developer.fawrystaging.com/docs/server-apis/create-payment-refno-apis
 */
final class FawryGateway implements Gateway
{
    public const NAME = 'fawry';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?FawryClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['merchant_code', 'secure_key']);

        if (($request->method ?? 'pay_at_fawry') !== 'pay_at_fawry') {
            throw UnsupportedOperationException::forGateway(self::NAME, 'the ['.$request->method.'] payment method');
        }

        $key = $request->idempotencyKey;

        if ($key !== null && $this->idempotency !== null) {
            $cached = $this->idempotency->get($key);

            if ($cached instanceof PaymentSession) {
                return $cached;
            }
        }

        $session = $this->toSession($this->client()->charge($this->toPayload($request)), $request);

        if ($key !== null && $this->idempotency !== null) {
            $this->idempotency->put($key, $session, $this->integer('idempotency_ttl', 86400));
        }

        return $session;
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secureKey = $this->string('secure_key');

        if ($secureKey === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.fawry.secure_key']);
        }

        if (! FawrySignature::verifyNotification($payload, $secureKey)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $this->toEvent($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $merchantCode = (string) $this->string('merchant_code');
        $merchantRefNum = $request->reference;
        $customerProfileId = $request->extras['customer_profile_id'] ?? null;
        $paymentMethod = (string) $this->string('payment_method');
        $amount = $request->amount->toDecimalString();

        $payload = [
            'merchantCode' => $merchantCode,
            'merchantRefNum' => $merchantRefNum,
            'paymentMethod' => $paymentMethod,
            'customerName' => trim($request->customer->firstName.' '.$request->customer->lastName),
            'customerMobile' => $request->customer->phone,
            'customerEmail' => $request->customer->email ?? 'NA',
            'amount' => $amount,
            'currencyCode' => $request->amount->currency,
            'language' => $this->string('language') ?? 'en-gb',
            'description' => $request->description ?? $request->reference,
            'chargeItems' => $this->items($request),
            'signature' => FawrySignature::charge(
                $merchantCode,
                $merchantRefNum,
                is_string($customerProfileId) ? $customerProfileId : null,
                $paymentMethod,
                $amount,
                (string) $this->string('secure_key'),
            ),
        ];

        if (is_string($customerProfileId) && $customerProfileId !== '') {
            $payload['customerProfileId'] = $customerProfileId;
        }

        $webhook = $request->notificationUrl ?? $this->string('notification_url');

        if ($webhook !== null) {
            $payload['orderWebHookUrl'] = $webhook;
        }

        if ($request->expirationSeconds !== null) {
            $payload['paymentExpiry'] = (time() + $request->expirationSeconds) * 1000;
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(PaymentRequest $request): array
    {
        if ($request->items === []) {
            return [[
                'itemId' => $request->reference,
                'description' => $request->description ?? $request->reference,
                'price' => $request->amount->toDecimalString(),
                'quantity' => 1,
            ]];
        }

        return array_map(
            static fn (LineItem $item): array => [
                'itemId' => $item->id ?? $item->name,
                'description' => $item->description ?? $item->name,
                'price' => $item->amount->toDecimalString(),
                'quantity' => $item->quantity,
            ],
            $request->items,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $referenceNumber = $data['referenceNumber'] ?? null;

        if (! is_string($referenceNumber) && ! is_int($referenceNumber)) {
            throw GatewayException::invalidResponse(self::NAME, 'charge');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $referenceNumber,
            orderId: isset($data['orderRefNumber']) ? (string) $data['orderRefNumber'] : null,
            paymentReference: (string) $referenceNumber,
            expiresAt: isset($data['expirationTime']) && is_scalar($data['expirationTime']) ? (string) $data['expirationTime'] : null,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toEvent(array $payload): WebhookEvent
    {
        $orderStatus = strtoupper((string) ($payload['orderStatus'] ?? ''));

        $status = match ($orderStatus) {
            'PAID' => PaymentStatus::Succeeded,
            'REFUNDED', 'PARTIAL_REFUNDED' => PaymentStatus::Refunded,
            'CANCELED', 'CANCELLED', 'EXPIRED', 'FAILED' => PaymentStatus::Failed,
            'NEW' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $orderStatus !== '' ? $orderStatus : 'unknown'),
        };

        $currency = $this->string('currency') ?? 'EGP';

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) ($payload['fawryRefNumber'] ?? $payload['paymentRefrenceNumber'] ?? ''),
            orderId: isset($payload['fawryRefNumber']) ? (string) $payload['fawryRefNumber'] : null,
            reference: isset($payload['merchantRefNumber']) ? (string) $payload['merchantRefNumber'] : null,
            amount: Money::of(FawrySignature::amount($payload['paymentAmount'] ?? '0'), $currency),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            pan: null,
            createdAt: isset($payload['paymentTime']) && is_scalar($payload['paymentTime']) ? (string) $payload['paymentTime'] : null,
            raw: $payload,
        );
    }

    private function client(): FawryClient
    {
        if ($this->client instanceof FawryClient) {
            return $this->client;
        }

        return new FawryClient(
            $this->string('base_url') ?? 'https://www.atfawry.com',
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
                $missing[] = 'tahseel.drivers.fawry.'.$key;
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
