<?php

declare(strict_types=1);

namespace Tahseel\Gateways\Manual;

use Tahseel\Contracts\Gateway;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\WebhookEvent;
use Tahseel\Exceptions\UnsupportedOperationException;

/**
 * Vodafone Cash, InstaPay and anything else a customer pays by transferring
 * money to the merchant directly.
 *
 * There is no gateway here and nothing to sign: the customer transfers to the
 * merchant's wallet or InstaPay handle, quotes the reference this driver hands
 * back, and a human confirms the money arrived in the approval panel. That
 * decision raises PaymentSucceeded through the same events as a signed
 * callback, so the rest of the application does not care which it was.
 */
final class ManualGateway implements Gateway
{
    public const NAME = 'manual';

    public function __construct(private readonly ManualPayments $payments) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function createPayment(PaymentRequest $request): PaymentSession
    {
        $payment = $this->payments->open($request, $request->method);

        return new PaymentSession(
            gateway: self::NAME,
            reference: $payment->merchant_reference,
            intentionId: $payment->reference,
            orderId: $payment->reference,
            paymentReference: $payment->reference,
            expiresAt: $payment->expires_at?->toIso8601String(),
            raw: [
                'reference' => $payment->reference,
                'method' => $payment->method,
                'method_label' => $payment->method_label,
                'account' => $payment->account,
                'amount' => $payment->payableLabel(),
                'order_amount' => $payment->amountLabel(),
                'payable_minor' => $payment->payableMinor(),
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'expires_at' => $payment->expires_at?->toIso8601String(),
                'instructions' => sprintf(
                    'Transfer %s to %s (%s) and quote the reference %s. Your order is confirmed once the transfer is checked.',
                    $payment->payableLabel(),
                    $payment->account,
                    $payment->method_label,
                    $payment->reference,
                ),
            ],
        );
    }

    /**
     * Manual payments have no callbacks. Money is confirmed by a human in the
     * panel, so there is nothing a gateway could sign and nothing to trust here.
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = []): WebhookEvent
    {
        throw UnsupportedOperationException::forGateway(self::NAME, 'webhooks: confirm manual payments in the approval panel instead');
    }
}
