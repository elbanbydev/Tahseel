<?php

declare(strict_types=1);

namespace Tahseel\Gateways\MyFatoorah;

/**
 * Verifies the `myfatoorah-signature` header on MyFatoorah webhook v2 events.
 *
 * The recipe is MyFatoorah's own: join the documented fields for the event
 * type as `Key=Value` pairs in the documented order (null becomes the empty
 * string), HMAC-SHA-256 the UTF-8 string with the webhook secret in binary
 * mode, base64 the digest and compare with the header.
 *
 * @see https://docs.myfatoorah.com/docs/webhook-signature
 * @see https://docs.myfatoorah.com/docs/webhook-v2-payment-status-data-model
 */
final class MyFatoorahSignature
{
    /**
     * The signed fields of a PAYMENT_STATUS_CHANGED event, in order.
     *
     * @param  array<string, mixed>  $data  the webhook's Data object
     */
    public static function paymentStatusString(array $data): string
    {
        $invoice = is_array($data['Invoice'] ?? null) ? $data['Invoice'] : [];
        $transaction = is_array($data['Transaction'] ?? null) ? $data['Transaction'] : [];

        return self::pairs([
            'Invoice.Id' => $invoice['Id'] ?? null,
            'Invoice.Status' => $invoice['Status'] ?? null,
            'Transaction.Status' => $transaction['Status'] ?? null,
            'Transaction.PaymentId' => $transaction['PaymentId'] ?? null,
            'Invoice.ExternalIdentifier' => $invoice['ExternalIdentifier'] ?? null,
        ]);
    }

    /**
     * The signed fields of a REFUND_STATUS_CHANGED event, in order.
     *
     * @param  array<string, mixed>  $data  the webhook's Data object
     */
    public static function refundStatusString(array $data): string
    {
        $refund = is_array($data['Refund'] ?? null) ? $data['Refund'] : [];
        $amount = is_array($data['Amount'] ?? null) ? $data['Amount'] : [];
        $invoice = is_array($data['ReferencedInvoice'] ?? null) ? $data['ReferencedInvoice'] : [];

        return self::pairs([
            'Refund.Id' => $refund['Id'] ?? null,
            'Refund.Status' => $refund['Status'] ?? null,
            'Amount.ValueInBaseCurrency' => $amount['ValueInBaseCurrency'] ?? null,
            'ReferencedInvoice.Id' => $invoice['Id'] ?? null,
        ]);
    }

    public static function sign(string $signedString, string $secret): string
    {
        return base64_encode(hash_hmac('sha256', $signedString, $secret, true));
    }

    public static function verify(string $signedString, ?string $headerSignature, string $secret): bool
    {
        if ($headerSignature === null || $headerSignature === '') {
            return false;
        }

        return hash_equals(self::sign($signedString, $secret), $headerSignature);
    }

    /**
     * Null values become the empty string, exactly as the docs demand.
     *
     * @param  array<string, mixed>  $fields
     */
    private static function pairs(array $fields): string
    {
        $pairs = [];

        foreach ($fields as $key => $value) {
            $pairs[] = $key.'='.(is_scalar($value) ? (string) $value : '');
        }

        return implode(',', $pairs);
    }
}
