<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers\Manual;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Models\ManualPayment;

/**
 * The merchant's side: see what came in, open the receipt, decide.
 *
 * Every action here is behind AuthorizeManualPanel, every write is a POST with
 * CSRF, and no request field can change an amount or reach a payment that is
 * not named in the URL.
 */
final readonly class ManualPanelController
{
    public function __construct(private ManualPayments $payments) {}

    public function index(Request $request): View
    {
        $filter = (string) $request->query('status', 'open');

        $query = ManualPayment::query()->orderByDesc('created_at')->limit(200);

        $query = match ($filter) {
            'approved' => $query->where('status', ManualPaymentStatus::Approved->value),
            'rejected' => $query->where('status', ManualPaymentStatus::Rejected->value),
            'all' => $query,
            default => $query->whereIn('status', [
                ManualPaymentStatus::Pending->value,
                ManualPaymentStatus::AwaitingReview->value,
            ]),
        };

        /** @var view-string $view */
        $view = 'tahseel::manual.index';

        return view($view, [
            'payments' => $query->get(),
            'filter' => in_array($filter, ['open', 'approved', 'rejected', 'all'], true) ? $filter : 'open',
        ]);
    }

    public function approve(Request $request, string $reference): RedirectResponse
    {
        return $this->decide($request, $reference, true);
    }

    public function reject(Request $request, string $reference): RedirectResponse
    {
        return $this->decide($request, $reference, false);
    }

    public function proof(string $reference): StreamedResponse
    {
        try {
            $payment = $this->payments->find($reference);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        }

        $path = $payment->proof_path;

        if ($path === null || $path === '') {
            abort(404);
        }

        $disk = Storage::disk($this->payments->disk());

        if (! $disk->exists($path)) {
            abort(404);
        }

        return $disk->download($path);
    }

    private function decide(Request $request, string $reference, bool $approve): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $note = is_string($validated['note'] ?? null) ? $validated['note'] : null;
        $by = 'user:'.(string) ($request->user()?->getAuthIdentifier() ?? 'unknown');

        try {
            $result = $approve
                ? $this->payments->approve($reference, $by, $note)
                : $this->payments->reject($reference, $by, $note);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        } catch (ManualPaymentClosedException $exception) {
            return back()->withErrors(['tahseel' => $exception->getMessage()]);
        }

        return back()->with('tahseel', $result['changed']
            ? ($approve ? 'Payment approved.' : 'Payment rejected.')
            : 'That payment was already decided; nothing changed.');
    }
}
