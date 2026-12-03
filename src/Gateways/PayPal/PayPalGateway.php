<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayPal;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsCapture;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Data\CaptureRequest;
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
 * PayPal driver on the server-side Orders v2 flow: create an order, redirect
 * the payer to the `approve` link, capture after the return, and let the
 * webhook settle the state.
 *
 * Amounts are decimal strings in the major unit ("250.00"), not integers.
 * Webhook authenticity is decided by PayPal itself: the transmission headers
 * plus the received event are posted to `verify-webhook-signature`, and only
 * `verification_status=SUCCESS` is accepted.
 *
 * @see https://developer.paypal.com/docs/api/orders/v2/
 * @see https://developer.paypal.com/api/rest/webhooks/
 */
final class PayPalGateway implements Gateway, SupportsCapture, SupportsRefunds
{
    public const NAME = 'paypal';

    /**
     * The documented webhook event types this driver maps. Anything else
     * (disputes, payouts, subscriptions) is refused, never guessed.
     *
     * PAYMENT.REFUND.* events describe the refund object, not the original
     * payment; they never mark a payment refunded.
     */
    private const EVENT_STATUSES = [
        'PAYMENT.CAPTURE.COMPLETED' => PaymentStatus::Succeeded,
        'PAYMENT.CAPTURE.PENDING' => PaymentStatus::Pending,
        'PAYMENT.CAPTURE.DENIED' => PaymentStatus::Failed,
        'PAYMENT.CAPTURE.REFUNDED' => PaymentStatus::Refunded,
        'PAYMENT.CAPTURE.REVERSED' => PaymentStatus::Failed,
        'PAYMENT.REFUND.PENDING' => PaymentStatus::Pending,
        'PAYMENT.REFUND.FAILED' => PaymentStatus::Failed,
        'CHECKOUT.ORDER.APPROVED' => PaymentStatus::Pending,
        'CHECKOUT.PAYMENT-APPROVAL.REVERSED' => PaymentStatus::Failed,
    ];

