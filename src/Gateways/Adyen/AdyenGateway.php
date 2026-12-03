<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Adyen;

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
 * Adyen driver: create a Checkout API session, redirect the shopper to
 * Adyen's hosted checkout, and let HMAC-signed Standard webhooks settle
 * the state.
 *
 * Amounts are MINOR units (1130 is 11.30 EUR), on sessions and refunds
 * alike. The webhook signature recipe is followed to the letter: the
 * colon-joined payload
 * pspReference:originalReference:merchantAccountCode:merchantReference:value:currency:eventCode:success
 * (empty fields as empty strings), HMAC-SHA-256 keyed by the HEX-decoded
 * Customer-Area HMAC key, base64-encoded, compared in constant time
 * against each item's additionalData.hmacSignature. Every item in the
 * notification is verified before any is parsed. Refunds are
 * asynchronous: the API acknowledges the request and the outcome arrives
 * in a REFUND webhook, so a refund reports pending.
 *
 * Adyen settles status by webhook; there is no fetchPaymentStatus here.
 *
 * @see https://docs.adyen.com/api-explorer/Checkout/71/post/sessions
 * @see https://docs.adyen.com/development-resources/webhooks/verify-hmac-signatures
 * @see https://docs.adyen.com/api-explorer/Checkout/71/post/payments/(paymentPspReference)/refunds
 */
