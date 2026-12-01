<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Geidea;

use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Data\LineItem;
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
 * Geidea driver: create a checkout session, send the payer to Geidea's hosted
 * checkout page, and verify the signed callback.
 *
 * Geidea takes amounts in major units ("250.00"), signs every create session
 * request with an HMAC of the request fields, and signs callbacks the same way
 * over the order it returns.
 *
 * Which payment methods the hosted page offers is decided by the merchant's
 * Geidea account, so PaymentRequest::$method is not used by this driver.
 *
 * @see https://docs.geidea.net/docs/geidea-checkout-v2
 */
final class GeideaGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'geidea';

    private const DEFAULT_CHECKOUT_URL = 'https://www.merchant.geidea.net/hpp/checkout/?{sessionId}';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?GeideaClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['public_key', 'api_password']);

        if ($this->callbackUrl($request) === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.geidea.callback_url']);
        }

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->createSession($this->toPayload($request)), $request),
        );
    }

    /**
     * Geidea refunds by order id, and requires the amount: its API has no
     * "refund the rest" call.
     */
    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['public_key', 'api_password']);

        $orderId = $this->orderId($request->orderId);
        $amount = $request->amount;

        if ($amount === null) {
            throw new InvalidPaymentRequestException('Geidea needs the amount to refund; pass it on the RefundRequest.');
        }

        $publicKey = (string) $this->string('public_key');
        $timestamp = now()->format('n/j/Y g:i:s A');
        $refundAmount = $amount->toDecimalString();

        $payload = [
            'orderId' => $orderId,
            'refundAmount' => $amount->toMajor(),
            'timestamp' => $timestamp,
            'signature' => GeideaSignature::refund($timestamp, $publicKey, $refundAmount, $orderId, (string) $this->string('api_password')),
        ];

        $callback = $this->string('refund_callback_url') ?? $this->string('callback_url');

        if ($callback !== null) {
            $payload['callbackUrl'] = $callback;
        }

        $data = $this->client()->refund($payload);

        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: $this->operationStatus($data),
            orderId: $orderId,
            amount: $amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $apiPassword = $this->string('api_password');

        if ($apiPassword === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.geidea.api_password']);
        }

        if (! GeideaSignature::verifyCallback($payload, $apiPassword, $this->string('public_key'))) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        return $this->toEvent($payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $publicKey = (string) $this->string('public_key');
        $apiPassword = (string) $this->string('api_password');
        $amount = $request->amount->toDecimalString();
        $currency = $request->amount->currency;
        $reference = $request->reference;
        $timestamp = $this->timestamp();

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'timestamp' => $timestamp,
            'merchantReferenceId' => $reference,
            'signature' => GeideaSignature::session($publicKey, $amount, $currency, $reference, $timestamp, $apiPassword),
            'callbackUrl' => (string) $this->callbackUrl($request),
            'paymentOperation' => 'Pay',
            'language' => $this->string('language') ?? 'en',
            'customer' => $this->customer($request),
        ];

        $return = $request->redirectionUrl ?? $this->string('return_url');

        if ($return !== null) {
            $payload['returnUrl'] = $return;
        }

        $order = [];

        if ($request->description !== null) {
            $order['description'] = $request->description;
        }

        $items = $this->items($request);

        if ($items !== []) {
            $order['items'] = $items;
        }

        if ($order !== []) {
            $payload['order'] = $order;
        }

        return $payload;
    }

    /**
     * @return array<string, string>
     */
    private function customer(PaymentRequest $request): array
    {
        $dial = $this->string('phone_country_code') ?? '+20';
        $phone = $request->customer->phone;

        $number = str_starts_with($phone, $dial) ? substr($phone, strlen($dial)) : ltrim($phone, '+');

        $customer = [
            'firstName' => $request->customer->firstName,
            'lastName' => $request->customer->lastName,
            'phoneNumber' => $number,
            'phonecountrycode' => $dial,
        ];

        if ($request->customer->email !== null) {
            $customer['email'] = $request->customer->email;
        }

        return $customer;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(PaymentRequest $request): array
    {
        return array_map(
            static fn (LineItem $item): array => [
                'merchantItemId' => $item->id ?? $item->name,
                'name' => $item->name,
                'description' => $item->description ?? $item->name,
                'count' => $item->quantity,
                'price' => $item->amount->toMajor(),
            ],
            $request->items,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $responseCode = $data['responseCode'] ?? null;

        if (is_scalar($responseCode) && (string) $responseCode !== '000') {
            throw GatewayException::fromResponse(self::NAME, 'create session', 200, $data);
        }

        $session = $data['session'] ?? null;

        if (! is_array($session) || ! is_string($session['id'] ?? null) || $session['id'] === '') {
            throw GatewayException::invalidResponse(self::NAME, 'create session');
        }

        $expiresAt = $session['expiryDate'] ?? null;

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: $session['id'],
            orderId: isset($session['paymentIntentId']) && is_scalar($session['paymentIntentId']) ? (string) $session['paymentIntentId'] : null,
            checkoutUrl: $this->checkoutUrl($session['id']),
            expiresAt: is_scalar($expiresAt) ? (string) $expiresAt : null,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function toEvent(array $payload): WebhookEvent
    {
        $order = $payload['order'] ?? null;

        if (! is_array($order)) {
            throw InvalidWebhookException::unsupportedType(self::NAME, 'callback without an order');
        }

        $responseCode = $order['responseCode'] ?? $payload['responseCode'] ?? null;
        $status = $this->status($order, $responseCode);

        // Geidea's signed `status` stays "Success" on a refund callback; the
        // detail lives in `detailedStatus` (per Geidea's sample callbacks, not
        // verified live). detailedStatus is NOT a signed field, so this is a
        // documented trust decision, recorded in the security audit.
        if ($status === PaymentStatus::Succeeded) {
            $detail = strtoupper((string) ($order['detailedStatus'] ?? ''));

            $status = match ($detail) {
                'REFUNDED', 'PARTIALLY_REFUNDED', 'PARTIALLYREFUNDED' => PaymentStatus::Refunded,
                'VOIDED' => PaymentStatus::Voided,
                default => $status,
            };
        }

        $currency = is_string($order['currency'] ?? null) ? $order['currency'] : ($this->string('currency') ?? 'EGP');
        $amount = $order['totalAmount'] ?? $order['amount'] ?? '0';

        // `timeStamp` is the signed per-callback time; `createdDate` is the
        // order's creation time, constant across its callbacks, so it can
        // never order them.
        $createdAt = isset($order['timeStamp']) && is_scalar($order['timeStamp'])
            ? (string) $order['timeStamp']
            : (isset($order['createdDate']) && is_scalar($order['createdDate']) ? (string) $order['createdDate'] : null);

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: $this->transactionId($order),
            orderId: isset($order['orderId']) && is_scalar($order['orderId']) ? (string) $order['orderId'] : null,
            reference: isset($order['merchantReferenceId']) && is_scalar($order['merchantReferenceId']) ? (string) $order['merchantReferenceId'] : null,
            amount: Money::of(GeideaSignature::amount($amount), $currency),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: $status === PaymentStatus::Voided,
            pan: null,
            createdAt: $createdAt,
            raw: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function status(array $order, mixed $responseCode): PaymentStatus
    {
        $status = strtoupper((string) ($order['status'] ?? ''));

        // Geidea asks merchants to trust a payment only when the status is
        // Success and both response codes are "000".
        if ($status === 'SUCCESS') {
            $code = is_scalar($responseCode) ? (string) $responseCode : '000';

            return $code === '000' ? PaymentStatus::Succeeded : PaymentStatus::Failed;
        }

        return match ($status) {
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentStatus::Refunded,
            'VOIDED' => PaymentStatus::Voided,
            'FAILED', 'FAILURE', 'DECLINED', 'CANCELLED', 'CANCELED', 'EXPIRED', 'REJECTED' => PaymentStatus::Failed,
            'INITIATED', 'INPROGRESS', 'IN_PROGRESS', 'PENDING', 'AUTHORIZED' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $status !== '' ? $status : 'unknown'),
        };
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function transactionId(array $order): string
    {
        $transactions = $order['transactions'] ?? null;

        if (is_array($transactions)) {
            $payId = null;
            $lastId = null;

            foreach ($transactions as $transaction) {
                if (! is_array($transaction) || ! is_scalar($transaction['transactionId'] ?? null)) {
                    continue;
                }

                $id = (string) $transaction['transactionId'];
                $lastId = $id;

                if (strtoupper((string) ($transaction['type'] ?? '')) === 'PAY') {
                    $payId = $id;
                }
            }

            if ($payId !== null) {
                return $payId;
            }

            if ($lastId !== null) {
                return $lastId;
            }
        }

        return isset($order['orderId']) && is_scalar($order['orderId']) ? (string) $order['orderId'] : '';
    }

    private function orderId(?string $id): string
    {
        if ($id === null || trim($id) === '') {
            throw new InvalidPaymentRequestException('Geidea refunds are addressed by the Geidea order id from the callback.');
        }

        return trim($id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function operationStatus(array $data): PaymentStatus
    {
        $order = is_array($data['order'] ?? null) ? $data['order'] : $data;
        $status = strtoupper((string) ($order['status'] ?? ''));

        return match ($status) {
            'SUCCESS' => PaymentStatus::Succeeded,
            'FAILED', 'FAILURE', 'DECLINED', 'CANCELLED', 'CANCELED', 'REJECTED' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };
    }

    private function checkoutUrl(string $sessionId): string
    {
        $template = $this->string('checkout_url') ?? self::DEFAULT_CHECKOUT_URL;

        return str_replace('{sessionId}', rawurlencode($sessionId), $template);
    }

    private function timestamp(): string
    {
        $timezone = $this->string('timezone');

        return ($timezone !== null ? now($timezone) : now())->format('Y/m/d H:i:s');
    }

    private function callbackUrl(PaymentRequest $request): ?string
    {
        return $request->notificationUrl ?? $this->string('callback_url');
    }

    private function client(): GeideaClient
    {
        if ($this->client instanceof GeideaClient) {
            return $this->client;
        }

        return new GeideaClient(
            $this->string('base_url') ?? 'https://api.merchant.geidea.net',
            (string) $this->string('public_key'),
            (string) $this->string('api_password'),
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
                $missing[] = 'tahseel.drivers.geidea.'.$key;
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