    private ?PayPalClient $resolvedClient = null;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?PayPalClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['client_id', 'client_secret']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createOrder($this->toPayload($request)), $request),
        );
    }

    /**
     * Capture an approved order. PayPal documents an empty capture body: the
     * full approved amount is taken, so a partial capture is refused instead
     * of silently taking more than asked.
     */
    public function capture(CaptureRequest $request): OperationResult
    {
        $this->assertConfigured(['client_id', 'client_secret']);

        if ($request->amount !== null) {
            throw new InvalidPaymentRequestException('PayPal captures the full approved order amount; the Orders v2 capture call takes no amount. Capture the whole order.');
        }

        $data = $this->client()->captureOrder($request->transactionId);
        $capture = $this->firstCapture($data);

        $status = strtoupper((string) ($capture['status'] ?? ''));
        $captureId = $capture['id'] ?? null;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'capture',
            status: match ($status) {
                'COMPLETED' => PaymentStatus::Succeeded,
                'PENDING' => PaymentStatus::Pending,
                default => PaymentStatus::Failed,
            },
            transactionId: is_scalar($captureId) && (string) $captureId !== '' ? (string) $captureId : null,
            amount: $this->captureAmount($capture),
            raw: $data,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['client_id', 'client_secret']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A PayPal refund needs the capture id (transactionId) the gateway returned, not the order id.');
        }

        $payload = [];

        // An omitted amount refunds whatever is left of the capture; a given
        // amount is a partial refund, sent as a decimal string.
        if ($request->amount !== null) {
            $payload['amount'] = [
                'currency_code' => $request->amount->currency,
                'value' => $request->amount->toDecimalString(),
            ];
        }

        if ($request->orderId !== null) {
            $payload['custom_id'] = $request->orderId;
        }

        $data = $this->client()->refundCapture(trim($request->transactionId), $payload);

        $status = strtoupper((string) ($data['status'] ?? ''));
        $refundId = $data['id'] ?? null;

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: match ($status) {
                'COMPLETED' => PaymentStatus::Refunded,
                'PENDING' => PaymentStatus::Pending,
                default => PaymentStatus::Failed,
            },
            transactionId: is_scalar($refundId) && (string) $refundId !== '' ? (string) $refundId : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $webhookId = $this->string('webhook_id');

        if ($webhookId === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paypal.webhook_id']);
        }

        // PayPal itself is the verifier: the five transmission headers plus
        // the received event go back to its verify-webhook-signature endpoint
        // and only SUCCESS is accepted. There is no local recipe to forge.
        $verify = [
            'auth_algo' => $this->header($headers, 'paypal-auth-algo'),
            'cert_url' => $this->header($headers, 'paypal-cert-url'),
            'transmission_id' => $this->header($headers, 'paypal-transmission-id'),
            'transmission_sig' => $this->header($headers, 'paypal-transmission-sig'),
            'transmission_time' => $this->header($headers, 'paypal-transmission-time'),
            'webhook_id' => $webhookId,
        ];

        foreach ($verify as $value) {
            if ($value === null) {
                throw InvalidSignatureException::forGateway(self::NAME);
            }
        }

        unset($payload['_raw']);

        $verify['webhook_event'] = $payload;

        $answer = $this->client()->verifyWebhookSignature($verify);
        $status = strtoupper((string) ($answer['verification_status'] ?? ''));

        if ($status !== 'SUCCESS') {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $type = strtoupper(trim((string) ($payload['event_type'] ?? '')));
        $resource = $payload['resource'] ?? null;

        if (! isset(self::EVENT_STATUSES[$type])) {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        if (! is_array($resource)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $resource */
        $status = self::EVENT_STATUSES[$type];

        $isOrder = str_starts_with($type, 'CHECKOUT.');
        $unit = $isOrder && is_array($resource['purchase_units'][0] ?? null) ? $resource['purchase_units'][0] : [];
        $amountData = $isOrder
            ? (is_array($unit['amount'] ?? null) ? $unit['amount'] : [])
            : (is_array($resource['amount'] ?? null) ? $resource['amount'] : []);

        $value = $amountData['value'] ?? '0';
        $currency = $amountData['currency_code'] ?? 'USD';

        $id = $resource['id'] ?? null;
        $reference = $isOrder
            ? ($unit['reference_id'] ?? null)
            : ($resource['custom_id'] ?? null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($id) ? (string) $id : '',
            orderId: is_scalar($reference) ? (string) $reference : null,
            reference: is_scalar($reference) ? (string) $reference : null,
            amount: Money::of(is_string($value) && $value !== '' ? $value : '0', is_string($currency) && $currency !== '' ? $currency : 'USD'),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($payload['create_time'] ?? null) && $payload['create_time'] !== '' ? $payload['create_time'] : null,
            raw: $resource,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $returnUrl = $request->redirectionUrl ?? $this->string('return_url');

        if ($returnUrl === null) {
            throw new InvalidPaymentRequestException('A PayPal order needs a return url (request or PAYPAL_RETURN_URL config) to bring the payer back after approval.');
        }

        $unit = [
            // reference_id links the order back to the merchant's reference;
            // custom_id travels onto the capture, so capture webhooks can be
            // matched to the same reference.
            'reference_id' => $request->reference,
            'custom_id' => $request->reference,
            'amount' => [
                'currency_code' => $request->amount->currency,
                'value' => $request->amount->toDecimalString(),
            ],
        ];

        if ($request->description !== null) {
            $unit['description'] = $request->description;
        }

        return [
            'intent' => 'CAPTURE',
            'purchase_units' => [$unit],
            'application_context' => [
                'return_url' => $returnUrl,
                'cancel_url' => $this->string('cancel_url') ?? $returnUrl,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $links = is_array($data['links'] ?? null) ? $data['links'] : [];
        $url = null;

        foreach ($links as $link) {
            if (! is_array($link)) {
                continue;
            }

            // The documented approval link is rel "approve"; the newer
            // JavaScript SDK v6 flow names the same redirect "payer-action".
            if (in_array($link['rel'] ?? null, ['approve', 'payer-action'], true) && is_string($link['href'] ?? null) && $link['href'] !== '') {
                $url = $link['href'];
                break;
            }
        }

        if ($url === null) {
            throw GatewayException::invalidResponse(self::NAME, 'create order');
        }

        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create order');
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
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function firstCapture(array $order): array
    {
        $units = is_array($order['purchase_units'] ?? null) ? $order['purchase_units'] : [];
        $captures = is_array($units[0]['payments']['captures'] ?? null) ? $units[0]['payments']['captures'] : [];
        $capture = $captures[0] ?? null;

        if (! is_array($capture)) {
            throw GatewayException::invalidResponse(self::NAME, 'capture order');
        }

        return $capture;
    }

    /**
     * @param  array<string, mixed>  $capture
     */
    private function captureAmount(array $capture): ?Money
    {
        $amount = is_array($capture['amount'] ?? null) ? $capture['amount'] : [];
        $value = $amount['value'] ?? null;
        $currency = $amount['currency_code'] ?? null;

        if (! is_string($value) || $value === '' || ! is_string($currency) || $currency === '') {
            return null;
        }

        return Money::of($value, $currency);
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

    private function client(): PayPalClient
    {
        if ($this->client instanceof PayPalClient) {
            return $this->client;
        }

        return $this->resolvedClient ??= new PayPalClient(
            $this->string('base_url') ?? 'https://api-m.paypal.com',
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
                $missing[] = 'tahseel.drivers.paypal.'.$key;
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
