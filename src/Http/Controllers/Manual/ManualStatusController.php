<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers\Manual;

use Illuminate\Http\JsonResponse;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Gateways\Manual\ManualPayments;

/**
 * The customer's page can poll this to show "waiting", "under review", "paid".
 *
 * It answers with the status and nothing else about the payment: no account
 * number, no name, no phone. The reference in the URL is the only credential.
 */
final readonly class ManualStatusController
{
    public function __construct(private ManualPayments $payments) {}

    public function __invoke(string $reference): JsonResponse
    {
        try {
            $payment = $this->payments->find($reference);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        }

        $status = $payment->status->isOpen() && $payment->hasExpired() ? 'expired' : $payment->status->value;

        return response()->json([
            'status' => $status,
            'reference' => $payment->reference,
            'amount' => $payment->payableLabel(),
            'expires_at' => $payment->expires_at?->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }
}
