<?php

declare(strict_types=1);

namespace Tahseel\Gateways\PayTabs;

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
 * PayTabs driver: create a hosted payment page, redirect the customer to
 * it, and settle the state from the signed callback.
 *
 * Amounts are MAJOR units with decimals (500 is 500.00), on sales and
 * refunds alike.
 *
 * Two documented verification recipes exist and they are not the same:
 * the callback/IPN signs the whole raw body (hex HMAC-SHA-256 keyed by the
 * profile's Server Key, in a Signature header), while the browser return
 * post signs the sorted, URL-encoded, non-empty fields with the signature
 * removed. The callback is what this driver verifies; the return is never
 * trusted for money.
 *
 * The documented status set is closed: A authorised, H on hold for
 * anti-fraud review, P pending, V voided, E error, D declined, X expired.
 * Only A means paid - H and P are not - and anything outside the set is
 * refused rather than guessed.
 *
 * @see https://support.paytabs.com/en/support/solutions/articles/60000992876-3-2-1-hosted-payment-page-apis-initiating-the-payment
 * @see https://support.paytabs.com/en/support/solutions/articles/60000718961-how-to-verify-the-response-received-from-paytabs-signature-verification-
 * @see https://support.paytabs.com/en/support/solutions/articles/60000711358-what-is-response-code-vs-the-response-status-
 * @see https://support.paytabs.com/en/support/solutions/articles/60000807026-7-4-hosted-payment-page-apis-refund-transaction
 */
final class PayTabsGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'paytabs';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?PayTabsClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['profile_id', 'server_key']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->request($this->toPayload($request)), $request),
        );
    }

    /**
     * The documented read: POST /payment/query with the tran_ref.
     */
    public function fetchPaymentStatus(string $tranRef): OperationResult
    {
        $this->assertConfigured(['profile_id', 'server_key']);

        $tranRef = trim($tranRef);

        if ($tranRef === '') {
            throw new InvalidPaymentRequestException('Fetching a PayTabs transaction needs its tran_ref.');
        }

        $transaction = $this->client()->query([
            'profile_id' => $this->profileId(),
            'tran_ref' => $tranRef,
        ]);

        return $this->toResult('verify', $transaction, $tranRef);
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['profile_id', 'server_key']);

        if ($request->transactionId === null || trim($request->transactionId) === '') {
            throw new InvalidPaymentRequestException('A PayTabs refund needs the tran_ref of the original sale (transactionId).');
        }

        $tranRef = trim($request->transactionId);

        if ($request->amount === null) {
            // PayTabs has no "refund whatever was captured" call: the amount
            // is a required field on every refund, full or partial.
            throw new InvalidPaymentRequestException('PayTabs refunds need an explicit amount; the API has no full-refund default.');
        }

        $payload = [
            'profile_id' => $this->profileId(),
            'tran_type' => 'refund',
            'tran_class' => 'ecom',
            'tran_ref' => $tranRef,
            'cart_id' => $request->orderId ?? 'refund-'.$tranRef,
            'cart_currency' => $request->amount->currency,
            'cart_amount' => $this->wireAmount($request->amount),
            'cart_description' => $request->reason !== null && trim($request->reason) !== ''
                ? trim($request->reason)
                : 'Refund '.$tranRef,
        ];

        $refund = $this->client()->request($payload);
        $result = is_array($refund['payment_result'] ?? null) ? $refund['payment_result'] : [];

        // A refund carries its own tran_ref and its own payment_result.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $this->mapStatus($this->statusCode($result), 'refund'),
            transactionId: is_scalar($refund['tran_ref'] ?? null) ? (string) $refund['tran_ref'] : $tranRef,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $refund,
        );
    }

    /**
     * The documented callback/IPN: a JSON body whose Signature header is
     * the hex HMAC-SHA-256 of the whole raw body, keyed by the profile's
     * Server Key. The raw bytes are hashed, not the parsed array, so the
     * controller hands them over as _raw.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $raw = $payload['_raw'] ?? null;
        unset($payload['_raw']);

        $serverKey = $this->string('server_key');

        if ($serverKey === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paytabs.server_key']);
        }

        $signature = $this->header($headers, 'signature');

        if (! is_string($raw) || $raw === '' || $signature === null) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        if (! hash_equals(hash_hmac('sha256', $raw, $serverKey), strtolower(trim($signature)))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $this->toEvent($payload);
    }

    /**
     * @param  array<string, mixed>  $callback
     */
    private function toEvent(array $callback): WebhookEvent
    {
        $result = is_array($callback['payment_result'] ?? null) ? $callback['payment_result'] : [];
        $tranType = strtolower(trim((string) ($callback['tran_type'] ?? 'sale')));
        $status = $this->mapStatus($this->statusCode($result), $tranType);
        $reference = $this->field($callback, 'cart_id');

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: $this->field($callback, 'tran_ref'),
            orderId: $reference === '' ? null : $reference,
            reference: $reference === '' ? null : $reference,
            amount: $this->amountOf($callback),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            createdAt: is_string($result['transaction_time'] ?? null) ? $result['transaction_time'] : null,
            raw: $callback,
        );
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function toResult(string $operation, array $transaction, string $fallbackRef): OperationResult
    {
        $result = is_array($transaction['payment_result'] ?? null) ? $transaction['payment_result'] : [];

        return new OperationResult(
            gateway: self::NAME,
            operation: $operation,
            status: $this->mapStatus($this->statusCode($result), strtolower(trim((string) ($transaction['tran_type'] ?? 'sale')))),
            transactionId: $this->field($transaction, 'tran_ref') !== '' ? $this->field($transaction, 'tran_ref') : $fallbackRef,
            orderId: $this->field($transaction, 'cart_id') !== '' ? $this->field($transaction, 'cart_id') : null,
            amount: $this->amountOf($transaction),
            raw: $transaction,
        );
    }

    /**
     * The documented closed set. Only A is paid; H (anti-fraud hold) and P
     * (pending, cash methods or a manual refund) are not. An unknown code
     * is refused instead of guessed.
     *
     * @param  array<string, mixed>  $result
     */
    private function statusCode(array $result): string
    {
        return strtoupper(trim((string) ($result['response_status'] ?? '')));
    }

    private function mapStatus(string $code, string $tranType): PaymentStatus
    {
        $isRefund = $tranType === 'refund';
        $isVoid = in_array($tranType, ['void', 'release'], true);

        return match ($code) {
            'A' => match (true) {
                $isRefund => PaymentStatus::Refunded,
                $isVoid => PaymentStatus::Voided,
                default => PaymentStatus::Succeeded,
            },
            'H', 'P' => PaymentStatus::Pending,
            'V' => PaymentStatus::Voided,
            'E', 'D', 'X' => PaymentStatus::Failed,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, 'response_status ['.($code === '' ? 'missing' : $code).']'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $callback = $request->notificationUrl ?? $this->string('callback_url');
        $return = $request->redirectionUrl ?? $this->string('return_url');

        $payload = [
            'profile_id' => $this->profileId(),
            'tran_type' => 'sale',
            'tran_class' => 'ecom',
            'cart_id' => $request->reference,
            'cart_currency' => $request->amount->currency,
            'cart_amount' => $this->wireAmount($request->amount),
            'cart_description' => $request->description ?? $request->reference,
        ];

        if ($callback !== null) {
            $payload['callback'] = $callback;
        }

        if ($return !== null) {
            $payload['return'] = $return;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function toSession(array $response, PaymentRequest $request): PaymentSession
    {
        // The docs: redirect the customer to redirect_url.
        $url = $response['redirect_url'] ?? null;
        $tranRef = $response['tran_ref'] ?? null;

        if (! is_string($url) || $url === '' || ! is_scalar($tranRef) || (string) $tranRef === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create payment');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $tranRef,
            orderId: $request->reference,
            checkoutUrl: $url,
            raw: $response,
        );
    }

    /**
     * PayTabs takes MAJOR units with decimals (500 or 1.3). Whole amounts
     * go as integers, anything with minor units as a decimal string so no
     * float rounding can creep in.
     */
    private function wireAmount(Money $amount): int|string
    {
        return $amount->minor % 100 === 0
            ? intdiv($amount->minor, 100)
            : $amount->toDecimalString();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function amountOf(array $payload): Money
    {
        $value = $payload['cart_amount'] ?? '0';
        $currency = $payload['cart_currency'] ?? ($this->string('currency') ?? 'EGP');

        return Money::of(
            is_scalar($value) ? (string) $value : '0',
            is_string($currency) && $currency !== '' ? $currency : 'EGP',
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function field(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The browser return post is signed differently from the callback: the
     * fields with `signature` removed, empty fields dropped, keys sorted,
     * keys and values URL-encoded and joined with &, then hex HMAC-SHA-256
     * with the Server Key. The docs publish a worked example with a sample
     * key and its expected hex, which is a fixture test.
     *
     * A verified return still says nothing about the money - it is the
     * customer's browser posting back - so it is offered for display and
     * the callback stays the only thing that settles a payment.
     *
     * @param  array<string, mixed>  $post
     */
    public function verifyReturnSignature(array $post): bool
    {
        $serverKey = $this->string('server_key');

        if ($serverKey === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.paytabs.server_key']);
        }

        $signature = $post['signature'] ?? null;

        if (! is_string($signature) || $signature === '') {
            return false;
        }

        unset($post['signature']);

        $fields = array_filter($post, static fn (mixed $value): bool => is_scalar($value) && (string) $value !== '');

        ksort($fields);

        return hash_equals(hash_hmac('sha256', http_build_query($fields), $serverKey), strtolower(trim($signature)));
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

    private function profileId(): int
    {
        return (int) $this->string('profile_id');
    }

    private function client(): PayTabsClient
    {
        if ($this->client instanceof PayTabsClient) {
            return $this->client;
        }

        return new PayTabsClient(
            $this->string('base_url') ?? 'https://secure-egypt.paytabs.com',
            (string) $this->string('server_key'),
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
                $missing[] = 'tahseel.drivers.paytabs.'.$key;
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
