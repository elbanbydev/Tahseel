<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers\Manual;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tahseel\Exceptions\DuplicateTransferReferenceException;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Gateways\Manual\ManualPayments;

/**
 * The customer's side: "I transferred, here is the reference and the receipt".
 *
 * The reference in the URL is the only credential, so it is generated
 * unguessable and the route is rate limited. Nothing sent here can touch the
 * amount, the status, or who gets paid.
 */
final readonly class ManualProofController
{
    public function __construct(private ManualPayments $payments) {}

    public function __invoke(Request $request, string $reference): JsonResponse
    {
        $config = (array) config('tahseel.drivers.manual.proof', []);
        $maxKb = max(1, (int) ($config['max_kb'] ?? 5120));
        $mimes = is_array($config['mimes'] ?? null) ? implode(',', array_map(strval(...), $config['mimes'])) : 'jpg,jpeg,png,webp,pdf';

        $validated = $request->validate([
            'transfer_reference' => ['nullable', 'string', 'max:120'],
            'proof' => ['nullable', 'file', 'mimes:'.$mimes, 'max:'.$maxKb],
        ]);

        $proof = $request->file('proof');
        $proof = $proof instanceof UploadedFile ? $proof : null;
        $transferReference = is_string($validated['transfer_reference'] ?? null) ? $validated['transfer_reference'] : null;

        if (($transferReference === null || trim($transferReference) === '') && $proof === null) {
            throw ValidationException::withMessages([
                'proof' => 'Send the transfer reference, a screenshot of the transfer, or both.',
            ]);
        }

        try {
            $payment = $this->payments->submitProof($reference, $transferReference, $proof);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        } catch (DuplicateTransferReferenceException|ManualPaymentClosedException $exception) {
            abort(409, $exception->getMessage());
        }

        return response()->json([
            'status' => $payment->status->value,
            'reference' => $payment->reference,
        ]);
    }
}
