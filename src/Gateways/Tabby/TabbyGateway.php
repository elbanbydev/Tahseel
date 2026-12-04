<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Tabby;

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
 * Tabby driver: the hosted checkout session, its notifications, capture and
 * refunds.
 *
 * Four things are worth saying plainly:
 *   - Tabby has no webhook signature. Its docs say you register a custom
 *     header with a secret you choose, and you check that header. That is the
 *     whole documented check, so this driver does exactly that in constant
 *     time and does not pretend to verify a body signature that does not
 *     exist.
 *   - An AUTHORIZED payment is not money yet. Only a captured payment is
 *     CLOSED and only CLOSED settles, so the driver implements capture and
 *     reports AUTHORIZED as pending rather than paid.
 *   - Webhooks send lowercase statuses ("authorized"), while the retrieve
 *     endpoint answers uppercase ("AUTHORIZED"). Both are read here.
 *   - The amount is a decimal string ("340.00"), not minor units, and only
 *     AED and SAR are documented currencies.
 *
 * @see https://docs.tabby.ai/pay-in-4-custom-integration/quick-start
 * @see https://docs.tabby.ai/pay-in-4-custom-integration/payment-processing
 * @see https://docs.tabby.ai/pay-in-4-custom-integration/webhooks
 */
final class TabbyGateway implements Gateway, SupportsCapture, SupportsRefunds
{
    public const NAME = 'tabby';

