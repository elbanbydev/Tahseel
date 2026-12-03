<?php

declare(strict_types=1);

namespace Tahseel\Gateways\MercadoPago;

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
 * Mercado Pago driver: create a Checkout Pro preference, redirect the
 * payer to its hosted init_point, and let signed notifications plus a
 * server-side fetch settle the state.
 *
 * Unlike most gateways, amounts here are MAJOR units with decimals
 * (199.9), on both preferences and refunds. Notifications carry no
 * status: the documented practice is to treat the payload as a change
 * signal and fetch the payment for the truth, which is what the webhook
 * parser does. The x-signature recipe is followed to the letter:
 * "id:{data.id};request-id:{x-request-id};ts:{ts};" HMAC-SHA-256 hex
 * keyed by the dashboard webhook secret, compared in constant time, with
 * a 300-second tolerance on the millisecond timestamp.
 *
 * @see https://www.mercadopago.com/developers/en/docs/your-integrations/notifications/webhooks
 * @see https://www.mercadopago.com/developers/en/docs/checkout-pro-preferences/create-payment-preference
 * @see https://www.mercadopago.com/developers/en/docs/checkout-api-payments/response-handling/query-results
 */
final class MercadoPagoGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'mercadopago';

    /**
     * The documented payment-status vocabulary mapped onto Tahseel's.
     * in_process/pending/authorized are money in motion, not settled.
     * charged_back is the payer disowning the charge, so it is a failure,
     * not a refund.
     */
    private const PAYMENT_STATUSES = [
        'approved' => PaymentStatus::Succeeded,
        'in_process' => PaymentStatus::Pending,
        'pending' => PaymentStatus::Pending,
        'authorized' => PaymentStatus::Pending,
        'in_mediation' => PaymentStatus::Pending,
        'rejected' => PaymentStatus::Failed,
        'cancelled' => PaymentStatus::Failed,
        'charged_back' => PaymentStatus::Failed,
        'refunded' => PaymentStatus::Refunded,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?MercadoPagoClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['access_token']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createPreference($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented server-side status check: GET /v1/payments/{id}.
     */
    public function fetchPaymentStatus(string $id): OperationResult
    {
        $this->assertConfigured(['access_token']);

        if (trim($id) === '') {
            throw new InvalidPaymentRequestException('Fetching a Mercado Pago payment needs its numeric payment id.');
        }

        $payment = $this->client()->fetchPayment(trim($id));

        return $this->toResult('verify', $payment, $id);
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['access_token']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Mercado Pago refund needs the payment id (transactionId) the gateway returned.');
        }

        // An empty body refunds the whole approved payment; an amount is a
        // partial refund in MAJOR units, the documented convention here.
        $payload = [];

        if ($request->amount !== null) {
            $payload['amount'] = $request->amount->toMajor();
        }

        // The documented X-Idempotency-Key header: a deterministic key
        // keeps a retried refund single.
        $idempotencyKey = 'tahseel-refund-'.trim($request->transactionId).'-'.($request->amount?->toMinor() ?? 'full');

        $refund = $this->client()->refund(trim($request->transactionId), $payload, $idempotencyKey);

        // approved is money gone; pending/in_process is honestly pending.
        $status = match (strtolower((string) ($refund['status'] ?? ''))) {
            'approved' => PaymentStatus::Refunded,
            'rejected' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $status,
            transactionId: is_scalar($refund['id'] ?? null) ? (string) $refund['id'] : $request->transactionId,
            orderId: $request->orderId,
            amount: $request->amount ?? null,
            raw: $refund,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        $this->verifySignature($payload, $query, $headers);

        // Only payment notifications carry a state this driver reports;
        // anything else is refused, never guessed.
        $type = strtolower(trim((string) ($payload['type'] ?? '')));

        if ($type !== 'payment') {
            throw InvalidWebhookException::unsupportedType(self::NAME, $type === '' ? 'unknown' : $type);
        }

        $data = $payload['data'] ?? null;
        // The data.id rides in the body and/or the query string.
        $paymentId = (is_array($data) ? ($data['id'] ?? null) : null) ?? ($query['data.id'] ?? null);

        if (! is_scalar($paymentId) || (string) $paymentId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        // The documented contract: the notification is only a signal, the
        // payment resource is the truth. Fetch it.
        $payment = $this->client()->fetchPayment((string) $paymentId);
        $status = $this->mapPaymentStatus($payment['status'] ?? null);
        $reference = is_scalar($payment['external_reference'] ?? null) ? (string) $payment['external_reference'] : null;
        $createdAt = $payment['date_approved'] ?? $payment['date_created'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : (string) $paymentId,
            orderId: $reference,
            reference: $reference,
            amount: $this->amountOf($payment),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($createdAt) && $createdAt !== '' ? $createdAt : null,
            raw: $payment,
        );
    }

    /**
     * The documented recipe, followed to the letter: x-signature carries
     * "ts=<ms>,v1=<hex>"; the signed manifest is
     * "id:{data.id};request-id:{x-request-id};ts:{ts};" with the data.id
     * lowercased when alphanumeric and absent values dropping their pair;
     * HMAC-SHA-256 hex keyed by the dashboard webhook secret, compared in
     * constant time; the millisecond timestamp gets a 300-second
     * tolerance (the official SDKs' default).
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    private function verifySignature(array $payload, array $query, array $headers): void
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.mercadopago.webhook_secret']);
        }

        $header = $this->header($headers, 'x-signature');

        if ($header === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $ts = null;
        $signature = null;

        foreach (explode(',', $header) as $part) {
            $pieces = explode('=', trim($part), 2);

            if (count($pieces) !== 2) {
                continue;
            }

            if ($pieces[0] === 'ts') {
                $ts = $pieces[1];
            } elseif ($pieces[0] === 'v1') {
                $signature = $pieces[1];
            }
        }

        if ($ts === null || ! ctype_digit($ts) || $signature === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        // data.id arrives as a query param on the notification url and/or
        // inside the body; the manifest uses it lowercased when present.
        $dataId = $query['data.id'] ?? (is_array($payload['data'] ?? null) ? ($payload['data']['id'] ?? null) : null);
        $requestId = $this->header($headers, 'x-request-id');

        $manifest = '';

        if (is_scalar($dataId) && (string) $dataId !== '') {
            $manifest .= 'id:'.strtolower((string) $dataId).';';
        }

        if ($requestId !== null) {
            $manifest .= 'request-id:'.$requestId.';';
        }

        $manifest .= 'ts:'.$ts.';';

        if (! hash_equals(hash_hmac('sha256', $manifest, $secret), strtolower(trim($signature)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        // ts is milliseconds; the official SDKs tolerate 300 seconds.
        if (abs((int) (microtime(true) * 1000) - (int) $ts) > $this->integer('webhook_tolerance', 300) * 1000) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }
    }

    private function mapPaymentStatus(mixed $status): PaymentStatus
    {
        return self::PAYMENT_STATUSES[strtolower((string) $status)] ?? PaymentStatus::Pending;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function toResult(string $operation, array $payment, string $fallbackId): OperationResult
    {
        return new OperationResult(
            gateway: self::NAME,
            operation: $operation,
            status: $this->mapPaymentStatus($payment['status'] ?? null),
            transactionId: is_scalar($payment['id'] ?? null) ? (string) $payment['id'] : $fallbackId,
            orderId: is_scalar($payment['external_reference'] ?? null) ? (string) $payment['external_reference'] : null,
            amount: $this->amountOf($payment),
            raw: $payment,
        );
    }

    /**
     * Amounts are documented as MAJOR units with decimals, so the payment
     * entity's transaction_amount converts back to minor units.
     *
     * @param  array<string, mixed>  $payment
     */
    private function amountOf(array $payment): Money
    {
        $amount = $payment['transaction_amount'] ?? 0;
        $currency = $payment['currency_id'] ?? ($this->string('currency') ?? 'BRL');

        $currency = is_string($currency) && $currency !== '' ? $currency : 'BRL';

        return Money::of(is_numeric($amount) ? (string) $amount : '0', $currency);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $callback = $request->redirectionUrl ?? $this->string('success_url');

        if ($callback === null) {
            throw new InvalidPaymentRequestException('A Mercado Pago preference needs a success return url (request or MERCADOPAGO_SUCCESS_URL config).');
        }

        // unit_price is a MAJOR-unit decimal - the one gateway that does
        // not take minor units.
        $payload = [
            'items' => [[
                'title' => $request->description ?? $request->reference,
                'quantity' => 1,
                'unit_price' => $request->amount->toMajor(),
                'currency_id' => $request->amount->currency,
            ]],
            'external_reference' => $request->reference,
            'back_urls' => [
                'success' => $callback,
                'pending' => $this->string('pending_url') ?? $callback,
                'failure' => $this->string('failure_url') ?? $callback,
            ],
            'auto_return' => 'approved',
        ];

        $payer = [];

        if (trim($request->customer->firstName) !== '') {
            $payer['name'] = $request->customer->firstName;
        }

        if (trim($request->customer->lastName) !== '') {
            $payer['surname'] = $request->customer->lastName;
        }

        if ($request->customer->email !== null) {
            $payer['email'] = $request->customer->email;
        }

        if ($payer !== []) {
            $payload['payer'] = $payer;
        }

        if ($request->expirationSeconds !== null) {
            // The documented pair bounds the preference's validity window.
            $payload['expires'] = true;
            $payload['expiration_date_from'] = date('c');
            $payload['expiration_date_to'] = date('c', time() + $request->expirationSeconds);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $preference
     */
    private function toSession(array $preference, PaymentRequest $request): PaymentSession
    {
        // The docs are explicit: redirect to init_point, never
        // sandbox_init_point.
        $url = $preference['init_point'] ?? null;
        $id = $preference['id'] ?? null;

        if (! is_string($url) || $url === '' || ! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create preference');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $id,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $preference,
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

    private function client(): MercadoPagoClient
    {
        if ($this->client instanceof MercadoPagoClient) {
            return $this->client;
        }

        return new MercadoPagoClient(
            $this->string('base_url') ?? 'https://api.mercadopago.com',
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
                $missing[] = 'tahseel.drivers.mercadopago.'.$key;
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