final class AdyenGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'adyen';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?AdyenClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['api_key', 'merchant_account']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession(
                $this->client()->createSession($this->toPayload($request), $this->idempotencyKey('session', $request->reference)),
                $request,
            ),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['api_key', 'merchant_account']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('An Adyen refund needs the pspReference (transactionId) the gateway returned.');
        }

        if ($request->amount === null) {
            // Adyen has no "refund whatever was captured" call; the amount
            // is required on every refund, full or partial.
            throw new InvalidPaymentRequestException('Adyen refunds need an explicit amount; the API has no full-refund default.');
        }

        $transactionId = trim($request->transactionId);

        $payload = [
            'merchantAccount' => $this->string('merchant_account'),
            'amount' => [
                'currency' => $request->amount->currency,
                'value' => $request->amount->toMinor(),
            ],
            'reference' => $request->orderId ?? $transactionId,
        ];

        $refund = $this->client()->refund($transactionId, $payload, $this->idempotencyKey('refund', $transactionId.'-'.$request->amount->toMinor()));

        // The API only acknowledges the request; the outcome arrives in a
        // REFUND webhook, so this is honestly pending.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Pending,
            transactionId: is_scalar($refund['pspReference'] ?? null) ? (string) $refund['pspReference'] : $transactionId,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $refund,
        );
    }

    /**
     * Standard webhooks: {live, notificationItems: [{NotificationRequestItem}]}.
     * Every item is signature-verified before any is parsed; the first
     * item with a supported eventCode settles the event.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        $items = $payload['notificationItems'] ?? null;

        if (! is_array($items) || $items === []) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $parsed = [];

        foreach ($items as $wrapper) {
            $item = is_array($wrapper) ? ($wrapper['NotificationRequestItem'] ?? null) : null;

            if (! is_array($item)) {
                throw GatewayException::invalidResponse(self::NAME, 'webhook');
            }

            $this->verifyItem($item);
            $parsed[] = $item;
        }

        foreach ($parsed as $item) {
            $eventCode = strtoupper(trim((string) ($item['eventCode'] ?? '')));

            if (in_array($eventCode, ['AUTHORISATION', 'REFUND', 'REFUND_FAILED'], true)) {
                return $this->toEvent($item, $eventCode);
            }
        }

        throw InvalidWebhookException::unsupportedType(self::NAME, (string) ($parsed[0]['eventCode'] ?? 'unknown'));
    }

    /**
     * The documented recipe, followed to the letter: colon-join
     * pspReference:originalReference:merchantAccountCode:merchantReference:value:currency:eventCode:success
     * with empty fields as empty strings; HMAC-SHA-256 keyed by the
     * HEX-decoded Customer-Area key; base64; constant-time compare.
     *
     * @param  array<string, mixed>  $item
     */
    private function verifyItem(array $item): void
    {
        $key = $this->string('hmac_key');

        if ($key === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.adyen.hmac_key']);
        }

        $binaryKey = hex2bin($key);

        if ($binaryKey === false) {
            throw new ConfigurationException('adyen: the configured hmac_key is not a hex string.');
        }

        $additional = is_array($item['additionalData'] ?? null) ? $item['additionalData'] : [];
        $signature = $additional['hmacSignature'] ?? null;

        if (! is_string($signature) || $signature === '') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];

        $signedPayload = implode(':', [
            $this->field($item, 'pspReference'),
            $this->field($item, 'originalReference'),
            $this->field($item, 'merchantAccountCode'),
            $this->field($item, 'merchantReference'),
            is_scalar($amount['value'] ?? null) ? (string) $amount['value'] : '',
            is_scalar($amount['currency'] ?? null) ? (string) $amount['currency'] : '',
            $this->field($item, 'eventCode'),
            $this->field($item, 'success'),
        ]);

        $expected = base64_encode(hash_hmac('sha256', $signedPayload, $binaryKey, true));

        if (! hash_equals($expected, $signature)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function toEvent(array $item, string $eventCode): WebhookEvent
    {
        $success = strtolower(trim((string) ($item['success'] ?? ''))) === 'true';
        $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
        $value = $amount['value'] ?? 0;
        $currency = $amount['currency'] ?? null;
        $reference = $this->field($item, 'merchantReference');
        $eventDate = $item['eventDate'] ?? null;

        $status = match ($eventCode) {
            'AUTHORISATION' => $success ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            'REFUND' => $success ? PaymentStatus::Refunded : PaymentStatus::Failed,
            default => PaymentStatus::Failed, // REFUND_FAILED
        };

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: $this->field($item, 'pspReference'),
            orderId: $reference === '' ? null : $reference,
            reference: $reference === '' ? null : $reference,
            amount: Money::minor(is_numeric($value) ? (int) $value : 0, is_string($currency) && $currency !== '' ? $currency : 'EUR'),
            success: $status === PaymentStatus::Succeeded,
            pending: false,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($eventDate) && $eventDate !== '' ? $eventDate : null,
            raw: $item,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $returnUrl = $request->redirectionUrl ?? $this->string('return_url');

        if ($returnUrl === null) {
            throw new InvalidPaymentRequestException('An Adyen session needs a return url (request or ADYEN_RETURN_URL config).');
        }

        return [
            'amount' => [
                'currency' => $request->amount->currency,
                'value' => $request->amount->toMinor(),
            ],
            'merchantAccount' => $this->string('merchant_account'),
            'reference' => $request->reference,
            'returnUrl' => $returnUrl,
        ];
    }

    /**
     * @param  array<string, mixed>  $session
     */
    private function toSession(array $session, PaymentRequest $request): PaymentSession
    {
        $url = $session['url'] ?? null;
        $id = $session['id'] ?? null;

        if (! is_string($url) || $url === '' || ! is_string($id) || $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create session');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: $id,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $session,
        );
    }

    private function idempotencyKey(string $operation, string $seed): string
    {
        // The documented Idempotency-Key: 64 chars max, a UUID
        // recommended; a deterministic key keeps a retried call single.
        return substr('tahseel-'.$operation.'-'.md5($seed), 0, 64);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function field(array $item, string $key): string
    {
        $value = $item[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    private function client(): AdyenClient
    {
        if ($this->client instanceof AdyenClient) {
            return $this->client;
        }

        return new AdyenClient(
            $this->string('base_url') ?? 'https://checkout-test.adyen.com/v71',
            (string) $this->string('api_key'),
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
                $missing[] = 'tahseel.drivers.adyen.'.$key;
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