    /**
     * The documented payment statuses. Uppercase here because they are
     * normalised before lookup; the webhook's lowercase spelling is accepted
     * too.
     */
    private const STATUSES = [
        'CREATED' => PaymentStatus::Pending,
        'AUTHORIZED' => PaymentStatus::Pending,
        'CLOSED' => PaymentStatus::Succeeded,
        'REJECTED' => PaymentStatus::Failed,
        'EXPIRED' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?TabbyClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['secret_key', 'merchant_code']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            function () use ($request): PaymentSession {
                $payload = [
                    'payment' => $this->paymentPayload($request),
                    'lang' => $this->string('lang') ?? 'en',
                    'merchant_code' => (string) $this->string('merchant_code'),
                ];

                $urls = $this->merchantUrls($request);

                if ($urls !== []) {
                    $payload['merchant_urls'] = $urls;
                }

                $body = $this->client()->createSession($payload);
                $status = strtolower((string) ($body['status'] ?? ''));

                $payment = is_array($body['payment'] ?? null) ? $body['payment'] : [];
                $paymentId = $payment['id'] ?? null;

                if (! is_scalar($paymentId) || (string) $paymentId === '') {
                    throw GatewayException::invalidResponse(self::NAME, 'create session');
                }

                $paymentId = (string) $paymentId;

                // Tabby answers "rejected" when its pre-scoring says no: that
                // is not an error, but there is no page to send the customer
                // to either, so it is reported as one with Tabby's own reason.
                if ($status === 'rejected') {
                    throw new GatewayException('tabby: the session was rejected by Tabby pre-scoring, so there is no checkout page to send the customer to.');
                }

                $checkoutUrl = $this->webUrl($body);

                if ($checkoutUrl === null) {
                    throw GatewayException::invalidResponse(self::NAME, 'create session');
                }

                return new PaymentSession(
                    gateway: self::NAME,
                    reference: $request->reference,
                    intentionId: $paymentId,
                    orderId: $paymentId,
                    checkoutUrl: $checkoutUrl,
                    raw: $body,
                );
            },
        );
    }

    /**
     * Tabby's documented webhook authentication is a header you register
     * yourself: the request carries it, and you compare it with the value you
     * gave Tabby. There is no signature over the body.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_auth_value');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.tabby.webhook_auth_value']);
        }

        $header = strtolower($this->string('webhook_auth_header') ?? 'X-Auth-Key');
        $sent = $this->header($headers, $header);

        if ($sent === null || ! hash_equals($secret, $sent)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $status = $this->status($payload['status'] ?? null);
        $paymentId = $payload['id'] ?? null;

        if (! is_scalar($paymentId) || (string) $paymentId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        $order = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $captures = is_array($payload['captures'] ?? null) ? $payload['captures'] : [];
        $refunds = is_array($payload['refunds'] ?? null) ? $payload['refunds'] : [];

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: (string) $paymentId,
            orderId: (string) $paymentId,
            reference: is_scalar($order['reference_id'] ?? null) ? (string) $order['reference_id'] : null,
            amount: $this->money($payload['amount'] ?? null, $payload['currency'] ?? null)
                ?? Money::minor(0, (string) ($this->string('currency') ?? 'AED')),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $refunds !== [] && $status === PaymentStatus::Succeeded && $this->fullyRefunded($payload, $refunds),
            voided: false,
            createdAt: is_string($payload['created_at'] ?? null) ? $payload['created_at'] : null,
            raw: $payload + ['_captures' => $captures],
        );
    }

    public function capture(CaptureRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $payload = [];

        if ($request->amount instanceof Money) {
            $payload['amount'] = $request->amount->toDecimalString();
        }

        $payload['reference_id'] = 'capture-'.$request->transactionId;

        $body = $this->client()->capture($request->transactionId, $payload);
        $status = $this->status($body['status'] ?? null);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'capture',
            status: $status,
            transactionId: $request->transactionId,
            orderId: $request->transactionId,
            amount: $request->amount,
            raw: $body,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $paymentId = $request->transactionId ?? $request->orderId;

        if (! is_string($paymentId) || trim($paymentId) === '') {
            throw new InvalidPaymentRequestException('A Tabby refund needs the payment id Tabby returned.');
        }

        $amount = $request->amount;

        // Tabby's refund request always carries an amount: the same call
        // serves full and partial refunds, and the full one has to name the
        // captured total.
        if (! $amount instanceof Money) {
            throw new InvalidPaymentRequestException('A Tabby refund needs the amount to refund; Tabby has no amount-less full refund.');
        }

        $body = $this->client()->refund($paymentId, [
            'amount' => $amount->toDecimalString(),
            'reference_id' => 'refund-'.$paymentId,
        ]);

        // Tabby's docs say a refund reflects instantly and cannot be
        // cancelled, so a 200 is a refund that happened.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Refunded,
            transactionId: $paymentId,
            orderId: $paymentId,
            amount: $amount,
            raw: $body,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(PaymentRequest $request): array
    {
        $customer = $request->customer;
        $name = trim($customer->firstName.' '.$customer->lastName);

        if ($name === '') {
            throw new InvalidPaymentRequestException('Tabby needs the buyer\'s name.');
        }

        $email = $customer->email;

        if (! is_string($email) || trim($email) === '') {
            throw new InvalidPaymentRequestException('Tabby needs the buyer\'s email.');
        }

        $phone = $customer->phone;

        if (trim($phone) === '') {
            throw new InvalidPaymentRequestException('Tabby needs the buyer\'s mobile number.');
        }

        $items = [];

        foreach ($request->items as $item) {
            $items[] = [
                'title' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => $item->amount->toDecimalString(),
                'category' => $this->string('item_category') ?? 'General',
            ];
        }

        if ($items === []) {
            $items[] = [
                'title' => mb_substr($request->description ?? $request->reference, 0, 120),
                'quantity' => 1,
                'unit_price' => $request->amount->toDecimalString(),
                'category' => $this->string('item_category') ?? 'General',
            ];
        }

        return [
            'amount' => $request->amount->toDecimalString(),
            'currency' => $request->amount->currency,
            'buyer' => array_filter([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'dob' => $this->string('buyer_dob'),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
            'shipping_address' => [
                'city' => $this->string('shipping_city') ?? 'Dubai',
                'address' => $this->string('shipping_address') ?? 'Dubai',
                'zip' => $this->string('shipping_zip') ?? '00000',
            ],
            'order' => [
                'reference_id' => $request->reference,
                'items' => $items,
                'tax_amount' => '0.00',
                'shipping_amount' => '0.00',
                'discount_amount' => '0.00',
            ],
            'buyer_history' => [
                'registered_since' => $this->string('buyer_registered_since') ?? '2020-01-01T00:00:00Z',
                'loyalty_level' => $this->integer('buyer_loyalty_level', 0),
            ],
            'order_history' => [],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function merchantUrls(PaymentRequest $request): array
    {
        $urls = [];

        $success = $request->redirectionUrl ?? $this->string('success_url');

        if (is_string($success) && $success !== '') {
            $urls['success'] = $success;
        }

        foreach (['cancel' => 'cancel_url', 'failure' => 'failure_url'] as $key => $config) {
            $url = $this->string($config);

            if ($url !== null) {
                $urls[$key] = $url;
            }
        }

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function webUrl(array $body): ?string
    {
        $products = $body['configuration']['available_products'] ?? null;

        if (! is_array($products)) {
            return null;
        }

        foreach ($products as $product) {
            if (! is_array($product) || ! is_array($product[0] ?? null)) {
                continue;
            }

            $url = $product[0]['web_url'] ?? null;

            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int|string, mixed>  $refunds
     */
    private function fullyRefunded(array $payload, array $refunds): bool
    {
        $amount = $payload['amount'] ?? null;

        if (! is_scalar($amount)) {
            return false;
        }

        $total = 0.0;

        foreach ($refunds as $refund) {
            if (is_array($refund) && is_scalar($refund['amount'] ?? null)) {
                $total += (float) $refund['amount'];
            }
        }

        return $total > 0.0 && $total >= (float) $amount;
    }

    private function status(mixed $status): PaymentStatus
    {
        $code = strtoupper(trim((string) $status));

        if ($code === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        return self::STATUSES[$code] ?? throw InvalidWebhookException::unsupportedType(self::NAME, 'status ['.$code.']');
    }

    private function money(mixed $amount, mixed $currency): ?Money
    {
        if (! is_scalar($amount) || ! is_numeric($amount)) {
            return null;
        }

        $code = is_scalar($currency) ? strtoupper(trim((string) $currency)) : '';

        if ($code === '') {
            return null;
        }

        $minor = (int) round(((float) $amount) * (10 ** ($code === 'KWD' ? 3 : 2)));

        return Money::minor($minor, $code);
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

    private function client(): TabbyClient
    {
        if ($this->client instanceof TabbyClient) {
            return $this->client;
        }

        return new TabbyClient(
            $this->string('base_url') ?? 'https://api.tabby.ai',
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
                $missing[] = 'tahseel.drivers.tabby.'.$key;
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
