<?php

declare(strict_types=1);

namespace Tahseel\Gateways\MyFatoorah;

use DateTimeImmutable;
use DateTimeZone;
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
 * MyFatoorah driver (Kuwait, Saudi Arabia and the rest of the Gulf), built on
 * the SendPayment invoice-link API and the signed webhook v2 events.
 *
 * MyFatoorah takes amounts in major units ("2.500" KWD). Its webhook signs a
 * documented field list with the webhook secret (HMAC-SHA-256, base64).
 *
 * @see https://docs.myfatoorah.com/docs/send-payment
 * @see https://docs.myfatoorah.com/docs/webhook-v2
 */
final class MyFatoorahGateway implements Gateway, SupportsRefunds
{
    public const NAME = 'myfatoorah';

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?IdempotencyStore $idempotency = null,
        private readonly ?MyFatoorahClient $client = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $this->assertConfigured(['api_key']);

        return IdempotentCreation::run(
            $this->idempotency,
            $request->idempotencyKey,
            $this->integer('idempotency_ttl', 86400),
            fn (): PaymentSession => $this->toSession($this->client()->sendPayment($this->toPayload($request)), $request),
        );
    }

    public function refund(RefundRequest $request): OperationResult
    {
        $this->assertConfigured(['api_key']);

        [$keyType, $key] = $this->refundKey($request);

        $payload = [
            'KeyType' => $keyType,
            'Key' => $key,
            'RefundChargeOnCustomer' => false,
            'ServiceChargeOnCustomer' => false,
            'Amount' => $request->amount !== null ? (float) $request->amount->toDecimalString() : null,
            'Comment' => $request->reason ?? 'Refund requested by the merchant',
        ];

        $payload = array_filter($payload, static fn (mixed $value): bool => $value !== null);

        $data = $this->client()->makeRefund($payload);

        // MakeRefund creates a request MyFatoorah's finance team executes, so
        // a clean response is a pending refund, not a completed one; the
        // REFUND_STATUS_CHANGED webhook carries the completion.
        return new OperationResult(
            gateway: self::NAME,
            operation: 'refund',
            status: PaymentStatus::Pending,
            transactionId: isset($data['RefundId']) && is_scalar($data['RefundId']) ? (string) $data['RefundId'] : null,
            orderId: $request->orderId,
            amount: $request->amount,
            raw: $data,
        );
    }

    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        $secret = $this->string('webhook_secret');

        if ($secret === null) {
            throw ConfigurationException::missing(self::NAME, ['tahseel.drivers.myfatoorah.webhook_secret']);
        }

        $data = $payload['Data'] ?? null;

        if (! is_array($data)) {
            throw GatewayException::invalidResponse(self::NAME, 'webhook');
        }

        /** @var array<string, mixed> $data */
        $code = is_array($payload['Event'] ?? null) ? ($payload['Event']['Code'] ?? null) : null;
        $signature = $this->header($headers, 'myfatoorah-signature');

        $event = match ($code) {
            1, '1' => $this->paymentEvent($data, $signature, $secret, $payload),
            2, '2' => $this->refundEvent($data, $signature, $secret, $payload),
            default => throw InvalidWebhookException::unsupportedType(self::NAME, is_scalar($code) ? (string) $code : 'unknown'),
        };

        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPayload(PaymentRequest $request): array
    {
        $payload = [
            // LNK: the link comes back to us; MyFatoorah emails/SMSes nobody.
            'NotificationOption' => 'LNK',
            'InvoiceValue' => (float) $request->amount->toDecimalString(),
            'DisplayCurrencyIso' => $request->amount->currency,
            'CustomerName' => trim($request->customer->firstName.' '.$request->customer->lastName),
            'CustomerReference' => $request->reference,
            'UserDefinedField' => $request->reference,
            'Language' => $this->string('language') ?? 'EN',
        ];

        $callback = $request->redirectionUrl ?? $this->string('callback_url');

        if ($callback !== null) {
            $payload['CallBackUrl'] = $callback;
            $payload['ErrorUrl'] = $this->string('error_url') ?? $callback;
        }

        $webhook = $request->notificationUrl ?? $this->string('webhook_url');

        if ($webhook !== null) {
            $payload['WebhookUrl'] = $webhook;
        }

        if ($request->customer->email !== null) {
            $payload['CustomerEmail'] = $request->customer->email;
        }

        if ($request->expirationSeconds !== null) {
            $payload['ExpiryDate'] = (new DateTimeImmutable('+'.$request->expirationSeconds.' seconds', new DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s');
        }

        if ($request->items !== []) {
            $items = [];

            foreach ($request->items as $item) {
                $items[] = [
                    'ItemName' => $item->name,
                    'Quantity' => $item->quantity,
                    'UnitPrice' => (float) $item->amount->toDecimalString(),
                ];
            }

            $payload['InvoiceItems'] = $items;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function toSession(array $data, PaymentRequest $request): PaymentSession
    {
        $url = $data['InvoiceURL'] ?? null;

        if (! is_string($url) || $url === '') {
            throw GatewayException::invalidResponse(self::NAME, 'SendPayment');
        }

        $invoiceId = $data['InvoiceId'] ?? null;

        if (! is_scalar($invoiceId) || (string) $invoiceId === '') {
            throw GatewayException::invalidResponse(self::NAME, 'SendPayment');
        }

        return new PaymentSession(
            gateway: self::NAME,
            reference: $request->reference,
            intentionId: (string) $invoiceId,
            orderId: (string) $invoiceId,
            checkoutUrl: $url,
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function paymentEvent(array $data, ?string $signature, string $secret, array $payload): WebhookEvent
    {
        if (! MyFatoorahSignature::verify(MyFatoorahSignature::paymentStatusString($data), $signature, $secret)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $invoice = is_array($data['Invoice'] ?? null) ? $data['Invoice'] : [];
        $transaction = is_array($data['Transaction'] ?? null) ? $data['Transaction'] : [];

        // The transaction status is inside the signed field list, so a value
        // we do not recognise is genuinely new: refuse it, never guess.
        $raw = strtoupper((string) ($transaction['Status'] ?? ''));

        $status = match ($raw) {
            'SUCCESS' => PaymentStatus::Succeeded,
            'FAILED', 'CANCELED', 'CANCELLED', 'EXPIRED', 'DECLINED' => PaymentStatus::Failed,
            'AUTHORIZE', 'AUTHORIZED', 'AUTHORISED', 'PENDING', '' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $raw),
        };

        $paymentId = $transaction['PaymentId'] ?? $transaction['Id'] ?? $invoice['Id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($paymentId) ? (string) $paymentId : '',
            orderId: isset($invoice['Id']) && is_scalar($invoice['Id']) ? (string) $invoice['Id'] : null,
            reference: $this->eventReference($invoice),
            amount: $this->eventAmount($data),
            success: $status === PaymentStatus::Succeeded,
            pending: $status === PaymentStatus::Pending,
            refunded: false,
            voided: false,
            createdAt: $this->eventDate($payload),
            raw: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function refundEvent(array $data, ?string $signature, string $secret, array $payload): WebhookEvent
    {
        if (! MyFatoorahSignature::verify(MyFatoorahSignature::refundStatusString($data), $signature, $secret)) {
            throw InvalidSignatureException::forGateway(self::NAME);
        }

        $refund = is_array($data['Refund'] ?? null) ? $data['Refund'] : [];
        $invoice = is_array($data['ReferencedInvoice'] ?? null) ? $data['ReferencedInvoice'] : [];

        $raw = strtoupper((string) ($refund['Status'] ?? ''));

        $status = match ($raw) {
            'REFUNDED' => PaymentStatus::Refunded,
            'CANCELED', 'CANCELLED', 'REJECTED', 'FAILED' => PaymentStatus::Failed,
            'PENDING', 'REQUESTED', '' => PaymentStatus::Pending,
            default => throw InvalidWebhookException::unsupportedType(self::NAME, $raw),
        };

        $refundId = $refund['Id'] ?? null;

        return new WebhookEvent(
            gateway: self::NAME,
            status: $status,
            transactionId: is_scalar($refundId) ? 'refund-'.(string) $refundId : '',
            orderId: isset($invoice['Id']) && is_scalar($invoice['Id']) ? (string) $invoice['Id'] : null,
            reference: null,
            amount: $this->eventAmount($data),
            success: false,
            pending: $status === PaymentStatus::Pending,
            refunded: $status === PaymentStatus::Refunded,
            voided: false,
            createdAt: $this->eventDate($payload),
            raw: $data,
        );
    }

    /**
     * We send the merchant's reference in both CustomerReference and
     * UserDefinedField; the v2 payload carries it back as
     * Invoice.ExternalIdentifier / Invoice.UserDefinedField.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function eventReference(array $invoice): ?string
    {
        foreach (['ExternalIdentifier', 'UserDefinedField', 'Reference'] as $key) {
            $value = $invoice[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function eventAmount(array $data): Money
    {
        $amount = is_array($data['Amount'] ?? null) ? $data['Amount'] : [];
        $value = $amount['ValueInBaseCurrency'] ?? $amount['ValueInDisplayCurrency'] ?? '0';
        $currency = $amount['BaseCurrency'] ?? $amount['DisplayCurrency'] ?? ($this->string('currency') ?? 'KWD');

        // Money holds two decimals; a three-decimal fils value (KWD and
        // friends) is rounded to hundredths here. Sub-hundredths of a dinar
        // are not representable in the package's amount type.
        $normalized = number_format((float) (is_scalar($value) ? (string) $value : '0'), 2, '.', '');

        return Money::of($normalized, is_string($currency) && $currency !== '' ? $currency : 'KWD');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function eventDate(array $payload): ?string
    {
        $date = is_array($payload['Event'] ?? null) ? ($payload['Event']['CreationDate'] ?? null) : null;

        return is_string($date) && $date !== '' ? $date : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function refundKey(RefundRequest $request): array
    {
        if ($request->transactionId !== null && trim($request->transactionId) !== '') {
            return ['PaymentId', trim($request->transactionId)];
        }

        if ($request->orderId !== null && trim($request->orderId) !== '') {
            return ['InvoiceId', trim($request->orderId)];
        }

        throw new InvalidPaymentRequestException('A MyFatoorah refund needs the PaymentId (transactionId) or the InvoiceId (orderId).');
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

    private function client(): MyFatoorahClient
    {
        if ($this->client instanceof MyFatoorahClient) {
            return $this->client;
        }

        return new MyFatoorahClient(
            $this->string('base_url') ?? 'https://api.myfatoorah.com',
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
                $missing[] = 'tahseel.drivers.myfatoorah.'.$key;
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
