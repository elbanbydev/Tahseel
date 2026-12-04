<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Flutterwave;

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
 * Flutterwave driver: create a hosted checkout link, redirect the customer
 * to it, and let notifications plus the documented verify call settle the
 * state.
 *
 * Amounts are MAJOR units (7500 is 7,500 naira), on payments and refunds
 * alike - the opposite of Paystack and most of the other drivers.
 *
 * Webhooks carry no HMAC. Flutterwave echoes the dashboard's secret hash
 * verbatim in a `verif-hash` header, which proves only that the sender
 * knows the secret; the docs' own advice is to then re-query the verify
 * endpoint before giving value. Both are done here: the header is checked
 * in constant time first, then the authenticated read is the truth, so a
 * forged POST can never mark anything paid.
 *
 * Refund notifications are a different shape (a flat PascalCase object
 * with no event field) and are settled the same way, through GET
 * /v3/refunds/{id}.
 *
 * @see https://developer.flutterwave.com/api/charge/standard
 * @see https://developer.flutterwave.com/docs/webhooks
 * @see https://developer.flutterwave.com/api/transactions/verify-transaction
 * @see https://developer.flutterwave.com/docs/payment-operations/refunds
 */
final class FlutterwaveGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'flutterwave';

    /**
     * The documented transaction-status vocabulary mapped onto Tahseel's.
     * Anything unrecognised stays pending rather than being called a
     * success: the customer's money has not been confirmed either way.
     */
    private const PAYMENT_STATUSES = [
        'successful' => PaymentStatus::Succeeded,
        'failed' => PaymentStatus::Failed,
        'cancelled' => PaymentStatus::Failed,
        'canceled' => PaymentStatus::Failed,
        'pending' => PaymentStatus::Pending,
        'processing' => PaymentStatus::Pending,
    ];

    /**
     * The documented refund vocabulary. "completed" is deliberately NOT
     * money back: the docs define it as initiated and pending
     * disbursement. Only the completed-* statuses are finished.
     */
    private const REFUND_STATUSES = [
        'completed-mpgs' => PaymentStatus::Refunded,
        'completed-bank-transfer' => PaymentStatus::Refunded,
        'completed-momo' => PaymentStatus::Refunded,
        'completed-offline' => PaymentStatus::Refunded,
        'completed-preauth' => PaymentStatus::Refunded,
        'completed' => PaymentStatus::Pending,
        'pending-mpgs' => PaymentStatus::Pending,
        'pending-bank-transfer' => PaymentStatus::Pending,
        'pending-momo' => PaymentStatus::Pending,
        'processing' => PaymentStatus::Pending,
        'failed' => PaymentStatus::Failed,
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?FlutterwaveClient $client = null,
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
            fn (): PaymentSession => $this->toSession(
                $this->data('create payment', $this->client()->createPayment($this->toPayload($request))),
                $request,
            ),
        );
    }

    /**
     * The documented server-side check: GET /v3/transactions/{id}/verify.
     * This is the call Flutterwave tells you to make after the customer
     * comes back to redirect_url.
     */
    public function fetchPaymentStatus(string $id): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        $id = trim($id);

        if ($id === '') {
            throw new InvalidPaymentRequestException('Fetching a Flutterwave transaction needs its id (data.id).');
        }

        $transaction = $this->data('verify transaction', $this->client()->verifyTransaction($id));

        return new OperationResult(
            gateway: self::NAME,
            operation: 'verify',
            status: $this->mapPaymentStatus($transaction['status'] ?? null),
            transactionId: $this->idOf($transaction, $id),
            orderId: $this->referenceOf($transaction),
            amount: $this->amountOf($transaction),
            raw: $transaction,
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['secret_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A Flutterwave refund needs the transaction id (data.id) the gateway returned.');
        }

        $transactionId = trim($request->transactionId);

        // An omitted amount refunds the whole payment; an amount is a
        // partial refund, in MAJOR units.
        $payload = [];

        if ($request->amount !== null) {
            $payload['amount'] = $this->wireAmount($request->amount);
        }

        if ($request->reason !== null && trim($request->reason) !== '') {
            $payload['comments'] = trim($request->reason);
        }

        $refund = $this->data('refund', $this->client()->refund($transactionId, $payload));

        // The id in the response is the REFUND's own id (the docs' data.id),
        // which is what GET /v3/refunds/{id} takes; the payment id stays in
        // raw.tx_id. A "completed" refund is initiated, not finished, so the
        // honest status here is usually pending.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $this->mapRefundStatus($refund['status'] ?? null),
            transactionId: $this->idOf($refund, $transactionId),
            orderId: $request->orderId,
            amount: $request->amount ?? $this->amountOf($refund, 'amount_refunded'),
            raw: $refund,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        unset($payload['_raw']);

        // The documented shared secret, checked before anything in the
        // body is read, in constant time.
        $this->assertVerifHash($headers);

        // Refund notifications are their own documented shape: a flat
        // PascalCase object with no event field.
        if (! isset($payload['event']) && isset($payload['AmountRefunded'], $payload['TransactionId'])) {
            return $this->refundEvent($payload);
        }

        $event = $payload['event'] ?? null;

        if (! is_string($event) || strtolower(trim($event)) !== 'charge.completed') {
            throw InvalidWebhookException::unsupportedType(self::NAME, is_string($event) && trim($event) !== '' ? $event : 'unknown');
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $id = $data['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        // A failed payment arrives as charge.completed too, so the status is
        // never read from the event name. The notification is only a signal:
        // the authenticated verify call is the truth.
        return $this->toEvent(
            $this->data('verify transaction', $this->client()->verifyTransaction((string) $id)),
            (string) $id,
        );
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    private function refundEvent(array $notification): WebhookEvent
    {
        $id = $notification['id'] ?? null;

        if (! is_scalar($id) || (string) $id === '') {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        // Same rule as a charge: the payload is a signal, the documented
        // read is the truth.
        $refund = $this->data('fetch refund', $this->client()->fetchRefund((string) $id));
        $status = $this->mapRefundStatus($refund['status'] ?? $notification['status'] ?? null);
        $transactionId = $refund['transaction_id'] ?? $notification['TransactionId'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($transactionId) ? (string) $transactionId : '',
            orderId: null,
            reference: null,
            // Refund payloads carry no currency, so the configured one
            // labels the amount.
            amount: $this->amountOf($refund, 'amount_refunded'),
            success: $status === PaymentStatus::Refunded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($refund['created_at'] ?? null) ? $refund['created_at'] : null,
            raw: $refund,
        );
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function toEvent(array $transaction, string $fallbackId): WebhookEvent
    {
        $status = $this->mapPaymentStatus($transaction['status'] ?? null);
        $reference = $this->referenceOf($transaction);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: $this->idOf($transaction, $fallbackId),
            orderId: $reference,
            reference: $reference,
            amount: $this->amountOf($transaction),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: is_string($transaction['created_at'] ?? null) ? $transaction['created_at'] : null,
            raw: $transaction,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $redirectUrl = $request->redirectionUrl ?? $this->string('redirect_url');

        if ($redirectUrl === null) {
            throw new InvalidPaymentRequestException('A Flutterwave payment needs a redirect url (request or FLUTTERWAVE_REDIRECT_URL config).');
        }

        $email = $request->customer->email;

        if ($email === null || trim($email) === '') {
            throw new InvalidPaymentRequestException('Flutterwave requires a customer email on every payment; set one on the Customer.');
        }

        $payload = [
            'tx_ref' => $request->reference,
            'amount' => $this->wireAmount($request->amount),
            'currency' => $request->amount->currency,
            'redirect_url' => $redirectUrl,
            'customer' => [
                'email' => $email,
                'name' => trim($request->customer->firstName.' '.$request->customer->lastName),
                'phonenumber' => $request->customer->phone,
            ],
        ];

        // The documented session window is minutes, maximum 1440.
        if ($request->expirationSeconds !== null) {
            $payload['session_duration'] = min(1440, max(1, (int) ceil($request->expirationSeconds / 60)));
        }

        $paymentOptions = $this->string('payment_options');

        if ($paymentOptions !== null) {
            $payload['payment_options'] = $paymentOptions;
        }

        $title = $this->string('title');

        if ($title !== null) {
            $payload['customizations'] = ['title' => $title];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function toSession(array $payment, PaymentRequest $request): PaymentSession
    {
        // The docs: redirect the customer to the link in data.link.
        $url = $payment['link'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create payment');
        }

        // Flutterwave returns no transaction id at creation; the merchant's
        // own tx_ref is what every later read and callback is matched on.
        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: $request->reference,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $payment,
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function assertVerifHash(array $headers): void
    {
        $secret = $this->string('secret_hash');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.flutterwave.secret_hash']);
        }

        $received = $this->header($headers, 'verif-hash');

        if ($received === null || ! hash_equals($secret, $received)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }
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

    private function mapPaymentStatus(mixed $status): PaymentStatus
    {
        return self::PAYMENT_STATUSES[strtolower(trim((string) $status))] ?? PaymentStatus::Pending;
    }

    private function mapRefundStatus(mixed $status): PaymentStatus
    {
        return self::REFUND_STATUSES[strtolower(trim((string) $status))] ?? PaymentStatus::Pending;
    }

    /**
     * Flutterwave takes MAJOR units: the docs' own examples send 7500 for
     * 7,500 naira. Whole amounts go as integers, anything with minor units
     * as a decimal string so no float rounding can creep in.
     */
    private function wireAmount(Money $amount): int|string
    {
        return $amount->minor % 100 === 0
            ? intdiv($amount->minor, 100)
            : $amount->toDecimalString();
    }

    /**
     * Flutterwave reports MAJOR units: `amount` on a transaction,
     * `amount_refunded` on a refund.
     *
     * @param  array<string, mixed>  $payload
     */
    private function amountOf(array $payload, string $key = 'amount'): Money
    {
        $value = $payload[$key] ?? 0;
        $currency = $payload['currency'] ?? $this->string('currency') ?? 'NGN';

        return Money::of(
            is_scalar($value) ? (string) $value : '0',
            is_string($currency) && $currency !== '' ? $currency : 'NGN',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function idOf(array $payload, string $fallback): string
    {
        $id = $payload['id'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : $fallback;
    }

    /**
     * The merchant reference, which Flutterwave echoes back as tx_ref.
     *
     * @param  array<string, mixed>  $payload
     */
    private function referenceOf(array $payload): ?string
    {
        $reference = $payload['tx_ref'] ?? null;

        return is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null;
    }

    /**
     * The v3 envelope is {status, message, data}. The refund read is
     * documented with a bare object, so both shapes are accepted.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function data(string $operation, array $body): array
    {
        $data = $body['data'] ?? null;

        if (is_array($data)) {
            return $data;
        }

        if (array_key_exists('data', $body) || array_key_exists('message', $body)) {
            // An envelope whose data is null: nothing usable came back.
            throw GatewayException::invalidResponse(self::NAME, $operation);
        }

        return $body;
    }

    private function client(): FlutterwaveClient
    {
        if ($this->client instanceof FlutterwaveClient) {
            return $this->client;
        }

        return new FlutterwaveClient(
            $this->string('base_url') ?? 'https://api.flutterwave.com/v3',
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
                $missing[] = 'tahseel.drivers.flutterwave.'.$key;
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
