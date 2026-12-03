<?php

declare(strict_types=1);

namespace Tahseel\Gateways\HyperPay;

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
 * HyperPay driver (Saudi Arabia and the Gulf), built on the OPPWA-style
 * platform: a server-to-server checkout prepares the payment widget, and
 * webhooks arrive AES-256-GCM encrypted - the GCM authentication tag is the
 * signature, so a forged or tampered delivery fails to decrypt.
 *
 * @see https://hyperpay.docs.oppwa.com/integrations/widget
 * @see https://developer.peachpayments.com/docs/oppwa-guides-webhooks
 */
final class HyperPayGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'hyperpay';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?HyperPayClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['entity_id', 'access_token']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->prepareCheckout($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['entity_id', 'access_token']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A HyperPay refund needs the payment id (transactionId) the gateway returned.');
        }

        if ($request->amount === null) {
            throw new InvalidPaymentRequestException('A HyperPay refund needs the amount; the backoffice API has no automatic full-refund call.');
        }

        $data = $this->client()->backoffice(trim($request->transactionId), [
            'entityId' => (string) $this->string('entity_id'),
            'paymentType' => 'RF',
            'amount' => $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
        ]);

        $status = $this->statusFromResult($data);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status === PaymentStatus::Succeeded ? PaymentStatus::Refunded : $status,
            transactionId: isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.hyperpay.webhook_secret']);
        }

        // The body is a hex string, raw (text/plain) or in a JSON wrapper;
        // the controller hands a raw body to us as _raw.
        $hex = $payload['_raw'] ?? $payload['encryptedBody'] ?? null;

        if (! is_string($hex) || $hex === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $iv = $this->header($headers, 'x-initialization-vector');
        $tag = $this->header($headers, 'x-authentication-tag');

        if ($iv === null || $tag === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $json = HyperPayCrypto::decrypt($secret, $iv, $tag, $hex);

        if ($json === null) {
            // The GCM tag did not validate: forged, corrupted, or wrong secret.
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $type = strtoupper((string) ($decoded['type'] ?? ''));
        $event = $decoded['payload'] ?? null;

        if ($type !== 'PAYMENT' || ! is_array($event)) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        /** @var array<string, mixed> $event */
        return $this->paymentEvent($event);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $resultUrl = $request->redirectionUrl ?? $this->string('shopper_result_url');

        if ($resultUrl === null) {
            throw new InvalidPaymentRequestException('A HyperPay checkout needs a shopper result url (request or HYPERPAY_SHOPPER_RESULT_URL config): the widget sends the payer back there.');
        }

        $payload = [
            'entityId' => (string) $this->string('entity_id'),
            'amount' => $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
            // DB: debit (sale). PA (pre-auth) is a separate, deliberate choice.
            'paymentType' => $this->string('payment_type') ?? 'DB',
            'merchantTransactionId' => $request->reference,
            'shopperResultUrl' => $resultUrl,
            'customer.givenName' => $request->customer->firstName,
            'customer.surname' => $request->customer->lastName,
        ];

        if ($request->customer->email !== null) {
            $payload['customer.email'] = $request->customer->email;
        }

        if ($request->description !== null) {
            $payload['descriptor'] = $request->description;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'prepare checkout');
        }

        $code = is_array($data['result'] ?? null) ? ($data['result']['code'] ?? '') : '';

        // 000.200.100 is "successfully created checkout"; anything else is a
        // refused request wearing a polite shape.
        if (! is_string($code) || (HyperPayResultCodes::status((string) $code) === PaymentStatus::Failed && (string) $code !== '000.200.100')) {
            throw GatewayException::fromResponse(self::NAME, 'prepare checkout', 200, $data);
        }

        $base = rtrim($this->string('base_url') ?? 'https://eu-prod.oppwa.com', '/').'/';

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: (string) $id,
            // HyperPay embeds a widget rather than redirecting; this is the
            // widget script URL the checkout page loads with the checkout id.
            checkoutUrl: $base.'v1/paymentWidgets.js?checkoutId='.rawurlencode((string) $id),
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function paymentEvent(array $event): WebhookEvent
    {
        $status = $this->statusFromResult($event);
        $paymentType = strtoupper((string) ($event['paymentType'] ?? ''));

        if ($paymentType === 'RF' && $status === PaymentStatus::Succeeded) {
            $status = PaymentStatus::Refunded;
        }

        $amount = $event['amount'] ?? $event['presentationAmount'] ?? '0';
        $currency = $event['currency'] ?? $event['presentationCurrency'] ?? ($this->string('currency') ?? 'SAR');
        $card = is_array($event['card'] ?? null) ? $event['card'] : [];

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($event['id'] ?? null) ? (string) $event['id'] : '',
            orderId: is_scalar($event['merchantTransactionId'] ?? null) ? (string) $event['merchantTransactionId'] : null,
            reference: is_scalar($event['merchantTransactionId'] ?? null) ? (string) $event['merchantTransactionId'] : null,
            amount: Money::of(is_scalar($amount) ? (string) $amount : '0', is_string($currency) && $currency !== '' ? $currency : 'SAR'),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            pan: isset($card['last4Digits']) && is_scalar($card['last4Digits']) && (string) $card['last4Digits'] !== '' ? '****'.(string) $card['last4Digits'] : null,
            createdAt: is_string($event['timestamp'] ?? null) && $event['timestamp'] !== '' ? $event['timestamp'] : null,
            raw: $event,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function statusFromResult(array $data): PaymentStatus
    {
        $result = is_array($data['result'] ?? null) ? $data['result'] : [];

        return HyperPayResultCodes::status(is_scalar($result['code'] ?? null) ? (string) $result['code'] : '');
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

    private function client(): HyperPayClient
    {
        if ($this->client instanceof HyperPayClient) {
            return $this->client;
        }

        return new HyperPayClient(
            $this->string('base_url') ?? 'https://eu-prod.oppwa.com',
            (string) $this->string('access_token'),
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
                $missing[] = 'tahseel.drivers.hyperpay.'.$key;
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
